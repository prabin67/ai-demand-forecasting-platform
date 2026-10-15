<div class="mx-auto max-w-2xl space-y-6">
    <div>
        <flux:heading size="xl">{{ $warehouse ? 'Edit warehouse' : 'New warehouse' }}</flux:heading>
    </div>

    <form wire:submit="save" class="space-y-6">
        <div class="grid gap-6 sm:grid-cols-2">
            <flux:input wire:model="code" label="Code" placeholder="WH-01" description="Unique within your organization. Used in import files." required />
            <flux:input wire:model="name" label="Name" required />
        </div>

        <flux:input wire:model="city" label="City" />
        <flux:textarea wire:model="address" label="Address" rows="2" />

        <flux:switch wire:model="is_default" label="Default warehouse"
                     description="Used when an import row has no warehouse code. Choosing this replaces the current default." />
        @error('is_default') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

        <flux:switch wire:model="is_active" label="Active" />
        @error('is_active') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

        <div class="flex items-center gap-3">
            <flux:button type="submit" variant="primary">{{ $warehouse ? 'Save changes' : 'Create warehouse' }}</flux:button>
            <flux:button variant="ghost" :href="route('warehouses.index')" wire:navigate>Cancel</flux:button>
        </div>
    </form>
</div>