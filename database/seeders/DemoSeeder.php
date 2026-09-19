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
            ['name' => 'Main Warehouse', 'is_default' => true],
        );

        $categories = collect(['Raw Materials', 'Finished Goods', 'Packaging'])
            ->map(fn (string $name) => Category::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $organization->id, 'slug' => str($name)->slug()->toString()],
                ['name' => $name],
            ));

        if (Product::withoutGlobalScopes()->where('organization_id', $organization->id)->count() === 0) {
            Product::factory()->count(25)->create([
                'organization_id' => $organization->id,
                'category_id' => $categories->random()->id,
            ]);
        }
    }
}