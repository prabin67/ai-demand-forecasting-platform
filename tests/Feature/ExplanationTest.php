<?php

use App\Enums\Permission as PermissionEnum;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Livewire\Recommendations\Index;
use App\Models\ForecastRun;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\User;
use App\Services\Explanations\ExplanationService;
use App\Services\Explanations\NumberGuard;
use App\Services\Explanations\RecommendationFacts;
use App\Services\Explanations\TemplateExplanation;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function explainRec(Organization $org, array $overrides = []): ReorderRecommendation
{
    $run = new ForecastRun([
        'status' => 'completed',
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    $product = Product::factory()->create(['organization_id' => $org->id]);

    return ReorderRecommendation::create(array_merge([
        'organization_id' => $org->id,
        'forecast_run_id' => $run->id,
        'product_id' => $product->id,
        'status' => RecommendationStatus::Pending,
        'risk_level' => StockRisk::Critical,
        'lead_time_assumed' => false,
        'on_hand' => 10, 'reserved' => 0, 'on_order' => 0, 'inventory_position' => 10,
        'weekly_demand' => 10, 'demand_std' => 2,
        'lead_time_days' => 14, 'lead_time_std_days' => 2, 'service_level' => 0.95,
        'lead_time_demand' => 20, 'safety_stock' => 5, 'reorder_point' => 25, 'order_up_to_level' => 65,
        'stockout_risk' => 0.9, 'days_of_cover' => 7, 'recommended_quantity' => 55,
    ], $overrides));
}

function fakeModelReply(string $text)
{
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => $text]]])]);
}

beforeEach(function () {
    config([
        'explanations.enabled' => true,
        'explanations.key' => 'test-key',
        'explanations.url' => 'https://api.anthropic.com/v1/messages',
    ]);

    $this->org = Organization::factory()->create();
    $this->rec = explainRec($this->org);
    $this->facts = RecommendationFacts::from($this->rec, null);
});

test('the guard accepts numbers from the fact sheet, with thousands separators', function () {
    $allowed = [1080.0, 25.0, 95.5];

    expect(NumberGuard::unsupported('Order 1,080 units at 95.5% with a reorder point of 25.', $allowed))->toBe([]);
});

test('the guard reports numbers that are not in the fact sheet', function () {
    expect(NumberGuard::unsupported('Order 60 units, about 3 weeks of stock.', [55.0, 25.0]))->toBe(['60', '3']);
});

test('the fact sheet carries no names', function () {
    $json = json_encode($this->facts);
    $product = Product::withoutGlobalScopes()->find($this->rec->product_id);

    expect($json)->not->toContain($product->sku)->not->toContain($product->name);
});

test('the template restates the figures', function () {
    $text = TemplateExplanation::write($this->facts);

    expect($text)->toContain('55', '25', '14 days', '90%');
});

test('the template says when the lead time is an assumption', function () {
    $rec = explainRec($this->org, ['lead_time_assumed' => true]);

    expect(TemplateExplanation::write(RecommendationFacts::from($rec, null)))->toContain('assumption');
});

test('the template says no order is needed when none is', function () {
    $rec = explainRec($this->org, ['recommended_quantity' => 0, 'risk_level' => StockRisk::Healthy]);

    expect(TemplateExplanation::write(RecommendationFacts::from($rec, null)))->toContain('no order is needed');
});

test('a valid model reply is stored as an ai explanation', function () {
    fakeModelReply('Stock is 10 units against a reorder point of 25, so an order of 55 units is recommended.');

    app(ExplanationService::class)->explain($this->rec);

    $fresh = $this->rec->fresh();

    expect($fresh->explanation_source)->toBe('ai')
        ->and($fresh->explanation)->toContain('55 units')
        ->and($fresh->explained_at)->not->toBeNull();
});

test('a reply containing an invented number is replaced by the template', function () {
    fakeModelReply('Stock is 10 units, so order 60 units.');

    app(ExplanationService::class)->explain($this->rec);

    $fresh = $this->rec->fresh();

    expect($fresh->explanation_source)->toBe('template')
        ->and($fresh->explanation)->not->toContain('60 units');
});

test('a failing service falls back to the template', function () {
    Http::fake(['api.anthropic.com/*' => Http::response('error', 500)]);

    app(ExplanationService::class)->explain($this->rec);

    expect($this->rec->fresh()->explanation_source)->toBe('template');
});

test('without a key nothing is sent and the template is used', function () {
    config(['explanations.key' => null]);
    Http::fake();

    app(ExplanationService::class)->explain($this->rec);

    Http::assertNothingSent();
    expect($this->rec->fresh()->explanation_source)->toBe('template');
});

test('the request carries the fact sheet but no product names', function () {
    fakeModelReply('Stock is 10 units.');

    app(ExplanationService::class)->explain($this->rec);

    $product = Product::withoutGlobalScopes()->find($this->rec->product_id);

    Http::assertSent(fn ($request) => str_contains($request->body(), 'reorder_point')
        && ! str_contains($request->body(), $product->sku)
        && ! str_contains($request->body(), $product->name)
        && $request->hasHeader('x-api-key', 'test-key'));
});

describe('on the screen', function () {
    beforeEach(function () {
        $this->seed(PermissionSeeder::class);

        // Can view and generate explanations, like a Planner.
        $planner = Role::factory()->create(['organization_id' => $this->org->id]);
        $planner->syncPermissions([PermissionEnum::ReorderView, PermissionEnum::ReorderExplain]);

        $this->user = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $planner->id]);

        // Can only read, like a Viewer.
        $viewer = Role::factory()->create(['organization_id' => $this->org->id]);
        $viewer->syncPermissions([PermissionEnum::ReorderView]);

        $this->viewer = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $viewer->id]);

        config(['explanations.enabled' => false]);
    });

    test('a user who can view and explain can request an explanation', function () {
        Livewire::actingAs($this->user)->test(Index::class)->call('explain', $this->rec->id);

        expect($this->rec->fresh()->explanation)->not->toBeNull();
    });

    test('a user who can only view recommendations cannot request an explanation', function () {
        // With the service switched on, so any attempt would reach the paid API.
        config(['explanations.enabled' => true]);
        Http::fake();

        Livewire::actingAs($this->viewer)
            ->test(Index::class)
            ->call('explain', $this->rec->id)
            ->assertForbidden();

        Http::assertNothingSent();
        expect($this->rec->fresh()->explanation)->toBeNull();
    });

    test('a user without reorder view cannot', function () {
        $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

        Livewire::actingAs($stranger)->test(Index::class)->assertForbidden();

        expect($this->rec->fresh()->explanation)->toBeNull();
    });

    test('another organizations recommendation cannot be explained', function () {
        $foreign = explainRec(Organization::factory()->create());

        try {
            Livewire::actingAs($this->user)->test(Index::class)->call('explain', $foreign->id);
        } catch (ModelNotFoundException) {
            // Expected: the tenant scope hides the row.
        }

        expect(ReorderRecommendation::withoutGlobalScopes()->find($foreign->id)->explanation)->toBeNull();
    });

    test('requests are rate limited', function () {
        $component = Livewire::actingAs($this->user)->test(Index::class);

        foreach (range(1, 10) as $i) {
            $component->call('explain', $this->rec->id);
        }

        $this->rec->update(['explanation' => null]);

        $component->call('explain', $this->rec->id);

        expect($this->rec->fresh()->explanation)->toBeNull();
    });
});
