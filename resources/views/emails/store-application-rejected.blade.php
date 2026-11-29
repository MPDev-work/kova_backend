<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kova Store Application Update</title>
</head>
<body style="margin:0;padding:0;background-color:#f7f7f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111111;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f7f7f7;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:580px;background-color:#ffffff;border:1px solid #ececec;border-radius:22px;overflow:hidden;">
                    <!-- Top Brand Banner -->
                    <tr>
                        <td style="background:linear-gradient(135deg,#ff6e20 0%,#ff8b47 100%);padding:28px 32px;text-align:center;">
                            <div style="font-size:28px;font-weight:800;letter-spacing:1.5px;color:#ffffff;line-height:1;">
                                KOVA
                            </div>
                            <p style="margin:8px 0 0;font-size:13px;font-weight:600;color:#fff0e6;letter-spacing:0.4px;">
                                SELLER APPLICATION UPDATE
                            </p>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td style="padding:32px;">
                            <h1 style="margin:0 0 12px;font-size:22px;font-weight:700;color:#000000;line-height:1.3;">
                                Hi {{ $user->name }},
                            </h1>
                            <p style="margin:0 0 16px;font-size:14.5px;line-height:1.65;color:#555555;">
                                Thank you for applying to open a store on Kova. After reviewing your application for <strong style="color:#000000;">{{ $application->store_name }}</strong>, we were unable to approve it at this time.
                            </p>

                            <!-- Rejection Reason Card -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fff5f5;border:1px solid #fbd5d5;border-radius:16px;margin:20px 0 24px;">
                                <tr>
                                    <td style="padding:18px 20px;">
                                        <p style="margin:0 0 8px;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;color:#e5322d;">
                                            Reviewer Note
                                        </p>
                                        <p style="margin:0;font-size:14px;line-height:1.6;color:#333333;">
                                            {{ $rejectionReason }}
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:0 0 20px;font-size:14px;line-height:1.65;color:#555555;">
                                You can update your store details and submit a new application anytime.
                            </p>

                            <!-- Primary CTA Button -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 16px;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $reapplyUrl }}" target="_blank" rel="noopener noreferrer"
                                           style="display:inline-block;background-color:#ff6e20;color:#ffffff;font-size:14.5px;font-weight:700;text-decoration:none;padding:14px 32px;border-radius:999px;">
                                            Submit New Application
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <hr style="border:none;border-top:1px solid #ececec;margin:24px 0;">

                            <p style="margin:0;font-size:12px;line-height:1.6;color:#8a8a8a;">
                                If the button doesn&apos;t work, copy and paste this link into your browser:<br>
                                <a href="{{ $reapplyUrl }}" style="color:#ff6e20;word-break:break-all;">{{ $reapplyUrl }}</a>
                            </p>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color:#fafafa;border-top:1px solid #ececec;padding:18px 32px;text-align:center;">
                            <p style="margin:0;font-size:12px;color:#8a8a8a;">
                                © {{ date('Y') }} Kova Global Store &amp; Logistics. All rights reserved.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
