<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Crater\Models\BankTransaction;
use Crater\Models\CategorizationRule;
use Crater\Services\Accounting\Parsers\Normalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules (auto-apply), learned counterparties and keyword heuristics (suggestions only), and the one place
 * that turns a bank line into a journal entry.
 */
class CategorizationService
{
    /** keyword => [account code, direction (in|out|any), confidence] */
    protected const KEYWORDS = [
        ['/gst\s*on\s*(charges|fee)|sms\s*(charge|alert)|service\s*charge|bank\s*charge|\bchrgs?\b|annual\s*(fee|maintenance)|debit\s*card\s*(fee|annual)|min(imum)?\s*(bal|balance)\s*(charge|penalty)|\bamc\b|cheque\s*book|ecs\s*return\s*charge/i', '5290', 'out', 70],
        ['/\bint(erest)?\b[\s.]*(paid|pd|credit(ed)?|cr)\b|interest\s+on\s+(savings|sb|fd|deposit)|\bint\.?\s*pd\b|credit\s+interest/i', '4900', 'in', 70],
        ['/salary|payroll|wages|stipend/i', '5210', 'out', 60],
        ['/\brent\b|lease\s*rental/i', '5220', 'out', 55],
        ['/electricity|bescom|tneb|tangedco|msedcl|water\s*bill|\beb\s*bill|gas\s*bill|bsnl/i', '5230', 'out', 60],
        ['/airtel|jio|act\s*fibernet|broadband|hathway|hosting|godaddy|namecheap|bigrock|digitalocean|vercel|cloudflare|hostinger|\bdomain\b|amazon\s*web|\baws\b/i', '5240', 'out', 55],
        ['/google\s*workspace|gsuite|microsoft|adobe|zoom|slack|notion|github|figma|canva|openai|anthropic|subscription/i', '5250', 'out', 55],
        ['/facebook|meta\s*ads|google\s*ads|adwords|linkedin|advert/i', '5260', 'out', 55],
        ['/\buber\b|\bola\b|rapido|irctc|indigo|air\s*india|makemytrip|redbus|petrol|\bfuel\b|\bhotel\b|\bflight\b|\btaxi\b/i', '5270', 'out', 50],
        ['/consult|\baudit\b|legal|advocate|\bca\s*fee|professional\s*fee/i', '5280', 'out', 50],
        ['/insurance|\blic\b|premium/i', '5310', 'out', 50],
        ['/stationery|office\s*suppl/i', '5300', 'out', 50],
        ['/gstn|gst\s*(payment|challan|pmt)|\bcbic\b|\bcgst\b|\bsgst\b|\bigst\b/i', '2240', 'out', 60],
        ['/\btds\b|income\s*tax|\bitd\b|traces/i', '2230', 'out', 55],
    ];

    /** @var array<int, Collection> */
    protected $rules = [];

    /** @var array<int, array> */
    protected $learned = [];

    /** @var array<int, array> */
    protected $accountCache = [];

    public function __construct(protected LedgerService $ledger)
    {
    }

    // ------------------------------------------------------------------ rules

    public function rules(int $companyId): Collection
    {
        return $this->rules[$companyId] ??= CategorizationRule::where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('priority')->orderBy('id')
            ->get();
    }

    public function matchRule(int $companyId, BankTransaction $t): ?CategorizationRule
    {
        foreach ($this->rules($companyId) as $rule) {
            if ($rule->direction === 'in' && $t->amount <= 0) {
                continue;
            }
            if ($rule->direction === 'out' && $t->amount >= 0) {
                continue;
            }
            if (self::patternMatches($rule->match_type, $rule->pattern, (string) $t->description)) {
                return $rule;
            }
        }

        return null;
    }

    public static function patternMatches(string $type, string $pattern, string $haystack): bool
    {
        switch ($type) {
            case 'starts_with':
                return $pattern !== '' && stripos(trim($haystack), $pattern) === 0;
            case 'regex':
                return self::validRegex($pattern) && @preg_match('/'.str_replace('/', '\/', $pattern).'/i', $haystack) === 1;
            default:
                return $pattern !== '' && stripos($haystack, $pattern) !== false;
        }
    }

    public static function validRegex(string $pattern): bool
    {
        return $pattern !== '' && @preg_match('/'.str_replace('/', '\/', $pattern).'/i', '') !== false;
    }

    // ------------------------------------------------------------- suggestions

