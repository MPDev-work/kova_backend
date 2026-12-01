<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>Welcome to Kova Seller Center</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f5f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111111;-webkit-font-smoothing:antialiased;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        Your store "{{ $store->name }}" is approved on Kova. Open your Seller Center to add products and start selling.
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
                                        <span style="display:inline-block;background-color:#eaf7ec;border:1px solid #cbead0;color:#028a0f;font-size:11px;font-weight:700;letter-spacing:0.4px;text-transform:uppercase;padding:5px 12px;border-radius:999px;">
                                            Store Approved
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:32px 32px 28px;">
                            <h1 style="margin:0 0 10px;font-size:23px;font-weight:700;letter-spacing:-0.02em;color:#111111;line-height:1.3;">
                                Welcome to Kova Seller Center, {{ $user->name }}!
                            </h1>
                            <p style="margin:0 0 22px;font-size:14.5px;line-height:1.65;color:#555555;">
                                Congratulations — your application for <strong style="color:#111111;">{{ $store->name }}</strong> has been approved. Your account is now active in Seller Center and ready for customers.
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fafafa;border:1px solid #eaeaea;border-radius:16px;margin:0 0 22px;">
                                <tr>
                                    <td style="padding:18px 20px;">
                                        <p style="margin:0 0 12px;font-size:11px;font-weight:700;letter-spacing:0.7px;text-transform:uppercase;color:#8a8a8a;">
                                            Store Summary
                                        </p>
                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                            <tr>
                                                <td style="padding:5px 0;font-size:13px;color:#767676;width:110px;">Store Name</td>
                                                <td style="padding:5px 0;font-size:13.5px;font-weight:700;color:#111111;">{{ $store->name }}</td>
                                            </tr>
                                            @if($store->address)
                                            <tr>
                                                <td style="padding:5px 0;font-size:13px;color:#767676;vertical-align:top;">Location</td>
                                                <td style="padding:5px 0;font-size:13px;color:#333333;">{{ $store->address }}</td>
                                            </tr>
                                            @endif
                                            <tr>
                                                <td style="padding:5px 0;font-size:13px;color:#767676;">Status</td>
                                                <td style="padding:5px 0;font-size:13px;font-weight:700;color:#028a0f;">Approved &amp; Active</td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0;font-size:13px;color:#767676;vertical-align:top;">Storefront</td>
                                                <td style="padding:5px 0;font-size:13px;">
                                                    <a href="{{ $publicStoreUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;text-decoration:none;word-break:break-all;">{{ $publicStoreUrl }}</a>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:0 0 10px;font-size:12px;font-weight:700;letter-spacing:0.5px;text-transform:uppercase;color:#8a8a8a;">
                                Recommended Next Steps
                            </p>
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #eaeaea;border-radius:16px;margin:0 0 26px;">
                                <tr>
                                    <td style="padding:12px 18px;border-bottom:1px solid #f2f2f2;font-size:13.5px;color:#333333;">
                                        <span style="display:inline-block;width:20px;height:20px;line-height:20px;text-align:center;border-radius:999px;background-color:#fff4ed;color:#ff6e20;font-size:11px;font-weight:700;margin-right:8px;">1</span>
                                        Upload your first products, pricing, and stock quantities
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:12px 18px;border-bottom:1px solid #f2f2f2;font-size:13.5px;color:#333333;">
                                        <span style="display:inline-block;width:20px;height:20px;line-height:20px;text-align:center;border-radius:999px;background-color:#fff4ed;color:#ff6e20;font-size:11px;font-weight:700;margin-right:8px;">2</span>
                                        Connect your Bakong Account ID to accept instant KHQR payments
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:12px 18px;font-size:13.5px;color:#333333;">
                                        <span style="display:inline-block;width:20px;height:20px;line-height:20px;text-align:center;border-radius:999px;background-color:#fff4ed;color:#ff6e20;font-size:11px;font-weight:700;margin-right:8px;">3</span>
                                        Customize your store logo, banner, and customer policies
                                    </td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 20px;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $sellerDashboardUrl }}" target="_blank" rel="noopener noreferrer"
                                           style="display:inline-block;background-color:#ff6e20;color:#ffffff;font-size:14.5px;font-weight:700;text-decoration:none;padding:14px 32px;border-radius:999px;">
                                            Open Seller Center
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <hr style="border:none;border-top:1px solid #f0f0f0;margin:24px 0 18px;">

                            <p style="margin:0;font-size:12px;line-height:1.6;color:#8a8a8a;">
                                If the button doesn&apos;t work, copy and paste this link into your browser:<br>
                                <a href="{{ $sellerDashboardUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;word-break:break-all;">{{ $sellerDashboardUrl }}</a>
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
