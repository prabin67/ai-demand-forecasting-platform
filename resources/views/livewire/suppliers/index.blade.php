<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Suppliers</flux:heading>
            <flux:subheading>Who you buy from, and how long they take.</flux:subheading>
        </div>

        @can('suppliers.manage')
            <flux:button variant="primary" icon="plus" :href="route('suppliers.create')" wire:navigate>New supplier</flux:button>
        @endcan
    </div>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="Search by name, code or contact"
                    icon="magnifying-glass" class="sm:max-w-xs" />

        <flux:select wire:model.live="status" class="sm:max-w-40">
            <flux:select.option value="all">All statuses</flux:select.option>
            <flux:select.option value="active">Active</flux:select.option>
            <flux:select.option value="inactive">Inactive</flux:select.option>
        </flux:select>
    </div>

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Code</th>
                    <th class="px-4 py-3 font-medium">Name</th>
                    <th class="px-4 py-3 font-medium">Contact</th>
                    <th class="px-4 py-3 text-right font-medium">Products</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($suppliers as $supplier)
                    <tr wire:key="supplier-{{ $supplier->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3 font-mono text-xs">{{ $supplier->code }}</td>
                        <td class="px-4 py-3 font-medium">{{ $supplier->name }}</td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                            {{ $supplier->contact_name ?? '—' }}
                            @if ($supplier->phone)<p class="text-xs">{{ $supplier->phone }}</p>@endif
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $supplier->supplier_products_count }}</td>
                        <td class="px-4 py-3">
                            <flux:badge size="sm" :color="$supplier->is_active ? 'lime' : 'zinc'">
                                {{ $supplier->is_active ? 'Active' : 'Inactive' }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <flux:button size="sm" variant="ghost" :href="route('suppliers.products', $supplier->id)" wire:navigate>
                                    Products and lead times
                                </flux:button>
                                @can('suppliers.manage')
                                    <flux:button size="sm" variant="ghost" :href="route('suppliers.edit', $supplier->id)" wire:navigate>Edit</flux:button>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-12 text-center text-zinc-500">
                            {{ $search !== '' || $status !== 'all' ? 'No suppliers match these filters.' : 'No suppliers yet.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($suppliers->hasPages())
        <div>{{ $suppliers->links() }}</div>
    @endif
</div>