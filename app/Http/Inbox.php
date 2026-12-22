<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Inbox
{
    private function scope(Request $r)
    {
        $app = $r->attributes->get('client');
        $companies = $r->attributes->get('companies');
        $v = $r->validate([
            'priority' => 'sometimes|in:critical,high,normal,low',
            'unread' => 'sometimes|boolean',
            'app' => 'sometimes|string',
            'company' => 'sometimes|integer',
            'user_id' => 'prohibited',
            'limit' => 'sometimes|integer|min:1|max:100',
            'cursor' => 'sometimes|string|max:1024',
            'after_id' => 'sometimes|integer|min:0',
        ]);
        abort_if(
            ($v['app'] ?? $app->code) !== $app->code
                || (isset($v['company']) && ! in_array((int) $v['company'], $companies)),
            403,
        );
        $q = DB::table('notifications')
            ->where('user_id', $r->attributes->get('uid'))
            ->whereIn('company_id', isset($v['company']) ? [$v['company']] : $companies)
            ->whereIn(
                'event_id',
                DB::table('notification_events')
                    ->select('id')
                    ->where('application_id', $app->id),
            );
        if (isset($v['priority'])) {
            $q->where('priority', $v['priority']);
        }
        if ($r->boolean('unread')) {
            $q->whereNull('read_at');
        }
        if (isset($v['after_id'])) {
            $q->where('id', '>', $v['after_id']);
        }

        return $q;
    }

    public function index(Request $r)
    {
        $q = $this->scope($r);
        $page = $q->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate($r->integer('limit', 25));
        $eventKeys = DB::table('notifications as n')
            ->join('notification_events as ne', 'ne.id', '=', 'n.event_id')
            ->join('application_event_types as et', 'et.id', '=', 'ne.event_type_id')
            ->whereIn('n.id', collect($page->items())->pluck('id'))
            ->pluck('et.event_key', 'n.id');
        foreach ($page as $row) {
            $row->title = json_decode($row->title);
            $row->body = json_decode($row->body);
            $row->event_key = $eventKeys[$row->id] ?? null;
        }

        return ['data' => $page->items(), 'next_cursor' => $page->nextCursor()?->encode()];
    }

    public function unread(Request $r)
    {
        return ['data' => ['unread' => $this->scope($r)->whereNull('read_at')->count()]];
    }

    public function read(Request $r, int $id)
    {
        $q = $this->scope($r)->where('id', $id);
        abort_unless($q->exists(), 404);
        $q->whereNull('read_at')->update(['read_at' => now()]);

        return ['success' => true];
    }

    public function all(Request $r)
    {
        $q = $this->scope($r)->whereNull('read_at');
        $snapshot = (clone $q)->max('id') ?? 0;

        return ['data' => [
            'updated' => $q->where('id', '<=', $snapshot)->update(['read_at' => now()]),
            'through_id' => $snapshot,
        ]];
    }

    public function resolve(Request $r)
    {
        $v = $r->validate([
            'route_key' => 'required|string|max:160',
            'record_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
        ]);
        abort_unless($this->scope($r)->where($v)->exists(), 404);
        $app = $r->attributes->get('client');
        $pattern = DB::table('application_routes')
            ->where([
                'application_id' => $app->id,
                'route_key' => $v['route_key'],
                'active' => true,
            ])
            ->value('url_pattern');
        abort_unless($pattern, 404);

        return ['data' => [
            'url' => rtrim($app->base_url, '/').str_replace('{id}', $v['record_id'], $pattern),
        ]];
    }
}
