<?php

declare(strict_types=1);

namespace Modules\Access\Http\Controllers;

use App\Events\EditLockTakenOver;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class EditLockController extends Controller
{
    private const TTL_SECONDS = 90;

    public function acquire(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:48'],
            'id' => ['required', 'string', 'max:64'],
            'force' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $key = $this->cacheKey($data['type'], $data['id']);
        $existing = Cache::get($key);
        $force = (bool) ($data['force'] ?? false);

        if (is_array($existing) && (int) ($existing['user_id'] ?? 0) !== (int) $user->id) {
            if (! $force) {
                return ApiResponse::success([
                    'locked' => true,
                    'is_owner' => false,
                    'lock' => $existing,
                ]);
            }

            // Take over: notify previous editor immediately via Echo
            try {
                event(new EditLockTakenOver(
                    previousUserId: (int) $existing['user_id'],
                    resourceType: $data['type'],
                    resourceId: $data['id'],
                    takenOverByName: (string) $user->name,
                ));
            } catch (\Throwable) {
            }
        }

        $lock = [
            'user_id' => (int) $user->id,
            'user_name' => (string) $user->name,
            'user_role' => (string) ($user->role ?? ''),
            'acquired_at' => now()->toIso8601String(),
        ];

        Cache::put($key, $lock, now()->addSeconds(self::TTL_SECONDS));

        return ApiResponse::success([
            'locked' => false,
            'is_owner' => true,
            'lock' => $lock,
        ]);
    }

    public function release(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:48'],
            'id' => ['required', 'string', 'max:64'],
        ]);

        $user = $request->user();
        $key = $this->cacheKey($data['type'], $data['id']);
        $existing = Cache::get($key);

        if (is_array($existing) && (int) ($existing['user_id'] ?? 0) === (int) $user->id) {
            Cache::forget($key);
        }

        return ApiResponse::success(['released' => true]);
    }

    private function cacheKey(string $type, string $id): string
    {
        return 'edit_lock:' . preg_replace('/[^a-z0-9_-]/i', '_', $type) . ':' . preg_replace('/[^a-z0-9_-]/i', '_', $id);
    }
}
