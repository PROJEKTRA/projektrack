<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectTemplate;
use Modules\Projects\Domain\Templates;

/**
 * The gallery of project templates (PRD-TPL-01, PRD-PROJ-08).
 */
class TemplateController extends Controller
{
    public function index(Request $request, Templates $templates, CompanyDirectory $companies, TenantContext $tenant): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Projects::Templates', [
            'templates' => $templates->cards($user), 'form' => ProjectController::form($user, $companies, $tenant, null),
            // Who can be chosen for the places of a template (S-1806).
            'people' => $templates->mayChoosePeople($user) ? ProjectController::people() : [],
        ]);
    }

    public function start(Request $request, string $template, ProjectInput $input, Templates $templates): RedirectResponse
    {
        $user = $this->currentUser($request);
        $project = $templates->start($template, $input->validate($request, $user, null), $user, $request->input('fields'), self::team($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:saved')]);

        return to_route('projects.show', $project->id);
    }

    public function copy(Request $request, string $project, ProjectInput $input, Templates $templates): RedirectResponse
    {
        $user = $this->currentUser($request);
        $copy = $templates->copy(Project::query()->findOrFail($project), $input->validate($request, $user, null), $user, $request->input('fields'));
        Inertia::flash('toast', ['type' => $templates->leftOut() === null ? 'success' : 'warning', 'message' => $templates->leftOut() ?? __('projects:copied')]);

        return to_route('projects.show', $copy->id);
    }

    /** @return list<array{user_id: string, project_role_id: string}> the people chosen for the places of a template; a place can stay open */
    public static function team(Request $request): array
    {
        /** @var array{team?: list<array{user_id: string, project_role_id: string}>} $data */
        $data = $request->validate(['team' => ['sometimes', 'list', 'max:50'], 'team.*' => ['array:user_id,project_role_id'], 'team.*.user_id' => ['required', 'ulid'], 'team.*.project_role_id' => ['required', 'ulid']]);

        return $data['team'] ?? [];
    }

    public function import(Request $request, Templates $templates): RedirectResponse
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getSize() > Templates::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => __('projects:errors.template_file')]);
        }
        $templates->import((string) $file->get(), $this->currentUser($request));

        return back();
    }

    public function keep(Request $request, string $project, Templates $templates): RedirectResponse
    {
        self::keepFrom($request, $project, $templates, $this->currentUser($request));
        Inertia::flash('toast', ['type' => $templates->leftOut() === null ? 'success' : 'warning', 'message' => $templates->leftOut() ?? __('projects:templates.kept')]);

        return back();
    }

    public function export(Request $request, string $template, Templates $templates): JsonResponse
    {
        $payload = $templates->file($template, $this->currentUser($request));
        $name = $payload['name'] ?? null;
        $name = Str::slug(is_string($name) ? $name : $template) ?: 'template';

        return response()->json($payload, 200, ['Content-Disposition' => "attachment; filename=\"{$name}.json\"", 'Cache-Control' => 'no-store, private'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    public function destroy(Request $request, string $template, Templates $templates): RedirectResponse
    {
        $templates->delete($template, $this->currentUser($request));

        return back();
    }

    public static function keepFrom(Request $request, string $project, Templates $templates, User $user): ProjectTemplate
    {
        $request->validate(['name' => ['required', 'string', 'max:191'], 'description' => ['nullable', 'string', 'max:500']]);

        return $templates->keepFrom(Project::query()->findOrFail($project), $request->string('name')->toString(), $request->filled('description') ? $request->string('description')->toString() : null, $user);
    }
}
