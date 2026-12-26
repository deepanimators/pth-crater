<?php

namespace Crater\Services\Gst;

use Crater\Support\Gst\PlaceOfSupply;

/**
 * GSTR-1 preparation: B2B, B2CL, B2CS, exports, nil/exempt (table 8), credit/debit notes (CDNR / CDNUR, table 9B) and HSN
 * summary (table 12), built from issued invoices and the notes posted in sales_notes (GstNotesReader decides where each note
 * goes; notes of B2CS / nil invoices are netted into tables 7 / 8). "Documents issued" (table 13) is NOT included yet.
 *
 * `build()` returns an internal structure in minor units; `toPortalJson()` renders the offline-tool JSON.
 * The JSON key names follow the GST offline tool schema as remembered by the author and are NOT verified against the
 * current portal (see docs/ai-enterprise/06-india-compliance-implementation.md section "Not verified").
 */
class Gstr1Service
{
    /** @var GstContext */
    private $ctx;

    public function __construct(GstContext $ctx)
    {
        $this->ctx = $ctx;
    }

    public function build(string $from, string $to): array
    {
        $invoices = (new GstSalesReader($this->ctx))->invoices($from, $to);

        $b2b = $b2cl = $exp = [];
        $b2cs = [];
        $nil = [];
        $hsn = [];
        $warnings = [];
        $totals = ['taxable' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0, 'invoice_value' => 0, 'invoices' => 0];

        foreach ($invoices as $inv) {
            foreach ($inv['warnings'] as $w) {
                $warnings[] = ['invoice' => $inv['number'], 'code' => $w];
            }
            if (strlen($inv['number']) > 16) {
                $warnings[] = ['invoice' => $inv['number'], 'code' => 'invoice_number_shortened_for_portal'];
            }

            $taxedLines = [];
            foreach ($inv['lines'] as $line) {
                // nil/exempt table: zero-rated-by-no-tax lines of non-export invoices
                // (outward RCM supplies to a registered buyer carry no tax in the voucher but stay in B2B with rchrg = Y, as in Tally)
                if ($line['nil'] && $inv['category'] !== 'EXP' && $inv['treatment'] !== 'SEZ' && ! ($inv['reverse_charge'] && $inv['category'] === 'B2B')) {
                    $key = $this->nilKey($inv);
                    $nil[$key] = $nil[$key] ?? ['sply_ty' => $key, 'nil_amt' => 0, 'expt_amt' => 0, 'ngsup_amt' => 0];
                    $nil[$key][$line['nil_kind'] === 'exempt' ? 'expt_amt' : 'nil_amt'] += $line['taxable'];
                } else {
                    $taxedLines[] = $line;
                }

                $this->addHsn($hsn, $line, $inv);
            }

            if (! $taxedLines) {
                continue;
            }

            $inv['lines'] = $taxedLines;
            $totals['invoices']++;
            $totals['invoice_value'] += $inv['total'];
            foreach ($taxedLines as $l) {
                $totals['taxable'] += $l['taxable'];
                foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
                    $totals[$f] += $l[$f];
                }
            }

            switch ($inv['category']) {
                case 'B2B':
                    $b2b[$inv['ctin']][] = $inv;
                    break;
                case 'EXP':
                    $exp[] = $inv;
                    break;
                case 'B2CL':
                    $b2cl[$inv['pos']][] = $inv;
                    break;
                default:
                    foreach ($taxedLines as $l) {
                        $k = $inv['supply'].'|'.$inv['pos'].'|'.number_format($l['rate'], 2, '.', '');
                        $b2cs[$k] = $b2cs[$k] ?? ['sply_ty' => $inv['supply'] === PlaceOfSupply::INTRA ? 'INTRA' : 'INTER', 'pos' => $inv['pos'], 'rate' => $l['rate'],
                            'taxable' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
                        $b2cs[$k]['taxable'] += $l['taxable'];
                        foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
                            $b2cs[$k][$f] += $l[$f];
                        }
                    }
            }
        }

