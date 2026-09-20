<div class="mx-auto max-w-xl space-y-6">
    <div>
        <flux:heading size="xl">{{ $category ? 'Edit category' : 'New category' }}</flux:heading>
        <flux:subheading>
            {{ $category ? 'Update this category.' : 'Group products for reporting and forecasting.' }}
        </flux:subheading>
    </div>

    <form wire:submit="save" class="space-y-6">
        <flux:input wire:model.live.debounce.300ms="name" label="Name" required />

        <flux:input
            wire:model="slug"
            label="Slug"
            description="Used in URLs and data imports. Unique within your organization."
            required
        />

        <div class="flex items-center gap-3">
            <flux:button type="submit" variant="primary">
                {{ $category ? 'Save changes' : 'Create category' }}
            </flux:button>

            <flux:button variant="ghost" :href="route('categories.index')" wire:navigate>Cancel</flux:button>
        </div>
    </form>
</div>