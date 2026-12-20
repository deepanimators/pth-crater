<?php

namespace Crater\Services\Accounting\Parsers;

/**
 * OFX / QFX (SGML 1.x and XML 2.x) -> normalised rows (same shape as CsvParser; external_id = FITID).
 */
class OfxParser
{
    /**
     * @return array{rows:array,errors:array,skipped:int,account_last4:?string,closing_balance:?string,closing_date:?string}
     */
    public function parse(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $rows = [];
        $errors = [];
        $seen = [];

        preg_match_all('/<STMTTRN>(.*?)(?=<\/STMTTRN>|<STMTTRN>|<\/BANKTRANLIST>|<\/CCSTMTTRNRS>)/is', $text, $blocks);

        foreach ($blocks[1] as $i => $block) {
            $date = Normalizer::parseDate($this->tag($block, 'DTPOSTED') ?? '');
            $amount = Normalizer::parseMoney(str_replace(',', '.', (string) $this->tag($block, 'TRNAMT')));
            if ($date === null || $amount === null) {
                $errors[] = ['line' => $i + 1, 'message' => 'Transaction without a valid date or amount.'];
                continue;
            }
            if ($amount === 0) {
                continue;
            }

            $name = (string) $this->tag($block, 'NAME');
            $memo = (string) $this->tag($block, 'MEMO');
            $description = Normalizer::cleanDescription(trim($name.' '.($memo !== $name ? $memo : '')));
            $fitId = $this->tag($block, 'FITID');
            $key = $date.'|'.$amount.'|'.strtolower($description);
            $seen[$key] = ($seen[$key] ?? -1) + 1;

            $rows[] = [
                'date' => $date,
                'description' => $description,
                'amount' => Normalizer::formatMajor($amount),
                'balance' => null,
                'external_id' => $fitId !== null && $fitId !== '' ? mb_substr($fitId, 0, 120) : null,
                'reference' => $this->tag($block, 'CHECKNUM'),
                'occurrence' => $seen[$key],
                'line' => $i + 1,
            ];
        }

        $balance = $this->tag($text, 'BALAMT');
        $asOf = Normalizer::parseDate($this->tag($text, 'DTASOF') ?? '');
        $acct = $this->tag($text, 'ACCTID');

        return [
            'rows' => $rows,
            'errors' => $errors,
            'skipped' => 0,
            'account_last4' => $acct ? substr(preg_replace('/\D/', '', $acct), -4) ?: null : null,
            'closing_balance' => $balance !== null && ($m = Normalizer::parseMoney(str_replace(',', '.', $balance))) !== null ? Normalizer::formatMajor($m) : null,
            'closing_date' => $asOf,
        ];
    }

    protected function tag(string $block, string $tag): ?string
    {
        if (preg_match('/<'.$tag.'>\s*([^<\r\n]*)/i', $block, $m)) {
            return html_entity_decode(trim($m[1]));
        }

        return null;
    }
}
