<?php

namespace Crater\Services\ServiceApi;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Durable, never-expiring dedupe by (company_id, external_ref). The 24 h Idempotency-Key window only covers quick
 * retries; this ledger is what makes the Hub's at-least-once delivery an exactly-once effect.
 *
 *   unknown ref                      -> claim it (pending), create the document, mark done      => created
 *   known ref, same body             -> nothing is written                                      => replayed
 *   known ref, different body / kind -> 409 external_ref_conflict (+ existing document id)
 *   claim still pending              -> 409 request_in_progress (Retry-After), abandoned claims are re-checked
 *
 * Never call run() inside a DB transaction (the claim must be visible to concurrent callers immediately).
 */
class ExternalRefGuard
{
    /**
     * @param  callable():int  $create  creates the document, returns its id (must set external_ref on the document)
     * @return array{0:string,1:int} ['created'|'replayed', document id]
     */
    public function run(int $companyId, string $ref, string $kind, string $requestHash, ?int $keyId, callable $create): array
    {
        $stale = (int) config('service_api.claim_stale_seconds');

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $row = DB::table('service_api_documents')->where('company_id', $companyId)->where('external_ref', $ref)->first();

            if ($row) {
                if ($row->kind !== $kind || ! hash_equals((string) $row->request_hash, $requestHash)) {
                    throw new ServiceApiException(409, 'external_ref_conflict', 'This external_ref was already used with a different request.', [
                        'external_ref' => $ref, 'existing_kind' => $row->kind, 'existing_id' => $row->document_id ? (int) $row->document_id : null,
                    ]);
                }

                if ($row->state === 'done') {
                    return ['replayed', (int) $row->document_id];
                }

                if (strtotime((string) $row->updated_at) > time() - $stale) {
                    throw new ServiceApiException(409, 'request_in_progress', 'A request with this external_ref is still being processed.', ['external_ref' => $ref], 2);
                }

                // abandoned claim (process died): the document may exist already
                $existing = self::findDocumentId($kind, $companyId, $ref);
                if ($existing) {
                    DB::table('service_api_documents')->where('id', $row->id)->update(['state' => 'done', 'document_id' => $existing, 'updated_at' => now()]);

                    return ['replayed', $existing];
                }
                DB::table('service_api_documents')->where('id', $row->id)->where('state', 'pending')->delete();

                continue;
            }

            try {
                $claimId = DB::table('service_api_documents')->insertGetId([
                    'company_id' => $companyId, 'external_ref' => $ref, 'kind' => $kind, 'request_hash' => $requestHash,
                    'state' => 'pending', 'key_id' => $keyId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (QueryException $e) {
                continue; // lost the race for the claim: re-read it
            }

            try {
                $id = (int) $create();
            } catch (\Throwable $e) {
                DB::table('service_api_documents')->where('id', $claimId)->where('state', 'pending')->delete();

                throw $e;
            }

            DB::table('service_api_documents')->where('id', $claimId)->update(['state' => 'done', 'document_id' => $id, 'updated_at' => now()]);

            return ['created', $id];
        }

        throw new ServiceApiException(409, 'request_in_progress', 'A request with this external_ref is still being processed.', ['external_ref' => $ref], 2);
    }

    public static function findDocumentId(string $kind, int $companyId, string $ref): ?int
    {
        $table = ['invoice' => 'invoices', 'payment' => 'payments', 'credit_note' => 'sales_notes'][$kind] ?? null;
        $id = $table ? DB::table($table)->where('company_id', $companyId)->where('external_ref', $ref)->value('id') : null;

        return $id ? (int) $id : null;
    }

    /** stable fingerprint of a validated request body (key order and whitespace do not matter) */
    public static function hash(string $kind, array $body): string
    {
        $sort = function ($v) use (&$sort) {
            if (is_array($v)) {
                $isList = array_keys($v) === range(0, count($v) - 1);
                if (! $isList) {
                    ksort($v);
                }

                return array_map($sort, $v);
            }

            return $v;
        };

        return hash('sha256', $kind.'|'.json_encode($sort($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
