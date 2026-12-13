<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AccountVerificationCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $helpUrl = '';

    public string $securityUrl = '';

    public string $logoUrl = '';

    public function __construct(
        public User $user,
        public string $code,
        public string $subjectLine,
        public string $introText,
        public ?string $securityNote = null,
        public ?string $footerNote = null,
        public int $expiresMinutes = 10,
    ) {
        $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.frontend_url') ?: env('FRONTEND_URL', 'http://localhost:5173')), '/');
        $this->helpUrl = $frontendUrl.'/help';
        $this->securityUrl = $frontendUrl.'/account/security';
        $this->logoUrl = $frontendUrl.'/favicon.png';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.verification-code',
        );
    }
}
