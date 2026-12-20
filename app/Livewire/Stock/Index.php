<?php

namespace App\Livewire\Stock;

use App\Enums\InventoryTransactionType;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryLedger;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests, WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $warehouse = '';

    #[Url(except: 'all')]
    public string $show = 'all';

    #[Locked]
    public ?int $movementsFor = null;

    public bool $adjusting = false;

    // Strings, so a cleared input never throws. Validation does the checking.
    public string $adjustProductId = '';

    public string $adjustWarehouseId = '';

    public string $counted = '';

    public string $reason = '';

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('inventory.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedWarehouse(): void
    {
        $this->resetPage();
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function toggleMovements(int $productId): void
    {
        // Resolved through the tenant scope: another organization's id throws and returns 404.
        $product = Product::findOrFail($productId);

        $this->movementsFor = $this->movementsFor === $product->id ? null : $product->id;
    }

    public function startAdjust(int $productId): void
    {
        $this->authorize('inventory.adjust');

        $product = Product::findOrFail($productId);

        $this->resetValidation();
        $this->notice = null;
        $this->adjusting = true;
        $this->adjustProductId = (string) $product->id;
        $this->adjustWarehouseId = (string) (Warehouse::query()->orderByDesc('is_default')->orderBy('id')->value('id') ?? '');
        $this->counted = '';
        $this->reason = '';
    }

    public function cancelAdjust(): void
    {
        $this->reset(['adjusting', 'adjustProductId', 'adjustWarehouseId', 'counted', 'reason']);
        $this->resetValidation();
    }

    public function saveAdjust(InventoryLedger $ledger): void
    {
        $this->authorize('inventory.adjust');

        $organizationId = auth()->user()->organization_id;

        $this->counted = trim($this->counted);

        $data = $this->validate([
            'adjustProductId' => [
                'required',
                Rule::exists('products', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at'),
            ],
            'adjustWarehouseId' => [
                'required',
                Rule::exists('warehouses', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at'),
            ],
            'counted' => ['required', 'regex:/^\d{1,8}(\.\d{1,3})?$/'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'adjustProductId.exists' => 'That product is not available in your organization.',
            'adjustWarehouseId.exists' => 'That warehouse is not available in your organization.',
            'counted.regex' => 'Enter the counted quantity, such as 120 or 12.5 (up to 3 decimals).',
            'reason.required' => 'Say why the stock is being corrected.',
        ]);

        // Resolved again through the tenant scope, whatever the browser sent.
        $product = Product::findOrFail((int) $data['adjustProductId']);
        $warehouse = Warehouse::findOrFail((int) $data['adjustWarehouseId']);

        $counted = number_format((float) $data['counted'], 3, '.', '');

        $outcome = DB::transaction(function () use ($ledger, $product, $warehouse, $data, $counted) {
            // Locked first, so nothing can move the stock between reading it and correcting it.
            $ledger->lock($product->id, $warehouse->id);

            $current = $ledger->quantityFromLedger($product->id, $warehouse->id);
            $change = bcsub($counted, $current, 3);

            if (bccomp($change, '0', 3) === 0) {
                return null;
            }

            $ledger->record($product, $warehouse, InventoryTransactionType::Adjustment, $change, [
                'notes' => $data['reason'],
                'reference_type' => 'stock_count',
                'created_by' => auth()->id(),
            ]);

            AuditLogger::record(
                'stock.adjusted',
                "Stock count for {$product->sku} in {$warehouse->code}: {$current} to {$counted}",
                $product,
                [
                    'warehouse_id' => $warehouse->id,
                    'previous' => $current,
                    'counted' => $counted,
                    'change' => $change,
                    'reason' => $data['reason'],
                ],
            );

            return true;
        });

        if ($outcome === null) {
            $this->addError('counted', 'The count matches the recorded stock, so there is nothing to adjust.');

            return;
        }

        $this->notice = "Stock count recorded for {$product->sku}. Reorder recommendations use the new figure the next time a forecast is run.";

        $this->cancelAdjust();
    }

    /**
     * @param  Collection<int, Warehouse>  $warehouses
     */
    private function validId(string $value, Collection $warehouses): ?int
    {
        return ctype_digit($value) && $warehouses->contains('id', (int) $value) ? (int) $value : null;
    }

    public function render(InventoryLedger $ledger): View
    {
        $warehouses = Warehouse::query()->orderByDesc('is_default')->orderBy('name')->get(['id', 'code', 'name']);

        $warehouseId = $this->validId($this->warehouse, $warehouses);

        $constrain = fn ($query) => $warehouseId === null ? $query : $query->where('warehouse_id', $warehouseId);

        $products = Product::query()
            ->with('category')
            ->withSum(['inventoryBalances as on_hand' => $constrain], 'quantity_on_hand')
            ->withSum(['inventoryBalances as reserved' => $constrain], 'quantity_reserved')
            ->withSum(['inventoryBalances as on_order' => $constrain], 'quantity_on_order')
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->where(function ($q) use ($term) {
                    $q->where('name', 'ilike', $term)->orWhere('sku', 'ilike', $term);
                });
            })
            ->when($this->show === 'negative', fn ($q) => $q->whereHas(
                'inventoryBalances',
                fn ($b) => $constrain($b)->where('quantity_on_hand', '<', 0),
            ))
            ->when($this->show === 'none', fn ($q) => $q->whereDoesntHave(
                'inventoryBalances',
                fn ($b) => $constrain($b)->where('quantity_on_hand', '>', 0),
            ))
            ->orderBy('name')
            ->paginate(20);

        $movementProduct = null;
        $movements = collect();

        if ($this->movementsFor !== null) {
            $movementProduct = Product::find($this->movementsFor);

            if ($movementProduct !== null) {
                $movements = InventoryTransaction::query()
                    ->with('warehouse:id,code')
                    ->where('organization_id', $movementProduct->organization_id)
                    ->where('product_id', $movementProduct->id)
                    ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
                    ->orderByDesc('occurred_at')
                    ->orderByDesc('id')
                    ->limit(15)
                    ->get();
            }
        }

        $adjustProduct = ctype_digit($this->adjustProductId) ? Product::find((int) $this->adjustProductId) : null;
        $adjustWarehouseId = $this->validId($this->adjustWarehouseId, $warehouses);

        $adjustCurrent = $adjustProduct !== null && $adjustWarehouseId !== null
            ? $ledger->quantityFromLedger($adjustProduct->id, $adjustWarehouseId)
            : null;

        return view('livewire.stock.index', [
            'products' => $products,
            'warehouses' => $warehouses,
            'movementProduct' => $movementProduct,
            'movements' => $movements,
            'adjustProduct' => $adjustProduct,
            'adjustCurrent' => $adjustCurrent,
        ]);
    }
}
