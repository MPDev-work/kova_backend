<?php

namespace Tests\Feature;

use App\Mail\StoreApplicationRejectedMail;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StoreApplicationRejectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_rejection_deletes_records_sends_notification_and_email_and_allows_reapply(): void
    {
        Mail::fake();

        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $customerRole = Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
        Role::firstOrCreate(['slug' => 'store_owner'], ['name' => 'Store Owner']);

        $admin = User::factory()->create();
        $admin->roles()->attach($adminRole->id);

        $customer = User::factory()->create(['email' => 'applicant@example.com']);
        $customer->roles()->attach($customerRole->id);

        // 1. Customer submits store application
        Sanctum::actingAs($customer);
        $applyResp = $this->postJson('/api/v1/store-applications/apply', [
            'store_name' => 'Weyoung',
            'store_address' => 'Tonle Basak, Chamkar Mon, Phnom Penh',
            'phone' => '0987654321',
            'email' => 'weyoung@example.com',
        ])->assertStatus(201);

        $applicationId = $applyResp->json('data.id');

        // 2. Admin rejects the application
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/store-applications/{$applicationId}/reject", [
            'rejection_reason' => 'Incomplete business details.',
        ])->assertOk()->assertJsonPath('data.deleted', true);

        // No rejected store or application record remains in database
        $this->assertDatabaseMissing('store_applications', ['id' => $applicationId]);
        $this->assertDatabaseMissing('stores', ['user_id' => $customer->id]);
        $this->assertEquals(0, Store::withTrashed()->where('user_id', $customer->id)->count());

        // In-app notification created
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'type' => 'store_rejected',
            'action_url' => '/become-a-seller',
        ]);

        // Rejection email sent with store name and reason
        Mail::assertSent(StoreApplicationRejectedMail::class, function (StoreApplicationRejectedMail $mail) use ($customer) {
            return $mail->hasTo($customer->email)
                && $mail->hasCc('weyoung@example.com')
                && $mail->storeName === 'Weyoung'
                && $mail->rejectionReason === 'Incomplete business details.';
        });

        // 3. Customer can immediately submit a fresh store application
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/store-applications/apply', [
            'store_name' => 'Weyoung Updated',
            'store_address' => 'Tonle Basak, Chamkar Mon, Phnom Penh',
            'phone' => '0987654321',
            'email' => 'weyoung@example.com',
        ])->assertStatus(201);

        $this->assertEquals(1, StoreApplication::where('user_id', $customer->id)->count());
        $this->assertEquals(1, Store::where('user_id', $customer->id)->count());
    }
}
