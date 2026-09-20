<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Categories</flux:heading>
            <flux:subheading>
                {{ $categories->count() }} {{ Str::plural('category', $categories->count()) }} in your catalogue
            </flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" :href="route('categories.create')" wire:navigate>
            New category
        </flux:button>
    </div>

    <flux:input
        wire:model.live.debounce.300ms="search"
        placeholder="Search categories"
        icon="magnifying-glass"
        class="max-w-xs"
    />

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Name</th>
                    <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Slug</th>
                    <th class="px-4 py-3 text-right font-medium text-zinc-700 dark:text-zinc-300">Products</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>

            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($categories as $category)
                    <tr wire:key="category-{{ $category->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3 font-medium text-zinc-900 dark:text-white">
                            {{ $category->name }}
                        </td>
                        <td class="px-4 py-3 font-mono text-xs text-zinc-600 dark:text-zinc-400">
                            {{ $category->slug }}
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums text-zinc-600 dark:text-zinc-400">
                            {{ $category->products_count }}
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    :href="route('categories.edit', $category)"
                                    wire:navigate
                                >
                                    Edit
                                </flux:button>

                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    wire:click="delete({{ $category->id }})"
                                    wire:confirm="{{ $category->products_count > 0
                                        ? 'This category is used by '.$category->products_count.' '.Str::plural('product', $category->products_count).'. Those products will be kept but left without a category. Delete anyway?'
                                        : 'Delete this category?' }}"
                                >
                                    Delete
                                </flux:button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-4 py-12 text-center text-zinc-500 dark:text-zinc-400">
                            {{ $search !== '' ? 'No categories match that search.' : 'No categories yet.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>