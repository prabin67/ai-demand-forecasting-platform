<div class="space-y-6">
    @if ($notice)
        <flux:callout :variant="$noticeIsError ? 'danger' : 'success'" :icon="$noticeIsError ? 'x-circle' : 'check-circle'" heading="{{ $notice }}" />
    @endif

    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ $order->po_number }}</flux:heading>
            <flux:subheading>
                {{ $order->supplier->name }}
                @if ($order->warehouse) · into {{ $order->warehouse->name }} @endif
            </flux:subheading>
        </div>

        <div class="flex items-center gap-2">
            <flux:badge :color="$order->status->color()">{{ $order->status->label() }}</flux:badge>
            <flux:button variant="ghost" :href="route('purchase-orders.index')" wire:navigate>Back</flux:button>
        </div>
    </div>

    @can('purchasing.manage')
        <div class="flex flex-wrap gap-2">
            @if ($order->status === $statuses::Draft)
                <flux:button variant="primary" wire:click="sendOrder">Mark as sent</flux:button>
            @endif

            @if ($order->status === $statuses::Sent)
                <flux:button variant="primary" wire:click="receiveOrder" wire:confirm="Record all items as received?">
                    Mark as received
                </flux:button>
            @endif

            @if (in_array($order->status, [$statuses::Draft, $statuses::Sent], true))
                <flux:button variant="ghost" wire:click="cancelOrder" wire:confirm="Cancel this purchase order?">
                    Cancel order
                </flux:button>
            @endif
        </div>
    @endcan

    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Order value</p>
            <p class="mt-1 text-lg font-semibold tabular-nums">{{ number_format((float) $order->total(), 2) }}</p>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Promised lead time</p>
            <p class="mt-1 text-lg font-semibold tabular-nums">{{ $order->lead_time_days }} days</p>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Expected</p>
            <p class="mt-1 text-lg font-semibold">{{ $order->expected_at?->format('d M Y') ?? '—' }}</p>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Actual lead time</p>
            <p class="mt-1 text-lg font-semibold tabular-nums">
                {{ $order->actualLeadDays() === null ? '—' : $order->actualLeadDays().' days' }}
            </p>
            @if ($order->actualLeadDays() !== null)
                <p class="text-xs text-zinc-500">
                    {{ $order->actualLeadDays() - $order->lead_time_days > 0 ? 'Later than promised' : 'On time or early' }}
                </p>
            @endif
        </div>
    </div>

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Product</th>
                    <th class="px-4 py-3 text-right font-medium">Quantity</th>
                    <th class="px-4 py-3 text-right font-medium">Unit cost</th>
                    <th class="px-4 py-3 text-right font-medium">Line total</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($order->items as $item)
                    <tr wire:key="item-{{ $item->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $item->product->name }}</p>
                            <p class="font-mono text-xs text-zinc-500">{{ $item->product->sku }}</p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ number_format((float) $item->quantity, 0) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{ $item->unit_cost === null ? '—' : number_format((float) $item->unit_cost, 2) }}
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{ $item->unit_cost === null ? '—' : number_format((float) bcmul((string) $item->quantity, (string) $item->unit_cost, 2), 2) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="text-xs text-zinc-500">
        Created {{ $order->created_at->diffForHumans() }}@if ($order->creator) by {{ $order->creator->name }}@endif.
        @if ($order->sent_at) Sent {{ $order->sent_at->diffForHumans() }}. @endif
        @if ($order->received_at) Received {{ $order->received_at->diffForHumans() }}. @endif
        @if ($order->cancelled_at) Cancelled {{ $order->cancelled_at->diffForHumans() }}. @endif
    </p>
</div>