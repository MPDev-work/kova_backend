<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StoreApplicationRejectedMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $reapplyUrl;

    public string $helpUrl = '';

    public string $logoUrl = '';

    public function __construct(
        public User $user,
        public string $storeName,
        public string $rejectionReason
    ) {
        $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.frontend_url') ?: env('FRONTEND_URL', 'http://localhost:5173')), '/');
        $this->reapplyUrl = $frontendUrl.'/become-a-seller';
        $this->helpUrl = $frontendUrl.'/help';
        $this->logoUrl = $frontendUrl.'/favicon.png';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Update on your Kova store application \"{$this->storeName}\"",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.store-application-rejected',
        );
    }
}
