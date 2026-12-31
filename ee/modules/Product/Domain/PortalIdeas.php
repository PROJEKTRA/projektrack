<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\I18n\Formats;
use App\Licensing\EditionGate;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\ServiceDesk\Contracts\PortalCustomers;

/**
 * What a contact of a customer sees and does with ideas (S-2071). Every query starts from the customers of the visitor.
 * An idea is theirs only when it was sent from the portal: naming a customer on an idea of the team shows them nothing.
 * Of all others they get the title for outside, state and answer, field by field, and never that there is more.
 *
 * @phpstan-type Shown array{id: string, title: string, state: string, answer: string|null, product: string, ours: bool, open: bool, voted: bool, votes: int|null, by?: string, at?: string, company?: string, description?: string|null}
 */
final class PortalIdeas
{
    /** So many ideas one account sends within an hour. */
    public const int PER_HOUR = 10;

    private const int PAGE = 50;

    /** @var array<string, string>|null */
    private ?array $products = null;

    public function __construct(private readonly PortalCustomers $portal, private readonly History $history, private readonly EditionGate $editions, private readonly ModuleRegistry $modules, private readonly Formats $formats) {}

    /** @return array<string, string> id => name of the products that take ideas now */
    public function products(): array
    {
        if ($this->products === null) {
            $this->products = [];
            if ($this->editions->allows($this->modules->get('product')->edition)) {
                foreach (Product::query()->where('portal_open', true)->where('state', 'active')->orderBy('name')->orderBy('id')->get(['id', 'name']) as $product) {
                    $this->products[$product->id] = $product->name;
                }
            }
        }

        return $this->products;
    }

    /** Whether the visitor has something to read or to write here. */
    public function isThere(): bool
    {
        return $this->portal->customers() !== [] && ($this->products() !== [] || $this->ours()->exists());
    }

    /** @return array{rows: list<Shown>, more: bool} the newest first */
    public function rows(bool $ours, int $page): array
    {
        $found = ($ours ? $this->ours() : $this->visible())->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get();

        return ['rows' => $this->show(array_values($found->take(self::PAGE)->all())), 'more' => $found->count() > self::PAGE];
    }

    /** @return Shown with the text, when it is an idea of the own customer */
    public function one(string $id): array
    {
        $idea = $this->visible()->findOrFail($id);
        $shown = $this->show([$idea])[0];

        return $shown['ours'] ? [...$shown, 'description' => $idea->description] : $shown;
    }

    public function send(string $productId, ?string $companyId, string $title, ?string $description): Idea
    {
        $user = $this->portal->visitor();
        $customers = $this->portal->customers();
        isset($this->products()[$productId]) || $this->refuse('product_id', 'product:portal.errors.product');
        $companyId ??= count($customers) === 1 ? (string) array_key_first($customers) : '';
        isset($customers[$companyId]) || $this->refuse('company_id', 'product:portal.errors.company');

        return DB::transaction(function () use ($user, $productId, $companyId, $title, $description, $customers): Idea {
            // Two ideas at once wait for each other, and an account that ended meanwhile sends none.
            abort_if(User::query()->lockForUpdate()->findOrFail($user->id)->deactivated_at !== null, 404);
            $latest = Idea::query()->where('author_id', $user->id)->where('created_at', '>', now()->subHour())->orderByDesc('created_at')->limit(self::PER_HOUR)->get();
            if ($latest->count() >= self::PER_HOUR) {
                $this->refuse('title', 'product:portal.errors.many', ['n' => self::PER_HOUR, 'time' => $latest->last()?->created_at->copy()->addHour()->setTimezone($this->formats->for($user)->timezone)->format('H:i') ?? '']);
            }
            $idea = new Idea(['product_id' => $productId, 'title' => $title, 'description' => $description, 'state' => 'new', 'author_id' => $user->id, 'company_id' => $companyId]);
            $this->history->save('idea', $idea, [], $user);
            IdeaRequest::query()->create(['idea_id' => $idea->id, 'company_id' => $companyId, 'contact_id' => $customers[$companyId]['contact_id']]);
            $this->note($idea, $user, $companyId, $customers[$companyId]['contact_id']);

            return $idea;
        }, 3);
    }

