<?php

namespace Tests\Feature;

use App\Mail\AccountVerificationCodeMail;
use App\Mail\LoginVerificationCodeMail;
use App\Mail\StoreApplicationRejectedMail;
use App\Mail\StoreApprovedWelcomeMail;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_verification_code_mail_renders_clean_minimal_template(): void
    {
        $user = User::factory()->make([
            'name' => 'Sok Dara',
            'email' => 'dara@example.com',
        ]);

        $mail = new LoginVerificationCodeMail($user, '482913', 10);
        $html = $mail->render();

        $this->assertStringContainsString('Kova', $html);
        $this->assertStringContainsString('Marketplace', $html);
        $this->assertStringContainsString('alt="Kova Marketplace"', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Hi Sok Dara,', $html);
        $this->assertStringContainsString('482913', $html);
        $this->assertStringContainsString('10 minutes', $html);
        $this->assertStringContainsString('Kova Help Center', $html);
    }

    public function test_account_verification_code_mail_renders_custom_copy_and_security_link(): void
    {
        $user = User::factory()->make([
            'name' => 'Bopha',
            'email' => 'bopha@example.com',
        ]);

        $mail = new AccountVerificationCodeMail(
            user: $user,
            code: '739104',
            subjectLine: 'Confirm your Kova email address change',
            introText: 'Enter this code to confirm changing your email address.',
            securityNote: 'If you did not request this change, please secure your account immediately.',
            footerNote: "You're receiving this email because a contact email update was requested.",
            expiresMinutes: 10,
        );
        $html = $mail->render();

        $this->assertStringContainsString('Kova', $html);
        $this->assertStringContainsString('Marketplace', $html);
        $this->assertStringContainsString('alt="Kova Marketplace"', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Hi Bopha,', $html);
        $this->assertStringContainsString('739104', $html);
        $this->assertStringContainsString('Review your account security', $html);
        $this->assertStringContainsString('Kova Help Center', $html);
    }

    public function test_store_approved_welcome_mail_renders_store_card_and_cta(): void
    {
        $user = User::factory()->make([
            'name' => 'Vanna',
            'email' => 'vanna@example.com',
        ]);

        $store = new Store([
            'name' => 'Phnom Penh Sneakers',
            'slug' => 'phnom-penh-sneakers',
            'address' => 'Street 271, Phnom Penh',
        ]);

        $mail = new StoreApprovedWelcomeMail($user, $store);
        $html = $mail->render();

        $this->assertStringContainsString('Kova', $html);
        $this->assertStringContainsString('Marketplace', $html);
        $this->assertStringContainsString('alt="Kova Marketplace"', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Hi Vanna,', $html);
        $this->assertStringContainsString('Phnom Penh Sneakers', $html);
        $this->assertStringContainsString('Street 271, Phnom Penh', $html);
        $this->assertStringContainsString('Open Seller Center', $html);
        $this->assertStringContainsString('Kova Help Center', $html);
    }

    public function test_store_application_rejected_mail_renders_feedback_card_and_cta(): void
    {
        $user = User::factory()->make([
            'name' => 'Rithy',
            'email' => 'rithy@example.com',
        ]);

        $mail = new StoreApplicationRejectedMail(
            $user,
            'Kova Apparel',
            'Please upload a clearer business verification photo.'
        );
        $html = $mail->render();

        $this->assertStringContainsString('Kova', $html);
        $this->assertStringContainsString('Marketplace', $html);
        $this->assertStringContainsString('alt="Kova Marketplace"', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Hi Rithy,', $html);
        $this->assertStringContainsString('Kova Apparel', $html);
        $this->assertStringContainsString('Please upload a clearer business verification photo.', $html);
        $this->assertStringContainsString('Update &amp; Reapply', $html);
        $this->assertStringContainsString('Kova Help Center', $html);
    }

    public function test_user_controller_sends_styled_mailable_for_email_verification_code(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'verifyme@example.com',
            'email_verified_at' => null,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/users/verify/send', [
            'channel' => 'email',
        ])->assertOk();

        Mail::assertSent(AccountVerificationCodeMail::class, function (AccountVerificationCodeMail $mail) use ($user) {
            return $mail->hasTo($user->email)
                && strlen($mail->code) === 6
                && $mail->subjectLine === 'Your Kova email verification code';
        });
    }
}
