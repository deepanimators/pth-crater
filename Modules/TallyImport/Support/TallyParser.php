<?php

namespace Modules\TallyImport\Support;

use Modules\TallyImport\Support\ImportException;

/**
 * Turns a Tally export (XML, or the flat JSON schema documented in docs/enterprise-platform/17) into
 * normalised arrays. Pure: no database, no network. Money becomes minor units, dates Y-m-d.
 *
 * Normalised shapes
 *   group      {name, parent}
 *   ledger     {name, parent, opening_dr (signed minor, debit positive), closing_dr|null, bills:[{ref,date,credit_days,amount_dr}],
 *               tax_type, duty_head, email, phone, gstin, address}
 *   stock_item {name, parent, unit, rate (minor), hsn, description}
 *   voucher    {guid, type, number, date, narration, party, entries:[{ledger, side:Dr|Cr, amount (minor), bills?:[{name,type,amount_dr,credit_days}]}]}
 *   books_from Y-m-d|null (company BOOKSFROM / STARTINGFROM when the export carries it)
 *
 * SIGN RULE (docs/enterprise-platform/23, section 9): Tally writes debits as negative and credits as positive, both
 * for voucher AMOUNT (with ISDEEMEDPOSITIVE=Yes on the debit side) and for ledger / bill OPENINGBALANCE. We store
 * opening_dr / amount_dr as signed minor units with Debit positive, i.e. the negation of the Tally number.
 * Each normalised row may carry `parse_error` (string) when a field could not be read.
 */
class TallyParser
{
    /** @return array{groups:array,ledgers:array,stock_items:array,vouchers:array,format:string} */
    public function parse(string $content, ?string $format = null): array
    {
        $trim = ltrim($content);
        $format = $format ?: (($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) ? 'json' : 'xml');

        if (trim($content) === '') {
            throw new ImportException('The export is empty.');
        }

        return $format === 'json' ? $this->parseJson($content) : $this->parseXml($content);
    }

    // ------------------------------------------------------------------------------------- XML

    protected function parseXml(string $xml): array
    {
        // Tally writes numeric character references for control characters (&#4; ...) that XML 1.0 forbids.
        $xml = preg_replace('/&#(?:[0-8]|1[1-2]|1[4-9]|2[0-9]|3[0-1]);/', '', $xml);
        $xml = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml);

        $previous = libxml_use_internal_errors(true);
        // No LIBXML_NOENT / DTD loading: external entities are never resolved (XXE); NONET blocks network.
        $root = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($root === false) {
            throw new ImportException('The file is not valid XML'.($errors ? ': '.trim($errors[0]->message) : '.'));
        }

        $out = ['format' => 'xml', 'groups' => [], 'ledgers' => [], 'stock_items' => [], 'vouchers' => [], 'books_from' => null];

        foreach (['//COMPANY/BOOKSFROM', '//COMPANY/STARTINGFROM', '//SVFROMDATE'] as $path) {
            $found = $root->xpath($path);
            if ($found && trim((string) $found[0]) !== '') {
                try {
                    $out['books_from'] = TallyDecimal::date((string) $found[0]);
                    break;
                } catch (ImportException $e) {
                    // ignore an unreadable date; the owner sets mapping.opening_date
                }
            }
        }

        foreach ($root->xpath('//GROUP') ?: [] as $n) {
            $out['groups'][] = ['name' => $this->name($n), 'parent' => $this->text($n, 'PARENT')];
        }

        foreach ($root->xpath('//LEDGER') ?: [] as $n) {
            $row = [
                'name' => $this->name($n),
                'parent' => $this->text($n, 'PARENT'),
                'email' => $this->text($n, 'EMAIL'),
                'phone' => $this->text($n, 'LEDGERMOBILE') ?: $this->text($n, 'LEDGERPHONE'),
                'gstin' => $this->text($n, 'PARTYGSTIN') ?: $this->text($n, 'GSTREGISTRATIONNUMBER'),
                'address' => $this->address($n),
                'tax_type' => $this->text($n, 'TAXTYPE'),
                'duty_head' => $this->text($n, 'GSTDUTYHEAD'),
                'opening_dr' => 0,
                'closing_dr' => null,
                'bills' => [],
            ];
            $opening = $this->text($n, 'OPENINGBALANCE');
            if ($opening !== '') {
                try {
                    // Tally exports a debit opening balance as a negative number
                    $row['opening_dr'] = -TallyDecimal::minor($opening);
                } catch (ImportException $e) {
                    $row['parse_error'] = 'opening balance: '.$e->getMessage();
                }
            }
            $closing = $this->text($n, 'CLOSINGBALANCE');
            if ($closing !== '') {
                try {
                    $row['closing_dr'] = -TallyDecimal::minor($closing);
                } catch (ImportException $e) {
                    // informational only
                }
            }
            foreach ($n->xpath('BILLALLOCATIONS.LIST') ?: [] as $b) {
                $ref = $this->text($b, 'NAME');
                $amt = $this->text($b, 'OPENINGBALANCE') !== '' ? $this->text($b, 'OPENINGBALANCE') : $this->text($b, 'AMOUNT');
                if ($ref === '' || $amt === '') {
                    continue;
                }
                try {
                    $date = $this->text($b, 'BILLDATE');
                    $row['bills'][] = [
                        'ref' => $ref,
                        'date' => $date !== '' ? TallyDecimal::date($date) : null,
                        'credit_days' => $this->days($this->text($b, 'BILLCREDITPERIOD')),
                        'amount_dr' => -TallyDecimal::minor($amt),
                    ];
                } catch (ImportException $e) {
                    $row['parse_error'] = 'bill '.$ref.': '.$e->getMessage();
                }
            }
            $out['ledgers'][] = $row;
        }

