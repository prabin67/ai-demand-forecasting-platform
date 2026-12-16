<?php

namespace App\Services\Organizations;

use App\Enums\Permission;
use App\Models\Organization;
use App\Models\Role;
use Illuminate\Support\Facades\DB;

class ProvisionsOrganization
{
    /**
     * Default roles every new organization receives.
     *
     * @return array<string, array{name: string, permissions: array<Permission>}>
     */
    public static function defaultRoles(): array
    {
        return [
            'owner' => [
                'name' => 'Owner',
                'permissions' => Permission::cases(),
            ],
            'planner' => [
                'name' => 'Planner',
                'permissions' => [
                    Permission::ProductsView,
                    Permission::ProductsManage,
                    Permission::CategoriesManage,
                    Permission::SuppliersView,
                    Permission::SuppliersManage,
                    Permission::InventoryView,
                    Permission::InventoryAdjust,
                    Permission::WarehousesManage,
                    Permission::DataImport,
                    Permission::ForecastsView,
                    Permission::ForecastsRun,
                    Permission::ReorderView,
                    Permission::ReorderExplain,
                    Permission::PurchaseOrdersView,
                ],
            ],
            'viewer' => [
                'name' => 'Viewer',
                'permissions' => [
                    Permission::ProductsView,
                    Permission::SuppliersView,
                    Permission::InventoryView,
                    Permission::ForecastsView,
                    Permission::ReorderView,
                    Permission::PurchaseOrdersView,
                ],
            ],
        ];
    }

    public function provision(Organization $organization): void
    {
        DB::transaction(function () use ($organization) {
            foreach (static::defaultRoles() as $slug => $definition) {
                $role = new Role([
                    'name' => $definition['name'],
                    'slug' => $slug,
                ]);

                $role->organization_id = $organization->id;
                $role->is_system = true;
                $role->save();

                $role->syncPermissions($definition['permissions']);
            }
        });
    }
}
