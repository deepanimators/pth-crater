<?php

namespace Crater\Support\Cron;

use Illuminate\Support\Facades\DB;

/**
 * TTL lease lock stored in `cron_leases`.
 *
 * Why not pg_advisory_lock? The app talks to Neon through pgbouncer in transaction mode, where a
 * session-level advisory lock is taken on one backend and "released" on another (it leaks), and an
 * xact-level lock would force a long "idle in transaction" session (forbidden by CLAUDE.md). A lease
 * row is acquired by ONE atomic UPDATE/INSERT, survives pooling, and expires on its own if the
 * function is killed (Vercel 300 s limit). `acquire()` waits up to $waitSeconds (polling), i.e. the
 * "lock with timeout" semantics of pg_advisory_lock.
 */
class CronLease
{
    protected $name;
    protected $owner;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->owner = bin2hex(random_bytes(8));
    }

    public function acquire(int $ttlSeconds, float $waitSeconds = 0): bool
    {
        $deadline = microtime(true) + $waitSeconds;

        do {
            if ($this->tryOnce($ttlSeconds)) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep(250000);
        } while (true);
    }

    protected function tryOnce(int $ttl): bool
    {
        $now = time();

        $took = DB::table('cron_leases')->where('name', $this->name)->where('locked_until', '<', $now)
            ->update(['owner' => $this->owner, 'locked_until' => $now + $ttl]);

        if ($took) {
            return true;
        }

        // first use ever: the unique primary key makes exactly one inserter win
        return (bool) DB::table('cron_leases')->insertOrIgnore([
            'name' => $this->name, 'owner' => $this->owner, 'locked_until' => $now + $ttl,
        ]);
    }

    public function release(?array $result = null): void
    {
        try {
            DB::table('cron_leases')->where('name', $this->name)->where('owner', $this->owner)->update([
                'locked_until' => 0, 'last_run_at' => date('Y-m-d H:i:s'),
                'last_result' => $result ? substr(json_encode($result), 0, 4000) : null,
            ]);
        } catch (\Throwable $e) {
        }
    }
}
