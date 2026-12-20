<?php

namespace Crater\Services\Accounting\Parsers;

/**
 * Bank statement CSV -> normalised rows. Works on a pasted/loaded CSV text: finds the real header row
 * after the preamble banks put on top, detects the delimiter and the date / description / debit / credit /
 * amount / balance / reference columns (SBI, HDFC, ICICI, Axis, Kotak, IOB and generic exports).
 *
 * Row shape: date (Y-m-d), description, amount (signed MAJOR units "1234.50"), balance (major|null),
 * external_id (reference|null), occurrence (n-th identical date|amount|description in the file).
 */
class CsvParser
{
    protected const SYNONYMS = [
        'date' => ['date', 'txndate', 'transactiondate', 'valuedate', 'postdate', 'postingdate', 'tranxdate', 'trandate', 'bookingdate', 'transdate'],
        'description' => ['description', 'narration', 'particulars', 'transactionremarks', 'details', 'remarks', 'transactiondetails', 'transactiondescription', 'narrations', 'transactionparticulars'],
        'debit' => ['debit', 'withdrawalamt', 'withdrawalamount', 'withdrawal', 'withdrawals', 'debitamount', 'dr', 'debitamt', 'paidout', 'moneyout', 'drtransactionamount'],
        'credit' => ['credit', 'depositamt', 'depositamount', 'deposit', 'deposits', 'creditamount', 'cr', 'creditamt', 'paidin', 'moneyin', 'crtransactionamount'],
        'amount' => ['amount', 'transactionamount', 'amountinr', 'txnamount', 'amt'],
        'balance' => ['balance', 'closingbalance', 'runningbalance', 'availablebalance', 'balanceinr', 'closebalance'],
        'reference' => ['chqrefno', 'chequerefno', 'refno', 'reference', 'referencenumber', 'chequeno', 'chqno', 'utr', 'transactionid', 'txnid', 'instrumentid', 'refchqno', 'chequenumber', 'transactionreference'],
        'type' => ['drcr', 'crdr', 'type', 'txntype', 'transactiontype', 'debitcredit', 'creditdebit'],
    ];

