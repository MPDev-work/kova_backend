<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Cloudinary\MediaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PurgeScheduledUserDeletions extends Command
{
    protected $signature = 'users:purge-scheduled-deletions';

    protected $description = 'Permanently delete user accounts whose 30-day scheduled deletion grace period has elapsed without logging back in.';

    public function handle(MediaService $mediaService): int
    {
        $expiredUsers = User::withTrashed()
            ->where('status', 'pending_deletion')
            ->whereNotNull('deletion_scheduled_at')
            ->where('deletion_scheduled_at', '<=', now())
            ->get();

        $purged = 0;

        foreach ($expiredUsers as $user) {
            try {
                $avatar = $user->avatar;
                $userId = $user->id;

                DB::transaction(function () use ($user) {
                    $user->tokens()->delete();
                    DB::table('login_challenges')->where('user_id', $user->id)->delete();
                    DB::table('user_verification_codes')->where('user_id', $user->id)->delete();
                    $user->forceDelete();
                });

                if ($avatar) {
                    $mediaService->deleteByUrlOrMedia($avatar);
                }

                Log::info("Permanently purged scheduled-deletion user #{$userId}.");
                $purged++;
            } catch (\Throwable $e) {
                Log::warning("Failed to purge scheduled-deletion user #{$user->id}: ".$e->getMessage());
            }
        }

        $this->info("Purged {$purged} expired account(s).");

        return self::SUCCESS;
    }
}
