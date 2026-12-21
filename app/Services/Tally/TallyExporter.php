<?php

namespace Crater\Services\Tally;

use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\DB;

/**
 * B7 Tally XML export. Two documents, imported in this order (Tally fails silently on a voucher whose ledger is unknown):
 *   1. masters()  - ledger masters: customers (Sundry Debtors), sales / duty / bank ledgers used by the vouchers
 *   2. vouchers() - Sales vouchers (invoices) and Receipt vouchers (payments), built from the POSTED general-ledger
 *                   journals so the export always agrees with the books.
 * Sign convention (Tally): a debit line has ISDEEMEDPOSITIVE=Yes and a NEGATIVE amount; a credit line has No and a positive amount.
 *
 * The envelope, tag names and GST ledger tags follow the commonly documented Tally Prime import format; they have not been
 * test-imported into a live Tally in this environment (see docs).
 */
class TallyExporter
{
    private const SOURCES = ['invoice' => 'Sales', 'payment' => 'Receipt'];

    /** @var int */
    private $companyId;

    /** @var array<int,array>|null */
    private $accounts;

    public function __construct(int $companyId)
    {
        $this->companyId = $companyId;
    }

    // ------------------------------------------------------------------ masters

    public function masters(string $tallyCompany, ?string $from = null, ?string $to = null): string
    {
        $messages = [];
        $seen = [];

        $customers = DB::table('customers')->where('company_id', $this->companyId)->orderBy('id');
        $hasGst = \Crater\Support\Gst\GstSchema::has('customers', 'gstin');

        foreach ($customers->cursor() as $c) {
            $name = $this->customerLedgerName($c);
            if (isset($seen[strtolower($name)])) {
                continue;
            }
            $seen[strtolower($name)] = true;

            $gstin = $hasGst ? Gstin::normalize($c->gstin) : null;
            $state = $hasGst && $c->state_code ? config('gst.states.'.Gstin::canonicalState($c->state_code)) : ($gstin ? config('gst.states.'.Gstin::stateCode($gstin)) : null);
            $reg = 'Unregistered';
            if ($gstin) {
                $reg = $hasGst && $c->gst_treatment === 'COMPOSITION' ? 'Composition' : 'Regular';
            }

            $x = '<LEDGER NAME="'.$this->e($name).'" RESERVEDNAME="">';
            $x .= '<NAME.LIST><NAME>'.$this->e($name).'</NAME></NAME.LIST>';
            $x .= '<PARENT>Sundry Debtors</PARENT>';
            $x .= '<ISBILLWISEON>Yes</ISBILLWISEON>';
            $x .= '<COUNTRYNAME>India</COUNTRYNAME>';
            if ($state) {
                $x .= '<LEDSTATENAME>'.$this->e($state).'</LEDSTATENAME>';
            }
            $x .= '<GSTREGISTRATIONTYPE>'.$reg.'</GSTREGISTRATIONTYPE>';
            if ($gstin) {
                $x .= '<PARTYGSTIN>'.$this->e($gstin).'</PARTYGSTIN>';
            }
            $x .= '</LEDGER>';
            $messages[] = $x;
        }

        foreach ($this->usedAccounts($from, $to) as $acc) {
            if ($acc['code'] === '1200') {
                continue; // receivables are booked on the customer ledger
            }
            $name = $this->accountLedgerName($acc);
            if (isset($seen[strtolower($name)])) {
                continue;
            }
            $seen[strtolower($name)] = true;

            $x = '<LEDGER NAME="'.$this->e($name).'" RESERVEDNAME="">';
            $x .= '<NAME.LIST><NAME>'.$this->e($name).'</NAME></NAME.LIST>';
            $x .= '<PARENT>'.$this->e($this->parentGroup($acc)).'</PARENT>';
            if ($duty = $this->dutyHead($acc['code'])) {
                $x .= '<TAXTYPE>GST</TAXTYPE><GSTDUTYHEAD>'.$duty.'</GSTDUTYHEAD>';
            }
            $x .= '</LEDGER>';
            $messages[] = $x;
        }

        return $this->envelope('All Masters', $tallyCompany, $messages);
    }

    // ------------------------------------------------------------------ vouchers

