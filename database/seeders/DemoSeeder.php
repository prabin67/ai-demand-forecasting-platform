<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Organizations\ProvisionsOrganization;
use Illuminate\Database\Seeder;

class DemoSeeder extends Seeder
{
    /** [sku, name, category, unit, unit cost in NPR] */
    private const PRODUCTS = [
        ['RM-1001', 'Steel Rod 12mm', 'Raw Materials', 'kg', 115],
        ['RM-1002', 'Copper Wire 2.5mm', 'Raw Materials', 'kg', 980],
        ['RM-1003', 'Portland Cement 50kg', 'Raw Materials', 'unit', 780],
        ['RM-1004', 'PVC Resin', 'Raw Materials', 'kg', 165],
        ['RM-1005', 'Mustard Oil, bulk', 'Raw Materials', 'litre', 240],
        ['RM-1006', 'Raw Cotton Yarn', 'Raw Materials', 'kg', 420],
        ['RM-1007', 'Industrial Paint Base', 'Raw Materials', 'litre', 310],
        ['RM-1008', 'Aluminium Sheet 1mm', 'Raw Materials', 'kg', 560],
        ['RM-1009', 'Wheat Flour, bulk', 'Raw Materials', 'kg', 62],
        ['FG-2001', 'LED Bulb 9W', 'Finished Goods', 'box', 1450],
        ['FG-2002', 'Ceiling Fan 48in', 'Finished Goods', 'unit', 3600],
        ['FG-2003', 'Steel Water Bottle 1L', 'Finished Goods', 'unit', 520],
        ['FG-2004', 'Cotton Bedsheet Set', 'Finished Goods', 'unit', 1850],
        ['FG-2005', 'Plastic Storage Box 30L', 'Finished Goods', 'unit', 690],
        ['FG-2006', 'Instant Noodles Carton', 'Finished Goods', 'box', 780],
        ['FG-2007', 'Laundry Detergent 1kg', 'Finished Goods', 'pack', 235],
        ['FG-2008', 'School Notebook 200pg', 'Finished Goods', 'pack', 380],
        ['FG-2009', 'Electric Kettle 1.5L', 'Finished Goods', 'unit', 2100],
        ['FG-2010', 'Hand Soap 100g', 'Finished Goods', 'box', 640],
        ['PK-3001', 'Corrugated Carton, Large', 'Packaging', 'unit', 85],
        ['PK-3002', 'Corrugated Carton, Small', 'Packaging', 'unit', 45],
        ['PK-3003', 'Bubble Wrap Roll', 'Packaging', 'metre', 28],
        ['PK-3004', 'Packing Tape 48mm', 'Packaging', 'pack', 320],
        ['PK-3005', 'Polythene Bags 10x14', 'Packaging', 'pack', 95],
        ['PK-3006', 'Pallet Wrap Film', 'Packaging', 'unit', 640],
    ];

    public function run(): void
    {
        $organization = Organization::firstOrCreate(
            ['slug' => 'demo-org'],
            ['name' => 'Demo Trading Company'],
        );

        if ($organization->roles()->count() === 0) {
            (new ProvisionsOrganization())->provision($organization);
        }

        $owner = $organization->roles()->where('slug', 'owner')->first();

        $user = User::first();

        if ($user !== null) {
            $user->organization_id = $organization->id;
            $user->role_id = $owner->id;
            $user->save();
        }

        Warehouse::withoutGlobalScopes()->firstOrCreate(
            ['organization_id' => $organization->id, 'code' => 'WH-01'],
            ['name' => 'Main Warehouse', 'city' => 'Birtamod', 'is_default' => true],
        );

        $categories = collect(['Raw Materials', 'Finished Goods', 'Packaging'])
            ->mapWithKeys(fn (string $name) => [
                $name => Category::withoutGlobalScopes()->firstOrCreate(
                    ['organization_id' => $organization->id, 'slug' => str($name)->slug()->toString()],
                    ['name' => $name],
                )->id,
            ]);

        foreach (self::PRODUCTS as [$sku, $name, $category, $unit, $cost]) {
            $exists = Product::withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('sku', $sku)
                ->exists();

            if ($exists) {
                continue;
            }

            $product = new Product([
                'category_id' => $categories[$category],
                'sku' => $sku,
                'name' => $name,
                'unit_of_measure' => $unit,
                'unit_cost' => $cost,
                'is_active' => true,
            ]);

            $product->organization_id = $organization->id;
            $product->save();
        }
    }
}