        foreach ($root->xpath('//STOCKITEM') ?: [] as $n) {
            $row = [
                'name' => $this->name($n),
                'parent' => $this->text($n, 'PARENT'),
                'unit' => $this->text($n, 'BASEUNITS'),
                'hsn' => $this->first($n, ['HSNCODE']),
                'description' => $this->text($n, 'DESCRIPTION'),
                'rate' => 0,
            ];
            $rate = $this->first($n, ['RATE']);
            if ($rate !== '') {
                try {
                    $row['rate'] = TallyDecimal::minor(explode('/', $rate)[0]);
                } catch (ImportException $e) {
                    $row['parse_error'] = 'rate: '.$e->getMessage();
                }
            }
            $out['stock_items'][] = $row;
        }

        foreach ($root->xpath('//VOUCHER') ?: [] as $n) {
            $out['vouchers'][] = $this->xmlVoucher($n);
        }

        return $out;
    }

    protected function xmlVoucher(\SimpleXMLElement $n): array
    {
        $row = [
            'guid' => $this->text($n, 'GUID'),
            'type' => (string) ($n['VCHTYPE'] ?? '') ?: $this->text($n, 'VOUCHERTYPENAME'),
            'number' => $this->text($n, 'VOUCHERNUMBER'),
            'date' => '',
            'narration' => $this->text($n, 'NARRATION'),
            'party' => $this->text($n, 'PARTYLEDGERNAME'),
            'entries' => [],
        ];

        try {
            $row['date'] = TallyDecimal::date($this->text($n, 'DATE'));
        } catch (ImportException $e) {
            $row['parse_error'] = $e->getMessage();
        }

        $nodes = [];
        $list = $n->xpath('ALLLEDGERENTRIES.LIST') ?: [];
        foreach ($list ?: ($n->xpath('LEDGERENTRIES.LIST') ?: []) as $e) {
            $nodes[] = $e;
        }
        // item invoices keep the sales/purchase ledger inside the inventory allocation
        foreach (['ALLINVENTORYENTRIES.LIST', 'INVENTORYENTRIES.LIST'] as $inv) {
            foreach ($n->xpath($inv.'/ACCOUNTINGALLOCATIONS.LIST') ?: [] as $e) {
                $nodes[] = $e;
            }
        }

        foreach ($nodes as $e) {
            $ledger = $this->text($e, 'LEDGERNAME');
            if ($ledger === '') {
                continue;
            }
            try {
                $amount = TallyDecimal::minor($this->text($e, 'AMOUNT'));
            } catch (ImportException $ex) {
                $row['parse_error'] = 'entry '.$ledger.': '.$ex->getMessage();
                continue;
            }
            $debit = strtolower($this->text($e, 'ISDEEMEDPOSITIVE')) === 'yes';
            $entry = ['ledger' => $ledger, 'side' => $debit ? 'Dr' : 'Cr', 'amount' => abs($amount)];
            $bills = [];
            foreach ($e->xpath('BILLALLOCATIONS.LIST') ?: [] as $b) {
                $name = $this->text($b, 'NAME');
                try {
                    $bAmount = abs(TallyDecimal::minor($this->text($b, 'AMOUNT')));
                } catch (ImportException $ex) {
                    continue;
                }
                // a bill allocation always has the sign (side) of its ledger entry
                $bills[] = ['name' => $name, 'type' => $this->text($b, 'BILLTYPE'), 'amount_dr' => $debit ? $bAmount : -$bAmount,
                    'credit_days' => $this->days($this->text($b, 'BILLCREDITPERIOD'))];
            }
            if ($bills) {
                $entry['bills'] = $bills;
            }
            $row['entries'][] = $entry;
        }

        return $row;
    }

    /** "30 Days" / "30" -> 30; anything else (a date, empty) -> null */
    protected function days(string $v): ?int
    {
        return preg_match('/^\s*(\d{1,4})\s*(?:days?)?\s*$/i', $v, $m) ? (int) $m[1] : null;
    }

    protected function name(\SimpleXMLElement $n): string
    {
        $name = (string) ($n['NAME'] ?? '');
        if ($name === '') {
            $name = $this->text($n, 'NAME');
        }
        if ($name === '') {
            $first = $n->xpath('LANGUAGENAME.LIST/NAME.LIST/NAME');
            $name = $first ? trim((string) $first[0]) : '';
        }

        return $name;
    }

    protected function text(\SimpleXMLElement $n, string $child): string
    {
        $found = $n->xpath($child);

        return $found ? trim((string) $found[0]) : '';
    }

    protected function first(\SimpleXMLElement $n, array $names): string
    {
        foreach ($names as $name) {
            $found = $n->xpath('.//'.$name);
            if ($found && trim((string) $found[0]) !== '') {
                return trim((string) $found[0]);
            }
        }

        return '';
    }

    protected function address(\SimpleXMLElement $n): string
    {
        $lines = [];
        foreach ($n->xpath('ADDRESS.LIST/ADDRESS') ?: [] as $line) {
            $lines[] = trim((string) $line);
        }

        return implode(', ', array_filter($lines));
    }

    // ------------------------------------------------------------------------------------ JSON

    protected function parseJson(string $json): array
    {
        $data = json_decode($json, true);
        if (! is_array($data)) {
            throw new ImportException('The file is not valid JSON.');
        }

        $out = ['format' => 'json', 'groups' => [], 'ledgers' => [], 'stock_items' => [], 'vouchers' => [], 'books_from' => null];

        foreach ($data['groups'] ?? [] as $g) {
            $out['groups'][] = ['name' => trim((string) ($g['name'] ?? '')), 'parent' => trim((string) ($g['parent'] ?? ''))];
        }

        foreach ($data['ledgers'] ?? [] as $l) {
            $row = [
                'name' => trim((string) ($l['name'] ?? '')),
                'parent' => trim((string) ($l['parent'] ?? '')),
                'email' => trim((string) ($l['email'] ?? '')),
                'phone' => trim((string) ($l['phone'] ?? '')),
                'gstin' => trim((string) ($l['gstin'] ?? '')),
                'address' => trim((string) ($l['address'] ?? '')),
                'tax_type' => trim((string) ($l['tax_type'] ?? '')),
                'duty_head' => trim((string) ($l['duty_head'] ?? '')),
                'opening_dr' => 0,
                'closing_dr' => null,
                'bills' => [],
            ];
            if (isset($l['opening_balance']) && $l['opening_balance'] !== '') {
                try {
                    $amount = abs(TallyDecimal::minor((string) $l['opening_balance']));
                    $row['opening_dr'] = strtolower((string) ($l['opening_type'] ?? 'Dr')) === 'cr' ? -$amount : $amount;
                } catch (ImportException $e) {
                    $row['parse_error'] = 'opening balance: '.$e->getMessage();
                }
            }
            $out['ledgers'][] = $row;
        }

        foreach ($data['stock_items'] ?? [] as $s) {
            $row = [
                'name' => trim((string) ($s['name'] ?? '')),
                'parent' => trim((string) ($s['parent'] ?? '')),
                'unit' => trim((string) ($s['unit'] ?? '')),
                'hsn' => trim((string) ($s['hsn'] ?? '')),
                'description' => trim((string) ($s['description'] ?? '')),
                'rate' => 0,
            ];
            if (isset($s['rate']) && $s['rate'] !== '') {
                try {
                    $row['rate'] = TallyDecimal::minor((string) $s['rate']);
                } catch (ImportException $e) {
                    $row['parse_error'] = 'rate: '.$e->getMessage();
                }
            }
            $out['stock_items'][] = $row;
        }

        foreach ($data['vouchers'] ?? [] as $v) {
            $row = [
                'guid' => trim((string) ($v['guid'] ?? '')),
                'type' => trim((string) ($v['type'] ?? '')),
                'number' => trim((string) ($v['number'] ?? '')),
                'date' => '',
                'narration' => trim((string) ($v['narration'] ?? '')),
                'party' => trim((string) ($v['party'] ?? '')),
                'entries' => [],
            ];
            try {
                $row['date'] = TallyDecimal::date((string) ($v['date'] ?? ''));
            } catch (ImportException $e) {
                $row['parse_error'] = $e->getMessage();
            }
            foreach ($v['entries'] ?? [] as $e) {
                $ledger = trim((string) ($e['ledger'] ?? ''));
                try {
                    $amount = abs(TallyDecimal::minor((string) ($e['amount'] ?? '')));
                } catch (ImportException $ex) {
                    $row['parse_error'] = 'entry '.$ledger.': '.$ex->getMessage();
                    continue;
                }
                $debit = array_key_exists('is_debit', $e) ? (bool) $e['is_debit'] : strtolower((string) ($e['side'] ?? 'Dr')) !== 'cr';
                $row['entries'][] = ['ledger' => $ledger, 'side' => $debit ? 'Dr' : 'Cr', 'amount' => $amount];
            }
            $out['vouchers'][] = $row;
        }

        return $out;
    }
}
