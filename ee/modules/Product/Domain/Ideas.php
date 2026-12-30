<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Models\StoredFile;
use App\Models\User;
use App\Support\Contains;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;

/**
 * Ideas of a product, votes for them and who asked (S-1941). The caller checks the permissions, except the one to see
 * customers: whoever has not got it reads how many asked and no name.
 *
 * @phpstan-type Row array{id: string, title: string, description: string|null, state: string, answer: string|null, votes: int, voted: bool, customers: int, author: string, at: string, from_customer: bool, company: string|null, outside: bool, outside_title: string|null}
 * @phpstan-type Asked array{id: string, company_id: string, company: string, contact: string|null, voted: bool}
 */
final class Ideas
{
    private const int MAX_FILES = 20;

    /** So many titles are compared with what somebody types, the newest first. */
    private const int COMPARED = 2000;

    public function __construct(private readonly Access $access, private readonly History $history, private readonly AuditLog $audit, private readonly FileStore $files, private readonly CompanyDirectory $companies, private readonly ContactDirectory $contacts) {}

    public function find(Product $product, string $id): Idea
    {
        return Idea::query()->where('product_id', $product->id)->findOrFail($id);
    }

    /** Whoever writes an idea is for it. */
    public function suggest(Product $product, string $title, ?string $description, ?string $companyId, ?string $contactId, User $author): Idea
    {
        return DB::transaction(function () use ($product, $title, $description, $companyId, $contactId, $author): Idea {
            $idea = new Idea(['product_id' => $product->id, 'title' => $title, 'description' => $description, 'state' => 'new', 'author_id' => $author->id]);
            $this->history->save('idea', $idea, [], $author);
            $this->vote($idea, $author);
            if ($companyId !== null) {
                $this->ask($idea, $companyId, $contactId, $author);
            }

            return $idea;
        }, 3);
    }

    public function change(Idea $idea, string $title, ?string $description, User $actor): void
    {
        DB::transaction(function () use ($idea, $title, $description, $actor): void {
            $idea = Idea::query()->lockForUpdate()->findOrFail($idea->id);
            $idea->fill(['title' => $title, 'description' => $description]);
            $this->history->save('idea', $idea, ['title', 'description'], $actor);
        }, 3);
    }

    /** The own idea as long as nobody has decided about it, or who decides. The words of a customer are changed by nobody. */
    public function mayChange(Idea $idea, User $user): bool
    {
        return $idea->company_id === null && ($this->access->may($user, 'product.ideas.manage') || ($idea->author_id === $user->id && $idea->state === 'new' && $this->access->may($user, 'product.ideas.submit')));
    }

    /** Shows it to every customer in the portal by this title; null takes that back (S-2071). */
    public function mark(Product $product, Idea $idea, ?string $title, User $actor): void
    {
        DB::transaction(function () use ($product, $idea, $title, $actor): void {
            $idea = Idea::query()->lockForUpdate()->findOrFail($idea->id);
            // The title stays for the next time.
            $idea->fill(['outside' => $title !== null, 'outside_title' => $title ?? $idea->outside_title]);
            if ($idea->isDirty()) {
                $this->history->save('idea', $idea, ['outside', 'outside_title'], $actor);
                $this->audit->record('product.idea_outside', $idea, ['title' => (string) $idea->outside_title, 'product' => $product->key, 'outside' => $idea->outside ? 'yes' : 'no'], $actor);
            }
        }, 3);
    }

    public function delete(Product $product, Idea $idea, User $actor): void
    {
        DB::transaction(function () use ($product, $idea, $actor): void {
            foreach (IdeaFile::query()->where('idea_id', $idea->id)->get() as $file) {
                $this->drop($file, $actor);
            }
            ProductEvent::query()->where('about_id', $idea->id)->delete();
            $this->audit->record('product.idea_deleted', $idea, ['title' => $idea->title, 'product' => $product->key], $actor);
            $idea->delete();
        });
    }

    /** One vote for each person: a second one, also at the same moment, is the first one. */
    public function vote(Idea $idea, User $user): void
    {
        IdeaVote::query()->createOrFirst(['idea_id' => $idea->id, 'user_id' => $user->id]);
    }

    public function unvote(Idea $idea, User $user): void
    {
        IdeaVote::query()->where('idea_id', $idea->id)->where('user_id', $user->id)->delete();
    }

