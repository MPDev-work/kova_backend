<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome to Kova Seller Center</title>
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
                                SELLER CENTER · APPROVED
                            </p>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td style="padding:32px;">
                            <h1 style="margin:0 0 12px;font-size:22px;font-weight:700;color:#000000;line-height:1.3;">
                                Welcome to Kova, {{ $user->name }}!
                            </h1>
                            <p style="margin:0 0 16px;font-size:14.5px;line-height:1.65;color:#555555;">
                                Great news — your seller application has been reviewed and <strong style="color:#029500;">approved</strong> by the Kova team. Your account has now been switched to a verified Seller account and your store is ready to go live.
                            </p>

                            <!-- Store Details Card -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fafafa;border:1px solid #ececec;border-radius:16px;margin:20px 0 24px;">
                                <tr>
                                    <td style="padding:18px 20px;">
                                        <p style="margin:0 0 8px;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;color:#8a8a8a;">
                                            Your Approved Store
                                        </p>
                                        <p style="margin:0 0 6px;font-size:17px;font-weight:700;color:#000000;">
                                            {{ $store->name }}
                                        </p>
                                        @if($store->address)
                                        <p style="margin:0 0 4px;font-size:13px;color:#666666;">
                                            {{ $store->address }}
                                        </p>
                                        @endif
                                        <p style="margin:8px 0 0;font-size:12.5px;color:#029500;font-weight:600;">
                                            Status: Approved &amp; Verified
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <!-- Primary CTA Button -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 16px;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $sellerDashboardUrl }}" target="_blank" rel="noopener noreferrer"
                                           style="display:inline-block;background-color:#ff6e20;color:#ffffff;font-size:14.5px;font-weight:700;text-decoration:none;padding:14px 32px;border-radius:999px;">
                                            Visit Your Store
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:18px 0 0;font-size:13px;line-height:1.6;color:#767676;text-align:center;">
                                From your Seller Dashboard you can add products, connect your Bakong Account ID for KHQR payments, customize your storefront, and manage orders.
                            </p>

                            <hr style="border:none;border-top:1px solid #ececec;margin:24px 0;">

                            <p style="margin:0;font-size:12px;line-height:1.6;color:#8a8a8a;">
                                If the button doesn&apos;t work, copy and paste this link into your browser:<br>
                                <a href="{{ $sellerDashboardUrl }}" style="color:#ff6e20;word-break:break-all;">{{ $sellerDashboardUrl }}</a>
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
