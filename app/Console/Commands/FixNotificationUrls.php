<?php

namespace App\Console\Commands;

use App\Models\LocationPendingJoin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixNotificationUrls extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:fix-urls';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix missing URLs in existing notifications';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Fixing notification URLs...');

        // Fix LocationMemberInvitationNotification notifications
        $this->fixLocationInvitationNotifications();

        $this->info('Done!');

        return Command::SUCCESS;
    }

    /**
     * Fix location member invitation notifications.
     */
    protected function fixLocationInvitationNotifications(): void
    {
        $notifications = DB::table('notifications')
            ->whereJsonContains('data->type', 'member_invitation')
            ->get();

        $fixed = 0;
        $skipped = 0;

        foreach ($notifications as $notification) {
            $data = json_decode($notification->data, true);

            // Skip if URL already exists
            if (isset($data['url']) && !empty($data['url'])) {
                $skipped++;
                continue;
            }

            // Try to find the invitation and generate the URL
            if (isset($data['invitation_id'])) {
                $invitation = LocationPendingJoin::find($data['invitation_id']);

                if ($invitation) {
                    $data['url'] = $invitation->getInvitationUrl();

                    DB::table('notifications')
                        ->where('id', $notification->id)
                        ->update(['data' => json_encode($data)]);

                    $fixed++;
                    $this->line("Fixed notification {$notification->id}");
                } else {
                    $this->warn("Could not find invitation {$data['invitation_id']} for notification {$notification->id}");
                }
            } else {
                $this->warn("Notification {$notification->id} does not have invitation_id");
            }
        }

        $this->info("Fixed {$fixed} location invitation notifications, skipped {$skipped}");
    }
}

