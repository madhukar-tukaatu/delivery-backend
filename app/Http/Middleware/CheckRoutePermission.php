<?php

namespace App\Http\Middleware;

use App\Support\RoutePermissionMapper;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRoutePermission
{
    public function handle(Request $request, Closure $next, ?string $requiredPermission = null): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return $next($request);
        }

        $routeName = optional($request->route())->getName();
        $permission = $requiredPermission ?: RoutePermissionMapper::fromRouteName($routeName);

        if (!$permission) {
            return response()->json([
                'success' => false,
                'message' => 'Route permission is not defined. Add a route name like admin.shipments.index or remove route.permission middleware.',
                'route_name' => $routeName,
            ], 403);
        }

        if ($user->can($permission)) {
            return $next($request);
        }

        // Allow .edit and .update to be used interchangeably so roles granted
        // "<resource>.edit" satisfy route names ending in ".update" and vice versa.
        if (str_ends_with($permission, '.update')) {
            $editPerm = substr($permission, 0, -7) . '.edit';
            if ($user->can($editPerm)) {
                return $next($request);
            }
        } elseif (str_ends_with($permission, '.edit')) {
            $updatePerm = substr($permission, 0, -5) . '.update';
            if ($user->can($updatePerm)) {
                return $next($request);
            }
        }

        // Branch operators and branch managers are authorized to view merchants scoped to their branch
        if ($permission === 'merchants.view' && ($user->branch_id || in_array($user->role, ['branch_manager', 'sub_branch_manager', 'branch_staff', 'operator', 'web'], true))) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'message' => 'Missing required permission: '.$permission,
        ], 403);
    }
}
