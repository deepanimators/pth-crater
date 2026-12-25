<?php

namespace Modules\GstCompliance\Gstr2b;

use Crater\Services\Gst\GstContext;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Outbox\OutboxService;
use Modules\GstCompliance\Support\Audit;

/**
 * GSTR-2B: import (file upload or GSP fetch), reconcile with purchase bills, ITC summary, IMS actions, mismatch report.
 * Every query is scoped by company_id; a document whose recipient GSTIN does not belong to the company is rejected.
 */
class Gstr2bService
{
    public const IMS_ACTIONS = ['pending', 'accepted', 'rejected'];

    private $reconciler;
    private $gateway;
    private $outbox;

    public function __construct(Gstr2bReconciler $reconciler, GspGateway $gateway, OutboxService $outbox)
    {
        $this->reconciler = $reconciler;
        $this->gateway = $gateway;
        $this->outbox = $outbox;
    }

    /** @throws \InvalidArgumentException */
    public function import(int $companyId, array $doc, string $source = 'file'): array
    {
        $parsed = Gstr2bParser::parse($doc);

        $own = GstContext::for($companyId)->allGstins;
        if (! in_array($parsed['gstin'], $own, true)) {
            throw new \InvalidArgumentException('This GSTR-2B belongs to GSTIN '.$parsed['gstin'].', which is not a GSTIN of this company.');
        }

        $hash = hash('sha256', json_encode($doc));
        $existing = DB::table('gst_gstr2b_imports')->where('company_id', $companyId)->where('gstin', $parsed['gstin'])->where('period', $parsed['period'])->where('payload_hash', $hash)->first();
        if ($existing) {
            return ['import_id' => (int) $existing->id, 'duplicate' => true] + $this->reconciler->reconcile($companyId, $parsed['gstin'], $parsed['period']);
        }

        $importId = DB::transaction(function () use ($companyId, $parsed, $hash, $source) {
            $id = DB::table('gst_gstr2b_imports')->insertGetId(['company_id' => $companyId, 'gstin' => $parsed['gstin'], 'period' => $parsed['period'], 'source' => $source,
                'payload_hash' => $hash, 'entry_count' => count($parsed['entries']), 'created_at' => now(), 'updated_at' => now()]);

            foreach ($parsed['entries'] as $e) {
                $key = ['company_id' => $companyId, 'gstin' => $parsed['gstin'], 'period' => $parsed['period'], 'section' => $e['section'],
                    'supplier_gstin' => $e['supplier_gstin'], 'doc_type' => $e['doc_type'], 'doc_no' => $e['doc_no']];
                $row = DB::table('gst_gstr2b_entries')->where($key)->first();
                $vals = $e + ['import_id' => $id, 'updated_at' => now()];
                unset($vals['section'], $vals['supplier_gstin'], $vals['doc_type'], $vals['doc_no']);
                if ($row) {
                    DB::table('gst_gstr2b_entries')->where('id', $row->id)->update($vals); // ims_action of the existing row is kept
                } else {
                    DB::table('gst_gstr2b_entries')->insert($key + $vals + ['created_at' => now()]);
                }
            }

            return $id;
        });

        $result = $this->reconciler->reconcile($companyId, $parsed['gstin'], $parsed['period']);
        Audit::log('created', $companyId, 'GstGstr2b', $importId, $parsed['gstin'].' '.$parsed['period'], [], ['entries' => count($parsed['entries']), 'source' => $source] + $result['summary']);

        return ['import_id' => (int) $importId, 'duplicate' => false, 'skipped_sections' => $parsed['skipped_sections'], 'warnings' => $parsed['warnings']] + $result;
    }

    /** Fetch through the GSP and import (run from the outbox / a button; needs credentials). */
    public function fetch(int $companyId, string $gstin, string $period): array
    {
        $doc = $this->gateway->call($companyId, $gstin, function (GspClient $c, GspSession $s) use ($period) {
            return $c->getGstr2b($s, $period);
        });

        return $this->import($companyId, $doc, 'gsp');
    }

    // ------------------------------------------------------------------ report

    public function report(int $companyId, string $gstin, string $period): array
    {
        $rows = DB::table('gst_gstr2b_entries')->where('company_id', $companyId)->where('gstin', $gstin)->where('period', $period)->orderBy('supplier_gstin')->orderBy('doc_no')->get();

        $claim = ['igst' => 0, 'cgst' => 0, 'sgst' => 0, 'cess' => 0];
        $reverse = $claim;
        $byStatus = [];
        $list = [];
        foreach ($rows as $r) {
            $m = json_decode($r->match_diff ?: '{}', true) ?: [];
            $itc = $m['itc'] ?? ['decision' => 'unknown', 'claimable' => $claim];
            foreach ($claim as $k => $_) {
                $claim[$k] += $itc['claimable'][$k] ?? 0;
                $reverse[$k] += $itc['reverse'][$k] ?? 0;
            }
            $byStatus[$r->match_status] = ($byStatus[$r->match_status] ?? 0) + 1;
            $list[] = ['id' => (int) $r->id, 'supplier_gstin' => $r->supplier_gstin, 'supplier_name' => $r->supplier_name, 'doc_type' => $r->doc_type, 'doc_no' => $r->doc_no,
                'doc_date' => $r->doc_date, 'taxable' => (int) $r->taxable, 'igst' => (int) $r->igst, 'cgst' => (int) $r->cgst, 'sgst' => (int) $r->sgst, 'cess' => (int) $r->cess,
                'match_status' => $r->match_status, 'bill_id' => $r->bill_id ? (int) $r->bill_id : null, 'diff' => $m['diff'] ?? null, 'itc_decision' => $itc['decision'],
                'itc_note' => $itc['note'] ?? '', 'suggested_action' => $m['suggested_action'] ?? 'pending', 'ims_action' => $r->ims_action, 'ims_synced' => $r->ims_synced];
        }

        return ['period' => $period, 'gstin' => $gstin, 'counts' => $byStatus, 'itc_claimable' => $claim, 'itc_reversal' => $reverse,
            'entries' => $list, 'books_not_in_2b' => $this->reconciler->booksNotIn2b($companyId, $gstin, $period)];
    }

