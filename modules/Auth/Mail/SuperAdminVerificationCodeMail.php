<?php

declare(strict_types=1);

namespace Modules\Auth\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class SuperAdminVerificationCodeMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $code,
        public readonly int $expiresInMinutes = 10,
        public readonly ?string $ipAddress = null
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Super Admin Verification Code - Tukaatu Express'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'auth::emails.super-admin-verification-code',
            with: [
                'user' => $this->user,
                'code' => $this->code,
                'expiresInMinutes' => $this->expiresInMinutes,
                'ipAddress' => $this->ipAddress,
            ]
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
