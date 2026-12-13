@extends('emails.layouts.base')

@section('title', 'Welcome to Kova Seller Center')

@section('preheader')
    Your store "{{ $store->name }}" is approved on Kova. Open your Seller Center to start selling.
@endsection

@section('content')
    <p style="margin:0 0 18px;font-size:16px;line-height:1.55;color:#111111;">
        Hi {{ $user->name }},
    </p>

    <p style="margin:0 0 20px;font-size:15.5px;line-height:1.65;color:#1f2937;">
        Congratulations &mdash; your store <strong style="font-weight:600;color:#111111;">{{ $store->name }}</strong> has been approved on Kova and is ready for customers.
    </p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e5e7eb;border-radius:14px;background-color:#ffffff;margin:0 0 22px;">
        <tr>
            <td style="padding:16px 20px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                    <tr>
                        <td width="44" valign="top" style="padding-right:14px;">
                            <div style="width:44px;height:44px;line-height:44px;text-align:center;border-radius:9999px;background-color:#fff4ed;color:#ff6e20;font-size:18px;font-weight:700;">
                                {{ strtoupper(mb_substr((string) $store->name, 0, 1)) ?: 'K' }}
                            </div>
                        </td>
                        <td valign="middle">
                            <p style="margin:0 0 2px;font-size:15.5px;font-weight:600;color:#111111;line-height:1.35;">
                                {{ $store->name }}
                            </p>
                            <p style="margin:0;font-size:13.5px;color:#059669;font-weight:500;line-height:1.45;">
                                Approved &middot; Active on Kova
                            </p>
                            @if($store->address)
                                <p style="margin:4px 0 0;font-size:13px;color:#6b7280;line-height:1.45;">
                                    {{ $store->address }}
                                </p>
                            @endif
                            <p style="margin:6px 0 0;font-size:13px;line-height:1.45;">
                                <a href="{{ $publicStoreUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;text-decoration:none;word-break:break-all;">{{ $publicStoreUrl }}</a>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 10px;font-size:14.5px;font-weight:600;color:#111111;line-height:1.5;">
        Next steps to start selling:
    </p>

    <ul style="margin:0 0 24px;padding-left:20px;font-size:14.5px;line-height:1.75;color:#374151;">
        <li>Upload your first products, pricing, and stock quantities</li>
        <li>Connect your Bakong Account ID to accept instant KHQR payments</li>
        <li>Customize your store logo, banner, and customer policies</li>
    </ul>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 24px;">
        <tr>
            <td>
                <a href="{{ $sellerDashboardUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block;background-color:#ff6e20;color:#ffffff;font-size:14.5px;font-weight:600;text-decoration:none;padding:13px 28px;border-radius:9999px;">
                    Open Seller Center
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 18px;font-size:14.5px;line-height:1.6;color:#1f2937;">
        Thanks,<br>
        The Kova Team
    </p>

    <p style="margin:0;font-size:12.5px;line-height:1.6;color:#9ca3af;">
        If the button doesn&apos;t work, open: <a href="{{ $sellerDashboardUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;text-decoration:none;word-break:break-all;">{{ $sellerDashboardUrl }}</a>
    </p>
@endsection

@section('footer_note')
    You&apos;re receiving this email because your Kova seller application for &ldquo;{{ $store->name }}&rdquo; was approved.
@endsection
