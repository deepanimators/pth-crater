<?php

namespace Modules\AiAssistant\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\AiAssistant\Contracts\AuditSink;
use Modules\AiAssistant\Contracts\OcrProvider;

/**
 * Bill / receipt extraction: file in private storage -> OcrProvider -> validated DRAFT bill for human review.
 *
 *  - the request carries only a storage KEY (bodies above ~64 KB are rejected by the host; files go to R2 via presigned
 *    upload) and the key must live under this company's prefix `ai-uploads/{company_id}/`;
 *  - the provider runs without tools; everything it returns is untrusted data: arithmetic is re-checked in PHP, text
 *    fields are scanned for injection phrases, amounts must be integers (minor units);
 *  - nothing is saved: the draft is returned for review; when it is clean and the vendor is known a PROPOSAL is created
 *    (same confirm path as chat proposals, ADR-001).
 */
class BillExtractor
{
    protected $ocr;
    protected $budget;
    protected $settings;
    protected $proposals;
    protected $audit;

    public function __construct(OcrProvider $ocr, AiBudget $budget, AiSettings $settings, ProposalService $proposals, AuditSink $audit)
    {
        $this->ocr = $ocr;
        $this->budget = $budget;
        $this->settings = $settings;
        $this->proposals = $proposals;
        $this->audit = $audit;
    }

    /**
     * @return array{draft:array,validation:array{ok:bool,issues:string[]},proposal_id:?int,vendor_match:?string}
     */
    public function extract(int $companyId, int $userId, string $fileKey, string $mime): array
    {
        $s = $this->settings->assertUsable($companyId);
        $this->assertKey($companyId, $fileKey);
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw new AiException('Only PDF, JPEG and PNG documents can be read.');
        }

        $perPage = (int) config('ai.limits.ocr_tokens_per_page');
        $this->budget->assertCanSpend($companyId, $s['monthly_token_limit'], $perPage);

        $this->audit->record('created', $companyId, $userId, 'AiExtraction', sha1($fileKey), 'AI bill extraction', ['feature' => 'extraction', 'file_key_sha1' => sha1($fileKey), 'mime' => $mime]);

        $raw = $this->ocr->extract(['file_key' => $fileKey, 'mime' => $mime, 'company_id' => $companyId]);

        $pages = max(1, (int) ($raw['pages'] ?? 1));
        $this->budget->record($companyId, $userId, 'extraction', 'ocr', null, $pages * $perPage, 0);

        [$draft, $issues, $flagged] = $this->normalise($companyId, $raw);

        $vendorId = $draft['vendor_id'];
        $proposalId = null;
        if (! $issues && ! $flagged && $vendorId) {
            $proposalId = $this->proposals->create($companyId, $userId, 'create_bill_draft', array_intersect_key($draft, array_flip(['vendor_id', 'bill_date', 'vendor_bill_number', 'notes', 'items'])),
                'Draft bill from document: '.($draft['vendor_name'] ?: 'unknown vendor').', total '.number_format($draft['total'] / 100, 2));
        }

        $this->audit->record('updated', $companyId, $userId, 'AiExtraction', sha1($fileKey), 'AI bill extraction finished', [
            'ok' => ! $issues && ! $flagged, 'issues' => $issues, 'vendor_matched' => (bool) $vendorId, 'proposal_id' => $proposalId, 'pages' => $pages,
        ], ['validation']);

