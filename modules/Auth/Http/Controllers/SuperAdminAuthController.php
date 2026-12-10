<?php

declare(strict_types=1);

namespace Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Auth\Mail\SuperAdminVerificationCodeMail;
use Modules\Auth\Models\SuperAdminLoginChallenge;
use Modules\Auth\Support\AuthUserPresenter;

final class SuperAdminAuthController extends Controller
{
    private const CODE_TTL_MINUTES = 10;
    private const MAX_CHALLENGE_ATTEMPTS = 5;
    private const REQUEST_LIMIT = 5;
    private const REQUEST_DECAY_SECONDS = 600;
    private const VERIFY_LIMIT = 10;
    private const VERIFY_DECAY_SECONDS = 600;

    public function requestCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $email = mb_strtolower(trim((string) $data['email']));
        $rateKey = $this->rateKey('request', $email, (string) $request->ip());

        if (RateLimiter::tooManyAttempts($rateKey, self::REQUEST_LIMIT)) {
            $seconds = RateLimiter::availableIn($rateKey);

            return ApiResponse::error(
                "Too many verification code requests. Try again in {$seconds} seconds.",
                429
            );
        }

        RateLimiter::hit($rateKey, self::REQUEST_DECAY_SECONDS);

        $user = $this->findEligibleSuperAdmin($email);

        if ($user !== null) {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            DB::transaction(function () use ($user, $code, $request): void {
                SuperAdminLoginChallenge::query()
                    ->where('user_id', $user->id)
                    ->whereNull('verified_at')
                    ->where('expires_at', '>', now())
                    ->update(['expires_at' => now()]);

                SuperAdminLoginChallenge::query()->create([
                    'user_id' => $user->id,
                    'code_hash' => Hash::make($code),
                    'attempts' => 0,
                    'max_attempts' => self::MAX_CHALLENGE_ATTEMPTS,
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
                ]);
            });

            Mail::to('madhugumangu@gmail.com', $user->name)->send(
                new SuperAdminVerificationCodeMail(
                    $user,
                    $code,
                    self::CODE_TTL_MINUTES,
                    $request->ip()
                )
            );
        }

        return ApiResponse::success(
            ['expires_in_minutes' => self::CODE_TTL_MINUTES],
            'If an active super administrator account matches that email, a 6-digit verification code has been sent.'
        );
    }

    public function verifyCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $email = mb_strtolower(trim((string) $data['email']));
        $verifyKey = $this->rateKey('verify', $email, (string) $request->ip());

        if (RateLimiter::tooManyAttempts($verifyKey, self::VERIFY_LIMIT)) {
            $seconds = RateLimiter::availableIn($verifyKey);

            return ApiResponse::error(
                "Too many verification attempts. Try again in {$seconds} seconds.",
                429
            );
        }

        $user = $this->findEligibleSuperAdmin($email);

        if ($user === null) {
            RateLimiter::hit($verifyKey, self::VERIFY_DECAY_SECONDS);

            return ApiResponse::error('Invalid or expired verification code.', 422);
        }

        $outcome = DB::transaction(function () use ($user, $data): array {
            /** @var SuperAdminLoginChallenge|null $challenge */
            $challenge = SuperAdminLoginChallenge::query()
                ->where('user_id', $user->id)
                ->whereNull('verified_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($challenge === null || $challenge->isExpired()) {
                return ['status' => 'invalid'];
            }

            if ($challenge->isExhausted()) {
                return ['status' => 'exhausted'];
            }

            if (!Hash::check($data['code'], $challenge->code_hash)) {
                $challenge->attempts += 1;
                $challenge->save();

                return [
                    'status' => $challenge->isExhausted() ? 'exhausted' : 'invalid',
                ];
            }

            $challenge->verified_at = now();
            $challenge->save();

            return ['status' => 'verified'];
        });

        if ($outcome['status'] !== 'verified') {
            RateLimiter::hit($verifyKey, self::VERIFY_DECAY_SECONDS);

            $message = $outcome['status'] === 'exhausted'
                ? 'Too many failed verification attempts. Request a new code.'
                : 'Invalid or expired verification code.';

            return ApiResponse::error($message, 422);
        }

        RateLimiter::clear($verifyKey);
        RateLimiter::clear($this->rateKey('request', $email, (string) $request->ip()));

        $user->forceFill([
            'last_login_at' => now(),
        ])->saveQuietly();

        $token = $user->createToken('super-admin-verified')->plainTextToken;

        return ApiResponse::success([
            'token' => $token,
            'user' => AuthUserPresenter::present($user->fresh()),
        ], 'Super admin verified successfully.');
    }

    public function verifyPin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'pin' => ['required', 'string', 'min:4', 'max:32'],
        ]);

        $pinHash = (string) env('SUPER_ADMIN_LOGIN_PIN_HASH', '');
        if ($pinHash === '') {
            return ApiResponse::error('Super admin PIN login is not configured.', 422);
        }

        $email = mb_strtolower(trim((string) $data['email']));
        $verifyKey = $this->rateKey('verify-pin', $email, (string) $request->ip());

        if (RateLimiter::tooManyAttempts($verifyKey, self::VERIFY_LIMIT)) {
            $seconds = RateLimiter::availableIn($verifyKey);

            return ApiResponse::error(
                "Too many verification attempts. Try again in {$seconds} seconds.",
                429
            );
        }

        $user = $this->findEligibleSuperAdmin($email);

        if ($user === null || !Hash::check($data['pin'], $pinHash)) {
            RateLimiter::hit($verifyKey, self::VERIFY_DECAY_SECONDS);

            return ApiResponse::error('Invalid email or verification PIN.', 422);
        }

        RateLimiter::clear($verifyKey);

        $user->forceFill([
            'last_login_at' => now(),
        ])->saveQuietly();

        $token = $user->createToken('super-admin-pin-verified')->plainTextToken;

        return ApiResponse::success([
            'token' => $token,
            'user' => AuthUserPresenter::present($user->fresh()),
        ], 'Super admin verified successfully.');
    }

    private function findEligibleSuperAdmin(string $email): ?User
    {
        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (!$user || !$user->is_active) {
            return null;
        }

        if (!method_exists($user, 'isSuperAdmin') || !$user->isSuperAdmin()) {
            return null;
        }

        return $user;
    }

    private function rateKey(string $action, string $email, string $ip): string
    {
        return 'super-admin-auth:' . $action . ':' . sha1($email . '|' . $ip);
    }
}
