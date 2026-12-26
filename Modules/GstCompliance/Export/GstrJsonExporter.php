<?php

namespace Modules\GstCompliance\Export;

use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\Gstr1Service;
use Crater\Services\Gst\Gstr3bService;
use Crater\Support\Gst\Gstin;
use Crater\Support\Gst\HsnDigits;
use Modules\GstCompliance\Gstr2b\Gstr2bService;
use Modules\GstCompliance\Support\Audit;

/**
 * GSTR-1 / GSTR-3B JSON for the GST offline tool / portal upload. The report builders (Gstr1Service, Gstr3bService) stay the
 * single source of truth and remain free; this class adds (a) a structural validator that lists every problem with a JSON path,
 * (b) the optional 2B-based ITC for 3B table 4, and (c) an audit entry for the export.
 *
 * NOT verified against the live GST portal / current offline utility: key names, version string and the `hash` field follow the
 * authors' understanding. The validator tells you what it checked; a CA must upload the file once to the portal sandbox/offline
 * tool before first real use (docs/enterprise-platform/16-gst-compliance.md).
 */
class GstrJsonExporter
{
    private const RATES = [0, 0.1, 0.25, 0.5, 1, 1.5, 3, 5, 6, 7.5, 12, 18, 28, 40];

    private $gstr2b;

    public function __construct(Gstr2bService $gstr2b)
    {
        $this->gstr2b = $gstr2b;
    }

    /** @return array{json:array,issues:array<int,array{path:string,code:string}>,filename:string} */
    public function gstr1(int $companyId, string $from, string $to, ?string $gstin = null): array
    {
        $ctx = GstContext::for($companyId, $gstin);
        $svc = new Gstr1Service($ctx);
        $built = $svc->build($from, $to);
        $json = $svc->toPortalJson($built);
        $issues = $this->validateGstr1($json);
        // G5: HSN digits by aggregate turnover (4 up to INR 5 crore, 6 above): a warning, never blocking
        foreach ((array) ($json['hsn']['data'] ?? []) as $i => $h) {
            if ($w = HsnDigits::warning($h['hsn_sc'] ?? '', $companyId)) {
                $issues[] = ['path' => "hsn.data[$i].hsn_sc", 'code' => $w['code'], 'severity' => 'warning', 'message_key' => $w['message_key'], 'params' => $w['params']];
            }
        }
        foreach ((array) ($built['warnings'] ?? []) as $w) {
            $issues[] = ['path' => 'report', 'code' => is_array($w) ? ($w['code'] ?? 'warning') : (string) $w];
        }
        Audit::log('exported', $companyId, 'GstReport', null, 'GSTR-1 '.date('mY', strtotime($from)), [], ['issues' => count($issues)]);

        return ['json' => $json, 'issues' => $issues, 'filename' => 'GSTR1_'.($ctx->gstin ?: 'NOGSTIN').'_'.date('mY', strtotime($from)).'.json'];
    }

    /** @return array{json:array,issues:array,filename:string,itc_source:string} */
    public function gstr3b(int $companyId, string $from, string $to, ?string $gstin = null, bool $itcFrom2b = false): array
    {
        $ctx = GstContext::for($companyId, $gstin);
        $svc = new Gstr3bService($ctx);
        $json = $svc->toPortalJson($svc->build($from, $to));
        $source = 'books';

        // table 3.1 / 4 completeness: inward supplies (exempt, nil, non-GST) are not tracked yet -> zero rows
        $json['inward_sup'] = $json['inward_sup'] ?? ['isup_details' => [['ty' => 'GST', 'inter' => 0, 'intra' => 0], ['ty' => 'NONGST', 'inter' => 0, 'intra' => 0]]];

        if ($itcFrom2b && $ctx->gstin) {
            $report = $this->gstr2b->report($companyId, $ctx->gstin, date('mY', strtotime($from)));
            if ($report['entries']) {
                $c = $report['itc_claimable'];
                $oth = ['ty' => 'OTH', 'iamt' => round($c['igst'] / 100, 2), 'camt' => round($c['cgst'] / 100, 2), 'samt' => round($c['sgst'] / 100, 2), 'csamt' => round($c['cess'] / 100, 2)];
                foreach ($json['itc_elg']['itc_avl'] as $i => $row) {
                    if ($row['ty'] === 'OTH') {
                        $json['itc_elg']['itc_avl'][$i] = $oth;
                    }
                }
                $json['itc_elg']['itc_net'] = array_diff_key($oth, ['ty' => 1]);
                $source = 'gstr2b';
            }
        }

        $issues = $this->validateGstr3b($json);
        Audit::log('exported', $companyId, 'GstReport', null, 'GSTR-3B '.date('mY', strtotime($from)), [], ['issues' => count($issues), 'itc_source' => $source]);

        return ['json' => $json, 'issues' => $issues, 'filename' => 'GSTR3B_'.($ctx->gstin ?: 'NOGSTIN').'_'.date('mY', strtotime($from)).'.json', 'itc_source' => $source];
    }

