<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use App\Files\FileStore;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\History;
use Modules\Product\Domain\Idea;
use Modules\Product\Domain\IdeaAnswers;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\IdeaWork;
use Modules\Product\Domain\ReleaseNotes;
use Modules\ServiceDesk\Contracts\PortalCustomers;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Ideas of a product (S-1941). */
class IdeaController extends Screen
{
    private const array STATE = ['type' => 'string', 'enum' => Idea::STATES];

    private const array ROW = ['type' => 'object', 'required' => ['id', 'title', 'state', 'votes', 'voted', 'customers'], 'properties' => [
        'id' => self::TEXT, 'title' => self::TEXT, 'description' => self::NULLABLE, 'state' => self::STATE, 'answer' => self::NULLABLE, 'votes' => self::NUMBER, 'voted' => [...self::FLAG, 'description' => 'By the user of the token.'], 'customers' => [...self::NUMBER, 'description' => 'How many customers asked for it or voted in the portal.'], 'author' => [...self::TEXT, 'description' => 'Not the name of a contact for who may not see customers.'], 'at' => self::TEXT,
        'from_customer' => [...self::FLAG, 'description' => 'It was sent from the portal.'], 'company' => [...self::NULLABLE, 'description' => 'The customer who sent it; null for who may not see customers.'], 'outside' => [...self::FLAG, 'description' => 'Every customer in the portal sees it by "outside_title", with state and answer.'], 'outside_title' => self::NULLABLE,
    ]];

    private const array ROWS = ['type' => 'object', 'required' => ['ideas'], 'properties' => ['ideas' => ['type' => 'array', 'items' => self::ROW]]];

    private const array WRITTEN = ['title' => ['type' => 'string', 'maxLength' => 200], 'description' => self::NULLABLE];

