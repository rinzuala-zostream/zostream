<?php

namespace App\Console\Commands;

use App\Http\Controllers\WhatsAppController;
use App\Models\New\Subscription;
use App\Models\UserModel;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class SubscriptionMaintenance extends Command
{
    private const REMINDER_DAYS_LEFT = [2, 0];

    protected $signature = 'app:subscription-maintenance
                            {--deactivate=1 : Whether to deactivate expired subscriptions}
                            {--reminder-days=2 : Send reminders for subscriptions expiring within this many days}
                            {--send-reminders=0 : Whether to send WhatsApp reminders to users}';

    protected $description = 'Deactivate expired subscriptions and send WhatsApp reminders.';

    public function __construct(
        protected WhatsAppController $whatsAppController
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $deactivate = filter_var((string) $this->option('deactivate'), FILTER_VALIDATE_BOOLEAN);
        $sendReminders = filter_var((string) $this->option('send-reminders'), FILTER_VALIDATE_BOOLEAN);
        $reminderDays = max((int) $this->option('reminder-days'), 1);

        if ($deactivate) {
            $this->deactivateExpiredSubscriptions();
        }

        if ($sendReminders) {
            $this->processExpiringSubscriptions($reminderDays);
        }

        return self::SUCCESS;
    }

    protected function deactivateExpiredSubscriptions(): void
    {
        $expiredIds = Subscription::query()
            ->where('is_active', true)
            ->expired()
            ->pluck('id');

        if ($expiredIds->isEmpty()) {
            $this->info('No expired subscriptions to deactivate.');

            return;
        }

        foreach ($expiredIds as $id) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
                $userId = Subscription::whereKey($id)->value('user_id');
                if (!$userId) return;
                app(\App\Services\SubscriptionLifecycleService::class)->lockAccount((string) $userId);
                Subscription::whereKey($id)->expired()->update(['is_active' => false]);
            }, 3);
        }

        $this->info("Deactivated {$expiredIds->count()} expired subscriptions.");
    }

    protected function processExpiringSubscriptions(int $reminderDays): void
    {
        $cutoff = now()->copy()->addDays($reminderDays)->endOfDay();

        $subscriptions = Subscription::with('plan')
            ->currentlyActive()
            ->whereHas('plan', fn ($query) => $query->where('is_active', true))
            ->where('end_at', '<=', $cutoff)
            ->orderBy('end_at')
            ->get();

        if ($subscriptions->isEmpty()) {
            $this->info("No active subscriptions expiring within {$reminderDays} day(s).");

            return;
        }

        foreach ($subscriptions as $subscription) {
            $daysLeft = (int) max(
                Carbon::now()->startOfDay()
                    ->diffInDays($subscription->end_at->copy()->startOfDay(), false),
                0
            );

            if (! in_array($daysLeft, self::REMINDER_DAYS_LEFT, true)) {
                $this->line("Skipped reminder for subscription #{$subscription->id}: {$daysLeft} day(s) left.");

                continue;
            }

            if ($subscription->whatsapp_reminder_sent_for?->isSameDay($subscription->end_at)
                && $subscription->whatsapp_reminder_days_left === $daysLeft) {
                $this->line("Skipped reminder for subscription #{$subscription->id}: already sent for {$daysLeft} day(s) left.");

                continue;
            }

            $this->sendReminderNotification($subscription, $daysLeft);
        }
    }

    protected function sendReminderNotification(Subscription $subscription, int $daysLeft): void
    {
        $user = UserModel::query()
            ->where('uid', $subscription->user_id)
            ->first();

        if (! $user) {
            $this->warn("Skipped reminder for subscription #{$subscription->id}: user phone not found.");

            return;
        }

        $phone = $this->resolvePhone($user);

        if ($phone === '') {
            $this->warn("Skipped reminder for subscription #{$subscription->id}: user phone not found.");

            return;
        }

        $name = $user->name ?? 'Zo Stream User';
        $planName = $subscription->plan?->name ?? 'subscription';
        $device_type = $subscription->plan?->device_type ?? 'unknown device';
        $daysText = $daysLeft <= 0 ? 'today' : "{$daysLeft} day(s)";

        try {
            $response = $this->whatsAppController->send(new Request([
                'to' => $phone,
                'type' => 'template',
                'template_name' => 'zostream_sub_reminder',
                'template_params' => [
                    $name,
                    $planName,
                    $device_type,
                    $daysText,
                ],
                'language' => 'en',
            ]));

            if ($response->getStatusCode() >= 400) {
                $payload = $response->getData(true);
                $error = is_array($payload)
                    ? ($payload['message'] ?? json_encode($payload))
                    : 'Unknown error';

                $this->warn("Reminder failed for subscription #{$subscription->id}: {$error}");

                Log::warning('Subscription reminder failed', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'phone' => $phone,
                    'error' => $error,
                ]);

                return;
            }

            $subscription->forceFill([
                'whatsapp_reminder_sent_for' => $subscription->end_at->toDateString(),
                'whatsapp_reminder_days_left' => $daysLeft,
            ])->save();

            app(\App\Services\Engagement\ExistingPushActivity::class)->record(userId: (string) $subscription->user_id);

            $this->info("Reminder sent for subscription #{$subscription->id}.");
        } catch (\Throwable $e) {
            $this->warn("Reminder failed for subscription #{$subscription->id}: {$e->getMessage()}");

            Log::error('Subscription reminder exception', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function resolvePhone(UserModel $user): string
    {
        $phone = $this->normalizePhone((string) $user->auth_phone);
        $countryCode = $this->normalizePhone((string) $user->country_code);

        if ($phone === '') {
            return '';
        }

        if ($countryCode === '') {
            return $phone;
        }

        $hasCountryCode = str_starts_with($phone, $countryCode) && strlen($phone) > 10;

        return $hasCountryCode ? $phone : $countryCode.$phone;
    }

    protected function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', trim($phone));
    }
}