    /** Notes that a customer asked; nothing is sent to them. The same contact counts once. */
    public function ask(Idea $idea, string $companyId, ?string $contactId, User $actor): void
    {
        abort_unless($this->seesCustomers($actor), 403);
        if ($this->companies->names([$companyId]) === []) {
            throw ValidationException::withMessages(['company_id' => __('product:errors.customer')]);
        }
        if ($contactId !== null && ($this->contacts->find($contactId)['company_id'] ?? null) !== $companyId) {
            throw ValidationException::withMessages(['contact_id' => __('product:errors.contact')]);
        }
        DB::transaction(function () use ($idea, $companyId, $contactId): void {
            Idea::query()->lockForUpdate()->findOrFail($idea->id);
            $known = IdeaRequest::query()->where('idea_id', $idea->id)->where('company_id', $companyId)->get();
            // The customer without a name is taken over by the first contact that is named.
            $bare = $known->firstWhere('contact_id', null);
            if ($contactId === null ? $known->isEmpty() : $known->firstWhere('contact_id', $contactId) === null) {
                if ($bare !== null) {
                    $bare->update(['contact_id' => $contactId]);
                } else {
                    IdeaRequest::query()->create(['idea_id' => $idea->id, 'company_id' => $companyId, 'contact_id' => $contactId]);
                }
            }
        }, 3);
    }

    public function unask(Idea $idea, string $requestId, User $actor): void
    {
        abort_unless($this->seesCustomers($actor), 403);
        IdeaRequest::query()->where('idea_id', $idea->id)->findOrFail($requestId)->delete();
    }

    public function seesCustomers(User $user): bool
    {
        // An app also needs the scope for customers, as with every other list of them.
        return $this->access->may($user, 'crm.view') && Access::appMay($user, 'crm:read');
    }

    /** @return list<array{id: string, name: string}> customers the person can name as the ones who asked */
    public function customers(User $user): array
    {
        return $this->seesCustomers($user) ? array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name']], $this->companies->choices()) : [];
    }

    /** @return list<array{id: string, name: string}> */
    public function contacts(string $companyId, User $user): array
    {
        abort_unless($this->seesCustomers($user), 403);

        return array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name']], $this->contacts->of($companyId));
    }

    /**
     * @return list<Asked> who asked, and then who voted in the portal without asking, with names; empty for who may not see customers
     */
    public function asked(Idea $idea, User $user): array
    {
        if (! $this->seesCustomers($user)) {
            return [];
        }
        $requests = IdeaRequest::query()->where('idea_id', $idea->id)->orderBy('id')->get();
        $voters = self::voters($idea, $requests);
        $names = $this->companies->names(Lists::strings([...$requests->pluck('company_id'), ...array_map(fn (IdeaVote $v): ?string => $v->company_id, $voters)]));
        $row = fn (IdeaRequest|IdeaVote $r): array => ['id' => $r->id, 'company_id' => (string) $r->company_id, 'company' => $names[(string) $r->company_id] ?? '', 'contact' => $r->contact_id === null ? null : ($this->contacts->find($r->contact_id)['name'] ?? null), 'voted' => $r instanceof IdeaVote];

        return array_map($row, [...array_values($requests->all()), ...$voters]);
    }

    /**
     * @param  Collection<int, IdeaRequest>  $requests
     * @return list<IdeaVote> votes of customers who did not ask themselves
     */
    public static function voters(Idea $idea, Collection $requests): array
    {
        $asked = $requests->pluck('contact_id')->filter()->all();

        return array_values(IdeaVote::query()->where('idea_id', $idea->id)->whereNotNull('company_id')->orderBy('id')->get()->reject(fn (IdeaVote $v): bool => in_array($v->contact_id, $asked, true))->all());
    }

    /**
     * Ideas of a product, those with the most votes first.
     *
     * @return array{rows: list<Row>, more: bool}
     */
    public function rows(Product $product, ?string $state, ?string $text, bool $newest, int $page, User $user): array
    {
        $size = 50;
        $found = Idea::query()->where('product_id', $product->id)
            ->when($state !== null, fn (Builder $q) => $q->where('state', $state))
            ->when($text !== null, fn (Builder $q) => Contains::where($q, 'title', (string) $text))
            ->when(! $newest, fn (Builder $q) => $q->orderByDesc(IdeaVote::query()->selectRaw('count(*)')->whereColumn('idea_id', 'product_ideas.id')))
            ->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * $size)->limit($size + 1)->get();

