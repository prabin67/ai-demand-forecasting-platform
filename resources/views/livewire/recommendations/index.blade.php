<div class="space-y-6">
    @if ($notice)
        <flux:callout variant="success" icon="check-circle" heading="{{ $notice }}" />
    @endif

    <div>
        <flux:heading size="xl">Reorder recommendations</flux:heading>

        @if ($run)
            <flux:subheading>
                From forecast run #{{ $run->id }}, completed {{ $run->completed_at?->diffForHumans() }}.
                Overall accuracy (WAPE):
                {{ isset($run->metrics['overall_wape']) ? round($run->metrics['overall_wape'] * 100, 1).'%' : 'n/a' }}.
            </flux:subheading>
        @endif
    </div>

    @if (! $run)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No forecast yet">
            Import sales history and run a forecast to get recommendations.
        </flux:callout>
    @else
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach (App\Enums\StockRisk::cases() as $level)
                <button
                    type="button"
                    wire:click="setRisk('{{ $level->value }}')"
                    wire:key="card-{{ $level->value }}"
                    class="rounded-lg border p-4 text-left transition hover:bg-zinc-50 dark:hover:bg-zinc-800/50
                        {{ $risk === $level->value ? 'border-zinc-900 ring-1 ring-zinc-900 dark:border-white dark:ring-white' : 'border-zinc-200 dark:border-zinc-700' }}"
                >
                    <flux:badge size="sm" :color="$level->color()">{{ $level->label() }}</flux:badge>
                    <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $counts[$level->value] ?? 0 }}</p>
                    <p class="text-xs text-zinc-500">products</p>
                </button>
            @endforeach
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <flux:input
                wire:model.live.debounce.300ms="search"
                placeholder="Search by name or SKU"
                icon="magnifying-glass"
                class="sm:max-w-xs"
            />

            <flux:select wire:model.live="status" class="sm:max-w-48">
                <flux:select.option value="all">All statuses</flux:select.option>
                <flux:select.option value="pending">Pending</flux:select.option>
                <flux:select.option value="approved">Approved</flux:select.option>
                <flux:select.option value="rejected">Rejected</flux:select.option>
                <flux:select.option value="not_required">No order needed</flux:select.option>
            </flux:select>

            @if ($search !== '' || $risk !== '' || $status !== 'all')
                <flux:button variant="ghost" wire:click="clearFilters">Clear</flux:button>
            @endif
        </div>

        <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                    <tr>
                        <th class="px-4 py-3 font-medium">Product</th>
                        <th class="px-4 py-3 font-medium">Risk</th>
                        <th class="px-4 py-3 text-right font-medium">Position</th>
                        <th class="px-4 py-3 text-right font-medium">Reorder point</th>
                        <th class="px-4 py-3 text-right font-medium">Cover (days)</th>
                        <th class="px-4 py-3 text-right font-medium">Order qty</th>
                        <th class="px-4 py-3 font-medium">Supplier</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>

                @forelse ($recommendations as $rec)
                    <tbody
                        wire:key="rec-{{ $rec->id }}"
                        x-data="{ open: false }"
                        class="border-t border-zinc-200 dark:border-zinc-700"
                    >
                        <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-4 py-3">
                                                              @can('forecasts.view')
                                    <a href="{{ route('forecasts.product', $rec->product_id) }}" wire:navigate
                                       class="font-medium text-zinc-900 hover:underline dark:text-white">{{ $rec->product->name }}</a>
                                @else
                                    <p class="font-medium text-zinc-900 dark:text-white">{{ $rec->product->name }}</p>
                                @endcan
                                <p class="font-mono text-xs text-zinc-500">{{ $rec->product->sku }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge size="sm" :color="$rec->risk_level->color()">{{ $rec->risk_level->label() }}</flux:badge>
                                <p class="mt-1 text-xs text-zinc-500">{{ round($rec->stockout_risk * 100) }}% stockout</p>
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ number_format($rec->inventory_position, 0) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ number_format($rec->reorder_point, 0) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">
                                {{ $rec->days_of_cover === null ? '—' : number_format($rec->days_of_cover, 0) }}
                            </td>
                            <td class="px-4 py-3 text-right font-semibold tabular-nums">
                                {{ $rec->recommended_quantity > 0 ? number_format($rec->recommended_quantity, 0) : '—' }}
                            </td>
                            <td class="px-4 py-3">
                                                                @if ($rec->supplier_id)
                                    @can('suppliers.view')
                                        <a href="{{ route('suppliers.products', $rec->supplier_id) }}" wire:navigate class="hover:underline">{{ $rec->supplier?->name }}</a>
                                    @else
                                        {{ $rec->supplier?->name }}
                                    @endcan
                                @else
                                    No supplier
                                @endif
                                <p class="text-xs text-zinc-500">
                                    {{ rtrim(rtrim(number_format($rec->lead_time_days, 1), '0'), '.') }} days
                                    @if ($rec->lead_time_assumed)
                                        <span class="text-amber-600">(assumed)</span>
                                    @endif
                                </p>
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge size="sm" :color="$rec->status->color()">{{ $rec->status->label() }}</flux:badge>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" x-on:click="open = ! open">
                                        <span x-text="open ? 'Hide working' : 'Show working'"></span>
                                    </flux:button>
                                    <flux:button size="sm" variant="ghost" :href="route('recommendations.what-if', $rec->id)" wire:navigate>
                                        What if
                                    </flux:button>
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        wire:click="explain({{ $rec->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="explain({{ $rec->id }})"
                                    >
                                        {{ $rec->explanation ? 'Re-explain' : 'Explain' }}
                                    </flux:button>
                                    @if ($rec->purchaseOrder)
                                        @can('purchasing.view')
                                            <flux:button size="sm" variant="ghost" :href="route('purchase-orders.show', $rec->purchaseOrder->id)" wire:navigate>
                                                {{ $rec->purchaseOrder->po_number }}
                                            </flux:button>
                                        @endcan
                                    @endif
                                    @can('reorder.approve')
                                        @if ($rec->status === App\Enums\RecommendationStatus::Pending)
                                            <flux:button size="sm" variant="primary" wire:click="approve({{ $rec->id }})">
                                                Approve
                                            </flux:button>
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                wire:click="reject({{ $rec->id }})"
                                                wire:confirm="Reject this recommendation?"
                                            >
                                                Reject
                                            </flux:button>
                                        @endif
                                    @endcan
                                </div>
                            </td>
                        </tr>

                        <tr x-show="open" x-cloak class="bg-zinc-50 dark:bg-zinc-800/40">
                            <td colspan="9" class="px-4 py-4">
                                 @if ($rec->explanation)
                                    <div class="mb-4 rounded-md border border-zinc-200 bg-white p-3 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                        <p>{{ $rec->explanation }}</p>
                                        <p class="mt-2 text-xs text-zinc-500">
                                            {{ $rec->explanation_source === 'ai'
                                                ? 'Written by an AI model from the figures below. The figures are calculated by the application, not by the model.'
                                                : 'Generated from a template using the figures below.' }}
                                        </p>
                                    </div>
                                @endif
                                <div class="grid gap-6 text-sm sm:grid-cols-3">
                                    <div class="space-y-1">
                                        <p class="font-medium">Stock position</p>
                                        <p>On hand: <span class="tabular-nums">{{ number_format($rec->on_hand, 0) }}</span></p>
                                        <p>Reserved: <span class="tabular-nums">−{{ number_format($rec->reserved, 0) }}</span></p>
                                        <p>On order: <span class="tabular-nums">+{{ number_format($rec->on_order, 0) }}</span></p>
                                        <p class="font-medium">Position: <span class="tabular-nums">{{ number_format($rec->inventory_position, 0) }}</span></p>
                                    </div>

                                    <div class="space-y-1">
                                        <p class="font-medium">Demand and supply</p>
                                        <p>Forecast demand: <span class="tabular-nums">{{ number_format($rec->weekly_demand, 1) }}</span> per week</p>
                                        <p>Forecast error (std): <span class="tabular-nums">{{ number_format($rec->demand_std, 1) }}</span> per week</p>
                                        <p>Lead time: {{ $rec->lead_time_days }} ± {{ $rec->lead_time_std_days }} days</p>
                                        <p>Service level: {{ round($rec->service_level * 100, 1) }}%</p>
                                    </div>

                                    <div class="space-y-1">
                                        <p class="font-medium">Result</p>
                                        <p>Demand over lead time: <span class="tabular-nums">{{ number_format($rec->lead_time_demand, 0) }}</span></p>
                                        <p>+ Safety stock: <span class="tabular-nums">{{ number_format($rec->safety_stock, 0) }}</span></p>
                                        <p class="font-medium">= Reorder point: <span class="tabular-nums">{{ number_format($rec->reorder_point, 0) }}</span></p>
                                        <p>Order-up-to level: <span class="tabular-nums">{{ number_format($rec->order_up_to_level, 0) }}</span></p>
                                        <p>Stockout probability: {{ round($rec->stockout_risk * 100, 1) }}%</p>
                                    </div>
                                </div>

                                <p class="mt-4 text-xs text-zinc-500">
                                    @if ($rec->recommended_quantity > 0)
                                        Position is at or below the reorder point, so order up to
                                        {{ number_format($rec->order_up_to_level, 0) }}
                                        (a gap of {{ number_format($rec->order_up_to_level - $rec->inventory_position, 0) }}),
                                        rounded to the supplier's minimum and order multiple:
                                        {{ number_format($rec->recommended_quantity, 0) }}.
                                    @else
                                        Position is above the reorder point, so no order is needed yet.
                                    @endif
                                    @if ($rec->decided_at)
                                        Decided {{ $rec->decided_at->diffForHumans() }}.
                                    @endif
                                </p>
                            </td>
                        </tr>
                    </tbody>
                @empty
                    <tbody>
                        <tr>
                            <td colspan="9" class="px-4 py-12 text-center text-zinc-500">
                                No recommendations match these filters.
                            </td>
                        </tr>
                    </tbody>
                @endforelse
            </table>
        </div>

        @if ($recommendations->hasPages())
            <div>{{ $recommendations->links() }}</div>
        @endif
    @endif
</div>