        // ---- credit / debit notes (G4): CDNR, CDNUR, and netting into B2CS / nil
        $cdnr = $cdnur = [];
        $noteTotals = ['credit_notes' => 0, 'debit_notes' => 0, 'cdnr' => 0, 'cdnur' => 0, 'b2cs_adjusted' => 0, 'nil_adjusted' => 0];
        foreach ((new GstNotesReader($this->ctx))->notes($from, $to) as $note) {
            foreach ($note['warnings'] as $w) {
                $warnings[] = ['invoice' => $note['number'], 'code' => $w];
            }
            if (strlen($note['number']) > 16) {
                $warnings[] = ['invoice' => $note['number'], 'code' => 'invoice_number_shortened_for_portal'];
            }
            $noteTotals[$note['note_type'] === 'C' ? 'credit_notes' : 'debit_notes']++;
            $sign = $note['note_type'] === 'C' ? -1 : 1;

            switch ($note['section']) {
                case 'cdnr':
                    $cdnr[$note['ctin']][] = $note;
                    $noteTotals['cdnr']++;
                    break;
                case 'cdnur':
                    $cdnur[] = $note;
                    $noteTotals['cdnur']++;
                    break;
                case 'nil_adjust':
                    foreach ($note['lines'] as $l) {
                        $key = $this->nilKey($note);
                        $nil[$key] = $nil[$key] ?? ['sply_ty' => $key, 'nil_amt' => 0, 'expt_amt' => 0, 'ngsup_amt' => 0];
                        $nil[$key][$l['nil_kind'] === 'exempt' ? 'expt_amt' : 'nil_amt'] += $sign * $l['taxable'];
                    }
                    $noteTotals['nil_adjusted']++;
                    break;
                default: // b2cs_adjust
                    foreach ($note['lines'] as $l) {
                        $k = $note['supply'].'|'.$note['pos'].'|'.number_format($l['rate'], 2, '.', '');
                        $b2cs[$k] = $b2cs[$k] ?? ['sply_ty' => $note['supply'] === PlaceOfSupply::INTRA ? 'INTRA' : 'INTER', 'pos' => $note['pos'], 'rate' => $l['rate'],
                            'taxable' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
                        $b2cs[$k]['taxable'] += $sign * $l['taxable'];
                        foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
                            $b2cs[$k][$f] += $sign * $l[$f];
                        }
                    }
                    $noteTotals['b2cs_adjusted']++;
            }
        }
        ksort($cdnr);

        // G5: HSN digits by aggregate turnover, a warning only
        foreach ($hsn as $h) {
            if ($w = \Crater\Support\Gst\HsnDigits::warning($h['hsn_sc'], $this->ctx->companyId)) {
                $warnings[] = ['invoice' => '', 'code' => $w['code'], 'hsn' => $h['hsn_sc'], 'digits' => $w['params']['digits']];
            }
        }

        ksort($b2b);
        ksort($b2cl);
        ksort($b2cs);
        ksort($nil);
        ksort($hsn);

