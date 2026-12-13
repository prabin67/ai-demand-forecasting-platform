<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Organizations\ProvisionsOrganization;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;

class SyncSystemRoles extends Command
{
    protected $signature = 'roles:sync';

    protected $description = 'Add any new permissions to the default roles of every organization';

    public function handle(): int
    {
        app(PermissionSeeder::class)->run();

        $count = 0;

        foreach (Organization::all() as $organization) {
            foreach (ProvisionsOrganization::defaultRoles() as $slug => $definition) {
                $role = Role::withoutGlobalScopes()
                    ->where('organization_id', $organization->id)
                    ->where('slug', $slug)
                    ->where('is_system', true)
                    ->first();

                if ($role === null) {
                    continue;
                }

                $ids = Permission::whereIn('name', array_map(fn ($p) => $p->value, $definition['permissions']))->pluck('id');

                // Additive only: a permission someone granted by hand is never removed.
                $role->permissions()->syncWithoutDetaching($ids);
                $count++;
            }
        }

        $this->info("Checked {$count} default roles.");

        return self::SUCCESS;
    }
}
