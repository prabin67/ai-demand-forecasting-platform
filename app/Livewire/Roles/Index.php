<?php

namespace App\Livewire\Roles;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests;

    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    /** @var array<int, string> */
    public array $selected = [];

    public ?string $notice = null;

    public bool $noticeIsError = false;

    public function mount(): void
    {
        $this->authorize('roles.manage');
    }

    /** @return array<int, string> */
    private function myPermissions(): array
    {
        return auth()->user()->role?->permissions->pluck('name')->all() ?? [];
    }

    /** The Owner always holds every permission and cannot be changed or deleted. */
    private function locked(Role $role): bool
    {
        return $role->is_system && $role->slug === 'owner';
    }

    private function say(string $message, bool $error = false): void
    {
        $this->notice = $message;
        $this->noticeIsError = $error;
    }

    private function clearForm(): void
    {
        $this->reset(['showForm', 'editingId', 'name', 'description', 'selected']);
        $this->resetValidation();
    }

    public function startAdd(): void
    {
        $this->authorize('roles.manage');

        $this->clearForm();
        $this->notice = null;
        $this->showForm = true;
    }

    public function startEdit(int $id): void
    {
        $this->authorize('roles.manage');

        $role = Role::with('permissions')->findOrFail($id);

        $this->clearForm();
        $this->notice = null;

        $this->editingId = $role->id;
        $this->name = $role->name;
        $this->description = $role->description ?? '';
        $this->selected = $role->permissions->pluck('name')->all();
        $this->showForm = true;
    }

    public function cancelForm(): void
    {
        $this->clearForm();
    }

    public function save(): void
    {
        $this->authorize('roles.manage');

        $role = $this->editingId === null ? null : Role::with('permissions')->findOrFail($this->editingId);

        if ($role !== null && $this->locked($role)) {
            $this->say('The Owner role always holds every permission and cannot be changed.', true);

            return;
        }

        $data = $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'selected' => ['array'],
            'selected.*' => ['string', Rule::in(Permission::pluck('name')->all())],
        ]);

        $mine = $this->myPermissions();
        $previous = $role === null ? [] : $role->permissions->pluck('name')->all();

        // Only permissions the user holds can be granted or taken away.
        // Anything already on the role that they do not hold stays as it was.
        $granted = array_values(array_intersect($data['selected'], $mine));
        $kept = array_values(array_diff($previous, $mine));
        $final = array_values(array_unique(array_merge($granted, $kept)));

        $slug = $role?->slug ?? Str::slug($data['name']);

        if ($role === null) {
            if ($slug === '') {
                $this->addError('name', 'Use letters or numbers in the name.');

                return;
            }

            if (Role::query()->where('slug', $slug)->exists()) {
                $this->addError('name', 'A role with this name already exists.');

                return;
            }
        }

        $name = trim($data['name']);
        $nameChanged = $role !== null && $role->name !== $name;

        DB::transaction(function () use ($role, $data, $name, $slug, $final, $previous, $nameChanged) {
            $target = $role ?? new Role;

            $target->fill(['name' => $name, 'description' => $data['description'] ?: null]);

            if ($role === null) {
                $target->slug = $slug;
            }

            $target->save();
            $target->syncPermissions($final);

            $added = array_values(array_diff($final, $previous));
            $removed = array_values(array_diff($previous, $final));

            if ($role === null || $added !== [] || $removed !== [] || $nameChanged) {
                AuditLogger::record(
                    $role === null ? 'access.role_created' : 'access.role_updated',
                    ($role === null ? 'Created the role ' : 'Updated the role ')."{$name}",
                    $target,
                    ['added' => $added, 'removed' => $removed],
                );
            }
        });

        $this->say($role === null ? 'Role created.' : 'Role updated.');
        $this->clearForm();
    }

    public function delete(int $id): void
    {
        $this->authorize('roles.manage');

        // Resolved through the tenant scope: another organization's id throws and returns 404.
        $role = Role::findOrFail($id);

        if ($role->is_system) {
            $this->say('Default roles cannot be deleted.', true);

            return;
        }

        $inUse = User::query()
            ->where('organization_id', auth()->user()->organization_id)
            ->where('role_id', $role->id)
            ->exists();

        if ($inUse) {
            $this->say('Some users still hold this role. Give them another role first.', true);

            return;
        }

        DB::transaction(function () use ($role) {
            AuditLogger::record('access.role_deleted', "Deleted the role {$role->name}", $role);

            $role->delete();
        });

        $this->clearForm();
        $this->say('Role deleted.');
    }

    public function render(): View
    {
        $editing = $this->editingId === null ? null : Role::find($this->editingId);

        return view('livewire.roles.index', [
            'roles' => Role::query()->withCount(['users', 'permissions'])->orderBy('name')->get(),
            'permissions' => Permission::orderBy('id')->get()->groupBy('group'),
            'mine' => $this->myPermissions(),
            'locked' => $editing !== null && $this->locked($editing),
        ]);
    }
}