    /**
     * @param  array<string,int|string>|null  $mapping  optional manual mapping field => column index
     * @return array{headers:array,mapping:array,rows:array,errors:array,skipped:int,delimiter:string,header_line:int,closing_balance:?string,closing_date:?string}
     */
    public function parse(string $text, ?array $mapping = null): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $delimiter = $this->detectDelimiter($text);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);

        $headerRow = null;
        $headerLine = 0;
        $detected = [];
        $line = 0;
        $dataRows = [];

        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            $line++;
            if ($cells === [null] || ! array_filter($cells, 'strlen')) {
                continue;
            }
            if ($headerRow === null) {
                if ($mapping !== null && $line === ($mapping['header_line'] ?? 0)) {
                    $headerRow = $cells;
                    $headerLine = $line;
                    $detected = $this->mapColumns($cells);
                    continue;
                }
                $try = $this->mapColumns($cells);
                if ($mapping === null && isset($try['date'], $try['description']) && (isset($try['amount']) || isset($try['debit']) || isset($try['credit']))) {
                    $headerRow = $cells;
                    $headerLine = $line;
                    $detected = $try;
                }
                continue;
            }
            $dataRows[] = [$line, $cells];
        }
        fclose($stream);

        if ($headerRow === null) {
            return [
                'headers' => [], 'mapping' => [], 'rows' => [],
                'errors' => ['Could not find a header row with date, description and amount/debit/credit columns.'],
                'skipped' => 0, 'delimiter' => $delimiter, 'header_line' => 0, 'closing_balance' => null, 'closing_date' => null,
            ];
        }

        $map = $detected;
        if ($mapping) {
            foreach (['date', 'description', 'debit', 'credit', 'amount', 'balance', 'reference', 'type'] as $f) {
                if (array_key_exists($f, $mapping) && $mapping[$f] !== null && $mapping[$f] !== '') {
                    $map[$f] = (int) $mapping[$f];
                }
            }
        }

        $rows = [];
        $errors = [];
        $skipped = 0;
        $seen = [];

        foreach ($dataRows as [$lineNo, $cells]) {
            $get = function ($field) use ($map, $cells) {
                return isset($map[$field]) && array_key_exists($map[$field], $cells) ? trim((string) $cells[$map[$field]]) : '';
            };

            $date = Normalizer::parseDate($get('date'));
            if ($date === null) {
                $skipped++; // footer, totals, opening balance lines
                continue;
            }

            $amount = $this->amount($get('amount'), $get('debit'), $get('credit'), $get('type'));
            if ($amount === null) {
                $errors[] = ['line' => $lineNo, 'message' => 'No debit, credit or amount value.'];
                continue;
            }
            if ($amount === 0) {
                $skipped++;
                continue;
            }

            $description = Normalizer::cleanDescription($get('description'));
            $balance = Normalizer::parseMoney($get('balance'));
            $reference = $get('reference');
            $key = $date.'|'.$amount.'|'.strtolower($description);
            $seen[$key] = ($seen[$key] ?? -1) + 1;

            $rows[] = [
                'date' => $date,
                'description' => $description,
                'amount' => Normalizer::formatMajor($amount),
                'balance' => $balance === null ? null : Normalizer::formatMajor($balance),
                'external_id' => null, // cheque/ref numbers repeat, so they are never used as unique ids
                'reference' => $reference !== '' ? $reference : null,
                'occurrence' => $seen[$key],
                'line' => $lineNo,
            ];
        }

        [$closingBalance, $closingDate] = $this->closing($rows);

        return [
            'headers' => array_map('trim', $headerRow),
            'mapping' => $map + ['header_line' => $headerLine],
            'rows' => $rows,
            'errors' => $errors,
            'skipped' => $skipped,
            'delimiter' => $delimiter,
            'header_line' => $headerLine,
            'closing_balance' => $closingBalance,
            'closing_date' => $closingDate,
        ];
    }

    protected function amount(string $amount, string $debit, string $credit, string $type): ?int
    {
        $d = Normalizer::parseMoney($debit);
        $c = Normalizer::parseMoney($credit);
        if ($d !== null || $c !== null) {
            return abs($c ?? 0) - abs($d ?? 0);
        }

        $a = Normalizer::parseMoney($amount);
        if ($a === null) {
            return null;
        }
        if ($type !== '') {
            if (preg_match('/^(dr|d|debit|withdrawal|wdl)/i', $type)) {
                return -abs($a);
            }
            if (preg_match('/^(cr|c|credit|deposit|dep)/i', $type)) {
                return abs($a);
            }
        }

        return $a;
    }

    /** Closing balance = balance printed on the chronologically last row. */
    protected function closing(array $rows): array
    {
        $best = null;
        foreach ($rows as $i => $r) {
            if ($r['balance'] === null) {
                continue;
            }
            if ($best === null || $r['date'] > $best['date'] || ($r['date'] === $best['date'] && $r['line'] > $best['line'] && $this->ascending($rows))) {
                $best = $r;
            } elseif ($r['date'] === $best['date'] && ! $this->ascending($rows) && $r['line'] < $best['line']) {
                $best = $r;
            }
        }

        return $best ? [$best['balance'], $best['date']] : [null, null];
    }

    protected function ascending(array $rows): bool
    {
        if (count($rows) < 2) {
            return true;
        }

        return $rows[0]['date'] <= end($rows)['date'];
    }

    protected function mapColumns(array $cells): array
    {
        $map = [];
        foreach ($cells as $i => $cell) {
            $norm = preg_replace('/[^a-z0-9]/', '', strtolower((string) $cell));
            if ($norm === '') {
                continue;
            }
            foreach (self::SYNONYMS as $field => $names) {
                if (! isset($map[$field]) && in_array($norm, $names, true)) {
                    $map[$field] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    protected function detectDelimiter(string $text): string
    {
        $sample = implode("\n", array_slice(explode("\n", $text), 0, 40));
        $best = ',';
        $max = 0;
        foreach ([',', ';', "\t", '|'] as $d) {
            $n = substr_count($sample, $d);
            if ($n > $max) {
                $max = $n;
                $best = $d;
            }
        }

        return $best;
    }
}
