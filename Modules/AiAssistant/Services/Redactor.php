<?php

namespace Modules\AiAssistant\Services;

/**
 * Replaces personal / sensitive identifiers with stable placeholders ([EMAIL_1], [PAN_1] ...) BEFORE text is sent to
 * a model, and puts the originals back in the model's answer (and in tool arguments the model echoes back).
 * One instance per request: the placeholder map lives only in memory.
 *
 * Redacted: GSTIN, PAN, Aadhaar, IFSC, e-mail, phone numbers, card numbers (Luhn-checked), bank account numbers that
 * follow an "account / a/c" label. NOT redacted: names, amounts, invoice numbers (the model needs them to answer).
 * $structured = true (tool results, JSON) skips bare digit-run patterns, where minor-unit amounts would be mistaken
 * for phone numbers.
 */
class Redactor
{
    /** @var array<string,string> placeholder => original */
    protected $map = [];

    /** @var array<string,string> original => placeholder */
    protected $reverse = [];

    /** @var array<string,int> */
    protected $counts = [];

    public function redact(string $text, bool $structured = false): string
    {
        $rules = [
            'GSTIN' => '/\b\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]\b/',
            'PAN' => '/\b[A-Z]{5}\d{4}[A-Z]\b/',
            'IFSC' => '/\b[A-Z]{4}0[A-Z0-9]{6}\b/',
            'EMAIL' => '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/',
        ];
        foreach ($rules as $type => $pattern) {
            $text = preg_replace_callback($pattern, function ($m) use ($type) {
                return $this->token($type, $m[0]);
            }, $text);
        }

        // "account no: 123456789012" keeps the label, hides the number
        $text = preg_replace_callback('/((?:a\/c|acct?|account)(?:\s*(?:no\.?|number|#))?\s*[:\-]?\s*)(\d{9,18})\b/i', function ($m) {
            return $m[1].$this->token('ACCOUNT', $m[2]);
        }, $text);

        if (! $structured) {
            $text = preg_replace_callback('/\b(?:\d[ -]?){13,19}\b/', function ($m) {
                $number = preg_replace('/\D/', '', $m[0]);

                return $this->luhn($number) ? $this->token('CARD', $m[0]) : $m[0];
            }, $text);
            $text = preg_replace_callback('/\b\d{4}[ -]\d{4}[ -]\d{4}\b/', function ($m) {
                return $this->token('AADHAAR', $m[0]);
            }, $text);
            $text = preg_replace_callback('/(?<![\w.])(?:\+91[\s-]?|0)?[6-9]\d{4}[\s-]?\d{5}\b/', function ($m) {
                return $this->token('PHONE', $m[0]);
            }, $text);
        } else {
            // only unmistakable phone forms inside structured data
            $text = preg_replace_callback('/(?<![\w.])(?:\+91[\s-]?)[6-9]\d{4}[\s-]?\d{5}\b/', function ($m) {
                return $this->token('PHONE', $m[0]);
            }, $text);
        }

        return $text;
    }

    /** Put originals back (model answers, tool arguments). */
    public function restore(string $text): string
    {
        return $this->map ? strtr($text, $this->map) : $text;
    }

    /** Restore inside nested arrays of strings (tool-call arguments). */
    public function restoreArray($value)
    {
        if (is_string($value)) {
            return $this->restore($value);
        }
        if (is_array($value)) {
            return array_map(function ($v) {
                return $this->restoreArray($v);
            }, $value);
        }

        return $value;
    }

    /** @return array<string,int> number of redactions per type (safe to audit: no values) */
    public function counts(): array
    {
        return $this->counts;
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    protected function token(string $type, string $original): string
    {
        $key = $type.'|'.$original;
        if (isset($this->reverse[$key])) {
            return $this->reverse[$key];
        }

        $this->counts[$type] = ($this->counts[$type] ?? 0) + 1;
        $placeholder = '['.$type.'_'.$this->counts[$type].']';
        $this->map[$placeholder] = $original;
        $this->reverse[$key] = $placeholder;

        return $placeholder;
    }

    protected function luhn(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 13 || $len > 19) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < $len; $i++) {
            $d = (int) $digits[$len - 1 - $i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $sum % 10 === 0;
    }
}