    // ------------------------------------------------------------------ validation

    public function validateGstr1(array $j): array
    {
        $issues = [];
        $add = function (string $path, string $code) use (&$issues) {
            $issues[] = ['path' => $path, 'code' => $code];
        };

        if (empty($j['gstin']) || ! Gstin::isValid($j['gstin'])) {
            $add('gstin', 'invalid_gstin');
        }
        if (! preg_match('/^(0[1-9]|1[0-2])20[0-9]{2}$/', (string) ($j['fp'] ?? ''))) {
            $add('fp', 'invalid_filing_period');
        }
        if (($j['hash'] ?? '') === 'hash') {
            $add('hash', 'placeholder_hash'); // the offline tool recomputes it; flagged so nobody believes it is a real checksum
        }

        foreach ((array) ($j['b2b'] ?? []) as $i => $sup) {
            if (! Gstin::isValid($sup['ctin'] ?? '')) {
                $add("b2b[$i].ctin", 'invalid_gstin');
            }
            foreach ($sup['inv'] as $k => $inv) {
                $this->invoice("b2b[$i].inv[$k]", $inv, $add, true);
            }
        }
        foreach ((array) ($j['b2cl'] ?? []) as $i => $grp) {
            foreach ($grp['inv'] as $k => $inv) {
                $this->invoice("b2cl[$i].inv[$k]", $inv, $add, false);
            }
        }
        foreach ((array) ($j['b2cs'] ?? []) as $i => $row) {
            if (! Gstin::knownState($row['pos'] ?? null)) {
                $add("b2cs[$i].pos", 'invalid_pos');
            }
            // table 7 is netted with credit notes of B2CS invoices (negative values are legitimate here)
            $this->amounts("b2cs[$i]", ['txval' => $row['txval'] ?? null, 'iamt' => $row['iamt'] ?? 0, 'camt' => $row['camt'] ?? 0, 'samt' => $row['samt'] ?? 0, 'csamt' => $row['csamt'] ?? 0], $add, true);
            $this->rate("b2cs[$i].rt", $row['rt'] ?? null, $add);
        }
        foreach ((array) ($j['cdnr'] ?? []) as $i => $sup) {
            if (! Gstin::isValid($sup['ctin'] ?? '')) {
                $add("cdnr[$i].ctin", 'invalid_gstin');
            }
            foreach ((array) ($sup['nt'] ?? []) as $k => $nt) {
                $this->note("cdnr[$i].nt[$k]", $nt, $add, false);
            }
        }
        foreach ((array) ($j['cdnur'] ?? []) as $i => $nt) {
            $this->note("cdnur[$i]", $nt, $add, true);
        }
        foreach ((array) ($j['hsn']['data'] ?? []) as $i => $h) {
            if (! preg_match('/^[0-9]{4,8}$/', (string) ($h['hsn_sc'] ?? ''))) {
                $add("hsn.data[$i].hsn_sc", 'invalid_hsn');
            }
            if (empty($h['uqc'])) {
                $add("hsn.data[$i].uqc", 'missing_uqc');
            }
        }

        return $issues;
    }

    private function invoice(string $p, array $inv, callable $add, bool $needsRchrg): void
    {
        if (! preg_match('/^[A-Za-z0-9\/-]{1,16}$/', (string) ($inv['inum'] ?? ''))) {
            $add("$p.inum", 'invalid_invoice_number');
        }
        if (! preg_match('/^\d{2}-\d{2}-\d{4}$/', (string) ($inv['idt'] ?? ''))) {
            $add("$p.idt", 'invalid_date_format');
        }
        $this->amounts($p, ['val' => $inv['val'] ?? null], $add);
        if (isset($inv['pos']) && ! Gstin::knownState($inv['pos'])) {
            $add("$p.pos", 'invalid_pos');
        }
        if ($needsRchrg && ! in_array($inv['rchrg'] ?? null, ['Y', 'N'], true)) {
            $add("$p.rchrg", 'invalid_reverse_charge');
        }
        if (empty($inv['itms'])) {
            $add("$p.itms", 'no_items');
        }
        foreach ((array) ($inv['itms'] ?? []) as $n => $it) {
            $d = $it['itm_det'] ?? [];
            $this->rate("$p.itms[$n].itm_det.rt", $d['rt'] ?? null, $add);
            $this->amounts("$p.itms[$n].itm_det", array_intersect_key($d, array_flip(['txval', 'iamt', 'camt', 'samt', 'csamt'])), $add);
        }
    }

