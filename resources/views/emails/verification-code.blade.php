@extends('emails.layouts.base')

@section('title', $subjectLine)

@section('preheader')
    Use code {{ $code }} to verify your Kova request. Expires in {{ $expiresMinutes }} minutes.
@endsection

@section('content')
    <p style="margin:0 0 18px;font-size:16px;line-height:1.55;color:#111111;">
        Hi {{ $user->name }},
    </p>

    <p style="margin:0 0 24px;font-size:15.5px;line-height:1.65;color:#1f2937;">
        {{ $introText }}
    </p>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 24px;">
        <tr>
            <td style="background-color:#f4f4f5;border-radius:14px;padding:18px 28px;text-align:center;">
                <span style="font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,monospace;font-size:32px;font-weight:600;letter-spacing:8px;padding-left:8px;color:#111111;line-height:1.2;-webkit-user-select:all;user-select:all;display:inline-block;">{{ $code }}</span>
            </td>
        </tr>
    </table>

    <p style="margin:0;font-size:14px;line-height:1.65;color:#6b7280;">
        It expires in {{ $expiresMinutes }} minutes. {{ $securityNote ?: "If you didn't request this email, you can safely ignore it." }}@if(!empty($securityUrl) && $securityNote && str_contains(strtolower($securityNote), 'secure'))
            <a href="{{ $securityUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;text-decoration:none;font-weight:500;">Review your account security</a>.
        @endif
    </p>
@endsection

@section('footer_note')
    {{ $footerNote ?: "You're receiving this email because a verification code was requested for your Kova account." }}
@endsection
