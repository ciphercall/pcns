<?php

namespace App\Http;

use App\Hub;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Registry
{
    public function sync(Request $r, string $app)
    {
        $client = $r->attributes->get('client');
        abort_unless($client->code === $app, 403);
        abort_unless($r->isJson(), 415);
        $v = validator($r->json()->all(), [
            'routes' => 'required|array|list|max:200',
            'routes.*' => 'array:route_key,url_pattern,label,active',
            'routes.*.route_key' => [
                'required',
                'distinct',
                'string',
                'max:160',
                'regex:/^'.preg_quote($app, '/').'\.[a-z0-9_.-]+$/D',
            ],
            'routes.*.label' => 'required|string|max:150',
            'routes.*.active' => 'sometimes|boolean',
            'routes.*.url_pattern' => [
                'required',
                'string',
                'max:255',
                'regex:#^/(?:[A-Za-z0-9_-]+/)*\{id\}(?:/[A-Za-z0-9_-]+)*$#D',
            ],
        ])->validate();
        DB::transaction(function () use ($v, $client) {
            foreach ($v['routes'] as $route) {
                DB::table('application_routes')->updateOrInsert(
                    ['application_id' => $client->id, 'route_key' => $route['route_key']],
                    $route + ['active' => true],
                );
                Hub::audit('route.synced', $route['route_key'], ['pattern' => $route['url_pattern']]);
            }
        });

        return ['success' => true];
    }

    public function applications()
    {
        return ['data' => DB::table('applications')->orderBy('id')->paginate(50)];
    }

    public function syncSchema(Request $r, string $app)
    {
        $client = $r->attributes->get('client');
        abort_unless($client->code === $app, 403);
        abort_unless($r->isJson(), 415);
        $key = preg_quote($app, '/');
        $routeKey = ['required', 'string', 'max:160', 'regex:/^'.$key.'\.[a-z0-9_.-]+$/D'];
        $v = validator($r->json()->all(), [
            'routes' => 'sometimes|array|list|max:200',
            'routes.*' => 'array:route_key,url_pattern,label,active',
            'routes.*.route_key' => array_merge(['distinct'], $routeKey),
            'routes.*.label' => 'required|string|max:150',
            'routes.*.active' => 'sometimes|boolean',
            'routes.*.url_pattern' => [
                'required',
                'string',
                'max:255',
                'regex:#^/(?:[A-Za-z0-9_-]+/)*\{id\}(?:/[A-Za-z0-9_-]+)*$#D',
            ],
            'event_types' => 'sometimes|array|list|max:500',
            'event_types.*' => 'array:event_key,schema_version,record_type,route_key,default_priority,mandatory',
            'event_types.*.event_key' => $routeKey,
            'event_types.*.schema_version' => 'required|integer|min:1|max:32767',
            'event_types.*.record_type' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
            'event_types.*.route_key' => $routeKey,
            'event_types.*.default_priority' => 'required|in:critical,high,normal,low',
            'event_types.*.mandatory' => 'sometimes|boolean',
        ])->validate();
        $routes = $v['routes'] ?? [];
        $types = $v['event_types'] ?? [];
        DB::transaction(function () use ($client, $routes, $types) {
            foreach ($routes as $route) {
                DB::table('application_routes')->updateOrInsert(
                    ['application_id' => $client->id, 'route_key' => $route['route_key']],
                    [
                        'url_pattern' => $route['url_pattern'],
                        'label' => $route['label'],
                        'active' => $route['active'] ?? true,
                    ],
                );
                Hub::audit('route.synced', $route['route_key'], ['pattern' => $route['url_pattern']]);
            }
            foreach ($types as $type) {
                $identity = [
                    'application_id' => $client->id,
                    'event_key' => $type['event_key'],
                    'schema_version' => $type['schema_version'],
                ];
                $schema = json_encode([
                    'record_type' => $type['record_type'],
                    'route_key' => $type['route_key'],
                ]);
                $existing = DB::table('application_event_types')->where($identity)->first();
                if ($existing) {
                    abort_if($existing->schema_json !== $schema, 409, 'Event version schema conflict.');
                    DB::table('application_event_types')->where('id', $existing->id)->update([
                        'default_priority' => $type['default_priority'],
                        'mandatory' => $type['mandatory'] ?? false,
                    ]);
                } else {
                    DB::table('application_event_types')->insert($identity + [
                        'schema_json' => $schema,
                        'default_priority' => $type['default_priority'],
                        'mandatory' => $type['mandatory'] ?? false,
                    ]);
                    Hub::audit('event.registered', $type['event_key'], $identity);
                }
            }
        });

        return ['success' => true, 'data' => [
            'routes' => count($routes),
            'event_types' => count($types),
        ]];
    }

    public function create(Request $r)
    {
        $schemes = (app()->environment('local', 'testing') || config('pcns.allow_http_origins'))
            ? 'http,https'
            : 'https';
        $v = $r->validate([
            'code' => ['required', 'regex:/^[a-z][a-z0-9_-]{1,47}$/D', 'unique:applications,code'],
            'name' => 'required|string|max:160',
            'base_url' => 'required|url:'.$schemes.'|max:255',
            'allowed_origins' => 'required|array|list|max:20',
            'allowed_origins.*' => 'required|url:'.$schemes.'|max:255',
            'rate_limit' => 'sometimes|integer|min:1|max:60000']);
        $v['allowed_origins'] = json_encode($v['allowed_origins']);
        $id = DB::table('applications')->insertGetId($v + ['created_at' => now()]);
        Hub::audit('application.created', $v['code']);

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $r, int $id)
    {
        $v = $r->validate([
            'active' => 'required|boolean',
            'rate_limit' => 'sometimes|integer|min:1|max:60000',
        ]);
        abort_unless(DB::table('applications')->where('id', $id)->exists(), 404);
        DB::table('applications')->where('id', $id)->update($v + ['updated_at' => now()]);
        Hub::audit('application.updated', (string) $id, $v);

        return ['success' => true];
    }

    public function credentials()
    {
        return ['data' => DB::table('application_credentials')
            ->select('key_id', 'application_id', 'created_at', 'expires_at', 'revoked_at')
            ->orderByDesc('id')
            ->paginate(50)];
    }

    public function issue(Request $r)
    {
        $v = $r->validate([
            'application_id' => 'required|integer|exists:applications,id',
            'expires_at' => 'sometimes|date|after:now',
        ]);

        return response()
            ->json(Hub::key($v['application_id'], $v['expires_at'] ?? null), 201)
            ->header('Cache-Control', 'no-store');
    }

    public function revoke(string $key)
    {
        abort_unless(
            DB::table('application_credentials')
                ->where('key_id', $key)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]),
            404,
        );
        Hub::audit('credential.revoked', $key);

        return ['success' => true];
    }

    public function failed()
    {
        return DB::table('notification_events')
            ->select('id', 'application_id', 'event_uuid', 'attempts', 'last_error', 'request_id')
            ->where('state', 'failed')
            ->orderByDesc('id')
            ->paginate();
    }

    public function retry(int $id)
    {
        DB::transaction(function () use ($id) {
            abort_unless(
                DB::table('notification_events')
                    ->where(['id' => $id, 'state' => 'failed'])
                    ->update(['state' => 'pending', 'next_attempt_at' => null, 'last_error' => null]),
                409,
            );
            Hub::audit('event.replayed', (string) $id);
        });

        return response()->json(['status' => 'pending'], 202);
    }
}
