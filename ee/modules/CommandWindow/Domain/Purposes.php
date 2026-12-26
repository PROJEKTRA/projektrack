<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Domain;

use App\Ai\Gateway;
use App\Assistant\Action;
use App\Assistant\Actions;
use App\Assistant\ExactReader;
use App\Files\FileStore;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a document can be for (S-1864). The person chooses, so what the document
 * says can never lead to another kind of action.
 */
final class Purposes
{
    public const string USE_CASE = 'command_window.document';

    public const string PICTURE = 'command_window.picture';

    /** The last action is the one it is for; those before it only where the person may do them as well. */
    private const array OF = [
        'customer' => ['create_company'],
        'project' => ['create_company', 'create_project', 'add_rate'],
        'tasks' => ['create_task'],
        'expense' => ['enter_expense'],
        'quote' => ['create_company', 'draft_quote'],
        'company' => ['set_up_seller'],
    ];

    /** Without this action the purpose is not there. */
    private const array MAIN = ['customer' => 'create_company', 'project' => 'create_project', 'tasks' => 'create_task', 'expense' => 'enter_expense', 'quote' => 'draft_quote', 'company' => 'set_up_seller'];

    /** From a document of the company only, never from a sentence (S-1865). */
    public const array DOCUMENT_ONLY = ['set_up_seller'];

    /** In words for the model. */
    public const array WORDS = [
        'customer' => 'one new customer, the company or person the document is about or from',
        'project' => 'one new project with its customer, and the hourly rate agreed for it',
        'tasks' => 'tasks, one for each thing somebody has to do',
        'expense' => 'one expense the person has paid, from this receipt',
        'company' => 'the data of the company of the person, whose own letterhead, invoice or entry in a register this is; never those of its customer',
        'quote' => 'one quote the person writes for the customer who asks for it here',
    ];

    public function __construct(private readonly Actions $actions, private readonly TenantModules $modules, private readonly Gateway $gateway, private readonly FileStore $files) {}

    public function available(User $user): bool
    {
        return $this->gateway->available($user, self::USE_CASE);
    }

    /** @return list<string> */
    public function offered(User $user): array
    {
        return array_values(array_filter(array_keys(self::OF), fn (string $purpose): bool => isset($this->actions($purpose, $user)[self::MAIN[$purpose]])
            // The page that saves it asks a person for more than a token has.
            && ! ($purpose === 'company' && $user->currentAccessToken() instanceof ApiToken)));
    }

    /** @return array<string, Action> what may be proposed for it */
    public function actions(string $purpose, User $user): array
    {
        $offered = $this->actions->offered($this->modules);

        return array_filter(array_intersect_key($offered, array_flip(self::OF[$purpose] ?? [])), fn (Action $a): bool => $a->may($user) && Interpreter::reaches($user, $a));
    }

    /**
     * What is in the file, for the person to see before anything is sent.
     *
     * @return array{kind: 'exact'|'table'|'text'|'picture', text: string, cut: bool, url: string|null}
     */
    public function open(UploadedFile $upload, User $user): array
    {
        ['mime' => $mime, 'contents' => $bytes] = $this->files->check($upload, 'assistant', $user);
        if (str_starts_with($mime, 'image/')) {
            if (! $this->gateway->available($user, self::PICTURE)) {
                throw ValidationException::withMessages(['file' => __('command_window:document.no_pictures')]);
            }

            return ['kind' => 'picture', 'text' => '', 'cut' => false, 'url' => null];
        }
        $extension = Str::lower(pathinfo($upload->getClientOriginalName(), PATHINFO_EXTENSION));
        if (in_array($extension, ['pdf', 'xml'], true)) {
            foreach (app()->tagged(ExactReader::TAG) as $reader) {
                /** @var ExactReader $reader */
                $found = $this->modules->isEnabled($reader->module()) ? $reader->recognize($user, $bytes) : null;
                if ($found !== null) {
                    return ['kind' => 'exact', 'text' => $found['text'], 'cut' => false, 'url' => $found['url']];
                }
            }
        }
        $read = DocumentText::of($mime, $extension, $bytes);
        // A list of customers has an import that checks every row; no model is needed for it.
        $list = ($read['rows'] ?? 0) > 1 && $user->can('crm.view') && $user->can('crm.manage') && $user->can('crm.tax_profile.manage');

        return ['kind' => $read['rows'] === null ? 'text' : 'table', 'text' => $read['text'], 'cut' => $read['cut'], 'url' => $list ? route('crm.companies.index', [], false) : null];
    }

    /**
     * The text of a photo, written down by the model (S-1866). It then goes on like the text of a document.
     *
     * @return array{request: string, text: string, cut: bool}
     */
    public function picture(UploadedFile $upload, User $user): array
    {
        ['mime' => $mime, 'contents' => $bytes] = $this->files->check($upload, 'assistant', $user);
        if (! str_starts_with($mime, 'image/')) {
            throw ValidationException::withMessages(['file' => __('core:files.error_type')]);
        }
        $answer = $this->gateway->ask($user, self::PICTURE, ['pictures' => 'The picture beside this text.'], 'Write down the text on the picture.', picture: DocumentText::small($bytes));
        $text = DocumentText::plain($answer->text);

        return ['request' => $answer->request, 'text' => mb_substr($text, 0, DocumentText::LONGEST), 'cut' => mb_strlen($text) > DocumentText::LONGEST];
    }
}