    /**
     * Store a suggestion (never a journal) on each uncategorized transaction without a rule match.
     * Learned counterparties beat keywords; confidence 50-90.
     */
    public function suggest(int $companyId, iterable $transactions): int
    {
        $learned = $this->learned($companyId);
        $accounts = $this->accountsByCode($companyId);
        $groups = []; // identical suggestion => ids, so a big import costs a handful of UPDATEs, not one per line

        foreach ($transactions as $t) {
            if ($t->status !== 'uncategorized') {
                continue;
            }
            $suggestion = null;
            $key = Normalizer::payeeKey($t->description);
            $dir = $t->amount > 0 ? 'in' : 'out';

            if ($key !== '' && isset($learned[$dir][$key])) {
                $best = $learned[$dir][$key];
                $confidence = min(90, 60 + 10 * min($best['count'] - 1, 3)) - ($best['consistency'] < 1 ? 15 : 0);
                $suggestion = [$best['account_id'], 'Same payee "'.$key.'" was categorised here '.$best['count'].'x before', $confidence];
            }

            if (! $suggestion) {
                foreach (self::KEYWORDS as [$re, $code, $direction, $conf]) {
                    if (($direction === 'any' || $direction === $dir) && preg_match($re, (string) $t->description)) {
                        $acct = $accounts[$code] ?? null;
                        if ($acct) {
                            $suggestion = [$acct->id, 'Looks like '.$acct->name.' (keyword match)', $conf];
                            break;
                        }
                    }
                }
            }

            if ($suggestion) {
                $groups[json_encode([$suggestion[0], mb_substr($suggestion[1], 0, 250), $suggestion[2]])][] = $t->id;
            }
        }

        $n = 0;
        foreach ($groups as $spec => $ids) {
            [$accountId, $reason, $confidence] = json_decode($spec, true);
            foreach (array_chunk($ids, 500) as $chunk) {
                BankTransaction::where('company_id', $companyId)->whereIn('id', $chunk)->where('status', 'uncategorized')->update([
                    'suggested_account_id' => $accountId,
                    'suggestion_reason' => $reason,
                    'confidence' => $confidence,
                ]);
            }
            $n += count($ids);
        }

        return $n;
    }

    /** payee key => most used account, per direction, from already categorized lines. */
    protected function learned(int $companyId): array
    {
        if (isset($this->learned[$companyId])) {
            return $this->learned[$companyId];
        }

        $rows = BankTransaction::where('company_id', $companyId)
            ->where('status', 'categorized')
            ->whereNotNull('category_account_id')
            ->orderBy('id', 'desc')->limit(2000)
            ->get(['description', 'amount', 'category_account_id']);

        $count = [];
        foreach ($rows as $r) {
            $key = Normalizer::payeeKey($r->description);
            if ($key === '') {
                continue;
            }
            $dir = $r->amount > 0 ? 'in' : 'out';
            $count[$dir][$key][$r->category_account_id] = ($count[$dir][$key][$r->category_account_id] ?? 0) + 1;
        }

        $out = ['in' => [], 'out' => []];
        foreach ($count as $dir => $keys) {
            foreach ($keys as $key => $byAccount) {
                arsort($byAccount);
                $total = array_sum($byAccount);
                $accountId = array_key_first($byAccount);
                $out[$dir][$key] = ['account_id' => $accountId, 'count' => $byAccount[$accountId], 'consistency' => $byAccount[$accountId] / $total];
            }
        }

        return $this->learned[$companyId] = $out;
    }

    protected function accountsByCode(int $companyId): array
    {
        if (! isset($this->accountCache[$companyId])) {
            AccountResolver::byCode($companyId, '1000'); // makes sure the chart exists
            $parents = Account::where('company_id', $companyId)->whereNotNull('parent_id')->pluck('parent_id')->flip();
            $this->accountCache[$companyId] = Account::where('company_id', $companyId)->where('is_active', true)->get()
                ->reject(function ($a) use ($parents) {
                    return $parents->has($a->id);
                })->keyBy('code')->all();
        }

        return $this->accountCache[$companyId];
    }

    // ---------------------------------------------------------------- posting

