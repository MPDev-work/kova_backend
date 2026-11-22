<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kova Sign-In Verification Code</title>
</head>
<body style="margin:0;padding:0;background-color:#f7f7f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111111;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f7f7f7;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;background-color:#ffffff;border:1px solid #ececec;border-radius:20px;overflow:hidden;">
                    <tr>
                        <td style="background:linear-gradient(135deg,#ff6e20,#ff8c42);padding:26px 32px;text-align:center;">
                            <div style="font-size:24px;font-weight:800;color:#ffffff;letter-spacing:-0.02em;">KOVA</div>
                            <p style="margin:6px 0 0;font-size:13px;color:#fff4ec;">Sign-in security verification</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px;">
                            <h1 style="margin:0 0 12px;font-size:20px;font-weight:700;color:#111111;">
                                Hi {{ $user->name }},
                            </h1>
                            <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#555555;">
                                Use the 6-digit verification code below to finish signing in to your Kova account.
                            </p>
                            <div style="background-color:#fff5ef;border:1px solid #ffd9c2;border-radius:16px;padding:20px;text-align:center;margin:0 0 22px;">
                                <span style="font-size:32px;font-weight:800;letter-spacing:10px;color:#ff6e20;font-family:'Courier New',monospace;">
                                    {{ $code }}
                                </span>
                            </div>
                            <p style="margin:0 0 8px;font-size:13px;line-height:1.6;color:#767676;">
                                This code expires in <strong>{{ $expiresMinutes }} minutes</strong>.
                            </p>
                            <p style="margin:0;font-size:12.5px;line-height:1.6;color:#8a8a8a;">
                                Keep this code private. Kova will never ask you to share it. If you did not try to sign in, you can safely ignore this email.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
