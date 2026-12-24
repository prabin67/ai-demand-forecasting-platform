<?php

namespace App\Livewire\Suppliers;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class Products extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $supplierId;

    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    // Strings, so a cleared input never throws. Validation does the checking.
    public string $productId = '';

    public string $supplierSku = '';

    public string $unitCost = '';

    // What it costs to place one order with this supplier. Blank uses the default.
    public string $orderCost = '';

    public string $leadTimeDays = '7';

    public string $leadTimeStdDevDays = '';

    public string $minimumOrderQuantity = '1';

    public string $orderMultiple = '';

    public bool $isPreferred = false;

    public bool $isActive = true;

    public ?string $notice = null;

    public function mount(Supplier $supplier): void
    {
        $this->authorize('suppliers.view');

        $this->supplierId = $supplier->id;
    }

    /** Resolved through the tenant scope on every call. */
    private function supplier(): Supplier
    {
        return Supplier::findOrFail($this->supplierId);
    }

    public function startAdd(): void
    {
        $this->authorize('suppliers.manage');

        $this->clearForm();
        $this->showForm = true;
    }

    public function startEdit(int $id): void
    {
        $this->authorize('suppliers.manage');

        $link = $this->supplier()->supplierProducts()->findOrFail($id);

        $this->clearForm();

        $this->editingId = $link->id;
        $this->productId = (string) $link->product_id;
        $this->supplierSku = $link->supplier_sku ?? '';
        $this->unitCost = $link->unit_cost ?? '';
        $this->orderCost = $link->order_cost ?? '';
        $this->leadTimeDays = (string) $link->lead_time_days;
        $this->leadTimeStdDevDays = $link->lead_time_std_dev_days === null ? '' : (string) $link->lead_time_std_dev_days;
        $this->minimumOrderQuantity = (string) $link->minimum_order_quantity;
        $this->orderMultiple = $link->order_multiple === null ? '' : (string) $link->order_multiple;
        $this->isPreferred = $link->is_preferred;
        $this->isActive = $link->is_active;
        $this->showForm = true;
    }

    public function cancelEdit(): void
    {
        $this->clearForm();
    }

    private function clearForm(): void
    {
        $this->reset([
            'showForm', 'editingId', 'productId', 'supplierSku', 'unitCost', 'orderCost', 'leadTimeDays',
            'leadTimeStdDevDays', 'minimumOrderQuantity', 'orderMultiple', 'isPreferred', 'isActive',
        ]);

        $this->resetValidation();
    }

    protected function rules(): array
    {
        $organizationId = auth()->user()->organization_id;

        return [
            'productId' => [
                'required',
                Rule::exists('products', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
                Rule::unique('supplier_products', 'product_id')
                    ->where('supplier_id', $this->supplierId)
                    ->ignore($this->editingId),
            ],
            'supplierSku' => ['nullable', 'string', 'max:255'],
            'unitCost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'orderCost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'leadTimeDays' => ['required', 'integer', 'min:1', 'max:365'],
            'leadTimeStdDevDays' => ['nullable', 'integer', 'min:0', 'max:180'],
            'minimumOrderQuantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'orderMultiple' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'isPreferred' => ['boolean'],
            'isActive' => ['boolean'],
        ];
    }

    protected function messages(): array
    {
        return [
            'productId.exists' => 'That product is not available in your organization.',
            'productId.unique' => 'This supplier is already linked to that product. Edit the existing link instead.',
        ];
    }

    public function saveLink(): void
    {
        $this->authorize('suppliers.manage');

        $supplier = $this->supplier();
        $link = null;

        if ($this->editingId !== null) {
            $link = $supplier->supplierProducts()->findOrFail($this->editingId);

            // The product of an existing link cannot be changed, whatever the browser sends.
            $this->productId = (string) $link->product_id;
        }

        $data = $this->validate();

        DB::transaction(function () use ($supplier, $link, $data) {
            $link ??= new SupplierProduct;

            $link->organization_id = $supplier->organization_id;
            $link->supplier_id = $supplier->id;
            $link->product_id = (int) $data['productId'];

            $link->fill([
                'supplier_sku' => $data['supplierSku'] ?: null,
                'unit_cost' => $data['unitCost'] === '' || $data['unitCost'] === null ? null : $data['unitCost'],
                'order_cost' => $data['orderCost'] === '' || $data['orderCost'] === null ? null : $data['orderCost'],
                'lead_time_days' => (int) $data['leadTimeDays'],
                'lead_time_std_dev_days' => $data['leadTimeStdDevDays'] === '' || $data['leadTimeStdDevDays'] === null
                    ? null : (int) $data['leadTimeStdDevDays'],
                'minimum_order_quantity' => (int) $data['minimumOrderQuantity'],
                'order_multiple' => $data['orderMultiple'] === '' || $data['orderMultiple'] === null
                    ? null : (int) $data['orderMultiple'],
                'is_preferred' => $data['isPreferred'],
                'is_active' => $data['isActive'],
            ]);

            $isNew = ! $link->exists;

            // Old and new value of every field that changed.
            $changes = collect($link->getDirty())
                ->except(['organization_id', 'supplier_id'])
                ->map(fn ($new, $key) => [$isNew ? null : $link->getOriginal($key), $new])
                ->all();

            $link->save();

            if ($changes !== []) {
                $product = Product::withoutGlobalScopes()->find($link->product_id);

                AuditLogger::record(
                    'supplier_product.saved',
                    ($isNew ? 'Linked ' : 'Changed terms for ').($product?->sku ?? 'a product').' with '.$supplier->name,
                    $link,
                    ['supplier_id' => $supplier->id, 'product_id' => $link->product_id, 'changes' => $changes],
                );
            }

            // The planner picks the preferred supplier first, so only one may hold the flag.
            if ($link->is_preferred) {
                SupplierProduct::query()
                    ->where('organization_id', $supplier->organization_id)
                    ->where('product_id', $link->product_id)
                    ->where('id', '!=', $link->id)
                    ->update(['is_preferred' => false]);
            }
        });

        $this->clearForm();

        $this->notice = 'Saved. Recommendations use these figures the next time a forecast is run.';
    }

    public function removeLink(int $id): void
    {
        $this->authorize('suppliers.manage');

        $supplier = $this->supplier();
        $link = $supplier->supplierProducts()->findOrFail($id);

        DB::transaction(function () use ($link, $supplier) {
            $link->delete();

            AuditLogger::record(
                'supplier_product.removed',
                'Removed a product from '.$supplier->name,
                $link,
                ['supplier_id' => $supplier->id, 'product_id' => $link->product_id],
            );
        });

        $this->clearForm();

        $this->notice = 'Link removed. Without a supplier, a product falls back to the default lead time.';
    }

    public function render(): View
    {
        $supplier = $this->supplier();

        $links = $supplier->supplierProducts()
            ->with('product')
            ->get()
            ->sortBy(fn (SupplierProduct $link) => mb_strtolower($link->product?->name ?? '~'))
            ->values();

        $options = collect();

        if ($this->showForm && $this->editingId === null) {
            $options = Product::query()
                ->where('is_active', true)
                ->whereNotIn('id', $links->pluck('product_id'))
                ->orderBy('name')
                ->get(['id', 'sku', 'name']);
        }

        return view('livewire.suppliers.products', [
            'supplier' => $supplier,
            'links' => $links,
            'options' => $options,
        ]);
    }
}
