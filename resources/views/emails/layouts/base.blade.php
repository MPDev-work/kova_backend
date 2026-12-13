@php
    $localFavicon = public_path('favicon.png');
    $embeddedLogo =
        isset($message) && method_exists($message, 'embed') && is_file($localFavicon)
            ? $message->embed($localFavicon)
            : null;
    $fallbackBaseUrl = rtrim(
        (string) (config('services.frontend.url') ?: config('app.frontend_url') ?: env('FRONTEND_URL', 'http://localhost:5173')),
        '/'
    );
    $brandLogoSrc = $embeddedLogo ?: ($logoUrl ?? $fallbackBaseUrl.'/favicon.png');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>@yield('title', 'Kova Marketplace')</title>
</head>
<body style="margin:0;padding:0;background-color:#ffffff;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Helvetica,Arial,sans-serif;color:#111111;-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale;">
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        @yield('preheader')
    </div>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#ffffff;">
        <tr>
            <td align="center" style="padding:40px 24px 36px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px;background-color:#ffffff;text-align:left;">
                    <tr>
                        <td style="padding:0 0 28px;">
                            <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td valign="middle" style="padding-right:10px;">
                                        <img src="{{ $brandLogoSrc }}" width="30" height="30" alt="Kova Marketplace" style="display:block;width:30px;height:30px;border-radius:7px;" />
                                    </td>
                                    <td valign="middle" style="font-size:19px;line-height:1;letter-spacing:-0.03em;">
                                        <span style="font-weight:700;color:#111111;">Kova</span> <span style="font-weight:500;color:#8e8e93;">Marketplace</span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:0;">
                            @yield('content')
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:32px 0 0;">
                            @hasSection('footer_note')
                                <p style="margin:0 0 10px;font-size:13.5px;line-height:1.6;color:#6b7280;">
                                    @yield('footer_note')
                                </p>
                            @endif

                            @if(!empty($helpUrl))
                                <p style="margin:0 0 10px;font-size:13.5px;line-height:1.6;color:#6b7280;">
                                    Questions? Visit the <a href="{{ $helpUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;text-decoration:none;font-weight:500;">Kova Help Center</a>.
                                </p>
                            @endif

                            <p style="margin:0;font-size:12px;line-height:1.5;color:#9ca3af;">
                                &copy; {{ date('Y') }} Kova Marketplace
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
