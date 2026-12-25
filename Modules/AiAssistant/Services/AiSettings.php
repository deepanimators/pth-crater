<?php

namespace Modules\AiAssistant\Services;

use Illuminate\Support\Facades\DB;

/**
 * Per-company AI switches (ADR-009): opt-in with a versioned consent, company kill-switch, monthly token budget.
 * The global kill-switch (config ai.kill_switch / AI_KILL_SWITCH) overrides everything.
 */
class AiSettings
{
    public function get(int $companyId): array
    {
        $row = DB::table('ai_settings')->where('company_id', $companyId)->first();
        $limits = config('ai.limits');

        return [
            'enabled' => $row ? (bool) $row->enabled : false,
            'kill_switch' => $row ? (bool) $row->kill_switch : false,
            'monthly_token_limit' => $row ? (int) $row->monthly_token_limit : (int) $limits['default_monthly_tokens'],
            'consent_version' => $row ? $row->consent_version : null,
            'consent_at' => $row ? $row->consent_at : null,
            'notice_version' => config('ai.notice_version'),
            'global_kill_switch' => (bool) config('ai.kill_switch'),
            'provider' => config('ai.provider'),
        ];
    }

    /** @throws AiDisabled */
    public function assertUsable(int $companyId): array
    {
        if (config('ai.kill_switch')) {
            throw new AiDisabled('kill_switch_global');
        }

        $s = $this->get($companyId);
        if ($s['kill_switch']) {
            throw new AiDisabled('kill_switch');
        }
        if (! $s['enabled'] || $s['consent_version'] !== config('ai.notice_version')) {
            throw new AiDisabled('not_enabled');
        }

        return $s;
    }

    /**
     * Owner-only changes. Enabling requires accepting the current notice version (consent is recorded with user + time).
     *
     * @param array $in enabled?, kill_switch?, monthly_token_limit?, accept_notice_version?
     * @return array{old:array,new:array}
     */
    public function update(int $companyId, int $userId, array $in): array
    {
        $old = $this->get($companyId);
        $values = [];

        if (array_key_exists('kill_switch', $in)) {
            $values['kill_switch'] = (bool) $in['kill_switch'];
        }
        if (array_key_exists('monthly_token_limit', $in)) {
            $limit = (int) $in['monthly_token_limit'];
            if ($limit < 0 || $limit > (int) config('ai.limits.max_monthly_tokens')) {
                throw new AiException('The monthly token limit is outside the allowed range.');
            }
            $values['monthly_token_limit'] = $limit;
        }
        if (array_key_exists('enabled', $in)) {
            $enable = (bool) $in['enabled'];
            if ($enable && ($in['accept_notice_version'] ?? null) !== config('ai.notice_version')) {
                throw new AiException('Accept the current AI data-processing notice (version '.config('ai.notice_version').') to enable AI.', 'consent_required');
            }
            $values['enabled'] = $enable;
            if ($enable) {
                $values['consent_version'] = config('ai.notice_version');
                $values['consent_user_id'] = $userId;
                $values['consent_at'] = now();
            }
        }

        if ($values) {
            $exists = DB::table('ai_settings')->where('company_id', $companyId)->exists();
            if ($exists) {
                DB::table('ai_settings')->where('company_id', $companyId)->update($values + ['updated_at' => now()]);
            } else {
                DB::table('ai_settings')->insert($values + ['company_id' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return ['old' => $old, 'new' => $this->get($companyId)];
    }
}
