<div class="space-y-6">
    @if ($notice)
        <flux:callout :variant="$noticeIsError ? 'danger' : 'success'" :icon="$noticeIsError ? 'x-circle' : 'check-circle'" heading="{{ $notice }}" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Roles</flux:heading>
            <flux:subheading>What each kind of user is allowed to do.</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="startAdd">New role</flux:button>
    </div>

    @if ($showForm)
        <form wire:submit="save" class="space-y-5 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading size="lg">{{ $editingId ? 'Edit role' : 'New role' }}</flux:heading>

            @if ($locked)
                <flux:callout icon="lock-closed" heading="The Owner role cannot be changed">
                    It always holds every permission, so nobody can lock themselves out.
                </flux:callout>
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="name" label="Name" :disabled="$locked" required />
                <flux:input wire:model="description" label="Description" :disabled="$locked" />
            </div>

            <div class="space-y-4">
                <p class="text-sm text-zinc-600 dark:text-zinc-400">
                    Greyed-out permissions are ones you do not hold yourself, so you cannot grant them.
                </p>

                @foreach ($permissions as $group => $items)
                    <div>
                        <p class="text-sm font-medium">{{ $group }}</p>

                        <div class="mt-1 grid gap-1 sm:grid-cols-2">
                            @foreach ($items as $permission)
                                @php
                                    $off = $locked || ! in_array($permission->name, $mine, true);
                                @endphp

                                <label wire:key="perm-{{ $permission->id }}" class="flex items-center gap-2 text-sm {{ $off ? 'opacity-60' : '' }}">
                                    <input
                                        type="checkbox"
                                        value="{{ $permission->name }}"
                                        wire:model="selected"
                                        class="rounded border-zinc-300"
                                        {{ $off ? 'disabled' : '' }}
                                    >
                                    {{ $permission->label }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="flex items-center gap-3">
                @unless ($locked)
                    <flux:button type="submit" variant="primary">{{ $editingId ? 'Save changes' : 'Create role' }}</flux:button>
                @endunless
                <flux:button variant="ghost" wire:click="cancelForm">{{ $locked ? 'Close' : 'Cancel' }}</flux:button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Role</th>
                    <th class="px-4 py-3 text-right font-medium">Permissions</th>
                    <th class="px-4 py-3 text-right font-medium">Users</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($roles as $role)
                    <tr wire:key="role-{{ $role->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3">
                            <p class="font-medium">
                                {{ $role->name }}
                                @if ($role->is_system)
                                    <flux:badge size="sm" color="blue" class="ml-1">Default</flux:badge>
                                @endif
                            </p>
                            @if ($role->description)
                                <p class="text-xs text-zinc-500">{{ $role->description }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $role->permissions_count }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $role->users_count }}</td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <flux:button size="sm" variant="ghost" wire:click="startEdit({{ $role->id }})">
                                    {{ $role->is_system && $role->slug === 'owner' ? 'View' : 'Edit' }}
                                </flux:button>

                                @unless ($role->is_system)
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        wire:click="delete({{ $role->id }})"
                                        wire:confirm="Delete this role?"
                                    >
                                        Delete
                                    </flux:button>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>