        return [
            'gstin' => $this->ctx->gstin,
            'period' => ['from' => $from, 'to' => $to],
            'supplier_state' => $this->ctx->stateCode,
            'b2b' => $b2b,
            'b2cl' => $b2cl,
            'b2cs' => array_values($b2cs),
            'exp' => $exp,
            'cdnr' => $cdnr,
            'cdnur' => $cdnur,
            'note_totals' => $noteTotals,
            'nil' => array_values($nil),
            'hsn' => array_values($hsn),
            'totals' => $totals,
            'warnings' => $warnings,
            'invoices_considered' => count($invoices),
            'not_included' => ['documents_issued', 'amendments', 'advances_received', 'ecommerce_supplies'],
        ];
    }

    // ------------------------------------------------------------------ HSN / nil

    /** one entry per GST rate, as the portal wants note items (table 9B) */
    private function noteLinesByRate(array $lines): array
    {
        $by = [];
        foreach ($lines as $l) {
            $k = number_format($l['rate'], 2, '.', '');
            $by[$k] = $by[$k] ?? ['rate' => $l['rate'], 'taxable' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
            $by[$k]['taxable'] += $l['taxable'];
            foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
                $by[$k][$f] += $l[$f];
            }
        }
        ksort($by);

        return array_values($by);
    }

    private function nilKey(array $inv): string
    {
        $registered = in_array($inv['treatment'], ['REGISTERED', 'COMPOSITION', 'SEZ'], true);
        $inter = $inv['supply'] === PlaceOfSupply::INTER;

        return ($inter ? 'INTR' : 'INTRA').($registered ? 'B2B' : 'B2C');
    }

    private function addHsn(array &$hsn, array $line, array $inv): void
    {
        $key = ($line['hsn'] !== '' ? $line['hsn'] : 'NA').'|'.$line['uqc'].'|'.number_format($line['rate'], 2, '.', '');
        $hsn[$key] = $hsn[$key] ?? ['hsn_sc' => $line['hsn'], 'desc' => '', 'uqc' => $line['uqc'], 'rate' => $line['rate'],
            'qty' => 0.0, 'val' => 0, 'taxable' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
        $row = &$hsn[$key];
        if ($row['desc'] === '' && $line['description'] !== '') {
            $row['desc'] = mb_substr($line['description'], 0, 30);
        }
        $row['qty'] += $line['qty'];
        $row['taxable'] += $line['taxable'];
        foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
            $row[$f] += $line[$f];
        }
        $row['val'] += $line['taxable'] + $line['iamt'] + $line['camt'] + $line['samt'] + $line['csamt'];
    }

    // ------------------------------------------------------------------ portal JSON

    /**
     * The portal accepts at most 16 characters ([A-Za-z0-9/-]). Our numbers (INV-000325/12/2026 = 18 chars) are shortened by
     * writing the year with two digits (INV-000325/12/26); anything still too long keeps its last 16 characters.
     * The shortened number must be agreed with the CA: it differs from the number printed on the invoice.
     */
    public static function portalInvoiceNumber($number): string
    {
        $n = preg_replace('/[^A-Za-z0-9\/\-]/', '', (string) $number);

        if (strlen($n) > 16) {
            $n = preg_replace('#/(\d{2})(\d{2})$#', '/$2', $n);
        }

        return strlen($n) > 16 ? substr($n, -16) : $n;
    }

    public function toPortalJson(array $data): array
    {
        $r = function ($minor) {
            return round($minor / 100, 2);
        };
        $period = date('mY', strtotime($data['period']['from']));
        $date = function ($d) {
            return date('d-m-Y', strtotime($d));
        };
        $inum = function ($n) {
            return self::portalInvoiceNumber($n);
        };
        $items = function (array $lines, bool $withSplit) use ($r) {
            $out = [];
            foreach ($lines as $n => $l) {
                $det = ['txval' => $r($l['taxable']), 'rt' => (float) $l['rate']];
                if ($withSplit) {
                    $det += ['iamt' => $r($l['iamt']), 'camt' => $r($l['camt']), 'samt' => $r($l['samt'])];
                } else {
                    $det += ['iamt' => $r($l['iamt'])];
                }
                $det['csamt'] = $r($l['csamt']);
                $out[] = ['num' => $n + 1, 'itm_det' => $det];
            }

            return $out;
        };

        $json = ['gstin' => $data['gstin'], 'fp' => $period, 'version' => 'GST3.1.6', 'hash' => 'hash'];

        foreach ($data['b2b'] as $ctin => $list) {
            $inv = [];
            foreach ($list as $i) {
                $iamt = array_sum(array_column($i['lines'], 'iamt'));
                $inv[] = [
                    'inum' => $inum($i['number']), 'idt' => $date($i['date']), 'val' => $r($i['total']),
                    'pos' => $i['pos'], 'rchrg' => $i['reverse_charge'] ? 'Y' : 'N',
                    'inv_typ' => $i['treatment'] === 'SEZ' ? ($iamt ? 'SEWP' : 'SEWOP') : 'R',
                    'itms' => $items($i['lines'], true),
                ];
            }
            $json['b2b'][] = ['ctin' => $ctin, 'inv' => $inv];
        }

        foreach ($data['b2cl'] as $pos => $list) {
            $inv = [];
            foreach ($list as $i) {
                $inv[] = ['inum' => $inum($i['number']), 'idt' => $date($i['date']), 'val' => $r($i['total']), 'itms' => $items($i['lines'], false)];
            }
            $json['b2cl'][] = ['pos' => $pos, 'inv' => $inv];
        }

        foreach ($data['b2cs'] as $row) {
            $json['b2cs'][] = ['sply_ty' => $row['sply_ty'], 'typ' => 'OE', 'pos' => $row['pos'], 'rt' => (float) $row['rate'],
                'txval' => $r($row['taxable']), 'iamt' => $r($row['iamt']), 'camt' => $r($row['camt']), 'samt' => $r($row['samt']), 'csamt' => $r($row['csamt'])];
        }

        foreach ($data['cdnr'] ?? [] as $ctin => $list) {
            $nt = [];
            foreach ($list as $n) {
                $nt[] = ['ntty' => $n['note_type'], 'nt_num' => $inum($n['number']), 'nt_dt' => $date($n['date']), 'val' => $r($n['total']),
                    'pos' => $n['pos'], 'rchrg' => 'N', 'inv_typ' => $n['treatment'] === 'SEZ' ? (array_sum(array_column($n['lines'], 'iamt')) ? 'SEWP' : 'SEWOP') : 'R',
                    'p_gst' => $n['pre_gst'] ? 'Y' : 'N', 'inum' => $inum($n['original_number']), 'idt' => $n['original_date'] ? $date($n['original_date']) : '',
                    'itms' => $items($this->noteLinesByRate($n['lines']), true)];
            }
            $json['cdnr'][] = ['ctin' => $ctin, 'nt' => $nt];
        }

        foreach ($data['cdnur'] ?? [] as $n) {
            $row = ['typ' => $n['cdnur_type'], 'ntty' => $n['note_type'], 'nt_num' => $inum($n['number']), 'nt_dt' => $date($n['date']), 'val' => $r($n['total']),
                'p_gst' => $n['pre_gst'] ? 'Y' : 'N', 'inum' => $inum($n['original_number']), 'idt' => $n['original_date'] ? $date($n['original_date']) : ''];
            if ($n['cdnur_type'] === 'B2CL') {
                $row['pos'] = $n['pos'];
            }
            $row['itms'] = $items($this->noteLinesByRate($n['lines']), false); // CDNUR carries IGST only
            $json['cdnur'][] = $row;
        }

        $byType = ['WPAY' => [], 'WOPAY' => []];
        foreach ($data['exp'] as $i) {
            $type = array_sum(array_column($i['lines'], 'iamt')) ? 'WPAY' : 'WOPAY';
            $byType[$type][] = ['inum' => $inum($i['number']), 'idt' => $date($i['date']), 'val' => $r($i['total']),
                'sbpcode' => '', 'sbnum' => '', 'sbdt' => '', 'itms' => array_map(function ($it) {
                    unset($it['itm_det']['camt'], $it['itm_det']['samt']);

                    return $it;
                }, $items($i['lines'], false))];
        }
        foreach ($byType as $type => $inv) {
            if ($inv) {
                $json['exp'][] = ['exp_typ' => $type, 'inv' => $inv];
            }
        }

        if ($data['nil']) {
            $json['nil'] = ['inv' => array_map(function ($n) use ($r) {
                return ['sply_ty' => $n['sply_ty'], 'expt_amt' => $r($n['expt_amt']), 'nil_amt' => $r($n['nil_amt']), 'ngsup_amt' => $r($n['ngsup_amt'])];
            }, $data['nil'])];
        }

        if ($data['hsn']) {
            $rows = [];
            foreach ($data['hsn'] as $n => $h) {
                $rows[] = ['num' => $n + 1, 'hsn_sc' => $h['hsn_sc'], 'desc' => $h['desc'], 'uqc' => $h['uqc'], 'qty' => round($h['qty'], 3),
                    'val' => $r($h['val']), 'txval' => $r($h['taxable']), 'iamt' => $r($h['iamt']), 'camt' => $r($h['camt']),
                    'samt' => $r($h['samt']), 'csamt' => $r($h['csamt'])];
            }
            $json['hsn'] = ['data' => $rows];
        }

        return $json;
    }
}