    /**
     * @param  int  $maxBytes  stop before the XML exceeds this size (hosting response limit); `next_after_id` resumes
     * @return array{xml:string,count:int,truncated:bool,next_after_id:?int,skipped:array}
     */
    public function vouchers(string $tallyCompany, string $from, string $to, int $afterId = 0, int $maxBytes = 4000000): array
    {
        $entries = DB::table('journal_entries as je')
            ->where('je.company_id', $this->companyId)
            ->where('je.status', 'posted')
            ->whereIn('je.source_type', array_keys(self::SOURCES))
            ->where('je.entry_date', '>=', $from)
            ->where('je.entry_date', '<=', $to)
            ->where('je.id', '>', $afterId)
            ->orderBy('je.id')
            ->get(['je.id', 'je.entry_date', 'je.source_type', 'je.source_id', 'je.memo']);

        $docs = $this->documents($entries);
        $messages = [];
        $size = 1000;
        $count = 0;
        $truncated = false;
        $nextAfter = null;
        $skipped = [];
        $lastId = $afterId;

        foreach ($entries as $e) {
            $doc = $docs[$e->source_type][$e->source_id] ?? null;
            if (! $doc) {
                $skipped[] = ['entry_id' => (int) $e->id, 'reason' => 'source_document_missing'];
                $lastId = (int) $e->id;
                continue;
            }

            $lines = DB::table('journal_lines')->where('journal_entry_id', $e->id)->orderBy('line_no')->orderBy('id')->get();
            $xml = $this->voucherXml($e, $doc, $lines);

            if ($size + strlen($xml) > $maxBytes && $count > 0) {
                $truncated = true;
                $nextAfter = $lastId;
                break;
            }

            $messages[] = $xml;
            $size += strlen($xml);
            $count++;
            $lastId = (int) $e->id;
        }

        return [
            'xml' => $this->envelope('Vouchers', $tallyCompany, $messages),
            'count' => $count,
            'truncated' => $truncated,
            'next_after_id' => $nextAfter,
            'skipped' => $skipped,
        ];
    }

    private function voucherXml(object $entry, array $doc, $lines): string
    {
        $isInvoice = $entry->source_type === 'invoice';
        $type = self::SOURCES[$entry->source_type];
        $party = $doc['party'];

        $x = '<VOUCHER VCHTYPE="'.$type.'" ACTION="Create" OBJVIEW="Accounting Voucher View">';
        $x .= '<DATE>'.date('Ymd', strtotime($entry->entry_date)).'</DATE>';
        $x .= '<VOUCHERTYPENAME>'.$type.'</VOUCHERTYPENAME>';
        $x .= '<VOUCHERNUMBER>'.$this->e($doc['number']).'</VOUCHERNUMBER>';
        $x .= '<PARTYLEDGERNAME>'.$this->e($party).'</PARTYLEDGERNAME>';
        $x .= '<NARRATION>'.$this->e(mb_substr((string) $entry->memo, 0, 200)).'</NARRATION>';
        $x .= '<EFFECTIVEDATE>'.date('Ymd', strtotime($entry->entry_date)).'</EFFECTIVEDATE>';
        $x .= '<PERSISTEDVIEW>Accounting Voucher View</PERSISTEDVIEW>';
        if ($isInvoice && ! empty($doc['pos'])) {
            $x .= '<PLACEOFSUPPLY>'.$this->e((string) config('gst.states.'.$doc['pos'], '')).'</PLACEOFSUPPLY>';
        }

        foreach ($lines as $l) {
            $acc = $this->accounts()[(int) $l->account_id] ?? null;
            if (! $acc) {
                continue;
            }
            $ledger = $acc['code'] === '1200' ? $party : $this->accountLedgerName($acc);
            $debit = (int) $l->debit;
            $credit = (int) $l->credit;
            $amount = $debit > 0 ? -$debit : $credit;

            $x .= '<ALLLEDGERENTRIES.LIST>';
            $x .= '<LEDGERNAME>'.$this->e($ledger).'</LEDGERNAME>';
            $x .= '<ISDEEMEDPOSITIVE>'.($debit > 0 ? 'Yes' : 'No').'</ISDEEMEDPOSITIVE>';
            if ($acc['code'] === '1200') {
                $x .= '<ISPARTYLEDGER>Yes</ISPARTYLEDGER>';
            }
            $x .= '<AMOUNT>'.number_format($amount / 100, 2, '.', '').'</AMOUNT>';
            $x .= '</ALLLEDGERENTRIES.LIST>';
        }

        return '<TALLYMESSAGE xmlns:UDF="TallyUDF">'.$x.'</VOUCHER></TALLYMESSAGE>';
    }

    // ------------------------------------------------------------------ helpers

