<?php

namespace App\Livewire\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\ReorderRule;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Form extends Component
{
    use AuthorizesRequests;

    public ?Product $product = null;

    public string $sku = '';

    public string $name = '';

    public string $description = '';

    public ?string $category_id = null;

    public string $unit_of_measure = 'unit';

    public ?string $unit_cost = null;

    public bool $is_active = true;

    // Planning overrides. Strings, so a cleared input never throws; blank means "use the default".
    public string $service_level = '';

    public string $cover_weeks = '';

    // Yearly cost of holding stock, as a percentage of unit cost.
    public string $holding_rate = '';

    public function mount(?Product $product = null): void
    {
        $this->authorize('products.manage');

        if ($product?->exists) {
            $this->product = $product;

            $this->sku = $product->sku;
            $this->name = $product->name;
            $this->description = $product->description ?? '';
            $this->category_id = $product->category_id ? (string) $product->category_id : null;
            $this->unit_of_measure = $product->unit_of_measure;
            $this->unit_cost = $product->unit_cost;
            $this->is_active = $product->is_active;

            $rule = ReorderRule::query()->where('product_id', $product->id)->first();

            $this->service_level = $rule?->service_level === null
                ? ''
                : rtrim(rtrim(number_format($rule->service_level * 100, 1, '.', ''), '0'), '.');

            $this->cover_weeks = $rule?->cover_weeks === null ? '' : (string) $rule->cover_weeks;

            $this->holding_rate = $rule?->holding_cost_rate === null
                ? ''
                : rtrim(rtrim(number_format($rule->holding_cost_rate * 100, 1, '.', ''), '0'), '.');
        }
    }

    protected function rules(): array
    {
        return [
            'sku' => [
                'required',
                'string',
                'max:255',
                // Same meaning as the unique index: organization + sku, soft-deleted rows included.
                Rule::unique('products', 'sku')
                    ->where('organization_id', auth()->user()->organization_id)
                    ->ignore($this->product?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')
                    ->where('organization_id', auth()->user()->organization_id),
            ],
            'unit_of_measure' => ['required', 'string', 'max:50'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'is_active' => ['boolean'],
            'service_level' => ['nullable', 'numeric', 'between:50,99.9'],
            'cover_weeks' => ['nullable', 'integer', 'between:0,52'],
            'holding_rate' => ['nullable', 'numeric', 'between:0.1,100'],
        ];
    }

    protected function messages(): array
    {
        return [
            'sku.unique' => 'This SKU is already in use in your organization, possibly by a product that has been deleted.',
            'category_id.exists' => 'That category is not available in your organization.',
            'service_level.between' => 'Use a service level from 50 to 99.9 percent, or leave it blank.',
            'cover_weeks.between' => 'Use a whole number of weeks from 0 to 52, or leave it blank.',
            'cover_weeks.integer' => 'Use a whole number of weeks, or leave it blank.',
            'holding_rate.between' => 'Use a yearly holding cost from 0.1 to 100 percent of unit cost, or leave it blank.',
        ];
    }

    public function save(): void
    {
        $this->authorize('products.manage');

        $validated = $this->validate();

        $product = $this->product ?? new Product;

        DB::transaction(function () use ($product, $validated) {
            $product->fill([
                'sku' => $validated['sku'],
                'name' => $validated['name'],
                'description' => $validated['description'] ?: null,
                'category_id' => $validated['category_id'] ?: null,
                'unit_of_measure' => $validated['unit_of_measure'],
                'unit_cost' => $validated['unit_cost'] ?: null,
                'is_active' => $validated['is_active'],
            ]);

            $product->save();

            $this->savePlanning($product);
        });

        session()->flash('status', $this->product ? 'Product updated.' : 'Product created.');

        $this->redirectRoute('products.index', navigate: true);
    }

    private function savePlanning(Product $product): void
    {
        $level = $this->service_level === '' ? null : round((float) $this->service_level / 100, 4);
        $cover = $this->cover_weeks === '' ? null : (int) $this->cover_weeks;
        $rate = $this->holding_rate === '' ? null : round((float) $this->holding_rate / 100, 4);

        $rule = ReorderRule::query()->where('product_id', $product->id)->first();

        $oldLevel = $rule?->service_level === null ? null : round($rule->service_level * 100, 1);
        $newLevel = $level === null ? null : round($level * 100, 1);
        $oldCover = $rule?->cover_weeks;
        $oldRate = $rule?->holding_cost_rate === null ? null : round($rule->holding_cost_rate * 100, 1);
        $newRate = $rate === null ? null : round($rate * 100, 1);

        $changes = [];

        if ($oldLevel !== $newLevel) {
            $changes['service_level'] = [$oldLevel, $newLevel];
        }

        if ($oldCover !== $cover) {
            $changes['cover_weeks'] = [$oldCover, $cover];
        }

        if ($oldRate !== $newRate) {
            $changes['holding_cost_rate'] = [$oldRate, $newRate];
        }

        if ($changes === []) {
            return;
        }

        if ($level === null && $cover === null && $rate === null) {
            $rule?->delete();
        } else {
            $rule ??= new ReorderRule;
            $rule->product_id = $product->id;
            $rule->fill(['service_level' => $level, 'cover_weeks' => $cover, 'holding_cost_rate' => $rate]);
            $rule->save();
        }

        AuditLogger::record(
            'product.planning_changed',
            "Changed planning settings for {$product->sku}",
            $product,
            ['changes' => $changes],
        );
    }

    public function render(): View
    {
        return view('livewire.products.form', [
            'categories' => Category::orderBy('name')->get(),
            'defaultServiceLevel' => round((float) config('inventory.default_service_level') * 100, 1),
            'defaultCoverWeeks' => (int) config('inventory.default_cover_weeks'),
            'defaultHoldingRate' => round((float) config('inventory.default_holding_rate', 0.2) * 100, 1),
        ]);
    }
}
