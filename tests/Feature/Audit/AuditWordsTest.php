<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Finder\Finder;

/*
 * The audit log says in words what happened: every key the code records has a text of its own
 * (audit.action), or one for its area and one for what was done (audit.area, audit.did).
 */

/** Keys put together in the code: how they are written there, and what they become. */
const AUDIT_PUT_TOGETHER = [
    'expenses.{$what}' => ['expenses.changed', 'expenses.removed', 'expenses.submitted', 'expenses.approved', 'expenses.paid_back', 'expenses.paid_back_undone', 'expenses.receipt_opened'],
    'projects.status_report.{$what}' => ['projects.status_report.created', 'projects.status_report.updated', 'projects.status_report.deleted', 'projects.status_report.approved', 'projects.status_report.version_created'],
    'projects.{$this->object}.fields_changed' => ['projects.project.fields_changed', 'projects.work_package.fields_changed', 'projects.contract.fields_changed'],
    'automation_pro.hook_{$what}' => ['automation_pro.hook_called', 'automation_pro.hook_refused'],
    '{$module}.second_look_given' => ['quotes.second_look_given', 'invoices.second_look_given'],
    '{$module}.second_look_refused' => ['quotes.second_look_refused', 'invoices.second_look_refused'],
    '{$subject->module}.second_look_asked' => ['quotes.second_look_asked', 'invoices.second_look_asked'],
    // Its events have texts in the module; the keys come from there.
    'licensing.order.{$event}' => [],
];

/** @return array<string, string> the keys of the audit log to the file that writes them */
function auditKeys(): array
{
    $argument = '((?:[^,()]|(\((?:[^()]|(?-1))*\)))+)';
    $keys = [];
    foreach (Finder::create()->files()->name('*.php')->in(array_filter([base_path('app'), base_path('modules'), base_path('ee/modules'), base_path('routes')], is_dir(...)))->exclude('tests') as $file) {
        $code = $file->getContents();
        if (! str_contains($code, 'AuditLog')) {
            continue;
        }
        preg_match_all('/(?:audit(?:\(\))?|AuditLog::class\))->record\(\s*'.$argument.'/', $code, $direct);
        preg_match_all('/->forUser\(\$event->user,\s*'.$argument.'/', $code, $events);
        foreach ([...$direct[1], ...$events[1]] as $written) {
            // The argument of a call inside is no key.
            preg_match_all('/([\'"])((?:\{\$[^}]+\}|[a-z0-9_]+)\.[^\'"\s]+)\1/', (string) preg_replace('/\w\([^()]*\)/', '', $written), $found);
            foreach ($found[2] as $key) {
                $keys[$key] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }
    }

    return $keys;
}

/** @param array<string, string> $texts */
function hasAuditWords(string $key, array $texts): bool
{
    if (isset($texts["audit.action.{$key}"])) {
        return true;
    }
    preg_match_all('/[._]/', $key, $cuts, PREG_OFFSET_CAPTURE);

    return array_any($cuts[0], fn (array $cut): bool => isset($texts['audit.area.'.substr($key, 0, $cut[1])], $texts['audit.did.'.substr($key, $cut[1] + 1)]));
}

it('has words for every action the audit log records', function (string $locale) {
    $texts = json_decode((string) file_get_contents(lang_path("{$locale}/core.json")), true);
    $missing = [];
    foreach (auditKeys() as $key => $file) {
        if (str_contains($key, '{') && ! isset(AUDIT_PUT_TOGETHER[$key])) {
            $missing[] = "{$key} ({$file}): list what it becomes in this test";
        }
        foreach (AUDIT_PUT_TOGETHER[$key] ?? [$key] as $one) {
            if (! hasAuditWords($one, $texts)) {
                $missing[] = "{$one} ({$file})";
            }
        }
    }
    $licensing = base_path("ee/modules/Licensing/lang/{$locale}/licensing.json");
    foreach (is_file($licensing) ? array_keys(json_decode((string) file_get_contents($licensing), true)) : [] as $id) {
        $key = str_replace('event.', 'licensing.order.', $id);
        if (str_starts_with($id, 'event.') && ! hasAuditWords($key, $texts)) {
            $missing[] = $key;
        }
    }

    expect($missing)->toBe([]);
})->with(['en', 'bs']);

it('finds the actions, however they are written', function () {
    $keys = array_keys(auditKeys());

    // Plain, by an event of the sign-in, one of two, from the console, and put together.
    expect($keys)->toContain('invoices.finalized', 'auth.login', 'users.invitation_accepted', 'webhooks.switched_on', 'webhooks.switched_off', 'backup.created', 'expenses.{$what}')
        ->and(count($keys))->toBeGreaterThan(300);
});
