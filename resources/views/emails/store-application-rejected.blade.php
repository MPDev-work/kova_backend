<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>Kova Seller Application Update</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f5f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111111;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        An update regarding your Kova seller application for "{{ $storeName }}" — review the feedback and reapply anytime.
    </div>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f5f5f5;padding:36px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:580px;background-color:#ffffff;border:1px solid #eaeaea;border-radius:24px;overflow:hidden;">
                    <tr>
                        <td style="padding:22px 32px;border-bottom:1px solid #f0f0f0;background-color:#ffffff;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td align="left" valign="middle">
                                        <span style="font-size:22px;font-weight:800;letter-spacing:-0.03em;color:#111111;line-height:1;">KOVA<span style="color:#ff6e20;">.</span></span>
                                    </td>
                                    <td align="right" valign="middle">
                                        <span style="display:inline-block;background-color:#fef0ef;border:1px solid #fad2cf;color:#d92d20;font-size:11px;font-weight:700;letter-spacing:0.4px;text-transform:uppercase;padding:5px 12px;border-radius:999px;">
                                            Application Update
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:32px 32px 28px;">
                            <h1 style="margin:0 0 10px;font-size:22px;font-weight:700;letter-spacing:-0.02em;color:#111111;line-height:1.3;">
                                Update on your seller application
                            </h1>
                            <p style="margin:0 0 20px;font-size:14.5px;line-height:1.65;color:#555555;">
                                Hi <strong style="color:#111111;font-weight:600;">{{ $user->name }}</strong>, thank you for applying to open <strong style="color:#111111;font-weight:600;">{{ $storeName }}</strong> on Kova. After reviewing your submission, we weren&apos;t able to approve it just yet.
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fff8f8;border:1px solid #fad2cf;border-radius:16px;margin:0 0 22px;">
                                <tr>
                                    <td style="padding:18px 20px;">
                                        <p style="margin:0 0 8px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.7px;color:#d92d20;">
                                            Reviewer Feedback
                                        </p>
                                        <p style="margin:0;font-size:14px;line-height:1.65;color:#222222;">
                                            {{ $rejectionReason }}
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fafafa;border:1px solid #eaeaea;border-radius:14px;margin:0 0 24px;">
                                <tr>
                                    <td style="padding:14px 18px;">
                                        <p style="margin:0 0 4px;font-size:12.5px;font-weight:700;color:#111111;">
                                            How to proceed
                                        </p>
                                        <p style="margin:0;font-size:13px;line-height:1.6;color:#666666;">
                                            Please address the reviewer note above, double-check your store name, location, and contact details, and submit a fresh application anytime.
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 20px;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $reapplyUrl }}" target="_blank" rel="noopener noreferrer"
                                           style="display:inline-block;background-color:#ff6e20;color:#ffffff;font-size:14.5px;font-weight:700;text-decoration:none;padding:14px 32px;border-radius:999px;">
                                            Update &amp; Reapply
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <hr style="border:none;border-top:1px solid #f0f0f0;margin:24px 0 18px;">

                            <p style="margin:0;font-size:12px;line-height:1.6;color:#8a8a8a;">
                                If the button doesn&apos;t work, copy and paste this link into your browser:<br>
                                <a href="{{ $reapplyUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;word-break:break-all;">{{ $reapplyUrl }}</a>
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="background-color:#fafafa;border-top:1px solid #f0f0f0;padding:18px 32px;text-align:center;">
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
