<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class Authenticate
{
    public function handle(Request $r, Closure $next, string $mode)
    {
        $r->attributes->set('trace', Str::uuid()->toString());
        abort_if(strlen($r->getContent()) > 262144, 413);
        if ($mode === 'admin') {
            $hash = config('pcns.admin_hash');
            abort_unless(
                $hash && $r->bearerToken() && hash_equals($hash, hash('sha256', $r->bearerToken())),
                401,
            );
            $r->attributes->set('actor', 'super-admin');
        } else {
            $key = DB::table('application_credentials as k')
                ->join('applications as a', 'a.id', '=', 'k.application_id')
                ->where('k.key_id', $r->header('X-PCNS-Key-Id', ''))
                ->whereNull('k.revoked_at')
                ->where(fn ($q) => $q->whereNull('k.expires_at')->orWhere('k.expires_at', '>', now()))
                ->where('a.active', true)
                ->first(['a.*', 'k.secret', 'k.key_id']);
            abort_unless($key, 401);
            $secret = decrypt($key->secret);
            unset($key->secret);
            $r->attributes->set('client', $key);
            $r->attributes->set('actor', $key->key_id);
            if (in_array($mode, ['socket', 'inbox'])) {
                $this->identity($r, $key, $secret, $mode);
            } else {
                $ts = $r->header('X-PCNS-Timestamp', '');
                abort_unless(ctype_digit($ts) && abs(time() - (int) $ts) <= 300, 401);
                $body = $r->getContent();
                if ($mode === 'event') {
                    abort_unless($r->isMethod('post') && $r->isJson(), 415);
                } else {
                    $body = $r->method()."\n".$r->getRequestUri()."\n".$body;
                }
                $signed = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);
                abort_unless(hash_equals($signed, $r->header('X-PCNS-Signature', '')), 401);
            }
            $bucket = 'pcns:'.$key->id;
            if (RateLimiter::tooManyAttempts($bucket, $key->rate_limit)) {
                abort(429, 'Rate limited', ['Retry-After' => RateLimiter::availableIn($bucket)]);
            }
            RateLimiter::hit($bucket, 60);
        }
        $response = $next($r);
        $response->headers->set('X-Request-ID', $r->attributes->get('trace'));

        return $response;
    }

    private function identity(Request $r, object $app, string $secret, string $mode): void
    {
        $parts = explode('.', (string) $r->bearerToken());
        abort_unless(
            count($parts) === 2
                && hash_equals(hash_hmac('sha256', 'pcns.'.$parts[0], $secret), $parts[1]),
            401,
        );
        $c = json_decode(base64_decode(strtr($parts[0], '-_', '+'), true) ?: '', true);
        abort_unless(
            is_array($c)
                && ($c['aud'] ?? null) === $mode
                && ($c['app'] ?? null) === $app->code
                && is_int($c['iat'] ?? null)
                && is_int($c['exp'] ?? null)
                && $c['iat'] <= time()
                && $c['exp'] > time()
                && $c['exp'] - $c['iat'] <= 600
                && is_int($c['sub'] ?? null)
                && $c['sub'] > 0,
            401,
        );
        abort_unless(DB::table('global_users')->where('id', $c['sub'])->where('active', true)->exists(), 403);
        $r->attributes->set('uid', $c['sub']);
        $refs = $c['company_refs'] ?? [$c['company_ref'] ?? null];
        abort_unless(is_array($refs) && array_is_list($refs) && count($refs) > 0 && count($refs) <= 100, 401);
        foreach ($refs as $ref) {
            abort_unless(is_string($ref) && strlen($ref) <= 64, 401);
        }
        $companies = DB::table('application_company_mappings as m')
            ->join('global_companies as c', 'c.id', '=', 'm.company_id')
            ->where('m.application_id', $app->id)
            ->whereIn('m.local_company_id', $refs)
            ->where('c.active', true)
            ->pluck('c.id')
            ->all();
        abort_unless(count($companies) === count(array_unique($refs)), 403);
        $r->attributes->set('companies', $companies);
    }
}
