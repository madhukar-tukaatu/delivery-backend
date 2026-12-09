<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Super Admin Verification Code</title>
</head>
<body style="margin: 0; padding: 0; background: #f3f4f6; font-family: Arial, Helvetica, sans-serif; color: #111827;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation">
        <tr>
            <td align="center" style="padding: 32px 16px;">
                <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width: 620px; background: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 16px rgba(0,0,0,0.08);">
                    <tr>
                        <td style="padding: 24px 28px; background: #0f172a; color: #ffffff;">
                            <div style="font-size: 13px; opacity: 0.8; margin-bottom: 6px;">Tukaatu Express</div>
                            <h1 style="margin: 0; font-size: 23px;">Super Admin Verification</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 30px 28px;">
                            <p style="line-height: 1.6;">Hello {{ $user->name }},</p>
                            <p style="line-height: 1.6;">Use the one-time verification code below to verify your Super Admin identity and sign in to the admin panel.</p>
                            <div style="margin: 26px 0; padding: 18px 24px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 10px; text-align: center;">
                                <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.12em; color: #64748b; margin-bottom: 8px;">Verification Code</div>
                                <div style="font-size: 32px; font-weight: 800; letter-spacing: 0.28em; color: #0f172a;">{{ $code }}</div>
                            </div>
                            <p style="font-size: 13px; color: #6b7280; line-height: 1.6;">
                                This code expires in <strong>{{ $expiresInMinutes }} minutes</strong> and can only be used once.
                                @if (!empty($ipAddress))
                                    <br>Request IP: {{ $ipAddress }}
                                @endif
                            </p>
                            <p style="font-size: 13px; color: #6b7280;">If you did not request this verification code, ignore this email and review your account security.</p>
                            <hr style="border: 0; border-top: 1px solid #e5e7eb; margin: 26px 0;">
                            <p style="margin-bottom: 0;">Regards,<br>Tukaatu Express</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