    /** Only the lines that need attention: everything except exact matches, plus the reverse list. */
    public function mismatchReport(int $companyId, string $gstin, string $period): array
    {
        $r = $this->report($companyId, $gstin, $period);
        $r['entries'] = array_values(array_filter($r['entries'], function ($e) {
            return $e['match_status'] !== 'exact';
        }));

        return $r;
    }

    public function mismatchCsv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['side', 'supplier_gstin', 'supplier_name', 'doc_type', 'doc_no', 'doc_date', 'taxable', 'igst', 'cgst', 'sgst', 'cess', 'match_status', 'itc_decision', 'suggested_action', 'ims_action']);
        $money = function ($m) {
            return number_format($m / 100, 2, '.', '');
        };
        foreach ($report['entries'] as $e) {
            fputcsv($out, ['2B', $e['supplier_gstin'], $e['supplier_name'], $e['doc_type'], $e['doc_no'], $e['doc_date'], $money($e['taxable']), $money($e['igst']), $money($e['cgst']),
                $money($e['sgst']), $money($e['cess']), $e['match_status'], $e['itc_decision'], $e['suggested_action'], $e['ims_action']]);
        }
        foreach ($report['books_not_in_2b'] as $b) {
            fputcsv($out, ['books', $b['supplier_gstin'], $b['supplier_name'], 'INV', $b['doc_no'], $b['doc_date'], $money($b['taxable']), $money($b['igst']), $money($b['cgst']),
                $money($b['sgst']), $money($b['cess']), 'books_not_in_2b', '', '', '']);
        }
        rewind($out);

        return stream_get_contents($out);
    }

    // ------------------------------------------------------------------ IMS

    /**
     * Record the user's accept / reject / pending decision and queue the push to the portal (through the GSP).
     *
     * @param  int[]  $entryIds
     */
    public function setImsAction(int $companyId, array $entryIds, string $action): array
    {
        if (! in_array($action, self::IMS_ACTIONS, true)) {
            throw new \InvalidArgumentException('Action must be pending, accepted or rejected.');
        }

        $rows = DB::table('gst_gstr2b_entries')->where('company_id', $companyId)->whereIn('id', $entryIds)->get();
        $found = $rows->pluck('id')->map(function ($i) {
            return (int) $i;
        })->all();
        $ignored = array_values(array_diff(array_map('intval', $entryIds), $found)); // other company's / unknown ids are ignored, never touched

        $queued = 0;
        foreach ($rows->groupBy('gstin') as $gstin => $group) {
            $ids = $group->pluck('id')->map(function ($i) {
                return (int) $i;
            })->all();
            DB::table('gst_gstr2b_entries')->where('company_id', $companyId)->whereIn('id', $ids)->update(['ims_action' => $action, 'updated_at' => now()]);

            $docs = $group->map(function ($r) use ($action) {
                return ['ctin' => $r->supplier_gstin, 'doc_no' => $r->doc_no, 'doc_date' => $r->doc_date, 'doc_type' => $r->doc_type, 'action' => $action];
            })->values()->all();
            $key = 'ims:'.substr(hash('sha256', $companyId.$gstin.$action.implode(',', $ids).microtime(true)), 0, 30);
            $this->outbox->enqueue($companyId, 'ims.sync', 'gstr2b', null, ['gstin' => (string) $gstin, 'ids' => $ids, 'docs' => $docs, 'action' => $action], $key);
            $queued += count($ids);
        }

        Audit::log('updated', $companyId, 'GstGstr2b', null, 'IMS '.$action, [], ['action' => $action, 'count' => $queued]);

        return ['updated' => $queued, 'ignored' => $ignored];
    }

    public function performImsSync(object $job, array $p): array
    {
        $res = $this->gateway->call((int) $job->company_id, $p['gstin'], function (GspClient $c, GspSession $s) use ($p) {
            return $c->setImsActions($s, $p['docs']);
        });
        DB::table('gst_gstr2b_entries')->where('company_id', $job->company_id)->whereIn('id', $p['ids'])->update(['ims_synced' => $p['action'], 'updated_at' => now()]);

        return $res;
    }

    public function failImsSync(object $job, array $p, string $message): void
    {
        // the local decision stays; ims_synced stays empty so the UI shows it as "not yet on the portal"
    }
}
