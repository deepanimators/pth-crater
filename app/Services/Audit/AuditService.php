<?php

namespace Crater\Services\Audit;

use Carbon\Carbon;
use Crater\Models\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The only writer of audit_logs. Rows form a per-company hash chain
 * (hash = sha256(prev_hash . canonical payload)) and the table is append-only (DB trigger),
 * which makes later edits detectable (see verify()).
 *
 * Auditing must never break a request: every public entry point swallows and logs errors.
 */
class AuditService
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public const EVENTS = [
        'created', 'updated', 'deleted', 'restored', 'login', 'logout', 'failed_login',
        'exported', 'sent_email', 'status_changed', 'void', 'reverse',
    ];

    /** Attribute names whose values must never be stored. */
    protected const SENSITIVE = '/password|passwd|remember_token|api_token|access_token|secret|credentials|authorization|private_key|smtp_pass|mail_pass/i';

    /**
     * Attribute names holding personal identifiers (e-mail, phone). They are never stored raw: the trail is append-only, so DPDP
     * erasure could not scrub them later. A keyed hash token is stored instead (see piiToken()).
     */
    protected const PII = '/(^|_)(e_?mail|phone|mobile|msisdn)(_|$)/i';

    protected const MAX_VALUE_LENGTH = 2048;

    protected const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    protected static bool $enabled = true;

    protected static ?string $requestId = null;

    /** Rows captured inside a business transaction, written once it commits (see record()). */
    protected static array $queue = [];

    protected static bool $draining = false;

    /** Disable auditing for the duration of a callback (seeders, backfills, tests). */
    public static function withoutAuditing(callable $callback)
    {
        $previous = self::$enabled;
        self::$enabled = false;

        try {
            return $callback();
        } finally {
            self::$enabled = $previous;
        }
    }

    public static function enabled(): bool
    {
        return self::$enabled && filter_var(env('AUDIT_ENABLED', true), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Record one audit row. Returns the new id or null (disabled / failed).
     *
     * @param array $data event, company_id?, user_id?, user_name?, auditable_type, auditable_id, auditable_label,
     *                    old_values?, new_values?, changed_fields?
     */
    public static function record(array $data): ?int
    {
        if (! self::enabled()) {
            return null;
        }

        try {
            $row = self::build($data);

            // Inside someone else's transaction the hash-chain lock would be held until that transaction ends and
            // block every other audited write for the company (imports, backfills). Queue the row instead and
            // write it right after the outermost commit; a rollback discards it (no audit row for work that never happened).
            if (DB::transactionLevel() > 0) {
                self::$queue[] = ['level' => DB::transactionLevel(), 'row' => $row];

                return null;
            }

            return self::write($row);
        } catch (\Throwable $e) {
            self::logFailure($e);

            return null;
        }
    }

    /** Called when the outermost transaction commits (or the request ends). $force writes even inside a transaction. */
    public static function drain(bool $force = false): void
    {
        if (self::$draining || self::$queue === [] || (! $force && DB::transactionLevel() > 0)) {
            return;
        }

        self::$draining = true;

        try {
            $queue = self::$queue;
            self::$queue = [];

            foreach ($queue as $item) {
                try {
                    self::write($item['row']);
                } catch (\Throwable $e) {
                    self::logFailure($e);
                }
            }
        } finally {
            self::$draining = false;
        }
    }

    /** A transaction rolled back to $level: forget rows queued by the work that was undone. */
    public static function discardAbove(int $level): void
    {
        self::$queue = array_values(array_filter(self::$queue, function ($item) use ($level) {
            return $item['level'] <= $level;
        }));
    }

    public static function pending(): int
    {
        return count(self::$queue);
    }

    /** Convenience for non-model events (exports, e-mails, backups ...). */
    public static function event(string $event, $companyId, string $type, $id, ?string $label, $old = null, $new = null, array $changed = []): ?int
    {
        return self::record([
            'event' => $event,
            'company_id' => $companyId,
            'auditable_type' => $type,
            'auditable_id' => $id,
            'auditable_label' => $label,
            'old_values' => $old,
            'new_values' => $new,
            'changed_fields' => $changed,
        ]);
    }

    /** Resolve who/where/when now, while the request context is still the one that caused the change. */
    protected static function build(array $data): array
    {
        $context = self::context();

        $companyId = array_key_exists('company_id', $data) ? $data['company_id'] : $context['company_id'];
        $companyId = $companyId === null || $companyId === '' ? null : (int) $companyId;

        $user = array_key_exists('user_id', $data) ? null : self::currentUser();
        $userId = array_key_exists('user_id', $data) ? $data['user_id'] : ($user ? $user->id : null);
        $userName = array_key_exists('user_name', $data) ? $data['user_name'] : ($user ? $user->name : null);

        $changed = array_values(array_unique(array_map('strval', $data['changed_fields'] ?? [])));
        $old = self::normalize($data['old_values'] ?? null);
        $new = self::normalize($data['new_values'] ?? null);

        $createdAt = Carbon::now('UTC')->format('Y-m-d H:i:s.u');

        return [
            'company_id' => $companyId,
            'user_id' => $userId === null ? null : (int) $userId,
            'user_name' => self::str($userName, 255),
            'event' => $data['event'],
            'auditable_type' => self::str($data['auditable_type'] ?? null, 120),
            'auditable_id' => isset($data['auditable_id']) ? self::str((string) $data['auditable_id'], 64) : null,
            'auditable_label' => self::str($data['auditable_label'] ?? null, 255),
            'old_values' => $old,
            'new_values' => $new,
            'changed_fields' => $changed,
            'ip' => self::str($data['ip'] ?? $context['ip'], 64),
            'user_agent' => self::str($data['user_agent'] ?? $context['user_agent'], 500),
            'url' => self::str($data['url'] ?? $context['url'], 1000),
            'method' => self::str($data['method'] ?? $context['method'], 10),
            'request_id' => self::str($data['request_id'] ?? $context['request_id'], 64),
            'created_at' => $createdAt,
        ];
    }

    /** Chain the row to the previous one and insert it (short transaction + per-chain advisory lock). */
    protected static function write(array $row): int
    {
        $companyId = $row['company_id'];
        $changed = $row['changed_fields'];
        $createdAt = $row['created_at'];

        $payload = self::canonicalJson(self::payload($row));
        $key = 'audit:'.($companyId ?? 'global');

        // Always begin/commit: nested calls become SAVEPOINTs, so a failed audit insert can never
        // leave the surrounding request transaction in an aborted state.
        DB::beginTransaction();

        try {
            // Serialise writers per chain, but NEVER block the request on it: a long transaction elsewhere
            // (import, backfill, test run) holds the same lock until it ends, and a plain
            // pg_advisory_xact_lock() made logins and saves wait for minutes. Wait a bounded time, then
            // write anyway (an exceedingly rare chain fork is flagged by the verify endpoint, which is
            // far better than a hung request).
            self::acquireChainLock($key, in_array($row['event'], ['login', 'logout', 'failed_login'], true) ? 300 : 2000);

            $prev = $companyId === null
                ? DB::selectOne('SELECT hash FROM audit_logs WHERE company_id IS NULL ORDER BY id DESC LIMIT 1')
                : DB::selectOne('SELECT hash FROM audit_logs WHERE company_id = ? ORDER BY id DESC LIMIT 1', [$companyId]);

            $prevHash = $prev ? $prev->hash : self::GENESIS;
            $hash = hash('sha256', $prevHash.$payload);

            $result = DB::selectOne(
                'INSERT INTO audit_logs (company_id, user_id, user_name, event, auditable_type, auditable_id, auditable_label,
                    old_values, new_values, changed_fields, ip, user_agent, url, method, request_id, prev_hash, hash, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::text[], ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [
                    $row['company_id'], $row['user_id'], $row['user_name'], $row['event'],
                    $row['auditable_type'], $row['auditable_id'], $row['auditable_label'],
                    $row['old_values'] === null ? null : self::json($row['old_values']),
                    $row['new_values'] === null ? null : self::json($row['new_values']),
                    self::pgArray($changed),
                    $row['ip'], $row['user_agent'], $row['url'], $row['method'], $row['request_id'],
                    $prevHash, $hash, $createdAt,
                ]
            );

            self::moveHead($companyId, (int) $result->id, $hash, $createdAt);

            DB::commit();

            return (int) $result->id;
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    protected static ?bool $headTable = null;

    protected static ?bool $headSigned = null;

    /** Whether audit_log_heads has the HMAC column (migration applied). */
    protected static function headIsSigned(): bool
    {
        if (self::$headSigned === null) {
            try {
                self::$headSigned = Schema::hasColumn('audit_log_heads', 'hmac');
            } catch (\Throwable $e) {
                self::$headSigned = false;
            }
        }

        return self::$headSigned;
    }

    protected static function chainKey(?int $companyId): string
    {
        return $companyId === null ? 'global' : 'c'.$companyId;
    }

    protected static function hasHeadTable(): bool
    {
        if (self::$headTable === null) {
            try {
                self::$headTable = Schema::hasTable('audit_log_heads');
            } catch (\Throwable $e) {
                self::$headTable = false;
            }
        }

        return self::$headTable;
    }

    /**
     * Anchor: remember the newest row of the chain (id + hash) so verify() can detect tail deletion.
     * Runs in a SAVEPOINT and never throws: a missing table (migration not applied yet) must not break auditing.
     */
    protected static function moveHead(?int $companyId, int $id, string $hash, string $at): void
    {
        if (! self::hasHeadTable()) {
            return;
        }

        DB::beginTransaction();

        try {
            $chain = self::chainKey($companyId);

            if (self::headIsSigned()) {
                DB::statement(
                    'INSERT INTO audit_log_heads (chain, last_id, last_hash, updated_at, hmac) VALUES (?, ?, ?, ?, ?)
                     ON CONFLICT (chain) DO UPDATE SET last_id = EXCLUDED.last_id, last_hash = EXCLUDED.last_hash, updated_at = EXCLUDED.updated_at, hmac = EXCLUDED.hmac',
                    [$chain, $id, $hash, $at, self::headSignature($chain, $id, $hash, $at)]
                );
            } else {
                DB::statement(
                    'INSERT INTO audit_log_heads (chain, last_id, last_hash, updated_at) VALUES (?, ?, ?, ?)
                     ON CONFLICT (chain) DO UPDATE SET last_id = EXCLUDED.last_id, last_hash = EXCLUDED.last_hash, updated_at = EXCLUDED.updated_at',
                    [$chain, $id, $hash, $at]
                );
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            self::$headTable = false;
            self::logFailure($e);
        }
    }

    /** Try to take the per-chain advisory lock for at most $maxMs milliseconds; returns whether it was taken. */
    protected static function acquireChainLock(string $key, int $maxMs): bool
    {
        $deadline = microtime(true) + ($maxMs / 1000);

        do {
            // set_config(..., true) == SET LOCAL; folded into the same round trip as the lock attempt.
            $row = DB::selectOne(
                "SELECT set_config('lock_timeout', '2s', true), set_config('statement_timeout', '8s', true), pg_try_advisory_xact_lock(hashtext(?)) AS got",
                [$key]
            );

            if ($row && ($row->got === true || $row->got === 't' || $row->got === 1 || $row->got === '1')) {
                return true;
            }

            usleep(50000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /** Fields covered by the hash, in a fixed order. */
    public static function payload(array $row): array
    {
        return [
            'company_id' => $row['company_id'] === null ? null : (int) $row['company_id'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'user_name' => $row['user_name'],
            'event' => $row['event'],
            'auditable_type' => $row['auditable_type'],
            'auditable_id' => $row['auditable_id'] === null ? null : (string) $row['auditable_id'],
            'auditable_label' => $row['auditable_label'],
            'old_values' => $row['old_values'],
            'new_values' => $row['new_values'],
            'changed_fields' => array_values($row['changed_fields'] ?? []),
            'ip' => $row['ip'],
            'user_agent' => $row['user_agent'],
            'url' => $row['url'],
            'method' => $row['method'],
            'request_id' => $row['request_id'],
            'created_at' => $row['created_at'],
        ];
    }

    public static function canonicalJson($value): string
    {
        return json_encode(self::sortKeys($value), self::JSON_FLAGS);
    }

    protected static function json($value): string
    {
        return json_encode($value, self::JSON_FLAGS);
    }

    protected static function sortKeys($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        // Associative arrays: sort by key; lists keep their order.
        $isList = array_keys($value) === range(0, count($value) - 1);

        if (! $isList) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $k => $v) {
            $value[$k] = self::sortKeys($v);
        }

        return $value;
    }

    /**
     * Verify the hash chain of one company (null = global chain) between two dates.
     * Returns ['verified' => bool, 'checked' => int, 'first_break' => ?array, 'chain_starts_at_id' => ?int].
     */
    public static function verify(?int $companyId, ?string $from = null, ?string $to = null): array
    {
        $query = DB::table('audit_logs')->orderBy('id');
        $companyId === null ? $query->whereNull('company_id') : $query->where('company_id', $companyId);

        $firstId = (clone $query)->value('id');

        if ($from) {
            $query->where('created_at', '>=', $from.' 00:00:00');
        }
        if ($to) {
            $query->where('created_at', '<=', $to.' 23:59:59.999999');
        }

        $checked = 0;
        $break = null;
        $expectedPrev = null;

        // Previous row of the chain just before the range, to anchor prev_hash.
        $rangeFirst = (clone $query)->first();
        if ($rangeFirst) {
            $before = DB::table('audit_logs')
                ->where(function ($q) use ($companyId) {
                    $companyId === null ? $q->whereNull('company_id') : $q->where('company_id', $companyId);
                })
                ->where('id', '<', $rangeFirst->id)
                ->orderByDesc('id')
                ->first();
            $expectedPrev = $before ? $before->hash : null;
        }

        $query->select('*', DB::raw('changed_fields::text AS changed_fields_text'))->chunkById(500, function ($rows) use (&$checked, &$break, &$expectedPrev, $firstId) {
            foreach ($rows as $r) {
                $checked++;

                if ($expectedPrev !== null && $r->prev_hash !== $expectedPrev) {
                    $break = ['id' => $r->id, 'reason' => 'prev_hash does not match the previous row (a row was removed, inserted or altered)'];

                    return false;
                }

                $row = [
                    'company_id' => $r->company_id,
                    'user_id' => $r->user_id,
                    'user_name' => $r->user_name,
                    'event' => $r->event,
                    'auditable_type' => $r->auditable_type,
                    'auditable_id' => $r->auditable_id,
                    'auditable_label' => $r->auditable_label,
                    'old_values' => $r->old_values === null ? null : json_decode($r->old_values, true),
                    'new_values' => $r->new_values === null ? null : json_decode($r->new_values, true),
                    'changed_fields' => AuditLog::parsePgArray($r->changed_fields_text),
                    'ip' => $r->ip,
                    'user_agent' => $r->user_agent,
                    'url' => $r->url,
                    'method' => $r->method,
                    'request_id' => $r->request_id,
                    'created_at' => Carbon::parse($r->created_at, 'UTC')->format('Y-m-d H:i:s.u'),
                ];

                $expectedHash = hash('sha256', $r->prev_hash.self::canonicalJson(self::payload($row)));

                if (! hash_equals($expectedHash, $r->hash)) {
                    $break = ['id' => $r->id, 'reason' => 'hash does not match the row content (the row was altered)'];

                    return false;
                }

                $expectedPrev = $r->hash;
            }
        }, 'id');

        // Tail anchor: the newest row of the chain must be the one the head points to (full-chain verification only).
        if ($break === null && ! $to && self::hasHeadTable()) {
            $head = DB::table('audit_log_heads')->where('chain', self::chainKey($companyId))->first();
            $tail = DB::table('audit_logs')
                ->where(function ($q) use ($companyId) {
                    $companyId === null ? $q->whereNull('company_id') : $q->where('company_id', $companyId);
                })
                ->orderByDesc('id')
                ->first(['id', 'hash']);

            // The anchor itself must be authentic: truncating the chain and rewriting the head to match is caught here.
            if ($head && self::headIsSigned()
                && (empty($head->hmac) || ! hash_equals(self::headSignature($head->chain, (int) $head->last_id, (string) $head->last_hash, $head->updated_at), (string) $head->hmac))) {
                $break = [
                    'id' => (int) $head->last_id,
                    'reason' => 'the chain head anchor failed its HMAC check (the anchor row was altered or is unsigned)',
                ];
            } elseif ($head && (! $tail || $tail->hash !== $head->last_hash)) {
                $break = [
                    'id' => (int) $head->last_id,
                    'reason' => 'the newest audit rows are missing (the chain head anchor no longer matches the tail of the chain)',
                ];
            }
        }

        return [
            'verified' => $break === null,
            'checked' => $checked,
            'first_break' => $break,
            'chain_starts_at_id' => $firstId ? (int) $firstId : null,
        ];
    }

    // ---------------------------------------------------------------- value helpers

    /** Redact, stringify floats, truncate. Returns null for empty input. */
    public static function normalize($values)
    {
        if ($values === null) {
            return null;
        }

        if (! is_array($values)) {
            $values = ['value' => $values];
        }

        $clean = self::clean($values);

        return $clean === [] ? null : $clean;
    }

    protected static function clean($values)
    {
        $out = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) {
                $out[$key] = '[REDACTED]';
                continue;
            }

            if (is_string($key) && is_string($value) && $value !== '' && preg_match(self::PII, $key)) {
                $out[$key] = self::piiToken($value);
                continue;
            }

            if (is_array($value)) {
                $out[$key] = self::clean($value);
            } elseif (is_object($value)) {
                $out[$key] = self::clean(method_exists($value, 'toArray') ? $value->toArray() : (array) $value);
            } elseif (is_float($value)) {
                $out[$key] = (string) $value;
            } elseif (is_string($value)) {
                $value = str_replace("\0", '', $value);
                $out[$key] = mb_strlen($value) > self::MAX_VALUE_LENGTH
                    ? mb_substr($value, 0, self::MAX_VALUE_LENGTH).'…[truncated '.(mb_strlen($value) - self::MAX_VALUE_LENGTH).' chars]'
                    : $value;
            } elseif (is_bool($value) || is_int($value) || $value === null) {
                $out[$key] = $value;
            } else {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * Irreversible, keyed pseudonym of a personal value: "[pii:<16 hex>]". The same value always yields the same token (an auditor
     * can see that an e-mail changed, or look a known e-mail up with piiToken()), but the value is not recoverable and nothing
     * personal remains in the append-only chain.
     */
    public static function piiToken(string $value): string
    {
        $value = mb_strtolower(trim($value));

        return '[pii:'.substr(hash_hmac('sha256', $value, self::derivedKey('audit-pii-v1')), 0, 16).']';
    }

    /** Sub-key derived from APP_KEY so the audit module never uses the application key directly. */
    protected static function derivedKey(string $purpose): string
    {
        $key = (string) config('app.key');
        if (strpos($key, 'base64:') === 0) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return hash_hmac('sha256', $purpose, $key, true);
    }

    /** HMAC that seals one head anchor row (chain, last_id, last_hash, updated_at). */
    public static function headSignature(string $chain, int $lastId, string $lastHash, ?string $updatedAt): string
    {
        $at = $updatedAt === null ? '' : Carbon::parse($updatedAt, 'UTC')->format('Y-m-d H:i:s.u');

        return hash_hmac('sha256', implode('|', [$chain, $lastId, $lastHash, $at]), self::derivedKey('audit-head-v1'));
    }

    public static function isSensitiveName(?string $name): bool
    {
        return $name !== null && preg_match(self::SENSITIVE, $name) === 1;
    }

    protected static function str($value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = str_replace("\0", '', (string) $value);

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    protected static function pgArray(array $items): string
    {
        return '{'.implode(',', array_map(function ($i) {
            return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], str_replace("\0", '', $i)).'"';
        }, $items)).'}';
    }

    // ---------------------------------------------------------------- request context

    public static function context(): array
    {
        $request = app()->bound('request') ? app('request') : null;
        $http = $request && ! app()->runningInConsole();

        return [
            'company_id' => $http ? $request->header('company') : null,
            'ip' => $http ? $request->ip() : null,
            'user_agent' => $http ? $request->userAgent() : null,
            'url' => $http ? $request->fullUrl() : null,
            'method' => $http ? $request->method() : null,
            'request_id' => $http ? self::requestId($request) : null,
        ];
    }

    public static function requestId($request = null): string
    {
        if (self::$requestId === null) {
            $header = $request ? ($request->header('x-vercel-id') ?: $request->header('x-request-id')) : null;
            self::$requestId = $header ? substr($header, 0, 64) : (string) Str::uuid();
        }

        return self::$requestId;
    }

    public static function resetRequest(): void
    {
        self::$requestId = null;
    }

    public static function currentUser()
    {
        try {
            return Auth::user() ?: (app()->bound('request') ? app('request')->user() : null);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function logFailure(\Throwable $e): void
    {
        try {
            Log::error('audit-log write failed: '.get_class($e).': '.$e->getMessage());
        } catch (\Throwable $ignored) {
            // nothing else we can do
        }
    }
}
