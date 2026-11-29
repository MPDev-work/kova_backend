<?php

namespace App\Mail;

use App\Models\StoreApplication;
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

    public function __construct(
        public User $user,
        public StoreApplication $application,
        public string $rejectionReason
    ) {
        $frontendUrl = rtrim((string) config('services.frontend.url', env('FRONTEND_URL', 'http://localhost:5173')), '/');
        $this->reapplyUrl = $frontendUrl.'/become-a-seller';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Update on your Kova store application \"{$this->application->store_name}\"",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.store-application-rejected',
        );
    }
}
