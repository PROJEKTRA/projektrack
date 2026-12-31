<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Contracts\ClientPanel;
use Modules\Projects\Contracts\ProjectDirectory;

/** The part "Portal" on the page of a customer: accounts of its contacts, and where its requests go. */
final readonly class CustomerCard implements ClientPanel
{
    public function __construct(private TenantModules $modules, private Permissions $permissions, private PortalAccounts $accounts, private Placing $placing, private ProjectDirectory $projects, private Desk $desk, private DeskOpen $open) {}

    public function of(string $companyId, User $user): ?array
    {
        if (! $this->modules->isEnabled('servicedesk') || ! $this->permissions->allows($user, 'crm.view')) {
            return null;
        }
        $agent = $this->permissions->allows($user, RequestReader::AGENT);
        $places = ServicePlace::query()->where('company_id', $companyId)->orderBy('request_type_id')->get();
        $projects = $this->projects->projects(array_values(array_unique($places->map(fn (ServicePlace $p): string => $p->project_id)->all())));
        $packages = $this->projects->workPackages(array_values(array_unique(array_filter($places->map(fn (ServicePlace $p): ?string => $p->work_package_id)->all()))));
        $open = PortalAccount::query()->where('company_id', $companyId)->whereNull('closed_at')->count();
        $types = RequestType::query()->orderBy('sort_order')->orderBy('id')->get();

        return [
            'contacts' => $this->accounts->of($companyId),
            'places' => ! $agent ? [] : array_values($places->map(fn (ServicePlace $p): array => [
                'request_type_id' => $p->request_type_id ?: null, 'project_id' => $p->project_id, 'work_package_id' => $p->work_package_id,
                'project' => $projects[$p->project_id]['name'] ?? '', 'package' => $packages[(string) $p->work_package_id]['name'] ?? null,
            ])->all()),
            'projects' => $agent ? $this->placing->choices($companyId, $user) : [],
            'kinds' => array_values($types->map(fn (RequestType $t): array => ['id' => $t->id, 'name' => $this->desk->text($t->name)])->all()),
            'company' => $companyId,
            // Asked before the customer is archived.
            'archive_warning' => $open === 0 ? null : __('servicedesk:card.archive_warning', ['count' => $open]),
            // An account can be closed or see less without a license too.
            'may' => ['invite' => $this->open->writes() && $this->permissions->allows($user, PortalAccounts::INVITE), 'close' => $this->permissions->allows($user, PortalAccounts::INVITE), 'place' => $agent && $this->open->writes()],
        ];
    }
}
