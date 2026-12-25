<?php

namespace Modules\GstCompliance\Gstr2b;

use Crater\Support\Gst\Gstin;

/**
 * Parses the GSTR-2B JSON as downloaded from the GST portal / returned by a GSP into flat, minor-unit entries.
 *
 * Understood layout (as documented for the GSTR-2B JSON; UNVERIFIED against a current portal download, see docs):
 *   { "data": { "gstin", "rtnprd":"MMYYYY", "gendt", "docdata": { "b2b":[{ctin,trdnm,inv:[{inum,dt,val,pos,rev,itcavl,rsn,
 *       items:[{rt,txval,igst,cgst,sgst,cess}] | txval,igst,cgst,sgst,cess}]}],
 *       "cdnr":[{ctin,trdnm,nt:[{ntnum,typ:C|D,dt,val,pos,rev,itcavl,rsn,items|totals}]}] } } }
 * Sections not handled yet (b2ba, cdnra, isd, impg, impgsez) are reported in `skipped_sections`, never silently dropped.
 */
class Gstr2bParser
{
    private const HANDLED = ['b2b', 'cdnr'];

    /**
     * @return array{gstin:string,period:string,generated_on:?string,entries:array<int,array>,skipped_sections:string[],warnings:string[]}
     *
     * @throws \InvalidArgumentException
     */
    public static function parse(array $doc): array
    {
        $data = $doc['data'] ?? $doc;
        $gstin = Gstin::normalize($data['gstin'] ?? '');
        $period = (string) ($data['rtnprd'] ?? '');

        if (! $gstin || ! preg_match('/^(0[1-9]|1[0-2])20[0-9]{2}$/', $period)) {
            throw new \InvalidArgumentException('Not a GSTR-2B document: gstin or return period (rtnprd, MMYYYY) is missing.');
        }

        $docdata = $data['docdata'] ?? [];
        $entries = [];
        $warnings = [];

        foreach ((array) ($docdata['b2b'] ?? []) as $sup) {
            $ctin = Gstin::normalize($sup['ctin'] ?? '');
            foreach ((array) ($sup['inv'] ?? []) as $inv) {
                $entries[] = self::entry('b2b', 'INV', $ctin, $sup['trdnm'] ?? null, $inv['inum'] ?? '', $inv, $warnings);
            }
        }
        foreach ((array) ($docdata['cdnr'] ?? []) as $sup) {
            $ctin = Gstin::normalize($sup['ctin'] ?? '');
            foreach ((array) ($sup['nt'] ?? []) as $nt) {
                $entries[] = self::entry('cdnr', strtoupper((string) ($nt['typ'] ?? 'C')) === 'D' ? 'DBN' : 'CRN', $ctin, $sup['trdnm'] ?? null, $nt['ntnum'] ?? '', $nt, $warnings);
            }
        }

        $skipped = [];
        foreach ($docdata as $section => $rows) {
            if (! in_array($section, self::HANDLED, true) && ! empty($rows)) {
                $skipped[] = $section;
            }
        }

        return ['gstin' => $gstin, 'period' => $period, 'generated_on' => $data['gendt'] ?? null, 'entries' => $entries, 'skipped_sections' => $skipped, 'warnings' => array_values(array_unique($warnings))];
    }

    private static function entry(string $section, string $type, ?string $ctin, ?string $name, $no, array $d, array &$warnings): array
    {
        $t = ['taxable' => 0, 'igst' => 0, 'cgst' => 0, 'sgst' => 0, 'cess' => 0];
        $sources = ! empty($d['items']) ? $d['items'] : [$d];
        foreach ($sources as $it) {
            $t['taxable'] += self::minor($it['txval'] ?? 0);
            $t['igst'] += self::minor($it['igst'] ?? 0);
            $t['cgst'] += self::minor($it['cgst'] ?? 0);
            $t['sgst'] += self::minor($it['sgst'] ?? 0);
            $t['cess'] += self::minor($it['cess'] ?? 0);
        }

        if (! $ctin || ! Gstin::isValid($ctin)) {
            $warnings[] = 'supplier_gstin_invalid';
        }

        return [
            'section' => $section, 'doc_type' => $type, 'supplier_gstin' => (string) $ctin, 'supplier_name' => $name,
            'doc_no' => mb_substr((string) $no, 0, 40), 'doc_date' => self::date($d['dt'] ?? null), 'doc_value' => self::minor($d['val'] ?? 0),
            'pos' => isset($d['pos']) ? str_pad((string) $d['pos'], 2, '0', STR_PAD_LEFT) : null,
            'reverse_charge' => strtoupper((string) ($d['rev'] ?? 'N')) === 'Y',
            'itc_avail' => strtoupper((string) ($d['itcavl'] ?? 'Y')) === 'N' ? 'N' : 'Y',
            'itc_reason' => isset($d['rsn']) ? mb_substr((string) $d['rsn'], 0, 60) : null,
        ] + $t;
    }

    public static function minor($rupees): int
    {
        return (int) round(((float) $rupees) * 100);
    }

    public static function date(?string $d): ?string
    {
        if (! $d) {
            return null;
        }
        $t = \DateTime::createFromFormat('d-m-Y', $d);

        return $t ? $t->format('Y-m-d') : (strtotime($d) ? date('Y-m-d', strtotime($d)) : null);
    }
}
