<div class="space-y-6">
  <x-notice :message="$notice" property="notice" />

    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ $supplier->name }}</flux:heading>
            <flux:subheading>
                <span class="font-mono">{{ $supplier->code }}</span> · products this supplier can deliver, with lead times
            </flux:subheading>
        </div>

        <div class="flex items-center gap-2">
            @can('suppliers.manage')
                <flux:button variant="primary" icon="plus" wire:click="startAdd">Link a product</flux:button>
            @endcan
            <flux:button variant="ghost" :href="route('suppliers.index')" wire:navigate>Back</flux:button>
        </div>
    </div>

    @if ($showForm)
        @can('suppliers.manage')
            <form wire:submit="saveLink" class="space-y-5 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading size="lg">{{ $editingId ? 'Edit lead time and order rules' : 'Link a product' }}</flux:heading>

                @if ($editingId)
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">
                        {{ $links->firstWhere('id', $editingId)?->product?->name ?? 'Product' }}
                    </p>
                @else
                    <flux:select wire:model="productId" label="Product">
                        <flux:select.option value="">Choose a product</flux:select.option>
                        @foreach ($options as $option)
                            <flux:select.option value="{{ $option->id }}">{{ $option->sku }} · {{ $option->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                <div class="grid gap-5 sm:grid-cols-3">
                    <flux:input wire:model="leadTimeDays" type="number" min="1" max="365" label="Lead time (days)"
                                description="From placing an order to receiving it." required />
                    <flux:input wire:model="leadTimeStdDevDays" type="number" min="0" max="180" label="Usual variation (± days)"
                                description="How much it typically varies. Blank means 20% of the lead time." />
                    <flux:input wire:model="unitCost" type="number" step="0.01" min="0" label="Unit cost" />
                </div>

                <div class="grid gap-5 sm:grid-cols-3">
                    <flux:input wire:model="minimumOrderQuantity" type="number" min="1" label="Minimum order quantity" required />
                    <flux:input wire:model="orderMultiple" type="number" min="1" label="Order in multiples of"
                                description="Blank means any quantity." />
                    <flux:input wire:model="supplierSku" label="Supplier's own code" />
                </div>

                <div class="grid gap-5 sm:grid-cols-3">
                    <flux:input wire:model="orderCost" type="number" step="0.01" min="0" label="Cost per order"
                                description="What each order with this supplier costs you (shipping, handling, admin). Blank uses the default. Used to size orders by cost." />
                </div>

                <div class="flex flex-wrap gap-8">
                    <flux:switch wire:model="isPreferred" label="Preferred for this product"
                                 description="Replaces any other preferred supplier for it." />
                    <flux:switch wire:model="isActive" label="Active" />
                </div>

                <div class="flex items-center gap-3">
                    <flux:button type="submit" variant="primary">Save</flux:button>
                    <flux:button variant="ghost" wire:click="cancelEdit">Cancel</flux:button>
                </div>
            </form>
        @endcan
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Product</th>
                    <th class="px-4 py-3 text-right font-medium">Lead time</th>
                    <th class="px-4 py-3 text-right font-medium">Minimum</th>
                    <th class="px-4 py-3 text-right font-medium">Multiple</th>
                    <th class="px-4 py-3 text-right font-medium">Unit cost</th>
                    <th class="px-4 py-3 text-right font-medium">Cost per order</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($links as $link)
                    <tr wire:key="link-{{ $link->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $link->product?->name ?? 'Deleted product' }}</p>
                            <p class="font-mono text-xs text-zinc-500">{{ $link->product?->sku }}</p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{ $link->lead_time_days }} days
                            <p class="text-xs text-zinc-500">
                                {{ $link->lead_time_std_dev_days === null ? 'variation assumed' : '± '.$link->lead_time_std_dev_days }}
                            </p>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ number_format($link->minimum_order_quantity) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $link->order_multiple ?? '—' }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{ $link->unit_cost === null ? '—' : number_format((float) $link->unit_cost, 2) }}
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{ $link->order_cost === null ? '—' : number_format((float) $link->order_cost, 2) }}
                        </td>
                        <td class="px-4 py-3">
                            @if ($link->is_preferred)
                                <flux:badge size="sm" color="blue">Preferred</flux:badge>
                            @endif
                            <flux:badge size="sm" :color="$link->is_active ? 'lime' : 'zinc'">
                                {{ $link->is_active ? 'Active' : 'Inactive' }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-3">
                            @can('suppliers.manage')
                                <div class="flex items-center justify-end gap-1">
                                    <flux:button size="sm" variant="ghost" wire:click="startEdit({{ $link->id }})">Edit</flux:button>
                                    <flux:button size="sm" variant="ghost" wire:click="removeLink({{ $link->id }})"
                                                 wire:confirm="Remove this product from the supplier?">
                                        Remove
                                    </flux:button>
                                </div>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-12 text-center text-zinc-500">No products linked to this supplier yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>