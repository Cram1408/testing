<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminRoleService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RolePermissionController extends Controller
{
    /**
     * Show Role & Permission Matrix.
     */
    public function index()
    {
        $admins = User::whereIn('role', ['admin', 'super_admin'])->get();
        $modules = AdminRoleService::getModules();
        $roleTemplates = AdminRoleService::getRoleTemplates();

        return view('admin.roles.index', compact('admins', 'modules', 'roleTemplates'));
    }

    /**
     * Batch save permissions for all administrators.
     *
     * BUG-062: the whole payload is validated (catalogue modules only,
     * string role titles, no nested arrays) and only plain admin
     * accounts can receive permissions — never customers or the
     * Super Admin. `permissions_present` lists every admin row shown
     * in the matrix so unchecking every box revokes all modules.
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'permissions'           => 'nullable|array',
            'permissions.*'         => 'array',
            'permissions.*.*'       => ['string', Rule::in(array_keys(AdminRoleService::getModules()))],
            'permissions_present'   => 'nullable|array',
            'permissions_present.*' => 'integer',
            'role_titles'           => 'nullable|array',
            'role_titles.*'         => 'nullable|string|max:100',
        ]);

        $permissionsData = $validated['permissions'] ?? [];
        $roleTitles = $validated['role_titles'] ?? [];
        $presentIds = array_map('intval', $validated['permissions_present'] ?? array_keys($permissionsData));

        // Validate every target before writing anything.
        $targets = [];
        foreach (array_unique(array_merge($presentIds, array_map('intval', array_keys($permissionsData)), array_map('intval', array_keys($roleTitles)))) as $userId) {
            $user = User::find($userId);
            if (! $user || $user->role !== 'admin') {
                throw ValidationException::withMessages([
                    'permissions' => 'Permissions can only be assigned to administrator accounts.',
                ]);
            }
            $targets[$userId] = $user;
        }

        try {
            foreach ($presentIds as $userId) {
                $user = $targets[$userId];
                $modules = array_values(array_unique($permissionsData[$userId] ?? []));
                $roleTitle = $roleTitles[$userId] ?? AdminRoleService::getRoleTitle($user);
                AdminRoleService::setPermissions($userId, $modules, $roleTitle);
            }
            // Role-title-only updates for admins not in the matrix rows.
            foreach ($roleTitles as $userId => $roleTitle) {
                $userId = (int) $userId;
                if ($roleTitle !== null && ! in_array($userId, $presentIds, true)) {
                    AdminRoleService::setPermissions($userId, AdminRoleService::getPermissionsForUser($userId), $roleTitle);
                }
            }
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Role and module permissions matrix updated successfully.');
    }
}
