<?php

namespace App\Livewire\Products;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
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
        }
    }

    protected function rules(): array
    {
        return [
            'sku' => [
                'required',
                'string',
                'max:255',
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
        ];
    }

    protected function messages(): array
    {
        return [
            'sku.unique' => 'This SKU is already in use in your organization, possibly by a product that has been deleted.',
            'category_id.exists' => 'That category is not available in your organization.',
        ];
    }

    public function save(): void
    {
        $this->authorize('products.manage');

        $validated = $this->validate();

        $product = $this->product ?? new Product;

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

        session()->flash('status', $this->product ? 'Product updated.' : 'Product created.');

        $this->redirectRoute('products.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.products.form', [
            'categories' => Category::orderBy('name')->get(),
        ]);
    }
}