    private const array DOES = ['type' => ['object', 'null'], 'description' => 'What the idea became; null as well when the token user may not open it.', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['task', 'initiative']], 'id' => self::TEXT, 'key' => self::NULLABLE, 'title' => self::TEXT, 'state' => self::TEXT]];

    private const array WORK = ['type' => 'object', 'required' => ['work'], 'properties' => ['work' => self::DOES]];

    private const array ASKED = ['company_id' => self::TEXT, 'contact_id' => self::NULLABLE];

    #[ApiOperation(summary: 'Ideas of a product, 50 on a page: those with the most votes first, or with ?sort=new the newest. ?state and ?q (text in the title) narrow it down, ?page goes on.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['ideas', 'more'], 'properties' => [...self::ROWS['properties'], 'more' => [...self::FLAG, 'description' => 'There is another page.'], 'customer_portal' => ['type' => 'object', 'description' => 'Whether the portal of customers is there, whether they send ideas for this product, and whether they see how many voted.', 'properties' => ['there' => self::FLAG, 'open' => self::FLAG, 'votes' => self::FLAG]]]], tag: 'product')]
    public function index(Request $request, string $product, Access $access, Ideas $ideas, PortalCustomers $portal): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $request->validate(['state' => ['nullable', Rule::in(Idea::STATES)], 'q' => ['nullable', 'string', 'max:200'], 'sort' => ['nullable', Rule::in(['votes', 'new'])], 'page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $by = ['state' => self::text($request, 'state'), 'q' => self::text($request, 'q'), 'sort' => $request->string('sort', 'votes')->toString(), 'page' => max(1, $request->integer('page', 1))];
        $found = $ideas->rows($model, $by['state'], $by['q'], $by['sort'] === 'new', $by['page'], $user);

        return $this->show('Product::Ideas', ['ideas' => $found['rows'], 'more' => $found['more'], 'customer_portal' => ['there' => $portal->isOpen(), 'open' => $model->portal_open, 'votes' => $model->portal_votes]], [
            'by' => $by, 'product' => $access->heading($model), 'may' => ['submit' => $access->may($user, 'product.ideas.submit'), 'manage' => $access->may($user, 'product.ideas.manage')], 'customers' => $access->may($user, 'product.ideas.submit') ? $ideas->customers($user) : [],
        ]);
    }

    #[ApiOperation(summary: 'Ideas that sound like ?title, the closest first, at most five.', scope: 'product:read', permission: 'product.view', response: self::ROWS, tag: 'product')]
    public function similar(Request $request, string $product, Access $access, Ideas $ideas): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $request->validate(['title' => ['required', 'string', 'max:200']]);

        return response()->json(['ideas' => $ideas->similar($model, $request->string('title')->toString(), $user)]);
    }

    #[ApiOperation(summary: 'Contacts of the customer ?company_id, to name the one who asked. Only for who may see customers.', scope: 'product:read', permission: 'product.ideas.submit', response: ['type' => 'object', 'required' => ['contacts'], 'properties' => ['contacts' => ['type' => 'array', 'items' => self::NAMED]]], tag: 'product')]
    public function contacts(Request $request, string $product, Access $access, Ideas $ideas): JsonResponse
    {
        $user = $this->currentUser($request);
        $access->product($product, $user);
        $request->validate(['company_id' => ['required', 'string', 'ulid']]);

        return response()->json(['contacts' => $ideas->contacts($request->string('company_id')->toString(), $user)]);
    }

    #[ApiOperation(summary: 'Suggest an idea. The author votes for it. A customer who asked can be named by who may see customers; nothing is sent to them.', scope: 'product:write', permission: 'product.ideas.submit', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['title'], 'properties' => [...self::WRITTEN, 'company_id' => self::NULLABLE, 'contact_id' => self::NULLABLE]], tag: 'product')]
    public function store(Request $request, string $product, Access $access, Ideas $ideas): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user, 'product.ideas.submit');
        $request->validate([...self::rules(), 'company_id' => ['nullable', 'required_with:contact_id', 'string', 'ulid'], 'contact_id' => ['nullable', 'string', 'ulid']]);
        $made = $ideas->suggest($model, $request->string('title')->trim()->toString(), self::text($request, 'description'), self::text($request, 'company_id'), self::text($request, 'contact_id'), $user);

        return $this->done(['id' => $made->id], 'product:toast.idea_saved', status: 201);
    }

    #[ApiOperation(summary: 'One idea with its files, who asked and what changed. Names of customers only for who may see customers; everybody else gets the number. The internal note and the mails that went out only for who decides.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['idea', 'asked', 'files', 'history'], 'properties' => [
        'idea' => self::ROW, 'asked' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'company_id' => self::TEXT, 'company' => self::TEXT, 'contact' => self::NULLABLE, 'voted' => [...self::FLAG, 'description' => 'Voted in the portal and did not ask: cannot be taken off.']]]],
        'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'size' => self::NUMBER, 'own' => self::FLAG]]], 'history' => self::HISTORY, 'work' => self::DOES,
        'inside' => ['type' => 'object', 'description' => 'Only for who decides about ideas.', 'properties' => ['internal_note' => self::NULLABLE, 'mails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['to' => self::TEXT, 'state' => self::STATE, 'at' => self::TEXT, 'status' => ['type' => 'string', 'enum' => ['queued', 'sent', 'failed']]]]]]],
    ]], tag: 'product')]
    public function idea(Request $request, string $product, string $idea, Access $access, Ideas $ideas, IdeaAnswers $answers, IdeaWork $work, ReleaseNotes $notes, History $history, PortalCustomers $portal): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $one = $ideas->find($model, $idea);
        $submit = $access->may($user, 'product.ideas.submit');
        $manage = $access->may($user, 'product.ideas.manage');

        return $this->show('Product::Idea', [
            'idea' => $ideas->read([$one], $user)[0], 'asked' => $ideas->asked($one, $user), 'files' => $ideas->files($one, $user), 'history' => $history->of($one->id, $user), 'work' => $work->of($one, $user),
            ...($manage ? ['inside' => ['internal_note' => $one->internal_note, 'mails' => $answers->mails($one, $user)]] : []),
        ], ['product' => $access->heading($model), 'customer_portal' => ['there' => $portal->isOpen()], 'may' => ['submit' => $submit, 'change' => $ideas->mayChange($one, $user), 'manage' => $manage, 'customers' => $ideas->seesCustomers($user), 'plan' => $access->may($user, 'product.manage')], 'notes' => $manage ? $notes->latest($model) : [], 'projects' => $manage ? $work->projects($model, $user) : [], 'customers' => $submit ? $ideas->customers($user) : []]);
    }

    #[ApiOperation(summary: 'Change title and text of an idea: the own one while it is new, or any with the right to decide.', scope: 'product:write', permission: 'product.ideas.submit', response: self::DONE, request: ['type' => 'object', 'required' => ['title'], 'properties' => self::WRITTEN], tag: 'product')]
    public function update(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        abort_unless($ideas->mayChange($one, $user), 403);
        $request->validate(self::rules());
        $ideas->change($one, $request->string('title')->trim()->toString(), self::text($request, 'description'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Who hears of a decision: names of people of the company who suggested the idea or voted, and the contacts who asked. No contacts for who may not see customers.', scope: 'product:read', permission: 'product.ideas.manage', response: ['type' => 'object', 'required' => ['people', 'contacts'], 'properties' => ['people' => self::IDS, 'contacts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'company' => self::TEXT, 'reachable' => [...self::FLAG, 'description' => 'Has a mail address, and access to the portal was not ended.'], 'voted' => [...self::FLAG, 'description' => 'Voted in the portal and did not ask.'], 'ended' => [...self::FLAG, 'description' => 'The company ended the access to the portal.'], 'untitled' => [...self::FLAG, 'description' => 'The idea is of another customer and has no title for outside, so there is nothing to call it by.']]]]]], tag: 'product')]
    public function audience(Request $request, string $product, string $idea, Access $access, Ideas $ideas, IdeaAnswers $answers): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json($answers->audience($ideas->find($access->product($product, $user, 'product.ideas.manage'), $idea), $user));
    }

    #[ApiOperation(summary: 'Say what becomes of an idea. "answer" is read by everybody who asked, and needed for "declined"; without it there is none any more. "internal_note" stays with those who decide and stays as it is when it is not sent. People of the company get a notice when state or answer is new. "contacts" are those who asked and get the answer by mail; for them, and for an idea that customers read in the portal, the token needs the scope product:share besides.', scope: 'product:write', permission: 'product.ideas.manage', response: ['type' => 'object', 'required' => ['people', 'mails'], 'properties' => ['people' => self::NUMBER, 'mails' => self::NUMBER]], request: ['type' => 'object', 'required' => ['state'], 'properties' => ['state' => self::STATE, 'answer' => self::NULLABLE, 'internal_note' => self::NULLABLE, 'contacts' => self::IDS]], tag: 'product')]
    public function decide(Request $request, string $product, string $idea, Access $access, Ideas $ideas, IdeaAnswers $answers): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user, 'product.ideas.manage');
        $one = $ideas->find($model, $idea);
        $request->validate(['state' => ['required', Rule::in(Idea::STATES)], 'answer' => ['nullable', 'string', 'max:5000'], 'internal_note' => ['nullable', 'string', 'max:5000'], 'contacts' => ['sometimes', 'list', 'max:200'], 'contacts.*' => ['string', 'ulid']]);
        $contacts = self::list($request, 'contacts');
        self::mayLeave($user, $contacts !== [] || $one->isReadOutside());
        $told = $answers->decide($model, $one, $request->string('state')->toString(), self::text($request, 'answer'), $request->has('internal_note') ? self::text($request, 'internal_note') : $one->internal_note, $contacts, $user);

        return $this->done($told, 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Make work of an idea: a task or an epic in a project of the product, or an initiative when no project is given. Needs the right to create tasks in the project, or to manage the product. An idea that has work already answers with that. "plan" sets a new or considered idea to planned.', scope: 'product:write', permission: 'product.ideas.manage', response: self::WORK, status: 201, request: ['type' => 'object', 'required' => ['title'], 'properties' => ['project_id' => self::NULLABLE, 'type_id' => self::NULLABLE, 'title' => ['type' => 'string', 'maxLength' => 200], 'description' => self::NULLABLE, 'plan' => self::FLAG]], tag: 'product')]
    public function make(Request $request, string $product, string $idea, Access $access, Ideas $ideas, IdeaWork $work): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user, 'product.ideas.manage');
        $one = $ideas->find($model, $idea);
        $request->validate([...self::rules(), 'project_id' => ['nullable', 'string', 'ulid'], 'type_id' => ['nullable', 'required_with:project_id', 'string', 'ulid'], 'plan' => ['sometimes', 'boolean']]);
        self::mayLeave($user, $request->boolean('plan') && $one->isReadOutside());
        $made = $work->make($model, $one, self::text($request, 'project_id'), self::text($request, 'type_id'), $request->string('title')->trim()->toString(), self::text($request, 'description'), $request->boolean('plan'), $user);

        return $this->done(['work' => $made], 'product:toast.saved', status: 201);
    }

    #[ApiOperation(summary: 'Link an idea to a task or an epic of the product that is there already.', scope: 'product:write', permission: 'product.ideas.manage', response: self::WORK, request: ['type' => 'object', 'required' => ['task_id'], 'properties' => ['task_id' => self::TEXT, 'plan' => self::FLAG]], tag: 'product')]
    public function link(Request $request, string $product, string $idea, Access $access, Ideas $ideas, IdeaWork $work): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user, 'product.ideas.manage');
        $one = $ideas->find($model, $idea);
        $request->validate(['task_id' => ['required', 'string', 'ulid'], 'plan' => ['sometimes', 'boolean']]);
        self::mayLeave($user, $request->boolean('plan') && $one->isReadOutside());

        return $this->done(['work' => $work->link($model, $one, $request->string('task_id')->toString(), $request->boolean('plan'), $user)], 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Take an idea and its work apart. The work stays.', scope: 'product:write', permission: 'product.ideas.manage', response: self::DONE, tag: 'product')]
    public function unlink(Request $request, string $product, string $idea, Access $access, Ideas $ideas, IdeaWork $work): Response
    {
        $user = $this->currentUser($request);
        $work->unlink($ideas->find($access->changeable($product, $user, 'product.ideas.manage'), $idea), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Delete an idea with its votes and files.', scope: 'product:write', permission: 'product.ideas.manage', response: self::DONE, tag: 'product')]
    public function destroy(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user, 'product.ideas.manage');
        $ideas->delete($model, $ideas->find($model, $idea), $user);

        return $this->done(toast: 'product:toast.deleted', to: route('product.ideas.index', $model->id));
    }

    #[ApiOperation(summary: 'Vote for an idea. A second vote of the same person changes nothing.', scope: 'product:write', permission: 'product.ideas.submit', response: self::DONE, tag: 'product')]
    public function vote(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        $ideas->vote($one, $user);

        return $this->done();
    }

    #[ApiOperation(summary: 'Take the own vote back.', scope: 'product:write', permission: 'product.ideas.submit', response: self::DONE, tag: 'product')]
    public function unvote(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        $ideas->unvote($one, $user);

        return $this->done();
    }

    #[ApiOperation(summary: 'Note that a customer asked for an idea. Nothing is sent to them. Only for who may see customers.', scope: 'product:write', permission: 'product.ideas.submit', response: self::DONE, status: 201, request: ['type' => 'object', 'required' => ['company_id'], 'properties' => self::ASKED], tag: 'product')]
    public function ask(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        $request->validate(['company_id' => ['required', 'string', 'ulid'], 'contact_id' => ['nullable', 'string', 'ulid']]);
        $ideas->ask($one, $request->string('company_id')->toString(), self::text($request, 'contact_id'), $user);

        return $this->done(toast: 'product:toast.saved', status: 201);
    }

    #[ApiOperation(summary: 'Take a customer off an idea.', scope: 'product:write', permission: 'product.ideas.submit', response: self::DONE, tag: 'product')]
    public function unask(Request $request, string $product, string $idea, string $asked, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        $ideas->unask($one, $asked, $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Add a file to an idea (multipart/form-data, field "file").', scope: 'product:write', permission: 'product.ideas.submit', response: self::ID, status: 201, request: ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]], tag: 'product')]
    public function attach(Request $request, string $product, string $idea, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $this->done(['id' => $ideas->attach($one, $file, $user)->id], 'product:toast.saved', status: 201);
    }

    #[ApiOperation(summary: 'Download a file of an idea.', scope: 'product:read', permission: 'product.view', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'product')]
    public function file(Request $request, string $product, string $idea, string $file, Access $access, Ideas $ideas, FileStore $files): StreamedResponse
    {
        return $files->download($ideas->file($ideas->find($access->product($product, $this->currentUser($request)), $idea), $file), false);
    }

    #[ApiOperation(summary: 'Remove a file from an idea: the own one, or any with the right to decide.', scope: 'product:write', permission: 'product.ideas.submit', response: self::DONE, tag: 'product')]
    public function detach(Request $request, string $product, string $idea, string $file, Access $access, Ideas $ideas): Response
    {
        [$user, $one] = $this->one($request, $product, $idea, $access, $ideas);
        $ideas->detach($one, $file, $user);

        return $this->done(toast: 'product:toast.deleted');
    }

    /** @return array{User, Idea} an idea the person may do something with */
    private function one(Request $request, string $product, string $idea, Access $access, Ideas $ideas): array
    {
        $user = $this->currentUser($request);

        return [$user, $ideas->find($access->changeable($product, $user, 'product.ideas.submit'), $idea)];
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        return ['title' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:16000']];
    }
}
