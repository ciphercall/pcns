<?php

namespace Tests\Feature;

use App\Provisioning\ApplicationProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ProvisionTest extends TestCase
{
    use RefreshDatabase;

    private function manifest(array $overrides = []): array
    {
        return $overrides + [
            'code' => 'scm_demo',
            'name' => 'SCM Demo',
            'base_url' => 'https://scm.ciphercall.dev',
            'allowed_origins' => ['https://scm.ciphercall.dev'],
            'key_id' => (string) Str::uuid(),
            'secret' => str_repeat('a', 64),
            'users' => [
                ['id' => 7, 'name' => 'Demo Admin', 'active' => true],
                ['id' => 8, 'name' => 'Demo User', 'active' => false],
            ],
            'companies' => [
                ['local_company_id' => 'default', 'name' => 'Demo Company'],
            ],
            'routes' => [
                [
                    'route_key' => 'scm_demo.purchase_order.view',
                    'url_pattern' => '/purchase-order-details/{id}',
                    'label' => 'Purchase order',
                ],
            ],
            'event_types' => [
                [
                    'event_key' => 'scm_demo.purchase_order.approved',
                    'schema_version' => 1,
                    'record_type' => 'purchase_order',
                    'route_key' => 'scm_demo.purchase_order.view',
                    'default_priority' => 'high',
                ],
            ],
        ];
    }

    public function test_provision_is_idempotent_and_detects_conflicts(): void
    {
        $provisioner = app(ApplicationProvisioner::class);
        $first = $this->manifest();
        $result = $provisioner->provision($first);
        $this->assertSame('scm_demo', $result['code']);
        $this->assertDatabaseHas('applications', ['code' => 'scm_demo', 'name' => 'SCM Demo']);
        $this->assertDatabaseHas('global_users', ['id' => 7, 'active' => true]);
        $this->assertDatabaseHas('global_users', ['id' => 8, 'active' => false]);
        $this->assertDatabaseCount('application_routes', 1);
        $this->assertDatabaseCount('application_event_types', 1);
        $this->assertDatabaseCount('application_company_mappings', 1);

        $second = $provisioner->provision(array_replace($first, [
            'name' => 'SCM Demo Renamed',
            'users' => [
                ['id' => 7, 'name' => 'Demo Admin', 'active' => false],
                ['id' => 9, 'name' => 'New User', 'active' => true],
            ],
        ]));
        $this->assertSame($result['id'], $second['id']);
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('application_credentials', 1);
        $this->assertDatabaseHas('applications', ['id' => $result['id'], 'name' => 'SCM Demo Renamed']);
        $this->assertDatabaseHas('global_users', ['id' => 7, 'active' => false]);
        $this->assertDatabaseHas('global_users', ['id' => 9, 'active' => true]);
        $this->assertDatabaseCount('application_company_mappings', 1);

        $this->expectException(RuntimeException::class);
        $provisioner->provision(array_replace($first, ['secret' => str_repeat('b', 64)]));
    }

    private function serviceSigned(string $method, string $path, array $body = []): array
    {
        $key = DB::table('application_credentials')->first();
        $secret = decrypt($key->secret);
        $raw = $method === 'GET' ? '' : json_encode($body);
        $ts = (string) time();
        $message = $method."\n".$path."\n".$raw;

        return [
            'uri' => $path,
            'headers' => [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_PCNS_KEY_ID' => $key->key_id,
                'HTTP_X_PCNS_TIMESTAMP' => $ts,
                'HTTP_X_PCNS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$message, $secret),
            ],
            'body' => $raw,
        ];
    }

    private function callSigned(string $method, string $path, array $body = [])
    {
        $signed = $this->serviceSigned($method, $path, $body);

        return $this->call($method, $signed['uri'], [], [], [], $signed['headers'], $signed['body']);
    }

    public function test_service_schema_and_catalog_sync(): void
    {
        $this->seed();
        $path = '/api/v1/applications/transport/schema';
        $schema = [
            'routes' => [
                [
                    'route_key' => 'transport.trip.approval.view',
                    'url_pattern' => '/trip-information/{id}',
                    'label' => 'Trip approval',
                ],
            ],
            'event_types' => [
                [
                    'event_key' => 'transport.trip.approval_requested',
                    'schema_version' => 1,
                    'record_type' => 'trip',
                    'route_key' => 'transport.trip.approval.view',
                    'default_priority' => 'high',
                ],
                [
                    'event_key' => 'transport.trip.approval_granted',
                    'schema_version' => 1,
                    'record_type' => 'trip',
                    'route_key' => 'transport.trip.approval.view',
                    'default_priority' => 'normal',
                ],
            ],
        ];

        $this->putJson($path, $schema)->assertUnauthorized();
        $other = $this->callSigned('PUT', '/api/v1/applications/hrm/schema', $schema);
        $other->assertForbidden();

        $this->callSigned('PUT', $path, $schema)
            ->assertOk()
            ->assertJsonPath('data.routes', 1)
            ->assertJsonPath('data.event_types', 2);
        $this->assertDatabaseHas('application_routes', ['route_key' => 'transport.trip.approval.view']);
        $this->assertDatabaseHas('application_event_types', ['event_key' => 'transport.trip.approval_requested']);
        $this->assertDatabaseHas('application_event_types', ['event_key' => 'transport.trip.approval_granted']);

        $this->callSigned('PUT', $path, $schema)->assertOk();
        $this->assertDatabaseCount('application_event_types', 4);

        $conflict = $schema;
        $conflict['event_types'][0]['record_type'] = 'other';
        $this->callSigned('PUT', $path, $conflict)->assertStatus(409);

        $catalog = [
            'users' => [
                ['id' => 90, 'name' => 'Synced User', 'active' => true],
                ['id' => 53, 'name' => 'Pilot 53', 'active' => false],
            ],
            'companies' => [
                ['local_company_id' => '55', 'name' => 'Synced Company'],
                ['local_company_id' => '3', 'name' => 'Ignored Existing'],
            ],
        ];
        $this->callSigned('PUT', '/api/v1/applications/transport/catalog', $catalog)
            ->assertOk()
            ->assertJsonPath('data.users', 2)
            ->assertJsonPath('data.companies.0.local_company_id', '55')
            ->assertJsonPath('data.companies.0.company_id', DB::table('application_company_mappings')
                ->where('local_company_id', '55')->value('company_id'));
        $this->assertDatabaseHas('global_users', ['id' => 90, 'name' => 'Synced User', 'active' => true]);
        $this->assertDatabaseHas('global_users', ['id' => 53, 'active' => false]);
        $this->assertDatabaseCount('application_company_mappings', 2);

        $this->callSigned('PUT', '/api/v1/applications/transport/catalog', $catalog)->assertOk();
        $this->assertDatabaseCount('application_company_mappings', 2);
        $this->assertDatabaseCount('global_users', 3);
    }
}
