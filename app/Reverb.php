<?php

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class Reverb
{
    public function authorize(Request $r)
    {
        $v = $r->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/D'],
            'channel_name' => 'required|string',
        ]);
        $app = $r->attributes->get('client');
        abort_unless(in_array($r->header('Origin'), json_decode($app->allowed_origins, true), true), 403);
        abort_unless($v['channel_name'] === 'private-user.'.$r->attributes->get('uid'), 403);
        $c = config('pcns.reverb');
        abort_unless($c['secret'] && $c['key'], 503);

        return ['auth' => $c['key'].':'.hash_hmac(
            'sha256',
            $v['socket_id'].':'.$v['channel_name'],
            $c['secret'],
        )];
    }

    public function flush(): void
    {
        $c = config('pcns.reverb');
        if (! $c['secret'] || ! $c['key'] || ! $c['id']) {
            return;
        }
        $due = DB::table('notification_deliveries')
            ->where('channel', 'reverb')
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
        foreach ((clone $due)->orderBy('id')->limit(100)->get() as $d) {
            if (! (clone $due)->where('id', $d->id)->update(['next_attempt_at' => now()->addSeconds(30)])) {
                continue;
            }
            $uid = DB::table('notifications')->where('id', $d->notification_id)->value('user_id');
            $body = json_encode([
                'name' => 'inbox.changed',
                'channels' => ['private-user.'.$uid],
                'data' => '{}',
            ]);
            $path = '/apps/'.$c['id'].'/events';
            $query = http_build_query([
                'auth_key' => $c['key'],
                'auth_timestamp' => time(),
                'auth_version' => '1.0',
                'body_md5' => md5($body),
            ]);
            $sig = hash_hmac('sha256', "POST\n$path\n$query", $c['secret']);
            $ok = false;
            $delay = 0;
            try {
                $response = Http::withoutRedirecting()
                    ->timeout(3)
                    ->withBody($body, 'application/json')
                    ->post(rtrim($c['url'], '/').$path.'?'.$query.'&auth_signature='.$sig);
                $ok = $response->successful();
                $delay = (int) $response->header('Retry-After');
            } catch (Throwable) {
            }
            $attempt = $d->attempts + 1;
            $nextAttemptAt = $ok
                ? null
                : now()->addSeconds(
                    max(
                        min($delay, 86400),
                        [30, 120, 300, 900, 3600, 3600][$attempt - 1] + random_int(0, 10),
                    ),
                );

            DB::table('notification_deliveries')->where('id', $d->id)->update([
                'attempts' => $attempt,
                'status' => $ok ? 'sent' : ($attempt >= 6 ? 'failed' : 'pending'),
                'last_error' => $ok ? null : 'signal_failed',
                'sent_at' => $ok ? now() : null,
                'next_attempt_at' => $nextAttemptAt,
            ]);
        }
    }
}
