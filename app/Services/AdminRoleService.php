<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AdminRoleService
{
    protected static string $permissionsFile = 'admin_permissions.json';
    protected static string $deactivatedFile = 'deactivated_users.json';

    /**
     * Standard permission modules available in the system.
     */
    public static function getModules(): array
    {
        return [
            'dashboard' => [
                'name'        => 'Dashboard Metrics',
                'description' => 'View total sales, revenue, orders, customers, and pending order statistics.',
                'icon'        => 'fa-chart-pie',
            ],
            'products' => [
                'name'        => 'Product & Category Management',
                'description' => 'Add, edit, delete, and manage products, categories, pricing, and images.',
                'icon'        => 'fa-boxes-stacked',
            ],
            'inventory' => [
                'name'        => 'Stock & Inventory Control',
                'description' => 'Monitor live variant stock, adjust quantities, and manage low stock alerts.',
                'icon'        => 'fa-warehouse',
            ],
            'orders' => [
                'name'        => 'Order Management & Fulfillment',
                'description' => 'Process shipments, update delivery statuses, cancellations, returns, and refunds.',
                'icon'        => 'fa-receipt',
            ],
            'customers' => [
                'name'        => 'Customer Management',
                'description' => 'Inspect customer profiles, order histories, contact details, and account status.',
                'icon'        => 'fa-users',
            ],
            'reports' => [
                'name'        => 'Reports & Analytics',
                'description' => 'Generate daily, weekly, and monthly revenue, order volume, and top products reports.',
                'icon'        => 'fa-chart-line',
            ],
        ];
    }

    /**
     * Predefined roles with their assigned modules.
     */
    public static function getRoleTemplates(): array
    {
        return [
            'super_admin' => [
                'title'       => 'Super Administrator',
                'description' => 'Unrestricted full access across all store systems, settings, and staff credentials.',
                'badge'       => 'bg-amber-600 text-white',
                'modules'     => ['dashboard', 'products', 'inventory', 'orders', 'customers', 'reports'],
            ],
            'store_manager' => [
                'title'       => 'Store Manager',
                'description' => 'Comprehensive management of products, inventory, orders, customer relations, and reports.',
                'badge'       => 'bg-blue-600 text-white',
                'modules'     => ['dashboard', 'products', 'inventory', 'orders', 'customers', 'reports'],
            ],
            'fulfillment_manager' => [
                'title'       => 'Order Fulfillment Specialist',
                'description' => 'Direct management of order fulfillment, shipping partners, tracking codes, and stock levels.',
                'badge'       => 'bg-purple-600 text-white',
                'modules'     => ['dashboard', 'orders', 'inventory'],
            ],
            'catalog_manager' => [
                'title'       => 'Catalog & Content Editor',
                'description' => 'Create and edit product listings, variants, pricing, descriptions, and category taxonomy.',
                'badge'       => 'bg-emerald-600 text-white',
                'modules'     => ['dashboard', 'products', 'inventory'],
            ],
            'customer_support' => [
                'title'       => 'Customer Support Representative',
                'description' => 'Look up customer profiles, track shipments, check invoices, and review order histories.',
                'badge'       => 'bg-slate-700 text-white',
                'modules'     => ['dashboard', 'orders', 'customers'],
            ],
        ];
    }

    /**
     * Check if an admin has permission for a specific module.
     *
     * BUG-036/044/052/054: deactivated accounts have no permissions,
     * corrupt permission state grants nothing, and only modules in the
     * catalogue above can ever be granted (settings/admin management
     * remain Super-Admin-only and are not assignable modules).
     */
    public static function hasPermission(User $user, string $module): bool
    {
        if (! $user->isAdmin() || self::isDeactivated($user->id)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return array_key_exists($module, self::getModules());
        }

        return in_array($module, self::getPermissionsForUser($user->id), true);
    }

    /**
     * Get list of permitted modules for a given user ID.
     *
     * BUG-054: no permission record means no modules — dashboard
     * metrics are no longer granted by default.
     */
    public static function getPermissionsForUser(int $userId): array
    {
        $allData = self::readJson(self::$permissionsFile);
        if ($allData === null) {
            return []; // Corrupt state: fail closed (BUG-052).
        }

        $modules = $allData[$userId]['modules'] ?? null;
        if (! is_array($modules)) {
            return [];
        }

        return array_values(array_intersect($modules, array_keys(self::getModules())));
    }

    /**
     * First admin page this user is allowed to open, for post-login and
     * permission-denied redirects (BUG-054: avoids redirecting an admin
     * without dashboard permission back to the dashboard in a loop).
     */
    public static function landingRoute(User $user): ?string
    {
        if ($user->isSuperAdmin() && ! self::isDeactivated($user->id)) {
            return 'admin.dashboard';
        }

        $routes = [
            'dashboard' => 'admin.dashboard',
            'products'  => 'admin.products.index',
            'inventory' => 'admin.inventory.index',
            'orders'    => 'admin.orders.index',
            'customers' => 'admin.customers.index',
            'reports'   => 'admin.reports.index',
        ];

        foreach ($routes as $module => $route) {
            if (self::hasPermission($user, $module)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Get display role title for a user.
     */
    public static function getRoleTitle(User $user): string
    {
        if ($user->isSuperAdmin()) {
            return 'Super Administrator';
        }

        $allData = self::readJson(self::$permissionsFile);
        $title = is_array($allData) ? ($allData[$user->id]['role_title'] ?? null) : null;

        return is_string($title) && $title !== '' ? $title : 'Store Administrator';
    }

    /**
     * Save/update permissions and role title for an administrator.
     *
     * BUG-062: only catalogue modules are stored, whatever was posted.
     * BUG-052: refuses to overwrite a corrupt state file.
     */
    public static function setPermissions(int $userId, array $modules, string $roleTitle = 'Store Administrator'): void
    {
        $allData = self::readJson(self::$permissionsFile);
        if ($allData === null) {
            throw new RuntimeException('Admin permission state is corrupt; refusing to overwrite it. Restore storage/app/' . self::$permissionsFile . ' from backup.');
        }

        $modules = array_values(array_intersect(
            array_filter($modules, 'is_string'),
            array_keys(self::getModules())
        ));

        $allData[$userId] = [
            'role_title' => $roleTitle,
            'modules'    => $modules,
            'updated_at' => now()->toIso8601String(),
        ];

        self::writeJson(self::$permissionsFile, $allData);
    }

    /**
     * Check if a user account is currently deactivated.
     *
     * BUG-052: corrupt deactivation state fails closed — every account
     * is treated as deactivated until the file is restored, rather
     * than silently reactivating suspended accounts.
     */
    public static function isDeactivated(int $userId): bool
    {
        $deactivated = self::readJson(self::$deactivatedFile);
        if ($deactivated === null) {
            return true;
        }

        return ! empty($deactivated[$userId]);
    }

    /**
     * Deactivate a user account with an optional reason note.
     */
    public static function deactivate(int $userId, string $reason = 'Account suspended by administrator.'): void
    {
        $deactivated = self::readJson(self::$deactivatedFile);
        if ($deactivated === null) {
            throw new RuntimeException('Deactivated-users state is corrupt; refusing to overwrite it. Restore storage/app/' . self::$deactivatedFile . ' from backup.');
        }

        $deactivated[$userId] = [
            'reason'         => $reason,
            'deactivated_at' => now()->toIso8601String(),
            'deactivated_by' => auth()->id(),
        ];

        self::writeJson(self::$deactivatedFile, $deactivated);
    }

    /**
     * Reactivate a user account.
     */
    public static function activate(int $userId): void
    {
        $deactivated = self::readJson(self::$deactivatedFile);
        if ($deactivated === null) {
            throw new RuntimeException('Deactivated-users state is corrupt; refusing to overwrite it. Restore storage/app/' . self::$deactivatedFile . ' from backup.');
        }

        if (isset($deactivated[$userId])) {
            unset($deactivated[$userId]);
            self::writeJson(self::$deactivatedFile, $deactivated);
        }
    }

    /**
     * Read a JSON state file.
     *
     * Returns [] when the file does not exist yet, the decoded array
     * when it is valid, and null when it exists but is corrupt
     * (unparseable, or not a JSON object) so callers can fail closed
     * instead of silently falling back to empty/default state (BUG-052).
     */
    protected static function readJson(string $filename): ?array
    {
        $path = storage_path('app/' . $filename);
        if (! File::exists($path)) {
            return [];
        }

        $decoded = json_decode(File::get($path), true);
        if (! is_array($decoded) || ( $decoded !== [] && array_is_list($decoded) )) {
            Log::error("Corrupt admin state file: {$filename}. Failing closed until it is restored from backup.");

            return null;
        }

        return $decoded;
    }

    /**
     * Write a JSON state file atomically under an exclusive lock, so a
     * crash or concurrent write cannot leave truncated JSON behind
     * (BUG-052).
     */
    protected static function writeJson(string $filename, array $data): void
    {
        $dir = storage_path('app');
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        $lock = fopen($dir . '/' . $filename . '.lock', 'c');
        try {
            if ($lock) {
                flock($lock, LOCK_EX);
            }

            $tmp = $dir . '/' . $filename . '.tmp-' . bin2hex(random_bytes(6));
            File::put($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            rename($tmp, $dir . '/' . $filename);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
