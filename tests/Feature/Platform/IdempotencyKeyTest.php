<?php

namespace Tests\Feature\Platform;

use Crater\Http\Middleware\IdempotencyKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** C5: Idempotency-Key middleware (sqlite :memory:, middleware driven directly). */
class IdempotencyKeyTest extends TestCase
{
    protected $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        (include_once base_path('database/migrations/2026_12_24_000000_create_idempotency_and_webhook_inbox_tables.php'));
        (new \CreateIdempotencyAndWebhookInboxTables())->up();
        $this->runs = 0;
    }

    protected function call_(array $body, ?string $key, int $user = 7, string $path = '/api/v1/invoices', int $status = 201)
    {
        $server = ['HTTP_COMPANY' => '1', 'CONTENT_TYPE' => 'application/json'];
        if ($key !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        $request = Request::create($path, 'POST', [], [], [], $server, json_encode($body));
        $request->setUserResolver(function () use ($user) {
            return (object) ['id' => $user];
        });

        return (new IdempotencyKey())->handle($request, function () use ($status) {
            $this->runs++;

            return response()->json(['id' => $this->runs], $status);
        });
    }

    public function test_without_header_every_request_executes()
    {
        $this->call_(['a' => 1], null);
        $this->call_(['a' => 1], null);
        $this->assertSame(2, $this->runs);
    }

    public function test_replays_the_stored_answer_and_executes_once()
    {
        $first = $this->call_(['a' => 1], 'key-12345678');
        $second = $this->call_(['a' => 1], 'key-12345678');

        $this->assertSame(201, $second->getStatusCode());
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame('true', $second->headers->get('Idempotent-Replayed'));
        $this->assertSame(1, $this->runs);
        $this->assertSame(1, DB::table('idempotency_keys')->count());
    }

    public function test_same_key_different_body_is_rejected()
    {
        $this->call_(['a' => 1], 'key-12345678');
        $r = $this->call_(['a' => 2], 'key-12345678');

        $this->assertSame(422, $r->getStatusCode());
        $this->assertSame('idempotency_key_reused', json_decode($r->getContent(), true)['error']);
        $this->assertSame(1, $this->runs);
    }

    public function test_keys_are_scoped_per_user()
    {
        $this->call_(['a' => 1], 'key-12345678', 7);
        $this->call_(['a' => 1], 'key-12345678', 8);
        $this->assertSame(2, $this->runs);
    }

    public function test_in_flight_key_answers_409_and_stale_lock_is_taken_over()
    {
        $this->call_(['a' => 1], 'key-12345678');
        DB::table('idempotency_keys')->update(['state' => 'processing', 'status_code' => null, 'response_body' => null,
            'locked_at' => date('Y-m-d H:i:s')]);

        $r = $this->call_(['a' => 1], 'key-12345678');
        $this->assertSame(409, $r->getStatusCode());
        $this->assertSame('2', $r->headers->get('Retry-After'));

        DB::table('idempotency_keys')->update(['locked_at' => date('Y-m-d H:i:s', time() - 300)]);
        $r = $this->call_(['a' => 1], 'key-12345678');
        $this->assertSame(201, $r->getStatusCode());
        $this->assertSame(2, $this->runs);
    }

    public function test_failures_are_not_stored_so_the_client_can_retry()
    {
        $this->call_(['a' => 1], 'key-12345678', 7, '/api/v1/invoices', 422);
        $this->assertSame(0, DB::table('idempotency_keys')->count());

        $ok = $this->call_(['a' => 1], 'key-12345678');
        $this->assertSame(201, $ok->getStatusCode());
        $this->assertSame(2, $this->runs);
    }

    public function test_only_create_endpoints_and_valid_keys_are_handled()
    {
        $this->call_(['a' => 1], 'key-12345678', 7, '/api/v1/items');
        $this->call_(['a' => 1], 'key-12345678', 7, '/api/v1/items');
        $this->assertSame(2, $this->runs); // not an idempotent path: untouched

        $bad = $this->call_(['a' => 1], 'short');
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertSame('invalid_idempotency_key', json_decode($bad->getContent(), true)['error']);

        foreach (['estimates', 'payments', 'customers', 'expenses'] as $p) {
            $this->assertContains('api/v1/'.$p, IdempotencyKey::PATHS);
        }
    }

    public function test_inert_when_the_table_is_missing()
    {
        \Illuminate\Support\Facades\Schema::drop('idempotency_keys');

        $this->call_(['a' => 1], 'key-12345678');
        $this->call_(['a' => 1], 'key-12345678');
        $this->assertSame(2, $this->runs); // never blocks a create
    }

    public function test_route_is_registered_on_the_authenticated_group()
    {
        $this->assertArrayHasKey('idempotent', app('router')->getMiddleware());
        $route = app('router')->getRoutes()->match(Request::create('/api/v1/invoices', 'POST'));
        $this->assertContains('idempotent', $route->gatherMiddleware());
    }
}
