<?php

namespace App\Mail;

use App\Models\Store;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class StoreApprovedWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $sellerDashboardUrl;

    public string $publicStoreUrl;

    public string $helpUrl = '';

    public string $logoUrl = '';

    public function __construct(
        public User $user,
        public Store $store
    ) {
        $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.frontend_url') ?: env('FRONTEND_URL', 'http://localhost:5173')), '/');
        $this->sellerDashboardUrl = $frontendUrl.'/seller';
        $this->publicStoreUrl = $frontendUrl.'/store/'.$store->slug;
        $this->helpUrl = $frontendUrl.'/help';
        $this->logoUrl = $frontendUrl.'/favicon.png';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Welcome to Kova! Your store \"{$this->store->name}\" is now approved",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.store-approved-welcome',
        );
    }
}
