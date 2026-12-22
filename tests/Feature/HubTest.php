<?php

namespace Tests\Feature;

use App\Jobs\ProcessEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class HubTest extends TestCase
{
    use RefreshDatabase;

    private array $event;

    private object $key;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->key = DB::table('application_credentials')->first();
        $this->secret = decrypt($this->key->secret);
        $this->event = json_decode(file_get_contents(base_path('examples/settlement.json')), true);
    }

    private function signed(
        array $body = [],
        int $age = 0,
        string $method = 'POST',
        string $path = '/api/v1/events',
        bool $bad = false,
    )
    {
        $raw = $method === 'GET' ? '' : json_encode($body ?: $this->event);
        $ts = time() - $age;
        $message = $method === 'POST' ? $raw : $method."\n".$path."\n".$raw;

        return $this->call(
            $method,
            $path,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_PCNS_KEY_ID' => $this->key->key_id,
                'HTTP_X_PCNS_TIMESTAMP' => (string) $ts,
                'HTTP_X_PCNS_SIGNATURE' => 'sha256='.hash_hmac(
                    'sha256',
                    $ts.'.'.$message,
                    $bad ? 'bad' : $this->secret,
                ),
            ],
            $raw,
        );
    }

    private function headers(int $user = 53, string $aud = 'inbox', int $ttl = 300)
    {
        $claims = [
            'sub' => $user,
            'company_ref' => '3',
            'app' => 'transport',
            'iat' => time(),
            'exp' => time() + $ttl,
            'aud' => $aud,
        ];
        $data = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        return [
            'X-PCNS-Key-Id' => $this->key->key_id,
            'Authorization' => 'Bearer '.$data.'.'.hash_hmac('sha256', 'pcns.'.$data, $this->secret),
            'Origin' => 'http://127.0.0.1:5173',
        ];
    }

    public function test_acceptance_replay_receipt_and_conflict(): void
    {
        $this->signed()->assertStatus(202)->assertJsonPath('data.duplicate', false);
        $this->signed()->assertOk()->assertJsonPath('data.duplicate', true);
        $this->signed(method: 'GET', path: '/api/v1/events/'.$this->event['event_id'])
            ->assertOk()
            ->assertJsonPath('data.state', 'processed');
        $this->event['actor_ref'] = '24';
        $this->signed()->assertStatus(409);
        $this->assertDatabaseCount('notification_events', 1);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('notification_deliveries', 2);
        $this->assertDatabaseHas('notification_audit_logs', ['action' => 'event.conflict']);
    }

    public function test_invalid_requests_are_not_stored(): void
    {
        $this->signed(age: 301)->assertUnauthorized();
        $this->signed(bad: true)->assertUnauthorized();
        foreach ([
            'application' => 'hrm',
            'company_ref' => '4',
            'schema_version' => 2,
            'event_type' => 'bad',
            'recipients' => [],
        ] as $key => $value) {
            $this->signed([$key => $value] + $this->event)
                ->assertStatus(in_array($key, ['application', 'company_ref']) ? 403 : 422);
        }
        DB::table('application_credentials')->update(['revoked_at' => now()]);
        $this->signed()->assertUnauthorized();
        $this->assertDatabaseCount('notification_events', 0);
    }

    public function test_inbox_and_read_isolation(): void
    {
        $this->signed()->assertStatus(202);
        $h = $this->headers();
        $path = '/api/v1/notifications';
        $this->getJson($path)->assertUnauthorized();
        $id = $this->getJson($path, $h)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title.bn', $this->event['notification']['title']['bn'])
            ->json('data.0.id');
        $this->getJson($path.'?company=999', $h)->assertForbidden();
        $this->getJson($path.'?app=hrm', $h)->assertForbidden();
        $this->getJson($path.'?limit=101', $h)->assertStatus(422);
        $this->patchJson("$path/$id/read", [], $this->headers(61))->assertNotFound();
        $this->patchJson("$path/$id/read", [], $h)->assertOk();
        $this->patchJson("$path/$id/read", [], $h)->assertOk();
        $this->getJson("$path/unread-count", $h)->assertJsonPath('data.unread', 0);
        $this->getJson("$path/unread-count", $this->headers(61))->assertJsonPath('data.unread', 1);
        $this->postJson("$path/read-all", [], $this->headers(61))->assertJsonPath('data.updated', 1);
    }

    public function test_recovery_skips_inactive_and_duplicate_users(): void
    {
        Queue::fake();
        DB::table('global_users')->where('id', 61)->update(['active' => false]);
        $this->event['recipients'][] = ['user_id' => '53'];
        $this->signed()->assertStatus(202);
        $this->assertDatabaseCount('notifications', 0);
        $this->artisan('pcns:recover')->assertSuccessful();
        Queue::assertPushed(ProcessEvent::class, 2);
        $job = new ProcessEvent(DB::table('notification_events')->value('id'));
        $job->handle();
        $job->handle();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('event_processing_attempts', 1);
    }

    public function test_only_registered_relative_links(): void
    {
        $this->signed()->assertStatus(202);
        $path = '/api/v1/applications/transport/routes';
        $route = ['route_key' => $this->event['link']['route_key'], 'label' => 'Review'];
        foreach (['//evil/{id}', 'https://evil/{id}', '/../{id}'] as $url) {
            $this->signed(
                ['routes' => [$route + ['url_pattern' => $url]]],
                0,
                'PUT',
                $path,
            )->assertStatus(422);
        }
        $this->signed(
            ['routes' => [$route + ['url_pattern' => '/review/{id}']]],
            0,
            'PUT',
            $path,
        )->assertOk();
        $this->getJson('/api/v1/routes/resolve?'.http_build_query($this->event['link']), $this->headers())
            ->assertJsonPath('data.url', 'http://127.0.0.1:5173/review/4521');
    }

    public function test_private_signals_and_expiry(): void
    {
        config([
            'pcns.reverb' => [
                'id' => '1',
                'secret' => 'test',
                'key' => 'key',
                'url' => 'https://reverb.test',
            ],
        ]);
        Http::fake(['*' => Http::response([], 200)]);
        $path = '/api/v1/socket/authorize';
        $data = ['channel_name' => 'private-user.53', 'socket_id' => '123.789'];
        $this->postJson($path, $data, $this->headers(53, 'socket', -1))->assertUnauthorized();
        $this->postJson($path, $data, $this->headers(61, 'socket'))->assertForbidden();
        $this->postJson($path, $data, $this->headers(53, 'socket'))->assertOk();
        $this->signed()->assertStatus(202);
        $this->artisan('pcns:signals')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('notification_deliveries', ['channel' => 'reverb', 'status' => 'sent']);
    }

    public function test_admin_rotation_and_kill_switch(): void
    {
        config(['pcns.admin_hash' => hash('sha256', 'demo')]);
        $headers = ['Authorization' => 'Bearer demo'];
        $path = '/api/v1/admin/credentials';
        $this->getJson($path)->assertUnauthorized();
        $this->postJson($path, ['application_id' => $this->key->application_id], $headers)->assertCreated();
        $this->getJson($path, $headers)->assertJsonMissingPath('data.data.0.secret');
        $this->signed()->assertStatus(202);
        $this->patchJson(
            '/api/v1/admin/applications/'.$this->key->application_id,
            ['active' => false],
            $headers,
        )->assertOk();
        $this->signed()->assertUnauthorized();
    }

    public function test_failed_fanout_rolls_back_and_admin_replay_preserves_identity(): void
    {
        Queue::fake();
        $this->signed()->assertStatus(202);
        $event = DB::table('notification_events')->first();
        $job = new ProcessEvent($event->id);
        DB::statement(
            "CREATE TRIGGER stop_second_user BEFORE INSERT ON notifications "
            .'WHEN NEW.user_id=61 BEGIN SELECT RAISE(ABORT,\'failed delivery\'); END',
        );
        for ($i = 0; $i < 6; $i++) {
            $job->handle();
            $this->travel(2)->hours();
        }
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 0);
        $this->assertDatabaseHas('notification_events', ['id' => $event->id, 'state' => 'failed']);
        DB::statement('DROP TRIGGER stop_second_user');
        config(['pcns.admin_hash' => hash('sha256', 'demo')]);
        $path = '/api/v1/admin/events/'.$event->id.'/retry';
        $this->postJson($path)->assertUnauthorized();
        $this->postJson($path, [], ['Authorization' => 'Bearer demo'])->assertStatus(202);
        $job->handle();
        $this->assertDatabaseHas('notification_events', [
            'event_uuid' => $event->event_uuid,
            'state' => 'processed',
        ]);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('event_processing_attempts', 7);
        $this->assertDatabaseHas('notification_audit_logs', ['action' => 'event.replayed']);
    }

    public function test_cursor_snapshot_and_preferences(): void
    {
        DB::table('notification_preferences')->insert([
            'user_id' => 61,
            'event_type_id' => DB::table('application_event_types')
                ->where('event_key', 'transport.trip.settlement_pending')
                ->value('id'),
            'channel' => 'inbox',
            'enabled' => false,
        ]);
        $this->signed()->assertStatus(202);
        $this->assertDatabaseCount('notifications', 1);
        $this->event['event_id'] = (string) Str::uuid();
        $this->event['notification']['priority'] = 'critical';
        $this->signed()->assertStatus(202);
        $this->assertDatabaseCount('notifications', 3);
        $url = '/api/v1/notifications';
        $first = $this->getJson($url.'?limit=1', $this->headers())->assertOk();
        $this->assertNotEmpty($first->json('next_cursor'));
        $this->getJson(
            $url.'?limit=1&cursor='.$first->json('next_cursor'),
            $this->headers(),
        )->assertJsonPath('data.0.priority', 'high');
        $this->postJson(
            $url.'/read-all',
            ['priority' => 'critical'],
            $this->headers(),
        )->assertJsonPath('data.updated', 1);
        $this->getJson($url.'/unread-count', $this->headers())->assertJsonPath('data.unread', 1);
    }

    public function test_app_throttle(): void
    {
        DB::table('applications')->update(['rate_limit' => 1]);
        $this->signed()->assertStatus(202);
        $this->signed()->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_database_worker_and_filtered_polling(): void
    {
        config(['queue.default' => 'database']);
        $this->signed()->assertStatus(202);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'notifications',
        ])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->getJson(
            '/api/v1/notifications?after_id=0&unread=1&priority=high',
            $this->headers(),
        )->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_admin_can_onboard_another_project_without_sharing_events(): void
    {
        config(['pcns.admin_hash' => hash('sha256', 'test-admin')]);
        $h = ['Authorization' => 'Bearer test-admin'];
        $base = '/api/v1/admin';
        $id = $this->postJson($base.'/applications', [
            'code' => 'sales',
            'name' => 'Sales',
            'base_url' => 'https://sales.example.test',
            'allowed_origins' => ['https://sales.example.test'],
        ], $h)->assertCreated()->json('id');
        $this->putJson($base.'/users/95', ['name' => 'New user', 'active' => true], $h)->assertOk();
        $this->postJson(
            "$base/applications/$id/companies",
            ['local_company_id' => '3', 'name' => 'Sales company'],
            $h,
        )->assertOk();
        $this->postJson("$base/applications/$id/event-types", [
            'event_key' => 'sales.invoice.created',
            'schema_version' => 1,
            'record_type' => 'invoice',
            'route_key' => 'sales.invoice.view',
            'default_priority' => 'normal',
            'mandatory' => false,
        ], $h)->assertOk();
        $this->signed()->assertStatus(202);
        $key = $this->postJson($base.'/credentials', ['application_id' => $id], $h)->assertCreated()->json();
        $this->key = (object) $key;
        $this->secret = $key['secret'];
        $this->signed()->assertForbidden();
        $this->signed(method: 'GET', path: '/api/v1/events/'.$this->event['event_id'])->assertNotFound();
        $this->getJson('/api/v1/notifications', $this->headers())->assertUnauthorized();
    }
}
