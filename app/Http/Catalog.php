<?php

namespace App\Http;

use App\Hub;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Catalog
{
    public function user(Request $r, int $id)
    {
        $v = $r->validate(['name' => 'required|string|max:150', 'active' => 'required|boolean']);
        abort_if($id < 1, 422);
        DB::table('global_users')->updateOrInsert(['id' => $id], $v + ['updated_at' => now()]);
        Hub::audit('user.synced', (string) $id, ['active' => $v['active']]);

        return ['success' => true];
    }

    public function company(Request $r, int $id)
    {
        $v = $r->validate([
            'local_company_id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{1,64}$/D'],
            'company_id' => 'nullable|integer|exists:global_companies,id',
            'name' => 'required_without:company_id|string|max:150',
        ]);
        abort_unless(DB::table('applications')->where('id', $id)->exists(), 404);

        return DB::transaction(function () use ($id, $v) {
            $where = ['application_id' => $id, 'local_company_id' => $v['local_company_id']];
            abort_if(DB::table('application_company_mappings')->where($where)->exists(), 409);
            $company = $v['company_id'] ?? DB::table('global_companies')->insertGetId([
                'name' => $v['name'],
                'created_at' => now(),
            ]);
            DB::table('application_company_mappings')->insert($where + ['company_id' => $company]);
            Hub::audit('company.mapped', (string) $company, $where);

            return ['company_id' => $company];
        });
    }

    public function syncCatalog(Request $r, string $app)
    {
        $client = $r->attributes->get('client');
        abort_unless($client->code === $app, 403);
        abort_unless($r->isJson(), 415);
        $v = validator($r->json()->all(), [
            'users' => 'sometimes|array|list|max:100000',
            'users.*' => 'array:id,name,active',
            'users.*.id' => 'required|integer|min:1',
            'users.*.name' => 'sometimes|nullable|string|max:150',
            'users.*.active' => 'sometimes|boolean',
            'companies' => 'sometimes|array|list|max:5000',
            'companies.*' => 'array:local_company_id,company_id,name',
            'companies.*.local_company_id' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]{1,64}$/D'],
            'companies.*.company_id' => 'sometimes|integer|min:1',
            'companies.*.name' => 'sometimes|nullable|string|max:150',
        ])->validate();
        $users = $v['users'] ?? [];
        $companies = $v['companies'] ?? [];

        return DB::transaction(function () use ($client, $users, $companies) {
            foreach ($users as $user) {
                $existing = DB::table('global_users')->where('id', $user['id'])->first();
                if ($existing) {
                    $update = ['updated_at' => now()];
                    if (array_key_exists('active', $user)) {
                        $update['active'] = $user['active'];
                    }
                    if (! empty($user['name'])) {
                        $update['name'] = $user['name'];
                    }
                    DB::table('global_users')->where('id', $user['id'])->update($update);
                } else {
                    DB::table('global_users')->insert([
                        'id' => $user['id'],
                        'name' => ! empty($user['name']) ? $user['name'] : $client->code.' '.$user['id'],
                        'active' => $user['active'] ?? true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
            $mappings = [];
            foreach ($companies as $company) {
                $local = (string) $company['local_company_id'];
                $scope = ['application_id' => $client->id, 'local_company_id' => $local];
                $mapping = DB::table('application_company_mappings')->where($scope)->first();
                if (! $mapping) {
                    $companyId = $company['company_id'] ?? null;
                    if ($companyId !== null) {
                        abort_unless(
                            DB::table('global_companies')->where('id', $companyId)->exists(),
                            422,
                        );
                    } else {
                        $companyId = DB::table('global_companies')->insertGetId([
                            'name' => ! empty($company['name'])
                                ? $company['name']
                                : $client->code.' '.$local,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                    DB::table('application_company_mappings')->insert($scope + ['company_id' => $companyId]);
                    $mapping = (object) ['company_id' => $companyId];
                }
                $mappings[] = [
                    'local_company_id' => $local,
                    'company_id' => (int) $mapping->company_id,
                ];
            }
            Hub::audit('catalog.synced', $client->code, [
                'users' => count($users),
                'companies' => count($companies),
            ]);

            return ['success' => true, 'data' => [
                'users' => count($users),
                'companies' => $mappings,
            ]];
        });
    }

    public function type(Request $r, int $id)
    {
        $code = DB::table('applications')->where('id', $id)->value('code');
        abort_unless($code, 404);
        $key = ['required', 'string', 'max:160', 'regex:/^'.preg_quote($code, '/').'\.[a-z0-9_.-]+$/D'];
        $v = $r->validate([
            'event_key' => $key,
            'schema_version' => 'required|integer|min:1|max:32767',
            'record_type' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
            'route_key' => $key,
            'default_priority' => 'required|in:critical,high,normal,low',
            'mandatory' => 'required|boolean',
        ]);
        $identity = [
            'application_id' => $id,
            'event_key' => $v['event_key'],
            'schema_version' => $v['schema_version'],
        ];
        $schema = ['record_type' => $v['record_type'], 'route_key' => $v['route_key']];
        abort_unless(
            DB::table('application_event_types')->insertOrIgnore($identity + [
                'schema_json' => json_encode($schema),
                'mandatory' => $v['mandatory'],
                'default_priority' => $v['default_priority'],
            ]),
            409,
        );
        Hub::audit('event.registered', $v['event_key'], $identity);

        return ['success' => true];
    }
}
