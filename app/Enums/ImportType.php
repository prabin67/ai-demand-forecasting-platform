<?php

namespace App\Enums;

enum ImportType: string
{
    case SalesHistory = 'sales_history';
    case Products = 'products';
    case Suppliers = 'suppliers';
    case InventoryOpening = 'inventory_opening';

    public function label(): string
    {
        return match ($this) {
            self::SalesHistory => 'Sales history',
            self::Products => 'Products',
            self::Suppliers => 'Suppliers',
            self::InventoryOpening => 'Opening stock',
        };
    }

    /**
     * Columns the file must contain.
     *
     * @return array<string>
     */
    public function requiredColumns(): array
    {
        return match ($this) {
            self::SalesHistory => ['sku', 'date', 'quantity'],
            self::Products => ['sku', 'name'],
            self::Suppliers => ['code', 'name'],
            self::InventoryOpening => ['sku', 'quantity'],
        };
    }

    /**
     * Columns the file may contain.
     *
     * @return array<string>
     */
    public function optionalColumns(): array
    {
        return match ($this) {
            self::SalesHistory => ['warehouse_code', 'unit_price', 'reference'],
            self::Products => ['description', 'category', 'unit_of_measure', 'unit_cost'],
            self::Suppliers => ['contact_name', 'email', 'phone', 'lead_time_days'],
            self::InventoryOpening => ['warehouse_code', 'unit_cost'],
        };
    }
}
