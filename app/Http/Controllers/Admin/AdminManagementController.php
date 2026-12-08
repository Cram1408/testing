<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminRoleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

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

        // BUG-025: role is not mass-assignable; this trusted, super-admin
        // only path sets it explicitly via forceFill().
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

        return redirect()->route('admin.admins.index')->with('success', "Administrator {$user->name} created successfully.");
    }

    public function edit(User $admin)
    {
        if ($admin->isSuperAdmin() && !auth()->user()->isSuperAdmin()) {
            abort(403, 'Unauthorized.');
        }

        $modules = AdminRoleService::getModules();
        $roleTemplates = AdminRoleService::getRoleTemplates();
        $userModules = AdminRoleService::getPermissionsForUser($admin->id);
        $roleTitle = AdminRoleService::getRoleTitle($admin);

        return view('admin.admins.edit', compact('admin', 'modules', 'roleTemplates', 'userModules', 'roleTitle'));
    }

    public function update(Request $request, User $admin)
    {
        $validated = $this->validateAdmin($request, $admin->id);

        $updateData = [
            'name'  => $validated['name'],
            'email' => strtolower($validated['email']),
            'role'  => $validated['role_type'],
            'phone' => $validated['phone'] ?? null,
        ];

        if (!empty($validated['password'])) {
            $updateData['password'] = Hash::make($validated['password']);
        }

        // BUG-025: $updateData contains 'role', which is not mass-assignable.
        $admin->forceFill($updateData)->save();
        $this->assignRoleAndPermissions($admin, $validated);

        return redirect()->route('admin.admins.index')->with('success', "Administrator {$admin->name} updated successfully.");
    }

    /**
     * Deactivate or reactivate an administrator account.
     */
    public function toggleStatus(User $admin)
    {
        if ($admin->isSuperAdmin() || $admin->id === auth()->id()) {
            return back()->with('error', 'You cannot deactivate the primary Super Administrator or your own account.');
        }

        if ($admin->is_deactivated) {
            AdminRoleService::activate($admin->id);
            $msg = "Administrator {$admin->name} has been reactivated.";
        } else {
            AdminRoleService::deactivate($admin->id, 'Deactivated by Super Admin ' . auth()->user()->name);
            $msg = "Administrator {$admin->name} has been deactivated.";
        }

        return back()->with('success', $msg);
    }

    /**
     * Delete an administrator account.
     */
    public function destroy(User $admin)
    {
        if ($admin->isSuperAdmin() || $admin->id === auth()->id()) {
            return back()->with('error', 'You cannot delete the primary Super Administrator or your own active account.');
        }

        $name = $admin->name;
        $admin->delete();

        return redirect()->route('admin.admins.index')->with('success', "Administrator {$name} deleted successfully.");
    }

    private function validateAdmin(Request $request, ?int $ignoreId = null): array
    {
        $uniqueEmail = $ignoreId ? 'unique:users,email,' . $ignoreId : 'unique:users,email';
        $passwordRule = $ignoreId
            ? ['nullable', 'string', Password::defaults(), 'confirmed']
            : ['required', 'string', Password::defaults(), 'confirmed'];

        return $request->validate([
            'name'       => 'required|string|max:100',
            'email'      => 'required|email|max:100|' . $uniqueEmail,
            'password'   => $passwordRule,
            'role_type'  => 'required|in:super_admin,admin',
            'role_title' => 'required|string|max:100',
            'modules'    => 'nullable|array',
            'modules.*'  => 'string',
            'phone'      => ['nullable', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($ignoreId)], // BUG-018
        ]);
    }

    private function assignRoleAndPermissions(User $user, array $validated): void
    {
        $modules = $validated['role_type'] === 'super_admin'
            ? array_keys(AdminRoleService::getModules())
            : ($validated['modules'] ?? ['dashboard']);

        AdminRoleService::setPermissions($user->id, $modules, $validated['role_title']);
    }
}

