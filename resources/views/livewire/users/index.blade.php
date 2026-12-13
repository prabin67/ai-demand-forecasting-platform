<div class="space-y-6">
    @if ($notice)
        <flux:callout :variant="$noticeIsError ? 'danger' : 'success'" :icon="$noticeIsError ? 'x-circle' : 'check-circle'" heading="{{ $notice }}" />
    @endif

    @if ($issuedPassword)
        <flux:callout variant="warning" icon="key" heading="Temporary password for {{ $issuedEmail }}">
            <p class="font-mono text-base">{{ $issuedPassword }}</p>
            <p class="mt-1 text-sm">Shown only now. Share it privately, and ask them to change it under Settings.</p>
            <flux:button size="sm" class="mt-2" wire:click="dismissPassword">I have copied it</flux:button>
        </flux:callout>
    @endif

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Users</flux:heading>
            <flux:subheading>People who can sign in to your organization, and what each can do.</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="startAdd">Add user</flux:button>
    </div>

    @if ($showForm)
        <form wire:submit="save" class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading size="lg">{{ $editingId ? 'Edit user' : 'Add a user' }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="name" label="Name" required />

                <flux:input
                    wire:model="email"
                    type="email"
                    label="Email"
                    :disabled="$editingId !== null"
                    description="{{ $editingId ? 'The email cannot be changed.' : 'They sign in with this address.' }}"
                />

                <flux:select wire:model="roleId" label="Role" :disabled="$editingSelf">
                    <flux:select.option value="">Choose a role</flux:select.option>
                    @foreach ($roles as $role)
                        <flux:select.option value="{{ $role->id }}">{{ $role->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($editingSelf)
                <flux:text size="sm">You cannot change your own role.</flux:text>
            @endif

            <div class="flex items-center gap-3">
                <flux:button type="submit" variant="primary">{{ $editingId ? 'Save changes' : 'Create user' }}</flux:button>
                <flux:button variant="ghost" wire:click="cancelForm">Cancel</flux:button>
            </div>
        </form>
    @endif

    <flux:input
        wire:model.live.debounce.300ms="search"
        placeholder="Search by name or email"
        icon="magnifying-glass"
        class="max-w-xs"
    />

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Name</th>
                    <th class="px-4 py-3 font-medium">Role</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($users as $user)
                    <tr wire:key="user-{{ $user->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3">
                            <p class="font-medium">
                                {{ $user->name }}
                                @if ($user->id === auth()->id())
                                    <flux:badge size="sm" color="blue" class="ml-1">You</flux:badge>
                                @endif
                            </p>
                            <p class="text-xs text-zinc-500">{{ $user->email }}</p>
                        </td>
                        <td class="px-4 py-3">
                            @if ($user->role)
                                <flux:badge size="sm" :color="$user->role->is_system ? 'blue' : 'zinc'">{{ $user->role->name }}</flux:badge>
                            @else
                                <span class="text-zinc-500">No role</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <flux:button size="sm" variant="ghost" wire:click="startEdit({{ $user->id }})">Edit</flux:button>

                                @if ($user->id !== auth()->id())
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        wire:click="removeAccess({{ $user->id }})"
                                        wire:confirm="Remove access for this user? The account stays, but they can no longer see any data."
                                    >
                                        Remove access
                                    </flux:button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-12 text-center text-zinc-500">No users match that search.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($users->hasPages())
        <div>{{ $users->links() }}</div>
    @endif
</div>