    /** The vote counts for the customer the idea is from, or for the first one of the visitor. */
    public function vote(string $id): void
    {
        $idea = $this->votable($id);
        $customers = $this->portal->customers();
        $company = isset($customers[$idea->company_id]) ? (string) $idea->company_id : (string) array_key_first($customers);
        $this->note($idea, $this->portal->visitor(), $company, $customers[$company]['contact_id']);
    }

    public function unvote(string $id): void
    {
        IdeaVote::query()->where('idea_id', $this->votable($id)->id)->where('user_id', $this->portal->visitor()->id)->delete();
    }

    private function note(Idea $idea, User $user, string $companyId, string $contactId): void
    {
        IdeaVote::query()->createOrFirst(['idea_id' => $idea->id, 'user_id' => $user->id], ['company_id' => $companyId, 'contact_id' => $contactId]);
    }

    private function votable(string $id): Idea
    {
        return $this->visible()->whereIn('product_id', array_keys($this->products()))->findOrFail($id);
    }

    /** @return Builder<Idea> */
    private function ours(): Builder
    {
        return Idea::query()->whereIn('company_id', array_keys($this->portal->customers()));
    }

    /** @return Builder<Idea> */
    private function visible(): Builder
    {
        $customers = array_keys($this->portal->customers());

        return $customers === [] ? Idea::query()->whereKey([]) : Idea::query()->where(fn (Builder $any) => $any->whereIn('company_id', $customers)
            ->orWhere(fn (Builder $marked) => $marked->where('outside', true)->whereIn('product_id', array_keys($this->products()))));
    }

    /**
     * @param  list<Idea>  $ideas
     * @return list<Shown>
     */
    private function show(array $ideas): array
    {
        $customers = $this->portal->customers();
        $me = $this->portal->visitor()->id;
        $ids = array_map(fn (Idea $i): string => $i->id, $ideas);
        $mine = Lists::strings(IdeaVote::query()->whereIn('idea_id', $ids)->where('user_id', $me)->pluck('idea_id'));
        $products = Product::query()->whereIn('id', array_unique(array_map(fn (Idea $i): string => $i->product_id, $ideas)))->get()->keyBy('id');
        // Counted only where the product shows it.
        $counted = array_map(fn (Idea $i): string => $i->id, array_filter($ideas, fn (Idea $i): bool => $products->get($i->product_id)?->portal_votes === true));
        $votes = array_count_values(Lists::strings(IdeaVote::query()->whereIn('idea_id', $counted)->pluck('idea_id')));
        $ours = fn (Idea $i): bool => isset($customers[$i->company_id]);
        // Names of the own colleagues only.
        $people = User::query()->whereIn('id', array_map(fn (Idea $i): string => $i->author_id, array_filter($ideas, $ours)))->get(['id', 'name'])->keyBy('id');

        return array_map(function (Idea $i) use ($customers, $mine, $products, $votes, $ours, $people): array {
            $product = $products->get($i->product_id);
            $own = $ours($i);

            return [
                'id' => $i->id, 'title' => $own ? $i->title : (string) $i->outside_title, 'state' => $i->state, 'answer' => $i->answer, 'product' => $product->name ?? '', 'ours' => $own, 'open' => isset($this->products()[$i->product_id]),
                'voted' => in_array($i->id, $mine, true), 'votes' => $product?->portal_votes === true ? $votes[$i->id] ?? 0 : null,
                ...($own ? ['by' => $people->get($i->author_id)->name ?? '', 'at' => $i->created_at->toIso8601String(), 'company' => count($customers) > 1 ? $customers[$i->company_id]['name'] : ''] : []),
            ];
        }, $ideas);
    }

    /** @param array<string, scalar> $args */
    private function refuse(string $field, string $text, array $args = []): never
    {
        throw ValidationException::withMessages([$field => __($text, $args)]);
    }
}
