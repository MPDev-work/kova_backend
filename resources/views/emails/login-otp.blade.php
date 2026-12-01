<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>Your Kova Sign-In Code</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f5f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111111;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        Use verification code {{ $code }} to finish signing in to Kova. Expires in {{ $expiresMinutes }} minutes.
    </div>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f5f5f5;padding:36px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px;background-color:#ffffff;border:1px solid #eaeaea;border-radius:24px;overflow:hidden;">
                    <tr>
                        <td style="padding:22px 32px;border-bottom:1px solid #f0f0f0;background-color:#ffffff;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td align="left" valign="middle">
                                        <span style="font-size:22px;font-weight:800;letter-spacing:-0.03em;color:#111111;line-height:1;">KOVA<span style="color:#ff6e20;">.</span></span>
                                    </td>
                                    <td align="right" valign="middle">
                                        <span style="display:inline-block;background-color:#fff4ed;border:1px solid #ffe0cc;color:#ff6e20;font-size:11px;font-weight:700;letter-spacing:0.4px;text-transform:uppercase;padding:5px 12px;border-radius:999px;">
                                            Security Code
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:32px 32px 28px;">
                            <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;letter-spacing:-0.02em;color:#111111;line-height:1.3;">
                                Verify your sign-in
                            </h1>
                            <p style="margin:0 0 24px;font-size:14.5px;line-height:1.65;color:#555555;">
                                Hi <strong style="color:#111111;font-weight:600;">{{ $user->name }}</strong>, enter the 6-digit verification code below to complete signing in to your Kova account.
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fafafa;border:1px solid #eaeaea;border-radius:16px;margin:0 0 22px;">
                                <tr>
                                    <td style="padding:24px 20px;text-align:center;">
                                        <p style="margin:0 0 10px;font-size:11px;font-weight:700;letter-spacing:0.8px;text-transform:uppercase;color:#8a8a8a;">
                                            One-Time Verification Code
                                        </p>
                                        <div style="font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,monospace;font-size:36px;font-weight:800;letter-spacing:10px;padding-left:10px;color:#ff6e20;line-height:1.2;-webkit-user-select:all;user-select:all;">
                                            {{ $code }}
                                        </div>
                                        <p style="margin:12px 0 0;font-size:12.5px;color:#767676;">
                                            Valid for <strong style="color:#111111;">{{ $expiresMinutes }} minutes</strong>
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fff9f5;border:1px solid #ffe4d1;border-radius:14px;">
                                <tr>
                                    <td style="padding:14px 18px;">
                                        <p style="margin:0 0 4px;font-size:12.5px;font-weight:700;color:#c24d10;">
                                            Keep your account secure
                                        </p>
                                        <p style="margin:0;font-size:12.5px;line-height:1.6;color:#666666;">
                                            Never share this code with anyone. Kova team members will never ask for it. If you did not request to sign in, you can safely ignore this email.
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="background-color:#fafafa;border-top:1px solid #f0f0f0;padding:18px 32px;text-align:center;">
                            <p style="margin:0 0 4px;font-size:12px;color:#767676;">
                                Sent automatically for account security · {{ $user->email }}
                            </p>
                            <p style="margin:0;font-size:11.5px;color:#979797;">
                                &copy; {{ date('Y') }} Kova Marketplace. All rights reserved.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
