<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ServiceDesk\Domain\BlockedSender;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\IncomingMails;
use Modules\ServiceDesk\Domain\MailCare;
use Modules\ServiceDesk\Domain\MailReader;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\RequestReader;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MailsApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array AT = ['type' => 'string', 'format' => 'date-time'];

    private const array DONE = ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]];

    private const array MADE = ['type' => 'object', 'required' => ['id', 'number'], 'properties' => ['id' => self::TEXT, 'number' => self::TEXT]];

    private const array ROW = [
        'id' => self::TEXT, 'status' => ['type' => 'string', 'enum' => InboundMail::STATUSES, 'description' => 'unreadable: it could not be read and stands in the mailbox. machine: an automatic mail. returned: a mail of ours that came back. gone: its time was over.'],
        'reason' => ['type' => ['string', 'null'], 'description' => 'Why it waits, for example unknown, check, several or no_access.'], 'email' => ['type' => ['string', 'null'], 'description' => 'The address the mail says it is from. Nothing proves it.'], 'sender' => self::TEXT, 'subject' => self::TEXT,
        'mailbox' => self::NONE, 'arrived_at' => self::AT, 'request' => ['type' => ['string', 'null'], 'description' => 'Number of the request it went to, if you see it.'],
    ];

    #[ApiOperation(summary: 'Mailboxes for requests: whether the last check went well, how many mails came today, and the test in both directions. They are set up only on the screen, because they hold a password.', scope: 'servicedesk:read', permission: 'servicedesk.mailboxes.manage', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
        'id' => self::TEXT, 'name' => self::TEXT, 'address' => self::TEXT, 'request_type_id' => self::NONE, 'checked_at' => self::NONE, 'error' => self::NONE, 'test' => ['type' => 'string', 'enum' => ['none', 'sent', 'works', 'late']], 'today' => ['type' => 'integer'],
    ]]]]], tag: 'servicedesk')]
    public function mailboxes(): JsonResponse
    {
        // Without the server and the user name, half of what it takes to sign in.
        return response()->json(['data' => array_map(fn (array $m): array => array_diff_key($m, ['host' => 0, 'username' => 0]), MailboxesController::list())]);
    }

    #[ApiOperation(summary: 'Mails that wait for a person, 50 per page ("page"). Five or more of one sender are not in the list but in "groups", with the last one there is; "from" lists the mails of one address. "show": waiting (the usual), spam, or log for what became of the others.', scope: 'servicedesk:read', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['data', 'page', 'pages', 'total'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => self::ROW]], 'groups' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['email' => self::TEXT, 'count' => ['type' => 'integer'], 'reason' => self::NONE, 'last' => self::TEXT]]], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'total' => ['type' => 'integer']]], tag: 'servicedesk')]
    public function index(Request $request, MailReader $reader): JsonResponse
    {
        $page = $reader->page($show = MailsController::chosen($request), $from = MailsController::from($request));

        return response()->json(['data' => $page['rows'], 'groups' => $show === 'waiting' && $from === '' ? $reader->groups() : [], 'page' => $page['page'], 'pages' => $page['pages'], 'total' => $page['total']]);
    }

    #[ApiOperation(summary: 'One mail with its text and files, what the mail server says about its sender, and the customers it may be from.', scope: 'servicedesk:read', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['id', 'status', 'body'], 'properties' => [
        ...self::ROW, 'body' => self::TEXT, 'sender_check' => ['type' => ['string', 'null'], 'description' => 'What the mail server says about the sender, only when it doubts: a good result can be written by who sends the mail.'], 'domain' => self::NONE, 'decided_at' => self::NONE, 'removed_on' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When it is removed if nobody decides.'],
        'held_back' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => self::TEXT, 'why' => self::TEXT]], 'description' => 'Files that did not come through.'],
        'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'name' => self::TEXT, 'bytes' => ['type' => 'integer'], 'scanned' => ['type' => 'boolean']]]],
        'known' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names of the contacts of customers with this address: a block of the address stops their mails too.'],
        'candidates' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['company_id' => self::TEXT, 'company' => self::TEXT, 'contact_id' => self::TEXT, 'name' => self::TEXT]]],
    ]], tag: 'servicedesk')]
    public function show(Request $request, string $mail, MailReader $reader): JsonResponse
    {
        return response()->json($reader->details(MailsController::find($mail), $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'A file of a mail that waits.', scope: 'servicedesk:read', permission: 'servicedesk.agent', response: ['type' => 'string', 'contentMediaType' => 'application/octet-stream'], tag: 'servicedesk')]
    public function file(string $mail, string $file, FileStore $files): StreamedResponse
    {
        return $files->download(MailsController::fileOf($mail, $file), false);
    }

    #[ApiOperation(summary: 'Make a request of a mail for a customer, with the time the mail arrived. "add_contact" keeps the sender as a contact and needs crm.contacts.manage. The sender gets a receipt only when the address belongs to a contact with access.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::MADE, status: 201, request: ['type' => 'object', 'required' => ['company_id'], 'properties' => ['company_id' => self::TEXT, 'contact_id' => self::NONE, 'add_contact' => ['type' => 'boolean']]], tag: 'servicedesk')]
    public function request(Request $request, string $mail, IncomingMails $mails): JsonResponse
    {
        $made = MailsController::made($request, $mail, $mails, $this->currentUser($request));

        return response()->json(['id' => $made->id, 'number' => $made->label()], 201);
    }

    #[ApiOperation(summary: 'Add a mail to a request you see, as a message of the customer. "number" is that of the request, for example R-1042.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::MADE, request: ['type' => 'object', 'required' => ['number'], 'properties' => ['number' => self::TEXT]], tag: 'servicedesk')]
    public function message(Request $request, string $mail, IncomingMails $mails, RequestReader $reader): JsonResponse
    {
        $to = MailsController::added($request, $mail, $mails, $reader, $this->currentUser($request));

        return response()->json(['id' => $to->id, 'number' => $to->label()]);
    }

    #[ApiOperation(summary: 'Mark a mail as spam. It can still become a request until it is removed.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::DONE, tag: 'servicedesk')]
    public function spam(Request $request, string $mail, IncomingMails $mails): JsonResponse
    {
        $mails->spam(MailsController::find($mail), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Remove all mails of one sender that wait, up to the mail "last" from its group: later ones stay.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['count'], 'properties' => ['count' => ['type' => 'integer']]], request: ['type' => 'object', 'required' => ['email', 'last'], 'properties' => ['email' => self::TEXT, 'last' => self::TEXT]], tag: 'servicedesk')]
    public function group(Request $request, IncomingMails $mails): JsonResponse
    {
        return response()->json(['count' => MailsController::removedGroup($request, $mails, $this->currentUser($request))]);
    }

    #[ApiOperation(summary: 'Send mails of this sender to spam from now on, or with "domain" those of all unknown senders of the domain.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::DONE, request: ['type' => 'object', 'properties' => ['domain' => ['type' => 'boolean']]], tag: 'servicedesk')]
    public function block(Request $request, string $mail, IncomingMails $mails): JsonResponse
    {
        $request->validate(['domain' => ['sometimes', 'boolean']]);
        $mails->block(MailsController::find($mail), $request->boolean('domain'), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Whose mails go to spam.', scope: 'servicedesk:read', permission: 'servicedesk.agent', response: ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => self::TEXT, 'who' => self::TEXT, 'domain' => ['type' => 'boolean'], 'by' => self::NONE, 'at' => self::NONE]]]]], tag: 'servicedesk')]
    public function blocks(MailReader $reader): JsonResponse
    {
        return response()->json(['data' => $reader->blocks()]);
    }

    #[ApiOperation(summary: 'Take a block back. Mails that went to spam meanwhile stay there.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::DONE, tag: 'servicedesk')]
    public function unblock(Request $request, string $block, IncomingMails $mails): JsonResponse
    {
        $mails->unblock(BlockedSender::query()->findOrFail($block), $this->currentUser($request));

        return response()->json(['done' => true]);
    }

    #[ApiOperation(summary: 'Confirm the address of the customer after a mail came back: mails go there again.', scope: 'servicedesk:write', permission: 'servicedesk.reply_public', response: self::DONE, tag: 'servicedesk')]
    public function confirm(Request $request, string $item, RequestReader $reader, PortalAccounts $accounts, MailCare $care): JsonResponse
    {
        MailsController::confirmed($item, $reader, $accounts, $care, $this->currentUser($request));

        return response()->json(['done' => true]);
    }
}
