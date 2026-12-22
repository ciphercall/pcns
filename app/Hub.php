<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Hub
{
    public static function audit(string $action, string $entity, array $diff = []): void
    {
        DB::table('notification_audit_logs')->insert([
            'actor' => request()->attributes->get('actor', 'system'),
            'action' => $action,
            'entity' => $entity,
            'diff' => json_encode($diff, JSON_THROW_ON_ERROR),
            'request_id' => request()->attributes->get('trace') ?? Str::uuid()->toString(),
            'created_at' => now(),
        ]);
    }

    public static function company(int $app, string $local): int
    {
        $id = DB::table('application_company_mappings as m')
            ->join('global_companies as c', 'c.id', '=', 'm.company_id')
            ->where('m.application_id', $app)
            ->where('m.local_company_id', $local)
            ->where('c.active', true)
            ->value('c.id');
        abort_unless($id, 403, 'Company outside application scope.');

        return $id;
    }

    public static function key(int $app, ?string $expires = null): array
    {
        $secret = bin2hex(random_bytes(32));
        $key_id = Str::uuid()->toString();
        DB::table('application_credentials')->insert([
            'application_id' => $app,
            'key_id' => $key_id,
            'secret' => encrypt($secret),
            'expires_at' => $expires,
            'created_at' => now(),
        ]);
        self::audit('credential.issued', $key_id, ['app' => $app]);

        return compact('key_id', 'secret');
    }
}
