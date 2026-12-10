<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Auth\Mail\SuperAdminVerificationCodeMail;
use Modules\Auth\Models\SuperAdminLoginChallenge;
use Tests\TestCase;

final class SuperAdminVerificationLoginTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_super_admin_can_request_and_verify_code_to_login(): void
    {
        $email = 'sa-' . Str::random(8) . '@example.com';

        $superAdmin = User::query()->create([
            'name' => 'Test Super Admin',
            'email' => $email,
            'phone' => '980000' . random_int(1000, 9999),
            'password' => Hash::make('StrongPass123'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $capturedCode = null;

        $requestResponse = $this->postJson('/api/v1/auth/super-admin/request-code', [
            'email' => $email,
        ]);

        $requestResponse->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(SuperAdminVerificationCodeMail::class, function (SuperAdminVerificationCodeMail $mail) use ($email, &$capturedCode): bool {
            if (strtolower($mail->user->email) !== strtolower($email)) {
                return false;
            }

            $capturedCode = $mail->code;
            return true;
        });

        $this->assertNotNull($capturedCode);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $capturedCode);

        $verifyResponse = $this->postJson('/api/v1/auth/super-admin/verify-code', [
            'email' => $email,
            'code' => $capturedCode,
        ]);

        $verifyResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $superAdmin->id)
            ->assertJsonPath('data.user.is_super_admin', true)
            ->assertJsonPath('data.user.section', 'admin');

        $token = $verifyResponse->json('data.token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $superAdmin->id);

        // Single-use: reusing the same code must fail.
        $this->postJson('/api/v1/auth/super-admin/verify-code', [
            'email' => $email,
            'code' => $capturedCode,
        ])->assertStatus(422);
    }

    public function test_non_super_admin_cannot_receive_or_verify_code(): void
    {
        $email = 'staff-' . Str::random(8) . '@example.com';

        User::query()->create([
            'name' => 'Branch Manager',
            'email' => $email,
            'phone' => '980000' . random_int(1000, 9999),
            'password' => Hash::make('StrongPass123'),
            'role' => 'branch_manager',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/auth/super-admin/request-code', [
            'email' => $email,
        ])->assertOk();

        Mail::assertNothingSent();

        $this->postJson('/api/v1/auth/super-admin/verify-code', [
            'email' => $email,
            'code' => '123456',
        ])->assertStatus(422);
    }

    public function test_inactive_super_admin_cannot_receive_code(): void
    {
        $email = 'inactive-sa-' . Str::random(8) . '@example.com';

        User::query()->create([
            'name' => 'Inactive Super Admin',
            'email' => $email,
            'phone' => '980000' . random_int(1000, 9999),
            'password' => Hash::make('StrongPass123'),
            'role' => 'super_admin',
            'is_active' => false,
        ]);

        $this->postJson('/api/v1/auth/super-admin/request-code', [
            'email' => $email,
        ])->assertOk();

        Mail::assertNothingSent();
    }

    public function test_challenge_locks_after_max_attempts_and_expires(): void
    {
        $email = 'lock-sa-' . Str::random(8) . '@example.com';

        $superAdmin = User::query()->create([
            'name' => 'Locked Super Admin',
            'email' => $email,
            'phone' => '980000' . random_int(1000, 9999),
            'password' => Hash::make('StrongPass123'),
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $capturedCode = null;

        $this->postJson('/api/v1/auth/super-admin/request-code', [
            'email' => $email,
        ])->assertOk();

        Mail::assertSent(SuperAdminVerificationCodeMail::class, function (SuperAdminVerificationCodeMail $mail) use (&$capturedCode): bool {
            $capturedCode = $mail->code;
            return true;
        });

        $wrongCode = $capturedCode === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/super-admin/verify-code', [
                'email' => $email,
                'code' => $wrongCode,
            ])->assertStatus(422);
        }

        // Even the correct code must fail once max attempts are exhausted.
        $this->postJson('/api/v1/auth/super-admin/verify-code', [
            'email' => $email,
            'code' => $capturedCode,
        ])->assertStatus(422);

        // Requesting a fresh code resets availability, then expires after 10 minutes.
        $secondCode = null;
        $this->postJson('/api/v1/auth/super-admin/request-code', [
            'email' => $email,
        ])->assertOk();

        Mail::assertSent(SuperAdminVerificationCodeMail::class, function (SuperAdminVerificationCodeMail $mail) use (&$secondCode): bool {
            $secondCode = $mail->code;
            return true;
        });

        $latestChallenge = SuperAdminLoginChallenge::query()
            ->where('user_id', $superAdmin->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $latestChallenge->forceFill([
            'expires_at' => now()->subMinute(),
        ])->save();

        $this->postJson('/api/v1/auth/super-admin/verify-code', [
            'email' => $email,
            'code' => $secondCode ?? $capturedCode,
        ])->assertStatus(422);
    }
}
