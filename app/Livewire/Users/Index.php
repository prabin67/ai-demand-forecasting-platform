<?php

namespace App\Livewire\Users;

use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests, WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $email = '';

    public string $roleId = '';

    public ?string $notice = null;

    public bool $noticeIsError = false;

    /** Shown once, right after an account is created. */
    public ?string $issuedPassword = null;

    public ?string $issuedEmail = null;

    public function mount(): void
    {
        $this->authorize('users.manage');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    private function organizationId(): int
    {
        return (int) auth()->user()->organization_id;
    }

    /** User has no tenant scope, so every query is filtered here. */
    private function members(): Builder
    {
        return User::query()->where('organization_id', $this->organizationId());
    }

    /** @return array<int, string> */
    private function myPermissions(): array
    {
        return auth()->user()->role?->permissions->pluck('name')->all() ?? [];
    }

    /** A role may be assigned only if every permission in it is one the assigner holds. */
    private function mayAssign(Role $role): bool
    {
        $role->loadMissing('permissions');

        return array_diff($role->permissions->pluck('name')->all(), $this->myPermissions()) === [];
    }

    private function mayManage(User $user): bool
    {
        return $user->role === null || $this->mayAssign($user->role);
    }

    private function isLastOwner(User $user): bool
    {
        $ownerId = Role::query()->where('slug', 'owner')->where('is_system', true)->value('id');

        if ($ownerId === null || $user->role_id !== $ownerId) {
            return false;
        }

        return ! $this->members()->where('role_id', $ownerId)->where('id', '!=', $user->id)->exists();
    }

    private function say(string $message, bool $error = false): void
    {
        $this->notice = $message;
        $this->noticeIsError = $error;
    }

    private function clearForm(): void
    {
        $this->reset(['showForm', 'editingId', 'name', 'email', 'roleId']);
        $this->resetValidation();
    }

    public function dismissPassword(): void
    {
        $this->issuedPassword = null;
        $this->issuedEmail = null;
    }

    public function startAdd(): void
    {
        $this->authorize('users.manage');

        $this->dismissPassword();
        $this->clearForm();
        $this->notice = null;
        $this->showForm = true;
    }

    public function startEdit(int $id): void
    {
        $this->authorize('users.manage');

        $this->dismissPassword();
        $this->notice = null;

        $user = $this->members()->with('role')->findOrFail($id);

        if (! $this->mayManage($user)) {
            $this->say('You cannot change a user who has more access than you.', true);

            return;
        }

        $this->clearForm();

        $this->editingId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->roleId = (string) ($user->role_id ?? '');
        $this->showForm = true;
    }

    public function cancelForm(): void
    {
        $this->clearForm();
    }

    public function save(): void
    {
        $this->authorize('users.manage');

        $organizationId = $this->organizationId();
        $editing = $this->editingId === null ? null : $this->members()->with('role')->findOrFail($this->editingId);

        $this->email = Str::lower(trim($this->email));

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'roleId' => ['required', Rule::exists('roles', 'id')->where('organization_id', $organizationId)],
        ];

        if ($editing === null) {
            $rules['email'] = ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')];
        }

        $data = $this->validate($rules, [
            'roleId.exists' => 'That role is not available in your organization.',
            'roleId.required' => 'Choose a role.',
            'email.unique' => 'That email address is already in use.',
        ]);

        // Resolved again through the tenant scope, whatever the browser sent.
        $role = Role::findOrFail((int) $data['roleId']);

        if (! $this->mayAssign($role)) {
            $this->addError('roleId', 'You can only assign roles whose permissions you hold yourself.');

            return;
        }

        if ($editing !== null) {
            $this->updateUser($editing, $role, trim($data['name']));

            return;
        }

        $password = Str::password(16);

        DB::transaction(function () use ($data, $role, $password, $organizationId) {
            $user = new User;
            $user->forceFill([
                'name' => trim($data['name']),
                'email' => $this->email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
                'organization_id' => $organizationId,
                'role_id' => $role->id,
            ])->save();

            AuditLogger::record(
                'access.user_created',
                "Created an account for {$user->email} with the role {$role->name}",
                $user,
                ['role_id' => $role->id],
            );
        });

        $this->issuedPassword = $password;
        $this->issuedEmail = $this->email;

        $this->clearForm();
        $this->say('User created. Their temporary password is shown below, once.');
    }

    private function updateUser(User $user, Role $role, string $name): void
    {
        if (! $this->mayManage($user)) {
            $this->say('You cannot change a user who has more access than you.', true);

            return;
        }

        $changesRole = $user->role_id !== $role->id;

        if ($changesRole && $user->id === auth()->id()) {
            $this->addError('roleId', 'You cannot change your own role.');

            return;
        }

        if ($changesRole && $this->isLastOwner($user)) {
            $this->addError('roleId', 'At least one Owner must remain in the organization.');

            return;
        }

        DB::transaction(function () use ($user, $role, $name, $changesRole) {
            $previous = $user->role?->name;

            $user->name = $name;
            $user->role_id = $role->id;
            $user->save();

            if ($changesRole) {
                AuditLogger::record(
                    'access.role_changed',
                    "Changed the role of {$user->email} from ".($previous ?? 'none')." to {$role->name}",
                    $user,
                    ['previous_role' => $previous, 'new_role' => $role->name],
                );
            }
        });

        $this->clearForm();
        $this->say('User updated.');
    }

    public function removeAccess(int $id): void
    {
        $this->authorize('users.manage');

        $this->dismissPassword();

        $user = $this->members()->with('role')->findOrFail($id);

        if ($user->id === auth()->id()) {
            $this->say('You cannot remove your own access.', true);

            return;
        }

        if (! $this->mayManage($user)) {
            $this->say('You cannot remove a user who has more access than you.', true);

            return;
        }

        if ($this->isLastOwner($user)) {
            $this->say('At least one Owner must remain in the organization.', true);

            return;
        }

        DB::transaction(function () use ($user) {
            // Recorded first, while the user still belongs to the organization.
            AuditLogger::record(
                'access.user_removed',
                "Removed access for {$user->email}",
                $user,
                ['role' => $user->role?->name],
            );

            $user->organization_id = null;
            $user->role_id = null;
            $user->save();
        });

        $this->clearForm();
        $this->say('Access removed. The account still exists but can no longer see any data.');
    }

    public function render(): View
    {
        $users = $this->members()
            ->with('role')
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->where(function ($q) use ($term) {
                    $q->where('name', 'ilike', $term)->orWhere('email', 'ilike', $term);
                });
            })
            ->orderBy('name')
            ->paginate(20);

        $roles = Role::query()
            ->with('permissions')
            ->orderBy('name')
            ->get()
            ->filter(fn (Role $role) => $this->mayAssign($role))
            ->values();

        return view('livewire.users.index', [
            'users' => $users,
            'roles' => $roles,
            'editingSelf' => $this->editingId !== null && $this->editingId === auth()->id(),
        ]);
    }
}
