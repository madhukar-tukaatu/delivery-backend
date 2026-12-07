<?php

namespace Modules\Access\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query()->with(['branch', 'merchant', 'roles:id,name,label', 'permissions:id,name,group'])->latest();
        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($x) use ($q) {
                $x->where('name', 'like', "%$q%")
                    ->orWhere('email', 'like', "%$q%")
                    ->orWhere('phone', 'like', "%$q%");
            });
        }
        if ($request->filled('role')) {
            $query->role($request->role);
        }
        return ApiResponse::success($query->paginate((int) $request->get('per_page', 20)));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['nullable', 'string', 'min:6'],
            'role' => ['required', 'string', 'exists:roles,name'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'merchant_id' => ['nullable', 'exists:merchants,id'],
            'is_active' => ['nullable', 'boolean'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'branch_id' => $data['branch_id'] ?? null,
            'merchant_id' => $data['merchant_id'] ?? null,
            'password' => Hash::make($data['password'] ?? 'password'),
            'is_active' => $data['is_active'] ?? true,
        ]);
        $user->syncRoles([$data['role']]);
        if (array_key_exists('permissions', $data)) {
            $user->syncPermissions($data['permissions'] ?? []);
        }

        return ApiResponse::success($user->load(['branch', 'merchant', 'roles:id,name,label', 'permissions:id,name,group']), 'User created.', 201);
    }

    public function show(User $user)
    {
        return ApiResponse::success($user->load(['branch', 'merchant', 'roles:id,name,label', 'permissions:id,name,group']));
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'unique:users,email,'.$user->id],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['nullable', 'string', 'min:6'],
            'role' => ['required', 'string', 'exists:roles,name'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'merchant_id' => ['nullable', 'exists:merchants,id'],
            'is_active' => ['nullable', 'boolean'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ]);

        $payload = [
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'branch_id' => $data['branch_id'] ?? null,
            'merchant_id' => $data['merchant_id'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];
        if (!empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        $user->update($payload);
        $user->syncRoles([$data['role']]);
        if (array_key_exists('permissions', $data)) {
            $user->syncPermissions($data['permissions'] ?? []);
        }

        if (! ($payload['is_active'] ?? true)) {
            try {
                $user->tokens()->delete();
            } catch (\Throwable) {
            }
            event(new \App\Events\UserAccessUpdated(
                $user->id,
                'account_disabled',
                'Your account has been disabled by an administrator.'
            ));
        } else {
            event(new \App\Events\UserAccessUpdated(
                $user->id,
                'permissions_updated',
                'Your role or permissions were updated by an administrator.'
            ));
        }

        return ApiResponse::success($user->load(['branch', 'merchant', 'roles:id,name,label', 'permissions:id,name,group']), 'User updated.');
    }

    public function destroy(User $user)
    {
        if ($user->isSuperAdmin()) {
            return ApiResponse::error('Super admin cannot be deleted.', 422);
        }
        $uid = (int) $user->id;
        try {
            $user->tokens()->delete();
        } catch (\Throwable) {
        }
        $user->delete();
        event(new \App\Events\UserAccessUpdated(
            $uid,
            'account_deleted',
            'Your account has been removed by an administrator.'
        ));
        return ApiResponse::success(null, 'User deleted.');
    }

    public function toggle(User $user)
    {
        if ($user->isSuperAdmin()) {
            return ApiResponse::error('Super admin cannot be disabled.', 422);
        }
        $nextActive = ! $user->is_active;
        $user->update(['is_active' => $nextActive]);
        if (! $nextActive) {
            try {
                $user->tokens()->delete();
            } catch (\Throwable) {
            }
            event(new \App\Events\UserAccessUpdated(
                $user->id,
                'account_disabled',
                'Your account has been disabled by an administrator.'
            ));
        } else {
            event(new \App\Events\UserAccessUpdated(
                $user->id,
                'permissions_updated',
                'Your account access has been restored.'
            ));
        }
        return ApiResponse::success($user, 'User status updated.');
    }
}
