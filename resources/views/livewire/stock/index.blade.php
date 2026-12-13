<div class="space-y-6">
    @if ($notice)
        <flux:callout variant="success" icon="check-circle" heading="{{ $notice }}" />
    @endif

    <div>
        <flux:heading size="xl">Stock levels</flux:heading>
        <flux:subheading>What is on hand, reserved and on order. Every figure comes from the movement ledger.</flux:subheading>
    </div>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input
            wire:model.live.debounce.300ms="search"
            placeholder="Search by name or SKU"
            icon="magnifying-glass"
            class="sm:max-w-xs"
        />

        <flux:select wire:model.live="warehouse" class="sm:max-w-48">
            <flux:select.option value="">All warehouses</flux:select.option>
            @foreach ($warehouses as $option)
                <flux:select.option value="{{ $option->id }}">{{ $option->name }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="show" class="sm:max-w-48">
            <flux:select.option value="all">All products</flux:select.option>
            <flux:select.option value="negative">Negative stock</flux:select.option>
            <flux:select.option value="none">No stock on hand</flux:select.option>
        </flux:select>
    </div>

    @if ($adjusting && $adjustProduct)
        @can('inventory.adjust')
            <form wire:submit="saveAdjust" class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <div>
                    <flux:heading size="lg">Stock count: {{ $adjustProduct->name }}</flux:heading>
                    <flux:text size="sm">
                        Enter what you physically counted. The difference is recorded as an adjustment, and the history is kept.
                    </flux:text>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:select wire:model.live="adjustWarehouseId" label="Warehouse">
                        @foreach ($warehouses as $option)
                            <flux:select.option value="{{ $option->id }}">{{ $option->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input wire:model="counted" label="Counted quantity" inputmode="decimal" placeholder="0" />

                    <div class="text-sm">
                        <p class="font-medium">Recorded stock here</p>
                        <p class="mt-2 tabular-nums">{{ $adjustCurrent === null ? '—' : App\Support\Quantity::format($adjustCurrent) }}</p>
                    </div>
                </div>

                <flux:input wire:model="reason" label="Reason" placeholder="Monthly stock take, damaged goods, missed receipt…" />

                <div class="flex items-center gap-3">
                    <flux:button type="submit" variant="primary">Record count</flux:button>
                    <flux:button variant="ghost" wire:click="cancelAdjust">Cancel</flux:button>
                </div>
            </form>
        @endcan
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Product</th>
                    <th class="px-4 py-3 text-right font-medium">On hand</th>
                    <th class="px-4 py-3 text-right font-medium">Reserved</th>
                    <th class="px-4 py-3 text-right font-medium">On order</th>
                    <th class="px-4 py-3 text-right font-medium">Position</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>

            @forelse ($products as $product)
                @php
                    $position = (float) $product->on_hand - (float) $product->reserved + (float) $product->on_order;
                @endphp

                <tbody wire:key="stock-{{ $product->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                    <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $product->name }}</p>
                            <p class="font-mono text-xs text-zinc-500">
                                {{ $product->sku }}@if ($product->category) · {{ $product->category->name }}@endif
                            </p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            <span @class(['text-red-600 dark:text-red-400' => (float) $product->on_hand < 0])>
                                {{ App\Support\Quantity::format($product->on_hand ?? 0) }}
                            </span>
                            <span class="text-xs text-zinc-500">{{ $product->unit_of_measure }}</span>
                            @if ((float) $product->on_hand < 0)
                                <p class="text-xs text-red-600 dark:text-red-400">recorded sales exceed stock</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums text-zinc-600 dark:text-zinc-400">
                            {{ App\Support\Quantity::format($product->reserved ?? 0) }}
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums text-zinc-600 dark:text-zinc-400">
                            {{ App\Support\Quantity::format($product->on_order ?? 0) }}
                        </td>
                        <td class="px-4 py-3 text-right font-semibold tabular-nums">
                            {{ App\Support\Quantity::format($position) }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <flux:button size="sm" variant="ghost" wire:click="toggleMovements({{ $product->id }})">
                                    {{ $movementsFor === $product->id ? 'Hide movements' : 'Movements' }}
                                </flux:button>

                                @can('inventory.adjust')
                                    <flux:button size="sm" variant="ghost" wire:click="startAdjust({{ $product->id }})">
                                        Count stock
                                    </flux:button>
                                @endcan
                            </div>
                        </td>
                    </tr>

                    @if ($movementsFor === $product->id && $movementProduct)
                        <tr class="bg-zinc-50 dark:bg-zinc-800/40">
                            <td colspan="6" class="px-4 py-4">
                                <p class="mb-2 text-sm font-medium">Latest {{ $movements->count() }} movements</p>

                                @if ($movements->isEmpty())
                                    <p class="text-sm text-zinc-500">No movements recorded for this product.</p>
                                @else
                                    <table class="w-full text-xs">
                                        <thead class="text-left text-zinc-500">
                                            <tr>
                                                <th class="py-1 pr-4 font-medium">Date</th>
                                                <th class="py-1 pr-4 font-medium">Type</th>
                                                <th class="py-1 pr-4 font-medium">Warehouse</th>
                                                <th class="py-1 pr-4 text-right font-medium">Change</th>
                                                <th class="py-1 font-medium">Note</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                                            @foreach ($movements as $movement)
                                                <tr wire:key="movement-{{ $movement->id }}">
                                                    <td class="whitespace-nowrap py-1.5 pr-4">{{ $movement->occurred_at->format('d M Y') }}</td>
                                                    <td class="py-1.5 pr-4">{{ $movement->type->label() }}</td>
                                                    <td class="py-1.5 pr-4">{{ $movement->warehouse?->code ?? '—' }}</td>
                                                    <td @class(['py-1.5 pr-4 text-right tabular-nums', 'text-red-600 dark:text-red-400' => (float) $movement->quantity_change < 0])>
                                                        {{ (float) $movement->quantity_change > 0 ? '+' : '' }}{{ App\Support\Quantity::format($movement->quantity_change) }}
                                                    </td>
                                                    <td class="py-1.5 text-zinc-600 dark:text-zinc-400">{{ $movement->notes ?? '' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @endif
                            </td>
                        </tr>
                    @endif
                </tbody>
            @empty
                <tbody>
                    <tr>
                        <td colspan="6" class="px-4 py-12 text-center text-zinc-500">No products match these filters.</td>
                    </tr>
                </tbody>
            @endforelse
        </table>
    </div>

    @if ($products->hasPages())
        <div>{{ $products->links() }}</div>
    @endif
</div>