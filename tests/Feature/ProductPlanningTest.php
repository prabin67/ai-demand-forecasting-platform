<?php

use App\Enums\Permission as PermissionEnum;
use App\Livewire\Products\Form;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRule;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

function makePlanningRule(Organization $org, Product $product, ?float $level, ?int $cover): ReorderRule
{
    $rule = new ReorderRule(['service_level' => $level, 'cover_weeks' => $cover]);
    $rule->organization_id = $org->id;
    $rule->product_id = $product->id;
    $rule->save();

    return $rule;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $this->org->id]);
    $role->syncPermissions([PermissionEnum::ProductsView, PermissionEnum::ProductsManage]);

    $this->user = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $role->id]);
    $this->product = Product::factory()->create(['organization_id' => $this->org->id]);
});

test('overrides are stored as a fraction and stamped with the organization', function () {
    Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product])
        ->set('service_level', '99')
        ->set('cover_weeks', '6')
        ->call('save')
        ->assertHasNoErrors();

    $rule = ReorderRule::withoutGlobalScopes()->first();

    expect($rule->service_level)->toBe(0.99)
        ->and($rule->cover_weeks)->toBe(6)
        ->and($rule->organization_id)->toBe($this->org->id)
        ->and($rule->product_id)->toBe($this->product->id);
});

test('one override can be set without the other', function () {
    Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product])
        ->set('service_level', '97.5')
        ->call('save')
        ->assertHasNoErrors();

    $rule = ReorderRule::withoutGlobalScopes()->first();

    expect($rule->service_level)->toBe(0.975)
        ->and($rule->cover_weeks)->toBeNull();
});

test('existing overrides are shown on the form as percentages', function () {
    makePlanningRule($this->org, $this->product, 0.975, 8);

    Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product])
        ->assertSet('service_level', '97.5')
        ->assertSet('cover_weeks', '8');
});

test('clearing both fields removes the override', function () {
    makePlanningRule($this->org, $this->product, 0.99, 6);

    Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product])
        ->set('service_level', '')
        ->set('cover_weeks', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(ReorderRule::withoutGlobalScopes()->count())->toBe(0);
});

test('a product with no overrides leaves no rule behind', function () {
    Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product])
        ->call('save')
        ->assertHasNoErrors();

    expect(ReorderRule::withoutGlobalScopes()->count())->toBe(0)
        ->and(AuditLog::withoutGlobalScopes()->count())->toBe(0);
});

test('a service level outside the allowed range is rejected', function () {
    foreach (['49', '99.95', '100', 'abc'] as $bad) {
        Livewire::actingAs($this->user)
            ->test(Form::class, ['product' => $this->product])
            ->set('service_level', $bad)
            ->call('save')
            ->assertHasErrors(['service_level']);
    }

    expect(ReorderRule::withoutGlobalScopes()->count())->toBe(0);
});

test('weeks of cover must be a whole number from 0 to 52', function () {
    foreach (['-1', '53', '1.5', 'abc'] as $bad) {
        Livewire::actingAs($this->user)
            ->test(Form::class, ['product' => $this->product])
            ->set('cover_weeks', $bad)
            ->call('save')
            ->assertHasErrors(['cover_weeks']);
    }

    expect(ReorderRule::withoutGlobalScopes()->count())->toBe(0);
});

test('a change is recorded with the old and new values, and only what changed', function () {
    $component = Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product])
        ->set('service_level', '99')
        ->set('cover_weeks', '6')
        ->call('save');

    $first = AuditLog::withoutGlobalScopes()->where('event', 'product.planning_changed')->first();

    expect($first->properties['changes']['service_level'])->toEqual([null, 99])
        ->and($first->properties['changes']['cover_weeks'])->toEqual([null, 6])
        ->and($first->user_id)->toBe($this->user->id);

    Livewire::actingAs($this->user)
        ->test(Form::class, ['product' => $this->product->fresh()])
        ->set('cover_weeks', '8')
        ->call('save');

    $second = AuditLog::withoutGlobalScopes()->where('event', 'product.planning_changed')->latest('id')->first();

    expect(array_keys($second->properties['changes']))->toBe(['cover_weeks'])
        ->and($second->properties['changes']['cover_weeks'])->toEqual([6, 8]);
});
