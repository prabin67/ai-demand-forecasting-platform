<div class="mx-auto max-w-2xl space-y-6">
    <div>
        <flux:heading size="xl">{{ $supplier ? 'Edit supplier' : 'New supplier' }}</flux:heading>
        <flux:subheading>Lead times for each product are set on the supplier's Products page.</flux:subheading>
    </div>

    <form wire:submit="save" class="space-y-6">
        <div class="grid gap-6 sm:grid-cols-2">
            <flux:input wire:model="code" label="Code" placeholder="SUP-001" description="Unique within your organization." required />
            <flux:input wire:model="name" label="Name" required />
        </div>

        <div class="grid gap-6 sm:grid-cols-2">
            <flux:input wire:model="contact_name" label="Contact person" />
            <flux:input wire:model="phone" label="Phone" />
        </div>

        <flux:input wire:model="email" type="email" label="Email" />
        <flux:textarea wire:model="address" label="Address" rows="2" />

        <flux:switch wire:model="is_active" label="Active" description="Inactive suppliers are not chosen for new recommendations." />

        <div class="flex items-center gap-3">
            <flux:button type="submit" variant="primary">{{ $supplier ? 'Save changes' : 'Create supplier' }}</flux:button>
            <flux:button variant="ghost" :href="route('suppliers.index')" wire:navigate>Cancel</flux:button>
        </div>
    </form>
</div>