<?php

namespace App\Enums;

enum Permission: string
{
    // Catalogue
    case ProductsView = 'products.view';
    case ProductsManage = 'products.manage';
    case CategoriesManage = 'categories.manage';

    // Supply
    case SuppliersView = 'suppliers.view';
    case SuppliersManage = 'suppliers.manage';

    // Inventory
    case InventoryView = 'inventory.view';
    case InventoryAdjust = 'inventory.adjust';
    case WarehousesManage = 'warehouses.manage';

    // Data
    case DataImport = 'data.import';

    // Forecasting
    case ForecastsView = 'forecasts.view';
    case ForecastsRun = 'forecasts.run';

    // Replenishment
    case ReorderView = 'reorder.view';
    case ReorderApprove = 'reorder.approve';
    case ReorderExplain = 'reorder.explain';
    // Purchasing
    case PurchaseOrdersView = 'purchasing.view';
    case PurchaseOrdersManage = 'purchasing.manage';

    // Administration
    case UsersManage = 'users.manage';
    case RolesManage = 'roles.manage';
    case AuditView = 'audit.view';

    public function group(): string
    {
        return match ($this) {
            self::ProductsView, self::ProductsManage, self::CategoriesManage => 'Catalogue',
            self::SuppliersView, self::SuppliersManage => 'Supply',
            self::InventoryView, self::InventoryAdjust, self::WarehousesManage => 'Inventory',
            self::DataImport => 'Data',
            self::ForecastsView, self::ForecastsRun => 'Forecasting',
            self::ReorderView, self::ReorderApprove, self::ReorderExplain => 'Replenishment',
            self::UsersManage, self::RolesManage, self::AuditView => 'Administration',
            self::PurchaseOrdersView, self::PurchaseOrdersManage => 'Purchasing',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ProductsView => 'View products',
            self::ProductsManage => 'Create and edit products',
            self::CategoriesManage => 'Manage categories',
            self::SuppliersView => 'View suppliers',
            self::SuppliersManage => 'Create and edit suppliers',
            self::InventoryView => 'View stock levels',
            self::InventoryAdjust => 'Adjust stock',
            self::WarehousesManage => 'Manage warehouses',
            self::DataImport => 'Import data files',
            self::ForecastsView => 'View forecasts',
            self::ForecastsRun => 'Run forecasts',
            self::ReorderView => 'View reorder recommendations',
            self::ReorderApprove => 'Approve reorder recommendations',
            self::ReorderExplain => 'Generate AI explanations',
            self::UsersManage => 'Manage users',
            self::RolesManage => 'Manage roles and permissions',
            self::AuditView => 'View audit logs',
            self::PurchaseOrdersView => 'View purchase orders',
            self::PurchaseOrdersManage => 'Send, receive and cancel purchase orders',
        };
    }
}
