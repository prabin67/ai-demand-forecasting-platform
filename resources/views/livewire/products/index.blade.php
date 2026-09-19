
    <div class="space-y-6">
        @if (session('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif
        <div class="flex items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-zinc-900 dark:text-white">Products</h1>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    {{ $products->total() }} {{ Str::plural('product', $products->total()) }} in your catalogue
                </p>
            </div>

            @can('products.manage')
                <flux:button variant="primary" icon="plus" :href="route('products.create')" wire:navigate>
                    New product
                </flux:button>
            @endcan
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <flux:input wire:model.live.debounce.300ms="search" placeholder="Search by name or SKU"
                icon="magnifying-glass" class="sm:max-w-xs" />

            <flux:select wire:model.live="category" placeholder="All categories" class="sm:max-w-48">
                <flux:select.option value="">All categories</flux:select.option>
                @foreach ($categories as $option)
                    <flux:select.option value="{{ $option->id }}">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="status" class="sm:max-w-40">
                <flux:select.option value="all">All statuses</flux:select.option>
                <flux:select.option value="active">Active</flux:select.option>
                <flux:select.option value="inactive">Inactive</flux:select.option>
            </flux:select>

            @if ($search !== '' || $category !== '' || $status !== 'all')
                <flux:button variant="ghost" wire:click="clearFilters">Clear</flux:button>
            @endif
        </div>

        <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                    <tr>
                        <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">SKU</th>
                        <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Name</th>
                        <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Category</th>
                        <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Unit</th>
                        <th class="px-4 py-3 text-right font-medium text-zinc-700 dark:text-zinc-300">Unit cost</th>
                        <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Status</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($products as $product)
                        <tr wire:key="product-{{ $product->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-4 py-3 font-mono text-xs text-zinc-600 dark:text-zinc-400">
                                {{ $product->sku }}
                            </td>
                            <td class="px-4 py-3 font-medium text-zinc-900 dark:text-white">
                                {{ $product->name }}
                            </td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                                {{ $product->category?->name ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                                {{ $product->unit_of_measure }}
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-zinc-900 dark:text-white">
                                {{ $product->unit_cost !== null ? number_format((float) $product->unit_cost, 2) : '—' }}
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge size="sm" :color="$product->is_active ? 'lime' : 'zinc'">
                                    {{ $product->is_active ? 'Active' : 'Inactive' }}
                                </flux:badge>
                            </td>
                            <td class="px-4 py-3 text-right">
                                @can('products.manage')
                                    <flux:button size="sm" variant="ghost" :href="route('products.edit', $product)"
                                        wire:navigate>
                                        Edit
                                    </flux:button>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-12 text-center text-zinc-500 dark:text-zinc-400">
                                @if ($search !== '' || $category !== '' || $status !== 'all')
                                    No products match these filters.
                                @else
                                    No products yet.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($products->hasPages())
            <div>{{ $products->links() }}</div>
        @endif
    </div>