    /** table 9B credit/debit note (CDNR row, or CDNUR row when $unregistered) */
    private function note(string $p, array $nt, callable $add, bool $unregistered): void
    {
        if (! in_array($nt['ntty'] ?? null, ['C', 'D'], true)) {
            $add("$p.ntty", 'invalid_note_type');
        }
        if (! preg_match('/^[A-Za-z0-9\/-]{1,16}$/', (string) ($nt['nt_num'] ?? ''))) {
            $add("$p.nt_num", 'invalid_note_number');
        }
        if (! preg_match('/^\d{2}-\d{2}-\d{4}$/', (string) ($nt['nt_dt'] ?? ''))) {
            $add("$p.nt_dt", 'invalid_date_format');
        }
        if (! in_array($nt['p_gst'] ?? null, ['Y', 'N'], true)) {
            $add("$p.p_gst", 'invalid_pre_gst_flag');
        }
        if (! preg_match('/^[A-Za-z0-9\/-]{1,16}$/', (string) ($nt['inum'] ?? '')) || ! preg_match('/^\d{2}-\d{2}-\d{4}$/', (string) ($nt['idt'] ?? ''))) {
            $add("$p.inum", 'missing_original_invoice'); // the portal needs the invoice a note refers to
        }
        $this->amounts($p, ['val' => $nt['val'] ?? null], $add);
        if ($unregistered) {
            if (! in_array($nt['typ'] ?? null, ['B2CL', 'EXPWP', 'EXPWOP'], true)) {
                $add("$p.typ", 'invalid_cdnur_type');
            }
            if (($nt['typ'] ?? null) === 'B2CL' && ! Gstin::knownState($nt['pos'] ?? null)) {
                $add("$p.pos", 'invalid_pos');
            }
        } elseif (! Gstin::knownState($nt['pos'] ?? null)) {
            $add("$p.pos", 'invalid_pos');
        }
        if (empty($nt['itms'])) {
            $add("$p.itms", 'no_items');
        }
        foreach ((array) ($nt['itms'] ?? []) as $n => $it) {
            $d = $it['itm_det'] ?? [];
            $this->rate("$p.itms[$n].itm_det.rt", $d['rt'] ?? null, $add);
            $this->amounts("$p.itms[$n].itm_det", array_intersect_key($d, array_flip(['txval', 'iamt', 'camt', 'samt', 'csamt'])), $add);
        }
    }

    private function rate(string $p, $rt, callable $add): void
    {
        if (! is_numeric($rt) || ! in_array((float) $rt, array_map('floatval', self::RATES), true)) {
            $add($p, 'invalid_rate');
        }
    }

    private function amounts(string $p, array $vals, callable $add, bool $allowNegative = false): void
    {
        foreach ($vals as $k => $v) {
            if ($v === null || ! is_numeric($v) || (! $allowNegative && $v < 0) || abs($v * 100 - round($v * 100)) > 1e-6) {
                $add("$p.$k", 'invalid_amount');
            }
        }
    }

    public function validateGstr3b(array $j): array
    {
        $issues = [];
        $add = function (string $path, string $code) use (&$issues) {
            $issues[] = ['path' => $path, 'code' => $code];
        };

        if (empty($j['gstin']) || ! Gstin::isValid($j['gstin'])) {
            $add('gstin', 'invalid_gstin');
        }
        if (! preg_match('/^(0[1-9]|1[0-2])20[0-9]{2}$/', (string) ($j['ret_period'] ?? ''))) {
            $add('ret_period', 'invalid_return_period');
        }
        foreach (['sup_details' => ['osup_det', 'osup_zero', 'osup_nil_exmp', 'isup_rev', 'osup_nongst'], 'itc_elg' => ['itc_avl', 'itc_rev', 'itc_net', 'itc_inelg'], 'inter_sup' => ['unreg_details', 'comp_details', 'uin_details']] as $sec => $keys) {
            foreach ($keys as $k) {
                if (! isset($j[$sec][$k])) {
                    $add("$sec.$k", 'missing_section');
                }
            }
        }
        foreach (['osup_det', 'osup_zero', 'isup_rev'] as $k) {
            $this->amounts('sup_details.'.$k, (array) ($j['sup_details'][$k] ?? []), $add);
        }
        foreach ((array) ($j['itc_elg']['itc_avl'] ?? []) as $i => $row) {
            $this->amounts("itc_elg.itc_avl[$i]", array_intersect_key($row, array_flip(['iamt', 'camt', 'samt', 'csamt'])), $add);
        }

        return $issues;
    }
}
