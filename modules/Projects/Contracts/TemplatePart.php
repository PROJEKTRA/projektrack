<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * What another module keeps in a project template (PRD-TPL-01, PRD-PROJ-08),
 * for example the first tasks. "refs" ties things together: a short name in
 * the template and the key ("package:id") in the project.
 */
interface TemplatePart
{
    /**
     * Make it in a new project. What the person may not do is left out.
     * A template may come from a file, so nothing in it can be trusted.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $refs  key by name
     * @return array<string, string> more keys by name, for links
     */
    public function apply(array $data, string $projectId, array $refs, TemplateTools $tools, User $actor): array;

    /**
     * Read it from a project, to make a template of it. New names are added to the refs.
     *
     * @param  array<string, string>  $refs  name by key
     * @return array<string, mixed>
     */
    public function take(string $projectId, array &$refs, TemplateTools $tools, User $actor): array;
}
