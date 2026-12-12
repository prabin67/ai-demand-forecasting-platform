<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif

    <div>
        <flux:heading size="xl">Purchase orders</flux:heading>
        <flux:subheading>Orders created from approved recommendations.</flux:subheading>
    </div>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input
            wire:model.live.debounce.300ms="search"
            placeholder="Search by order number or supplier"
            icon="magnifying-glass"
            class="sm:max-w-xs"
        />

        <flux:select wire:model.live="status" class="sm:max-w-48">
            <flux:select.option value="all">All statuses</flux:select.option>
            @foreach (App\Enums\PurchaseOrderStatus::cases() as $case)
                <flux:select.option value="{{ $case->value }}">{{ $case->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Order</th>
                    <th class="px-4 py-3 font-medium">Supplier</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                    <th class="px-4 py-3 text-right font-medium">Items</th>
                    <th class="px-4 py-3 text-right font-medium">Value</th>
                    <th class="px-4 py-3 font-medium">Expected</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($orders as $order)
                    <tr wire:key="po-{{ $order->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3 font-mono text-xs">{{ $order->po_number }}</td>
                        <td class="px-4 py-3">{{ $order->supplier->name }}</td>
                        <td class="px-4 py-3">
                            <flux:badge size="sm" :color="$order->status->color()">{{ $order->status->label() }}</flux:badge>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $order->items->count() }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ App\Support\Money::format($order->total(), 2) }}</td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $order->expected_at?->format('d M Y') ?? '—' }}</td>
                        <td class="px-4 py-3 text-right">
                            <flux:button size="sm" variant="ghost" :href="route('purchase-orders.show', $order->id)" wire:navigate>
                                Open
                            </flux:button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-12 text-center text-zinc-500">
                            No purchase orders yet. Approve a reorder recommendation to create one.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($orders->hasPages())
        <div>{{ $orders->links() }}</div>
    @endif
</div>