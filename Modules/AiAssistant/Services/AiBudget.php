<?php

namespace Modules\AiAssistant\Services;

use Illuminate\Support\Facades\DB;

/** Monthly token budget per company, metered from the ai_usage ledger (ADR-009). */
class AiBudget
{
    public function period(): string
    {
        return now()->format('Y-m');
    }

    public function used(int $companyId): int
    {
        return (int) DB::table('ai_usage')->where('company_id', $companyId)->where('period', $this->period())->sum('total_tokens');
    }

    /** @return array{limit:int,used:int,remaining:int,percent:float,warning:bool,period:string} */
    public function status(int $companyId, int $limit): array
    {
        $used = $this->used($companyId);

        return [
            'period' => $this->period(),
            'limit' => $limit,
            'used' => $used,
            'remaining' => max(0, $limit - $used),
            'percent' => $limit > 0 ? round($used * 100 / $limit, 1) : 100.0,
            'warning' => $limit > 0 && $used >= $limit * (float) config('ai.limits.warn_at', 0.8),
        ];
    }

    /** @throws AiBudgetExceeded when this call (estimated tokens) would push the company over its limit */
    public function assertCanSpend(int $companyId, int $limit, int $estimate = 0): void
    {
        if ($limit <= 0 || $this->used($companyId) + $estimate > $limit) {
            throw new AiBudgetExceeded();
        }
    }

    public function record(int $companyId, ?int $userId, string $feature, string $provider, ?string $model, int $prompt, int $completion): void
    {
        DB::table('ai_usage')->insert([
            'company_id' => $companyId, 'user_id' => $userId, 'period' => $this->period(), 'feature' => $feature,
            'provider' => $provider, 'model' => $model, 'prompt_tokens' => $prompt, 'completion_tokens' => $completion,
            'total_tokens' => $prompt + $completion, 'created_at' => now(),
        ]);
    }

    /** Rough token estimate (4 chars per token) used before a call is made. */
    public static function estimate(array $messages, int $maxOutput): int
    {
        return (int) ceil(mb_strlen(json_encode($messages, JSON_UNESCAPED_UNICODE)) / 4) + $maxOutput;
    }
}