        return ['rows' => $this->read(array_values($found->take($size)->all()), $user), 'more' => $found->count() > $size];
    }

    /**
     * @param  list<Idea>  $ideas
     * @return list<Row>
     */
    public function read(array $ideas, User $user): array
    {
        $ids = array_map(fn (Idea $i): string => $i->id, $ideas);
        $votes = $mine = $customers = [];
        foreach (IdeaVote::query()->whereIn('idea_id', $ids)->get(['idea_id', 'user_id', 'company_id']) as $vote) {
            if ($vote->company_id !== null) {
                $customers[$vote->idea_id][$vote->company_id] = true;
            }
            $votes[$vote->idea_id] = ($votes[$vote->idea_id] ?? 0) + 1;
            $mine[$vote->idea_id] = ($mine[$vote->idea_id] ?? false) || $vote->user_id === $user->id;
        }
        foreach (IdeaRequest::query()->whereIn('idea_id', $ids)->get(['idea_id', 'company_id']) as $request) {
            $customers[$request->idea_id][$request->company_id] = true;
        }
        $people = $this->access->names(array_map(fn (Idea $i): string => $i->author_id, $ideas));
        $companies = [];
        $sent = array_filter($ideas, fn (Idea $i): bool => $i->company_id !== null);
        if ($sent !== [] && $this->seesCustomers($user)) {
            $companies = $this->companies->names(Lists::strings(array_unique(array_map(fn (Idea $i): ?string => $i->company_id, $sent))));
            foreach (User::query()->whereIn('id', array_map(fn (Idea $i): string => $i->author_id, $sent))->get(['id', 'name']) as $author) {
                $people[$author->id] = $author->name;
            }
        }

        return array_map(fn (Idea $i): array => [
            'id' => $i->id, 'title' => $i->title, 'description' => $i->description, 'state' => $i->state, 'answer' => $i->answer, 'votes' => $votes[$i->id] ?? 0, 'voted' => $mine[$i->id] ?? false,
            'customers' => count($customers[$i->id] ?? []), 'author' => $people[$i->author_id] ?? '', 'at' => $i->created_at->toIso8601String(),
            'from_customer' => $i->company_id !== null, 'company' => $companies[(string) $i->company_id] ?? null, 'outside' => $i->outside, 'outside_title' => $i->outside_title,
        ], $ideas);
    }

    /**
     * Ideas that sound like what somebody types: at least half of the words of three letters and more begin a word of
     * the title, or the other way round.
     *
     * @return list<Row> at most five, the closest first
     */
    public function similar(Product $product, string $title, User $user): array
    {
        $typed = self::words($title);
        if ($typed === []) {
            return [];
        }
        $near = [];
        foreach (Idea::query()->where('product_id', $product->id)->latest()->limit(self::COMPARED)->get(['id', 'title']) as $idea) {
            $words = self::words($idea->title);
            $hits = count(array_filter($typed, fn (string $w): bool => array_any($words, fn (string $o): bool => str_starts_with($o, $w) || str_starts_with($w, $o))));
            if ($hits * 2 >= count($typed) && $hits > 0) {
                $near[] = [intdiv($hits * 1000, count($typed)), $idea->id];
            }
        }
        usort($near, fn (array $a, array $b): int => $b[0] <=> $a[0]);

        $ids = array_column(array_slice($near, 0, 5), 1);
        $found = Idea::query()->whereIn('id', $ids)->get()->keyBy('id');

        return $this->read(array_values(array_filter(array_map(fn (string $id): ?Idea => $found->get($id), $ids))), $user);
    }

    /** @return list<array{id: string, name: string, size: int, own: bool}> */
    public function files(Idea $idea, User $user): array
    {
        $links = IdeaFile::query()->where('idea_id', $idea->id)->orderBy('id')->get();
        $stored = StoredFile::query()->whereIn('id', $links->pluck('file_id'))->get()->keyBy('id');
        $files = [];
        foreach ($links as $link) {
            $file = $stored->get($link->file_id);
            if ($file !== null) {
                $files[] = ['id' => $link->id, 'name' => $file->original_name, 'size' => $file->size_bytes, 'own' => $file->uploaded_by === $user->id];
            }
        }

        return $files;
    }

    public function file(Idea $idea, string $id): StoredFile
    {
        return StoredFile::query()->findOrFail(IdeaFile::query()->where('idea_id', $idea->id)->findOrFail($id)->file_id);
    }

    public function attach(Idea $idea, UploadedFile $upload, User $actor): IdeaFile
    {
        return DB::transaction(function () use ($idea, $upload, $actor): IdeaFile {
            Idea::query()->lockForUpdate()->findOrFail($idea->id);
            if (IdeaFile::query()->where('idea_id', $idea->id)->count() >= self::MAX_FILES) {
                throw ValidationException::withMessages(['file' => __('product:errors.files', ['limit' => self::MAX_FILES])]);
            }

            return IdeaFile::query()->create(['idea_id' => $idea->id, 'file_id' => $this->files->store($upload, 'attachments', $actor)->id]);
        });
    }

    /** The own file, or who decides about ideas. */
    public function detach(Idea $idea, string $id, User $actor): void
    {
        $file = IdeaFile::query()->where('idea_id', $idea->id)->findOrFail($id);
        abort_unless($this->access->may($actor, 'product.ideas.manage') || $this->file($idea, $id)->uploaded_by === $actor->id, 403);
        DB::transaction(fn () => $this->drop($file, $actor));
    }

    private function drop(IdeaFile $file, User $actor): void
    {
        $stored = StoredFile::query()->findOrFail($file->file_id);
        $file->delete();
        $this->files->delete($stored, $actor);
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], fn (string $w): bool => mb_strlen($w) > 2)));
    }
}
