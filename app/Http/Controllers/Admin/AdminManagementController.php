<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminRoleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminManagementController extends Controller
{
    /**
     * List all administrators and staff accounts.
     */
    public function index()
    {
        $admins = User::whereIn('role', ['admin', 'super_admin'])
            ->latest()
            ->get();

        $modules = AdminRoleService::getModules();
        $roleTemplates = AdminRoleService::getRoleTemplates();

        return view('admin.admins.index', compact('admins', 'modules', 'roleTemplates'));
    }

    /**
     * Show form to create a new administrator.
     */
    public function create()
    {
        $modules = AdminRoleService::getModules();
        $roleTemplates = AdminRoleService::getRoleTemplates();

        return view('admin.admins.create', compact('modules', 'roleTemplates'));
    }

    public function store(Request $request)
    {
        $validated = $this->validateAdmin($request);

        try {
            $user = DB::transaction(function () use ($validated) {
                // BUG-025: role is not mass-assignable; this trusted,
                // super-admin only path sets it explicitly.
                $user = new User;
                $user->forceFill([
                    'name'              => $validated['name'],
                    'email'             => strtolower($validated['email']),
                    'password'          => Hash::make($validated['password']),
                    'role'              => $validated['role_type'],
                    'phone'             => $validated['phone'] ?? null,
                    'email_verified_at' => now(),
                ])->save();

                $this->assignRoleAndPermissions($user, $validated);

                return $user;
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.admins.index')->with('success', "Administrator {$user->name} created successfully.");
    }

    public function edit($admin)
    {
        $admin = $this->resolveAdmin($admin);

        $modules = AdminRoleService::getModules();
        $roleTemplates = AdminRoleService::getRoleTemplates();
        $userModules = AdminRoleService::getPermissionsForUser($admin->id);
        $roleTitle = AdminRoleService::getRoleTitle($admin);

        return view('admin.admins.edit', compact('admin', 'modules', 'roleTemplates', 'userModules', 'roleTitle'));
    }

    public function update(Request $request, $admin)
    {
        $admin = $this->resolveAdmin($admin);
        $validated = $this->validateAdmin($request, $admin->id);

        try {
            DB::transaction(function () use ($admin, $validated) {
                // Re-read under lock so the last-Super-Admin invariant
                // (BUG-067) is checked against current state.
                $target = User::whereIn('role', ['admin', 'super_admin'])
                    ->lockForUpdate()
                    ->findOrFail($admin->id);

                if ($target->isSuperAdmin() && $validated['role_type'] !== 'super_admin') {
                    $otherActiveSupers = User::where('role', 'super_admin')
                        ->where('id', '!=', $target->id)
                        ->lockForUpdate()
                        ->get()
                        ->reject(fn (User $u) => AdminRoleService::isDeactivated($u->id))
                        ->count();

                    if ($otherActiveSupers === 0) {
                        throw ValidationException::withMessages([
                            'role_type' => 'This is the last active Super Administrator and cannot be demoted. Promote another administrator first.',
                        ]);
                    }
                }

                $updateData = [
                    'name'  => $validated['name'],
                    'email' => strtolower($validated['email']),
                    'role'  => $validated['role_type'],
                    'phone' => $validated['phone'] ?? null,
                ];

                if (! empty($validated['password'])) {
                    $updateData['password'] = Hash::make($validated['password']);
                }

                // BUG-025: $updateData contains 'role', not mass-assignable.
                $target->forceFill($updateData)->save();
                $this->assignRoleAndPermissions($target, $validated);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.admins.index')->with('success', "Administrator {$admin->name} updated successfully.");
    }

    /**
     * Deactivate or reactivate an administrator account.
     */
    public function toggleStatus($admin)
    {
        $admin = $this->resolveAdmin($admin);

        if ($admin->isSuperAdmin() || $admin->id === auth()->id()) {
            return back()->with('error', 'You cannot deactivate the primary Super Administrator or your own account.');
        }

        try {
            if ($admin->is_deactivated) {
                AdminRoleService::activate($admin->id);
                $msg = "Administrator {$admin->name} has been reactivated.";
            } else {
                AdminRoleService::deactivate($admin->id, 'Deactivated by Super Admin ' . auth()->user()->name);
                $msg = "Administrator {$admin->name} has been deactivated.";
            }
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $msg);
    }

    /**
     * Delete an administrator account.
     */
    public function destroy($admin)
    {
        $admin = $this->resolveAdmin($admin);

        if ($admin->isSuperAdmin() || $admin->id === auth()->id()) {
            return back()->with('error', 'You cannot delete the primary Super Administrator or your own active account.');
        }

        $name = $admin->name;
        $admin->delete();

        return redirect()->route('admin.admins.index')->with('success', "Administrator {$name} deleted successfully.");
    }

    /**
     * BUG-068/072: only admin accounts are reachable here, resolved
     * after authorisation middleware. A customer id is a plain 404 —
     * it can never be promoted, demoted or deleted from this screen.
     */
    private function resolveAdmin($id): User
    {
        return User::whereIn('role', ['admin', 'super_admin'])->findOrFail($id);
    }

    private function validateAdmin(Request $request, ?int $ignoreId = null): array
    {
        $uniqueEmail = $ignoreId ? 'unique:users,email,' . $ignoreId : 'unique:users,email';
        $passwordRule = $ignoreId
            ? ['nullable', 'string', Password::defaults(), 'confirmed']
            : ['required', 'string', Password::defaults(), 'confirmed'];

        // BUG-062: modules must be catalogue strings; junk/nested
        // values and non-string role titles are clean 422s.
        return $request->validate([
            'name'       => 'required|string|max:100',
            'email'      => 'required|email|max:100|' . $uniqueEmail,
            'password'   => $passwordRule,
            'role_type'  => 'required|in:super_admin,admin',
            'role_title' => 'required|string|max:100',
            'modules'    => 'nullable|array|max:' . count(AdminRoleService::getModules()),
            'modules.*'  => ['string', Rule::in(array_keys(AdminRoleService::getModules()))],
            'phone'      => ['nullable', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($ignoreId)], // BUG-018
        ]);
    }

    private function assignRoleAndPermissions(User $user, array $validated): void
    {
        // BUG-054: no modules selected means no modules — dashboard
        // access is no longer granted silently by default.
        $modules = $validated['role_type'] === 'super_admin'
            ? array_keys(AdminRoleService::getModules())
            : array_values(array_unique($validated['modules'] ?? []));

        AdminRoleService::setPermissions($user->id, $modules, $validated['role_title']);
    }
}
