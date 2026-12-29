<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ServiceDesk\Domain\MessageFiles;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Contracts\Tasks;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Requests of customers for staff (S-1896, S-1994). */
class DeskController extends Controller
{
    public const int PER_PAGE = 50;

    public function index(Request $request, RequestReader $reader): Response
    {
        $user = $this->currentUser($request);
        $show = $request->query('show') === 'solved' ? 'solved' : 'open';
        $page = $reader->placed($user)->where('public_status', $show === 'solved' ? '=' : '!=', 'solved')->orderByDesc('arrived_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('ServiceDesk::Requests', [
            // Null for who may not place them (S-1994).
            'unplaced' => $user->can(RequestReader::AGENT) ? $reader->rows($reader->unplaced()->orderBy('arrived_at')->limit(200)->get()) : null,
            'show' => $show,
            'requests' => ['rows' => $reader->rows($page->getCollection()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'may' => ['settings' => $user->can('servicedesk.portal.manage'), 'types' => $user->can('servicedesk.request_types.manage')],
        ]);
    }

    public function show(Request $request, string $item, RequestReader $reader, Placing $placing): Response
    {
        $user = $this->currentUser($request);
        $model = $reader->find($item, $user);

        return Inertia::render('ServiceDesk::Request', [
            'request' => $reader->details($model, $user),
            'projects' => $model->unplaced() && $user->can(RequestReader::AGENT) ? $placing->choices($model->company_id, $user) : null,
        ]);
    }

    public function reply(Request $request, string $item, RequestReader $reader, Requests $requests): RedirectResponse
    {
        self::answered($request, $item, $reader, $requests, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.replied')]);

        return back();
    }

    public function removeText(Request $request, string $item, string $message, RequestReader $reader, Requests $requests): RedirectResponse
    {
        self::removed($item, $message, $reader, $requests, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.removed')]);

        return back();
    }

    public function place(Request $request, string $item, RequestReader $reader, Placing $placing): RedirectResponse
    {
        $placed = self::put($request, $item, $reader, $placing, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.placed')]);

        return to_route('work.issues.show', (string) $placed->issue_id);
    }

    public function file(Request $request, string $item, string $file, RequestReader $reader, FileStore $files): StreamedResponse
    {
        return $files->download(self::sent($item, $file, $reader, $this->currentUser($request)), false);
    }

    public function attach(Request $request, string $item, string $file, RequestReader $reader, Tasks $tasks): RedirectResponse
    {
        self::added($item, $file, $reader, $tasks, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.attached')]);

        return back();
    }

    public static function answered(Request $request, string $item, RequestReader $reader, Requests $requests, User $user): ServiceMessage
    {
        $model = $reader->find($item, $user);
        $request->validate([
            'body' => ['required', 'string', 'max:10000'], 'wait' => ['sometimes', 'boolean'], 'seen' => ['nullable', 'string', 'max:26'],
            'files' => ['sometimes', 'list', 'max:'.MessageFiles::PER_MESSAGE], 'files.*' => ['file'],
        ]);

        return $requests->reply($model, $user, $request->string('body')->toString(), self::files($request->file('files')), $request->boolean('wait'), $request->string('seen')->toString() ?: null);
    }

    public static function removed(string $item, string $message, RequestReader $reader, Requests $requests, User $user): void
    {
        $model = $reader->find($item, $user);
        $requests->removeText($model->messages()->findOrFail($message), $user);
    }

    public static function put(Request $request, string $item, RequestReader $reader, Placing $placing, User $user): ServiceRequest
    {
        $model = $reader->find($item, $user);
        $request->validate(['project_id' => ['required', 'string', 'max:26'], 'work_package_id' => ['nullable', 'string', 'max:26'], 'remember' => ['sometimes', 'boolean']]);
        $placing->place($model, $request->string('project_id')->toString(), $request->string('work_package_id')->toString() ?: null, $request->boolean('remember'), $user);

        return $model;
    }

    public static function sent(string $item, string $file, RequestReader $reader, User $user): StoredFile
    {
        return self::fileOf($reader->find($item, $user), $file);
    }

    public static function added(string $item, string $file, RequestReader $reader, Tasks $tasks, User $user): void
    {
        $model = $reader->find($item, $user);
        abort_unless(! $model->unplaced() && $tasks->may($user, 'work.edit', (string) $model->project_id), 403);
        $stored = self::fileOf($model, $file);
        abort_if($stored->isInfected(), 403);
        // A copy of its own: the text and the files of a message can be removed, the file of the task stays.
        $path = (string) tempnam(sys_get_temp_dir(), 'desk');
        try {
            file_put_contents($path, (string) Storage::disk($stored->disk)->get($stored->storage_key));
            $tasks->attach((string) $model->issue_id, new UploadedFile($path, $stored->original_name, $stored->mime_type, test: true), $user);
        } finally {
            @unlink($path);
        }
    }

    /** A file of a message of this request; files of its task are not found here. */
    public static function fileOf(ServiceRequest $request, string $id): StoredFile
    {
        return StoredFile::query()->whereKey($id)->whereIn('id', fn (QueryBuilder $q) => $q->select('file_id')->from('service_message_files')
            ->whereIn('service_message_id', $request->messages()->select('service_messages.id')->reorder()->toBase()))->firstOrFail();
    }

    /** @return list<UploadedFile> */
    public static function files(mixed $given): array
    {
        return array_values(array_filter(is_array($given) ? $given : [], fn (mixed $f): bool => $f instanceof UploadedFile));
    }
}