        return [
            'draft' => $draft,
            'validation' => ['ok' => ! $issues && ! $flagged, 'issues' => $issues, 'injection_suspected' => $flagged],
            'proposal_id' => $proposalId,
            'vendor_match' => $vendorId ? ($draft['vendor_gstin'] ? 'gstin' : 'name') : null,
        ];
    }

    protected function assertKey(int $companyId, string $key): void
    {
        if (! preg_match('#^ai-uploads/'.$companyId.'/[A-Za-z0-9._\-/]{1,200}$#', $key) || strpos($key, '..') !== false) {
            throw new AiException('The document does not belong to this company.', 'invalid_file_key');
        }
    }

    /** @return array{0:array,1:string[],2:bool} draft, issues, injection flag */
    protected function normalise(int $companyId, array $raw): array
    {
        $issues = [];
        $texts = [];
        $str = function ($v, $max = 150) use (&$texts) {
            $v = is_scalar($v) ? trim(strip_tags((string) $v)) : '';
            $texts[] = $v;

            return mb_substr($v, 0, $max);
        };
        $int = function ($v) use (&$issues) {
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_int($v) && ! (is_string($v) && preg_match('/^-?\d+$/', $v))) {
                $issues[] = 'amount_not_integer_minor_units';

                return null;
            }

            return (int) $v;
        };

        $date = null;
        if (! empty($raw['bill_date'])) {
            try {
                $date = Carbon::parse((string) $raw['bill_date'])->toDateString();
            } catch (\Throwable $e) {
                $issues[] = 'bill_date_invalid';
            }
        } else {
            $issues[] = 'bill_date_missing';
        }

        $items = [];
        $sum = 0;
        foreach (array_slice((array) ($raw['lines'] ?? []), 0, 50) as $i => $line) {
            $qty = is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : null;
            $price = $int($line['unit_price'] ?? null);
            $amount = $int($line['amount'] ?? null);
            $name = $str($line['description'] ?? '');
            if ($name === '' || $qty === null || $qty <= 0 || $price === null || $amount === null) {
                $issues[] = 'line_'.($i + 1).'_incomplete';
                continue;
            }
            if ((int) round($qty * $price) !== $amount) {
                $issues[] = 'line_'.($i + 1).'_amount_mismatch';
            }
            $items[] = ['name' => $name, 'quantity' => $qty, 'price' => $price, 'total' => $amount];
            $sum += $amount;
        }
        if (! $items) {
            $issues[] = 'no_lines';
        }

        $subtotal = $int($raw['subtotal'] ?? null);
        $tax = $int($raw['tax_total'] ?? 0) ?? 0;
        $total = $int($raw['total'] ?? null);
        if ($subtotal !== null && $subtotal !== $sum) {
            $issues[] = 'subtotal_does_not_match_lines';
        }
        if ($total === null) {
            $issues[] = 'total_missing';
        } elseif ($total !== ($subtotal ?? $sum) + $tax) {
            $issues[] = 'total_does_not_match_subtotal_plus_tax';
        }

        $vendorName = $str($raw['vendor_name'] ?? '');
        $gstin = strtoupper($str($raw['vendor_gstin'] ?? '', 15));
        $vendorId = $this->matchVendor($companyId, $gstin, $vendorName);
        $billNumber = $str($raw['bill_number'] ?? '', 60);

        $flagged = false;
        foreach ($texts as $t) {
            if ($t !== '' && PromptGuard::flagged($t)) {
                $flagged = true;
            }
        }
        if ($flagged) {
            $issues[] = 'possible_prompt_injection';
        }

        return [[
            'vendor_id' => $vendorId, 'vendor_name' => $vendorName, 'vendor_gstin' => $gstin ?: null,
            'vendor_bill_number' => $billNumber ?: null, 'bill_date' => $date, 'currency' => $str($raw['currency'] ?? 'INR', 3),
            'items' => $items, 'sub_total' => $subtotal ?? $sum, 'tax' => $tax, 'total' => $total ?? 0, 'notes' => 'Extracted by AI from an uploaded document; review before receiving.',
        ], array_values(array_unique($issues)), $flagged];
    }

    protected function matchVendor(int $companyId, string $gstin, string $name): ?int
    {
        $q = DB::table('vendors')->where('company_id', $companyId);
        if ($gstin !== '') {
            $id = (clone $q)->where('gstin', $gstin)->value('id');
            if ($id) {
                return (int) $id;
            }
        }
        if ($name !== '') {
            $id = (clone $q)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return null;
    }
}
