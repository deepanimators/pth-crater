<?php

namespace Modules\AiAssistant\Http;

use Crater\Http\Controllers\Controller;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\AiAssistant\Contracts\AuditSink;
use Modules\AiAssistant\Services\AiBudget;
use Modules\AiAssistant\Services\AiBudgetExceeded;
use Modules\AiAssistant\Services\AiDisabled;
use Modules\AiAssistant\Services\AiException;
use Modules\AiAssistant\Services\AiSettings;
use Modules\AiAssistant\Services\AiUnavailable;
use Modules\AiAssistant\Services\Assistant;
use Modules\AiAssistant\Services\BillExtractor;
use Modules\AiAssistant\Services\ProposalService;

/**
 * AI API (prefix /api/v1/ai, middleware module:ai-assistant). Company from the `company` header (already checked by the
 * `company` middleware). Using the assistant needs the company owner or the `view|create-ai-assistant` abilities; changing AI
 * settings is owner only. Clients never talk to a model provider: keys stay on the server (ADR-012).
 */
class AiController extends Controller
{
    protected function company(Request $request): int
    {
        return (int) $request->header('company');
    }

    protected function authorizeUse(Request $request): void
    {
        // RBAC `ai-assistant`: view (settings, usage, proposals) / create (chat, extract, confirm, reject); owner always passes.
        Rbac::authorize($request->user(), 'ai-assistant', Rbac::actionFor($request));
    }

    protected function guard(callable $callback, int $status = 200): JsonResponse
    {
        try {
            return response()->json($callback(), $status);
        } catch (AiDisabled $e) {
            return response()->json(['error' => 'ai_disabled', 'reason' => $e->reason, 'message' => $e->getMessage()], 403);
        } catch (AiBudgetExceeded $e) {
            return response()->json(['error' => 'ai_budget_exceeded', 'message' => $e->getMessage()], 429);
        } catch (AiUnavailable $e) {
            return response()->json(['error' => 'ai_unavailable', 'message' => $e->getMessage()], 503);
        } catch (AiException $e) {
            $notFound = in_array($e->errorCode, ['proposal_not_found'], true);

            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $notFound ? 404 : 422);
        }
    }

    public function settings(Request $request, AiSettings $settings, AiBudget $budget)
    {
        $this->authorizeUse($request);
        $c = $this->company($request);
        $s = $settings->get($c);

        return response()->json(['data' => $s + ['usage' => $budget->status($c, $s['monthly_token_limit'])]]);
    }

    public function updateSettings(Request $request, AiSettings $settings, AuditSink $audit)
    {
        $user = $request->user();
        abort_unless($user && $user->isOwner(), 403, 'Only the company owner can change AI settings.');
        $c = $this->company($request);

        return $this->guard(function () use ($request, $settings, $audit, $c, $user) {
            $in = $request->validate([
                'enabled' => 'sometimes|boolean', 'kill_switch' => 'sometimes|boolean', 'monthly_token_limit' => 'sometimes|integer|min:0',
                'accept_notice_version' => 'nullable|string|max:20',
            ]);
            $r = $settings->update($c, (int) $user->id, $in);
            $changed = array_keys(array_diff_assoc($r['new'], $r['old']));
            $audit->record('updated', $c, (int) $user->id, 'AiSettings', $c, 'AI settings', array_intersect_key($r['new'], array_flip($changed)), $changed);

            return ['data' => $r['new']];
        });
    }

    public function usage(Request $request, AiSettings $settings, AiBudget $budget)
    {
        $this->authorizeUse($request);
        $c = $this->company($request);

        return response()->json(['data' => $budget->status($c, $settings->get($c)['monthly_token_limit'])]);
    }

    public function chat(Request $request, Assistant $assistant)
    {
        $this->authorizeUse($request);

        return $this->guard(function () use ($request, $assistant) {
            $in = $request->validate([
                'message' => 'required|string|max:'.config('ai.limits.max_message_chars'),
                'history' => 'nullable|array|max:'.config('ai.limits.max_history_messages'),
                'history.*.role' => 'required_with:history|in:user,assistant',
                'history.*.content' => 'required_with:history|string|max:'.config('ai.limits.max_message_chars'),
            ]);

            return ['data' => $assistant->chat($this->company($request), (int) $request->user()->id, $in['message'], $in['history'] ?? [])];
        });
    }

    public function extractBill(Request $request, BillExtractor $extractor)
    {
        $this->authorizeUse($request);

        return $this->guard(function () use ($request, $extractor) {
            $in = $request->validate(['file_key' => 'required|string|max:300', 'mime' => 'required|string|max:60']);

            return ['data' => $extractor->extract($this->company($request), (int) $request->user()->id, $in['file_key'], $in['mime'])];
        });
    }

    public function proposals(Request $request, ProposalService $proposals)
    {
        $this->authorizeUse($request);
        $status = $request->query('status');

        return response()->json(['data' => $proposals->list($this->company($request), in_array($status, ['pending', 'confirmed', 'rejected', 'failed', 'expired'], true) ? $status : null)]);
    }

    public function confirm(Request $request, ProposalService $proposals, int $id)
    {
        $this->authorizeUse($request);

        return $this->guard(function () use ($request, $proposals, $id) {
            return ['data' => $proposals->confirm($this->company($request), (int) $request->user()->id, $id)];
        });
    }

    public function reject(Request $request, ProposalService $proposals, int $id)
    {
        $this->authorizeUse($request);

        return $this->guard(function () use ($request, $proposals, $id) {
            $proposals->reject($this->company($request), (int) $request->user()->id, $id);

            return ['data' => ['status' => 'rejected']];
        });
    }
}