    private function documents($entries): array
    {
        $out = ['invoice' => [], 'payment' => []];

        $invIds = $entries->where('source_type', 'invoice')->pluck('source_id')->unique()->values()->all();
        foreach (array_chunk($invIds, 400) as $chunk) {
            $q = DB::table('invoices')->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
                ->whereIn('invoices.id', $chunk)->select('invoices.id', 'invoices.invoice_number', 'customers.id as cid', 'customers.name');
            if (\Crater\Support\Gst\GstSchema::has('invoices', 'place_of_supply')) {
                $q->addSelect('invoices.place_of_supply');
            }
            foreach ($q->get() as $r) {
                $out['invoice'][$r->id] = ['number' => $r->invoice_number, 'party' => $this->customerLedgerName((object) ['id' => $r->cid, 'name' => $r->name]), 'pos' => $r->place_of_supply ?? null];
            }
        }

        $payIds = $entries->where('source_type', 'payment')->pluck('source_id')->unique()->values()->all();
        foreach (array_chunk($payIds, 400) as $chunk) {
            foreach (DB::table('payments')->leftJoin('customers', 'customers.id', '=', 'payments.customer_id')
                ->whereIn('payments.id', $chunk)->get(['payments.id', 'payments.payment_number', 'customers.id as cid', 'customers.name']) as $r) {
                $out['payment'][$r->id] = ['number' => $r->payment_number, 'party' => $this->customerLedgerName((object) ['id' => $r->cid, 'name' => $r->name])];
            }
        }

        return $out;
    }

    private function accounts(): array
    {
        if ($this->accounts === null) {
            $this->accounts = [];
            foreach (DB::table('accounts')->where('company_id', $this->companyId)->get() as $a) {
                $this->accounts[(int) $a->id] = ['id' => (int) $a->id, 'code' => (string) $a->code, 'name' => $a->name, 'type' => $a->type, 'subtype' => $a->subtype];
            }
        }

        return $this->accounts;
    }

    private function usedAccounts(?string $from, ?string $to): array
    {
        $q = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $this->companyId)->where('je.status', 'posted')
            ->whereIn('je.source_type', array_keys(self::SOURCES));
        if ($from) {
            $q->where('je.entry_date', '>=', $from);
        }
        if ($to) {
            $q->where('je.entry_date', '<=', $to);
        }

        $ids = $q->distinct()->pluck('jl.account_id')->map(function ($i) {
            return (int) $i;
        })->all();

        $all = $this->accounts();

        return array_values(array_filter(array_map(function ($id) use ($all) {
            return $all[$id] ?? null;
        }, $ids)));
    }

    public function customerLedgerName(object $c): string
    {
        $name = trim((string) ($c->name ?? ''));

        return $name !== '' ? $name : 'Customer '.($c->id ?? '');
    }

    private function accountLedgerName(array $a): string
    {
        return $a['name'];
    }

    private function parentGroup(array $a): string
    {
        $sub = (string) $a['subtype'];
        if (in_array($a['code'], ['2200', '2210', '2220', '2230', '2240'], true)) {
            return 'Duties & Taxes';
        }
        if ($sub === 'cash') {
            return 'Cash-in-Hand';
        }
        if ($sub === 'bank') {
            return 'Bank Accounts';
        }
        if ($a['code'] === '4100') {
            return 'Sales Accounts';
        }

        switch ($a['type']) {
            case 'asset':
                return 'Current Assets';
            case 'liability':
                return 'Current Liabilities';
            case 'equity':
                return 'Capital Account';
            case 'income':
                return 'Indirect Incomes';
            default:
                return 'Indirect Expenses';
        }
    }

    private function dutyHead(string $code): ?string
    {
        return ['2200' => 'Central Tax', '2210' => 'State Tax', '2220' => 'Integrated Tax'][$code] ?? null;
    }

    private function envelope(string $report, string $tallyCompany, array $messages): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<ENVELOPE><HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER><BODY><IMPORTDATA>'
            .'<REQUESTDESC><REPORTNAME>'.$report.'</REPORTNAME><STATICVARIABLES><SVCURRENTCOMPANY>'.$this->e($tallyCompany).'</SVCURRENTCOMPANY></STATICVARIABLES></REQUESTDESC>'
            .'<REQUESTDATA>'.implode("\n", array_map(function ($m) {
                return strpos($m, '<TALLYMESSAGE') === 0 ? $m : '<TALLYMESSAGE xmlns:UDF="TallyUDF">'.$m.'</TALLYMESSAGE>';
            }, $messages)).'</REQUESTDATA></IMPORTDATA></BODY></ENVELOPE>'."\n";
    }

    /** XML-safe text (control characters stripped; Tally rejects them silently). */
    private function e($value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $value);

        return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
