<?php

namespace App\Jobs;

use App\Hub;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $id) {}

    public static function enqueue(int $id, string $priority): void
    {
        try {
            Bus::dispatch((new self($id))->onQueue($priority === 'critical' ? 'critical' : 'notifications'));
        } catch (Throwable) {
            Log::warning('PCNS queue unavailable', ['event' => $id]);
        }
    }

    public function handle(): void
    {
        DB::transaction(function () {
            $e = DB::table('notification_events')
                ->where('id', $this->id)
                ->whereIn('state', ['pending', 'retry'])
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->lockForUpdate()
                ->first();
            if (! $e) {
                return;
            }
            $attempt = $e->attempts + 1;
            $error = null;
            $next = null;
            try {
                DB::transaction(fn () => $this->fanOut($e));
                $state = 'processed';
            } catch (Throwable $ex) {
                $error = class_basename($ex);
                $state = $attempt >= 6 ? 'failed' : 'retry';
                if ($state === 'retry') {
                    $next = now()->addSeconds([30, 120, 300, 900, 3600][$attempt - 1] + random_int(0, 10));
                }
                Log::warning('PCNS processing failed', [
                    'request_id' => $e->request_id,
                    'error' => $error,
                    'attempt' => $attempt,
                ]);
            }
            DB::table('notification_events')->where('id', $e->id)->update([
                'attempts' => $attempt,
                'state' => $state,
                'last_error' => $error,
                'next_attempt_at' => $next,
            ]);
            DB::table('event_processing_attempts')->insert([
                'event_id' => $e->id,
                'attempt_no' => $attempt,
                'outcome' => $state,
                'error_code' => $error,
                'request_id' => $e->request_id,
                'created_at' => now(),
            ]);
            if ($state === 'failed') {
                Hub::audit('event.failed', $e->event_uuid);
            }
        });
    }

    private function fanOut(object $e): void
    {
        $data = json_decode($e->payload_json, true, 512, JSON_THROW_ON_ERROR);
        $n = $data['notification'];
        $users = DB::table('global_users')
            ->where('active', true)
            ->whereIn('id', array_column($data['recipients'], 'user_id'));
        if ($n['priority'] !== 'critical') {
            $users->whereNotIn(
                'id',
                DB::table('notification_preferences')
                    ->select('user_id')
                    ->where([
                        'event_type_id' => $e->event_type_id,
                        'channel' => 'inbox',
                        'enabled' => false,
                    ]),
            );
        }
        foreach ($users->pluck('id') as $user) {
            $identity = ['event_id' => $e->id, 'user_id' => $user];
            DB::table('notifications')->insertOrIgnore($identity + [
                'company_id' => $e->company_id,
                'title' => json_encode($n['title']),
                'body' => json_encode($n['body']),
                'priority' => $n['priority'],
                'route_key' => $data['link']['route_key'],
                'record_id' => $data['link']['record_id'],
                'created_at' => now(),
            ]);
            $id = DB::table('notifications')->where($identity)->value('id');
            DB::table('notification_deliveries')->insertOrIgnore([
                'notification_id' => $id,
                'channel' => 'inbox',
                'status' => 'sent',
                'sent_at' => now(),
                'attempts' => 1,
            ]);
            if (config('pcns.reverb.secret')) {
                DB::table('notification_deliveries')->insertOrIgnore([
                    'notification_id' => $id,
                    'channel' => 'reverb',
                    'status' => 'pending',
                ]);
            }
        }
    }
}
