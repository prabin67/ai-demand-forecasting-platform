<?php

namespace App\Livewire\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Services\Purchasing\PurchaseOrderException;
use App\Services\Purchasing\PurchaseOrderService;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class Show extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $purchaseOrderId;

    public ?string $notice = null;

    public bool $noticeIsError = false;

    public function mount(PurchaseOrder $purchaseOrder): void
    {
        $this->authorize('purchasing.view');

        $this->purchaseOrderId = $purchaseOrder->id;
    }

    public function sendOrder(PurchaseOrderService $service): void
    {
        $this->perform(
            fn (PurchaseOrder $po) => $service->send($po),
            'Purchase order sent. Its quantity now counts as stock on order.',
        );
    }

    public function receiveOrder(PurchaseOrderService $service): void
    {
        $this->perform(
            fn (PurchaseOrder $po) => $service->receive($po, auth()->id()),
            'Goods received. Stock on hand has been updated.',
        );
    }

    public function cancelOrder(PurchaseOrderService $service): void
    {
        $this->perform(fn (PurchaseOrder $po) => $service->cancel($po), 'Purchase order cancelled.');
    }

    private function perform(callable $action, string $success): void
    {
        $this->authorize('purchasing.manage');

        // Resolved by id through the tenant scope, like every other action.
        $order = PurchaseOrder::findOrFail($this->purchaseOrderId);

        try {
            $action($order);
            $this->notice = $success;
            $this->noticeIsError = false;
        } catch (PurchaseOrderException $e) {
            $this->notice = $e->getMessage();
            $this->noticeIsError = true;
        }
    }

    public function render(): View
    {
        $order = PurchaseOrder::with(['supplier', 'warehouse', 'items.product', 'creator'])
            ->findOrFail($this->purchaseOrderId);

        return view('livewire.purchasing.show', [
            'order' => $order,
            'statuses' => PurchaseOrderStatus::class,
        ]);
    }
}