    /**
     * Categorise one bank line: deposit Dr bank ledger / Cr category, withdrawal Dr category / Cr bank ledger.
     */
    public function categorize(BankTransaction $t, Account $category, ?string $memo = null, ?int $userId = null, ?int $ruleId = null): BankTransaction
    {
        if (! in_array($t->status, ['uncategorized'], true)) {
            throw new LedgerException('This bank transaction is already '.$t->status.'. Undo it first.');
        }

        $bank = $t->bankAccount()->firstOrFail();
        if ((int) $category->company_id !== (int) $t->company_id) {
            throw new LedgerException('Category account not found in this company.');
        }
        if ((int) $category->id === (int) $bank->account_id) {
            throw new LedgerException('The category cannot be the bank account itself. Use a transfer account for money moved between your own accounts.');
        }

        $abs = abs((int) $t->amount);
        $deposit = $t->amount > 0;
        $text = $memo !== null && $memo !== '' ? $memo : mb_substr((string) $t->description, 0, 240);

        return DB::transaction(function () use ($t, $bank, $category, $abs, $deposit, $text, $userId, $ruleId) {
            $entry = $this->ledger->post((int) $t->company_id, [
                'date' => $t->txn_date->format('Y-m-d'),
                'memo' => $text,
                'source_type' => 'bank_transaction',
                'source_id' => $t->id,
                'creator_id' => $userId,
                'lines' => $deposit
                    ? [['account_id' => $bank->account_id, 'debit' => $abs, 'memo' => $text], ['account_id' => $category->id, 'credit' => $abs, 'memo' => $text]]
                    : [['account_id' => $category->id, 'debit' => $abs, 'memo' => $text], ['account_id' => $bank->account_id, 'credit' => $abs, 'memo' => $text]],
            ]);

            $t->update([
                'status' => 'categorized',
                'category_account_id' => $category->id,
                'journal_entry_id' => $entry->id,
                'rule_id' => $ruleId,
                'suggested_account_id' => null,
                'suggestion_reason' => null,
                'confidence' => null,
            ]);

            if ($ruleId) {
                CategorizationRule::where('id', $ruleId)->increment('times_applied');
            }

            return $t->fresh(['categoryAccount', 'journalEntry']);
        });
    }

    /** Void the journal (kept for audit) and put the line back to uncategorized. */
    public function undo(BankTransaction $t): BankTransaction
    {
        if ($t->status === 'uncategorized') {
            throw new LedgerException('Nothing to undo: this transaction is not categorised, matched or ignored.');
        }

        return DB::transaction(function () use ($t) {
            \Crater\Models\JournalEntry::where('company_id', $t->company_id)
                ->where('source_type', 'bank_transaction')->where('source_id', $t->id)
                ->where('status', 'posted')->get()
                ->each(function ($entry) {
                    $this->ledger->void($entry);
                });

            $t->update([
                'status' => 'uncategorized',
                'category_account_id' => null,
                'journal_entry_id' => null,
                'matched_type' => null,
                'matched_id' => null,
                'rule_id' => null,
            ]);

            return $t->fresh();
        });
    }

    /** "Create a rule from this transaction": contains <cleaned payee text>, direction of the line. */
    public function createRuleFrom(BankTransaction $t, Account $category): ?CategorizationRule
    {
        $pattern = $this->patternFor((string) $t->description);
        if ($pattern === '') {
            return null;
        }
        $direction = $t->amount > 0 ? 'in' : 'out';

        $existing = CategorizationRule::where('company_id', $t->company_id)
            ->where('match_type', 'contains')->where('direction', $direction)
            ->whereRaw('lower(pattern) = ?', [strtolower($pattern)])->first();
        if ($existing) {
            return $existing->account_id === $category->id ? $existing : null;
        }

        $this->rules = [];

        return CategorizationRule::create([
            'company_id' => $t->company_id,
            'name' => 'Auto: '.mb_substr($pattern, 0, 60),
            'match_type' => 'contains',
            'pattern' => $pattern,
            'direction' => $direction,
            'account_id' => $category->id,
            'priority' => 100,
            'is_active' => true,
        ]);
    }

    /** Short, reusable text from the description: the first meaningful word (two if the second is a real word). */
    protected function patternFor(string $description): string
    {
        $words = preg_split('/\s+/', Normalizer::payeeKey($description), -1, PREG_SPLIT_NO_EMPTY);
        if ($words) {
            return isset($words[1]) && strlen($words[1]) >= 5 ? $words[0].' '.$words[1] : $words[0];
        }

        return trim(preg_replace('/\d{4,}/', '', $description));
    }

    // ------------------------------------------------------------ bulk apply

    /**
     * Apply active rules to uncategorized lines (journal each), suggest for the rest.
     *
     * @return array{categorized:int,suggested:int,errors:array}
     */
    public function applyToUncategorized(int $companyId, Collection $transactions, ?int $userId = null): array
    {
        $categorized = 0;
        $errors = [];
        $rest = [];

        foreach ($transactions as $t) {
            $rule = $this->matchRule($companyId, $t);
            if (! $rule) {
                $rest[] = $t;
                continue;
            }
            try {
                $this->categorize($t, Account::where('company_id', $companyId)->findOrFail($rule->account_id), null, $userId, $rule->id);
                $categorized++;
            } catch (LedgerException $e) {
                $errors[] = ['id' => $t->id, 'message' => $e->getMessage()];
                $rest[] = $t;
            }
        }

        return [
            'categorized' => $categorized,
            'suggested' => $this->suggest($companyId, $rest),
            'errors' => $errors,
        ];
    }
}
