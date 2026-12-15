<?php

namespace App\Services\Purchasing;

use App\Enums\InventoryTransactionType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ReorderRecommendation;
use App\Models\SupplierProduct;
use App\Models\Warehouse;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryLedger;
use Illuminate\Support\Facades\DB;

class PurchaseOrderService
{
    public function __construct(private readonly InventoryLedger $ledger) {}

    /**
     * A draft order for an approved recommendation, or null when there is
     * nothing to order from (no supplier, or no quantity).
     */
    public function createFromRecommendation(ReorderRecommendation $rec, ?int $userId = null): ?PurchaseOrder
    {
        if ($rec->supplier_id === null || $rec->recommended_quantity <= 0) {
            return null;
        }

        $existing = PurchaseOrder::withoutGlobalScopes()
            ->where('reorder_recommendation_id', $rec->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }
        // A product with an order already open (draft or sent) is not ordered a second time.
        $openOrderId = DB::table('purchase_order_items as i')
            ->join('purchase_orders as p', 'p.id', '=', 'i.purchase_order_id')
            ->where('p.organization_id', $rec->organization_id)
            ->whereIn('p.status', ['draft', 'sent'])
            ->where('i.product_id', $rec->product_id)
            ->value('p.id');

        if ($openOrderId !== null) {
            return PurchaseOrder::withoutGlobalScopes()->find($openOrderId);
        }

        return DB::transaction(function () use ($rec, $userId) {
            $product = Product::withoutGlobalScopes()->findOrFail($rec->product_id);

            $unitCost = SupplierProduct::query()
                ->where('supplier_id', $rec->supplier_id)
                ->where('product_id', $rec->product_id)
                ->value('unit_cost') ?? $product->unit_cost;

            $leadDays = (int) ceil($rec->lead_time_days);

            $po = PurchaseOrder::create([
                'organization_id' => $rec->organization_id,
                'supplier_id' => $rec->supplier_id,
                'warehouse_id' => $this->defaultWarehouseId($rec->organization_id),
                'reorder_recommendation_id' => $rec->id,
                'status' => PurchaseOrderStatus::Draft,
                'lead_time_days' => $leadDays,
                'expected_at' => now()->addDays($leadDays)->toDateString(),
                'created_by' => $userId,
            ]);

            // Unique per organization, but not consecutive: it is built from the row id.
            $po->update(['po_number' => sprintf('PO-%06d', $po->id)]);

            PurchaseOrderItem::create([
                'organization_id' => $rec->organization_id,
                'purchase_order_id' => $po->id,
                'product_id' => $rec->product_id,
                'quantity' => $rec->recommended_quantity,
                'unit_cost' => $unitCost,
            ]);
            AuditLogger::record(
                'purchase_order.created',
                "Created draft purchase order {$po->po_number} for {$rec->recommended_quantity} units",
                $po,
                ['supplier_id' => $po->supplier_id, 'recommendation_id' => $rec->id, 'quantity' => $rec->recommended_quantity],
            );

            return $po;
        });
    }

    public function send(PurchaseOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $po = $this->lock($order);

            $this->require($po, [PurchaseOrderStatus::Draft], 'Only a draft purchase order can be sent.');

            $warehouseId = $po->warehouse_id ?? $this->defaultWarehouseId($po->organization_id);

            if ($warehouseId === null) {
                throw new PurchaseOrderException('Create a warehouse first, so the incoming stock has somewhere to be counted.');
            }

            $po->update([
                'status' => PurchaseOrderStatus::Sent,
                'warehouse_id' => $warehouseId,
                'sent_at' => now(),
                'expected_at' => now()->addDays($po->lead_time_days)->toDateString(),
            ]);

            $this->recalculate($po);
            AuditLogger::record('purchase_order.sent', "Marked {$po->po_number} as sent", $po, ['supplier_id' => $po->supplier_id]);
        });
    }

    public function receive(PurchaseOrder $order, ?int $userId = null): void
    {
        DB::transaction(function () use ($order, $userId) {
            $po = $this->lock($order);

            $this->require($po, [PurchaseOrderStatus::Sent], 'Only a sent purchase order can be received.');

            // Status first, so the rebuild below no longer counts it as on order.
            $po->update(['status' => PurchaseOrderStatus::Received, 'received_at' => now()]);

            $warehouse = Warehouse::withoutGlobalScopes()->findOrFail($po->warehouse_id);

            foreach ($po->items()->get() as $item) {
                $this->ledger->record(
                    Product::withoutGlobalScopes()->findOrFail($item->product_id),
                    $warehouse,
                    InventoryTransactionType::Receipt,
                    $item->quantity,
                    [
                        'unit_cost' => $item->unit_cost,
                        'reference_type' => 'purchase_order',
                        'reference_id' => $po->id,
                        'notes' => $po->po_number,
                        'created_by' => $userId,
                    ],
                );
            }
            AuditLogger::record('purchase_order.received', "Received {$po->po_number}", $po, ['supplier_id' => $po->supplier_id]);
        });
    }

    public function cancel(PurchaseOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $po = $this->lock($order);

            $this->require(
                $po,
                [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Sent],
                'Only a draft or sent purchase order can be cancelled.',
            );

            $wasSent = $po->status === PurchaseOrderStatus::Sent;

            $po->update(['status' => PurchaseOrderStatus::Cancelled, 'cancelled_at' => now()]);

            if ($wasSent) {
                $this->recalculate($po);
            }
            AuditLogger::record('purchase_order.cancelled', "Cancelled {$po->po_number}", $po, ['was_sent' => $wasSent]);
        });
    }

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        // Locked, so two people acting on the same order are handled one after the other.
        return PurchaseOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
    }

    /**
     * @param  array<PurchaseOrderStatus>  $allowed
     */
    private function require(PurchaseOrder $po, array $allowed, string $message): void
    {
        if (! in_array($po->status, $allowed, true)) {
            throw new PurchaseOrderException($message);
        }
    }

    private function recalculate(PurchaseOrder $po): void
    {
        foreach ($po->items()->get() as $item) {
            $this->ledger->recalculate($item->product_id, $po->warehouse_id, $po->organization_id);
        }
    }

    private function defaultWarehouseId(int $organizationId): ?int
    {
        return Warehouse::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');
    }
}
