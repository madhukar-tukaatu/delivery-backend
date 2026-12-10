<?php

declare(strict_types=1);

namespace Modules\Auth\Support;

use App\Models\User;
use Modules\Access\Models\MenuItem;

final class AuthUserPresenter
{
    /**
     * Format an authenticated user payload with roles, permissions, and visible menus.
     */
    public static function present(User $user): array
    {
        $user->load([
            'branch',
            'merchant',
        ]);

        $rawRoles = method_exists($user, 'roleNames')
            ? $user->roleNames()
            : array_filter([$user->role]);

        $roles = collect($rawRoles)
            ->filter()
            ->map(
                static fn ($role): string => is_string($role)
                    ? $role
                    : (string) ($role->name ?? $role->key ?? '')
            )
            ->filter()
            ->values()
            ->all();

        $rawPermissions = method_exists($user, 'permissionNames')
            ? $user->permissionNames()
            : [];

        $permissions = collect($rawPermissions)
            ->filter()
            ->map(
                static fn ($permission): string => is_string($permission)
                    ? $permission
                    : (string) ($permission->name ?? $permission->key ?? '')
            )
            ->filter()
            ->unique()
            ->values()
            ->all();

        $isMerchant = (bool) $user->merchant_id || in_array('merchant', $roles, true);
        $isStaff = count(array_intersect(['rider', 'pickup_staff'], $roles)) > 0;
        $section = $isMerchant ? 'merchant' : ($isStaff ? 'staff' : 'admin');

        $isSuperAdmin = method_exists($user, 'isSuperAdmin')
            ? $user->isSuperAdmin()
            : in_array('super_admin', $roles, true);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'roles' => $roles,
            'permissions' => $permissions,
            'branch' => $user->branch,
            'merchant' => $user->merchant,
            'is_active' => (bool) $user->is_active,
            'email_verified_at' => $user->email_verified_at,
            'account_setup_completed_at' => $user->account_setup_completed_at,
            'last_login_at' => $user->last_login_at,
            'is_super_admin' => $isSuperAdmin,
            'section' => $section,
            'menus' => MenuItem::visibleFor($user, $section),
        ];
    }
}
