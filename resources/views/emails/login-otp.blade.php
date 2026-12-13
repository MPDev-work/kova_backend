@extends('emails.layouts.base')

@section('title', 'Your Kova Sign-In Code')

@section('preheader')
    Use verification code {{ $code }} to finish signing in to Kova. Expires in {{ $expiresMinutes }} minutes.
@endsection

@section('content')
    <p style="margin:0 0 18px;font-size:16px;line-height:1.55;color:#111111;">
        Hi {{ $user->name }},
    </p>

    <p style="margin:0 0 24px;font-size:15.5px;line-height:1.65;color:#1f2937;">
        Enter this verification code to finish signing in to your Kova account.
    </p>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 24px;">
        <tr>
            <td style="background-color:#f4f4f5;border-radius:14px;padding:18px 28px;text-align:center;">
                <span style="font-family:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,monospace;font-size:32px;font-weight:600;letter-spacing:8px;padding-left:8px;color:#111111;line-height:1.2;-webkit-user-select:all;user-select:all;display:inline-block;">{{ $code }}</span>
            </td>
        </tr>
    </table>

    <p style="margin:0;font-size:14px;line-height:1.65;color:#6b7280;">
        It expires in {{ $expiresMinutes }} minutes. Never share this code with anyone &mdash; if you didn&apos;t request to sign in, you can safely ignore this email.
    </p>
@endsection

@section('footer_note')
    You&apos;re receiving this email because a sign-in was requested for {{ $user->email }}.
@endsection
