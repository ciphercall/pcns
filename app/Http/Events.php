<?php

namespace App\Http;

use App\Hub;
use App\Jobs\ProcessEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class Events
{
    public function store(Request $r)
    {
        $app = $r->attributes->get('client');
        $raw = $r->getContent();
        $data = json_decode($raw, true);
        abort_unless(is_array($data), 400);

        $id = Validator::make($data, [
            'event_id' => 'required|uuid',
            'application' => 'required|string',
        ])->validate()['event_id'];

        abort_unless($data['application'] === $app->code, 403);
        abort_unless($r->header('Idempotency-Key', $id) === $id, 422);

        $id = strtolower($id);
        $identity = ['application_id' => $app->id, 'event_uuid' => $id];
        $digest = hash('sha256', $raw);
        $existing = DB::table('notification_events')->where($identity)->first();

        if ($existing) {
            return $this->duplicate($existing, $digest);
        }

        $ref = ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'];
        $v = Validator::make($data, [
            'event_type' => 'required|string|max:160',
            'schema_version' => 'required|integer|min:1|max:32767',
            'occurred_at' => 'required|date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.v\Z',
            'company_ref' => $ref,
            'actor_ref' => ['sometimes', ...$ref],
            'record' => 'required|array:type,id',
            'record.type' => $ref,
            'record.id' => $ref,
            'notification' => 'required|array:priority,title,body',
            'notification.priority' => 'sometimes|in:low,normal,high,critical',
            'notification.title' => 'required|array:bn,en',
            'notification.body' => 'required|array:bn,en',
            'notification.title.bn' => 'required|string|max:200',
            'notification.title.en' => 'required|string|max:200',
            'notification.body.bn' => 'required|string|max:1500',
            'notification.body.en' => 'required|string|max:1500',
            'recipients' => 'required|array|list|min:1|max:500',
            'recipients.*' => 'array:user_id',
            'recipients.*.user_id' => 'required|integer|min:1|max:9223372036854775807',
            'link' => 'required|array:route_key,record_id',
            'link.route_key' => 'required|string|max:160',
            'link.record_id' => [...$ref, 'same:record.id'],
        ])->validate();

        abort_if(array_diff(array_keys($data), [...array_keys($v), 'event_id', 'application']), 422);

        $company = Hub::company($app->id, $v['company_ref']);
        $type = DB::table('application_event_types')
            ->where([
                'application_id' => $app->id,
                'event_key' => $v['event_type'],
                'schema_version' => $v['schema_version'],
                'active' => true,
            ])
            ->first();

        abort_unless($type, 422, 'Unknown event version.');

        $schema = json_decode($type->schema_json, true);
        abort_unless(
            $schema['record_type'] === $v['record']['type']
                && $schema['route_key'] === $v['link']['route_key']
                && DB::table('application_routes')
                    ->where([
                        'application_id' => $app->id,
                        'route_key' => $v['link']['route_key'],
                        'active' => true,
                    ])
                    ->exists(),
            422,
        );

        $v['notification']['priority'] = $type->mandatory
            ? 'critical'
            : ($v['notification']['priority'] ?? $type->default_priority);

        $inserted = DB::transaction(function () use ($identity, $digest, $type, $company, $v, $r, $id) {
            $ok = DB::table('notification_events')->insertOrIgnore(
                $identity + [
                    'digest' => $digest,
                    'company_id' => $company,
                    'event_type_id' => $type->id,
                    'schema_version' => $type->schema_version,
                    'actor_ref' => $v['actor_ref'] ?? null,
                    'record_ref' => $v['record']['id'],
                    'payload_json' => json_encode($v, JSON_THROW_ON_ERROR),
                    'occurred_at' => Carbon::parse($v['occurred_at'])->utc(),
                    'received_at' => now(),
                    'request_id' => $r->attributes->get('trace'),
                ],
            );

            if ($ok) {
                Hub::audit('event.accepted', $id);
            }

            return $ok;
        });

        $event = DB::table('notification_events')->where($identity)->first();
        if (! $inserted) {
            return $this->duplicate($event, $digest);
        }

        ProcessEvent::enqueue($event->id, $v['notification']['priority']);

        return $this->receipt($id, false);
    }

    private function duplicate(object $event, string $digest)
    {
        if ($event->digest !== $digest) {
            Hub::audit('event.conflict', $event->event_uuid);
            abort(409, 'UUID payload conflict.');
        }

        return $this->receipt($event->event_uuid, true);
    }

    private function receipt(string $id, bool $duplicate)
    {
        return response()->json([
            'success' => true,
            'data' => [
                'event_id' => $id,
                'status' => 'accepted',
                'duplicate' => $duplicate,
            ],
        ], $duplicate ? 200 : 202);
    }

    public function show(Request $r, string $id)
    {
        $event = DB::table('notification_events')
            ->where('application_id', $r->attributes->get('client')->id)
            ->where('event_uuid', $id)
            ->first([
                'event_uuid as event_id',
                'state',
                'received_at',
                'attempts',
                'last_error',
                'request_id',
            ]);

        abort_unless($event, 404);

        return ['data' => $event];
    }
}
