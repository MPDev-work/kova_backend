@extends('emails.layouts.base')

@section('title', 'Kova Seller Application Update')

@section('preheader')
    An update regarding your Kova seller application for "{{ $storeName }}" — review the feedback and reapply anytime.
@endsection

@section('content')
    <p style="margin:0 0 18px;font-size:16px;line-height:1.55;color:#111111;">
        Hi {{ $user->name }},
    </p>

    <p style="margin:0 0 20px;font-size:15.5px;line-height:1.65;color:#1f2937;">
        Thank you for applying to open <strong style="font-weight:600;color:#111111;">{{ $storeName }}</strong> on Kova. After reviewing your submission, we weren&apos;t able to approve it just yet.
    </p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e5e7eb;border-radius:14px;background-color:#ffffff;margin:0 0 20px;">
        <tr>
            <td style="padding:16px 20px;">
                <p style="margin:0 0 6px;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#dc2626;">
                    Reviewer feedback
                </p>
                <p style="margin:0;font-size:14.5px;line-height:1.6;color:#111111;">
                    {{ $rejectionReason }}
                </p>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 24px;font-size:14.5px;line-height:1.65;color:#4b5563;">
        Update your details based on the note above and submit a new application anytime.
    </p>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 24px;">
        <tr>
            <td>
                <a href="{{ $reapplyUrl }}" target="_blank" rel="noopener noreferrer" style="display:inline-block;background-color:#111111;color:#ffffff;font-size:14.5px;font-weight:600;text-decoration:none;padding:13px 28px;border-radius:9999px;">
                    Update &amp; Reapply
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 18px;font-size:14.5px;line-height:1.6;color:#1f2937;">
        Thanks,<br>
        The Kova Team
    </p>

    <p style="margin:0;font-size:12.5px;line-height:1.6;color:#9ca3af;">
        If the button doesn&apos;t work, open: <a href="{{ $reapplyUrl }}" target="_blank" rel="noopener noreferrer" style="color:#ff6e20;text-decoration:none;word-break:break-all;">{{ $reapplyUrl }}</a>
    </p>
@endsection

@section('footer_note')
    You&apos;re receiving this email regarding your Kova seller application for &ldquo;{{ $storeName }}&rdquo;.
@endsection
