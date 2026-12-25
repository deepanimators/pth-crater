<?php

namespace Modules\AiAssistant\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Contracts\AuditSink;
use Modules\AiAssistant\Services\Tools\ToolContext;

/**
 * The chat copilot: a bounded tool-calling loop over the fixed read-only tool set (+ proposal tool).
 *
 *   gates (kill-switch, opt-in + consent, monthly budget)  ->  redact PII  ->  provider round  ->  tool calls executed
 *   server side with company/user taken from the request  ->  results wrapped as untrusted data, scanned for injection
 *   ->  next round ...  ->  answer with placeholders restored.
 *
 * Audited to the audit log (via AuditSink): the request (hash + counts, never the text), every tool call (name + redacted
 * argument summary), blocks (budget / kill-switch / withheld write), the proposals it produced, the finish.
 */
class Assistant
{
    protected $provider;
    protected $settings;
    protected $budget;
    protected $tools;
    protected $audit;

    public function __construct(AiProvider $provider, AiSettings $settings, AiBudget $budget, ToolRegistry $tools, AuditSink $audit)
    {
        $this->provider = $provider;
        $this->settings = $settings;
        $this->budget = $budget;
        $this->tools = $tools;
        $this->audit = $audit;
    }

    /**
     * @param array $history prior turns [['role'=>'user|assistant','content'=>string]]; any other role is dropped
     * @return array{answer:string,proposals:int[],tools:string[],restricted:bool,usage:array,request_id:string}
     */
    public function chat(int $companyId, int $userId, string $message, array $history = []): array
    {
        $limits = config('ai.limits');
        $requestId = (string) Str::uuid();
        $message = trim($message);
        if ($message === '') {
            throw new AiException('Please enter a question.');
        }
        $message = mb_substr($message, 0, (int) $limits['max_message_chars']);

        try {
            $settings = $this->settings->assertUsable($companyId);
        } catch (AiDisabled $e) {
            $this->blocked($companyId, $userId, $requestId, 'disabled:'.$e->reason);
            throw $e;
        }
        $limit = $settings['monthly_token_limit'];

        $redactor = new Redactor();
        $messages = [['role' => 'system', 'content' => PromptGuard::systemPrompt((string) DB::table('companies')->where('id', $companyId)->value('name'))]];
        $kept = 0;
        foreach (array_slice($history, -1 * (int) $limits['max_history_messages']) as $turn) {
            // history comes from the client: only plain user / assistant text is accepted, never system or tool roles
            if (! is_array($turn) || ! in_array($turn['role'] ?? null, ['user', 'assistant'], true) || ! is_string($turn['content'] ?? null)) {
                continue;
            }
            $kept += mb_strlen($turn['content']);
            if ($kept > (int) $limits['max_history_chars']) {
                break;
            }
            $messages[] = ['role' => $turn['role'], 'content' => $this->clientText($turn['role'], $turn['content'], $redactor)];
        }
        $messages[] = ['role' => 'user', 'content' => $redactor->redact($message)];

        $this->audit->record('created', $companyId, $userId, 'AiRequest', $requestId, 'AI chat request', [
            'feature' => 'chat', 'provider' => $this->provider->name(), 'question_sha256' => hash('sha256', $message), 'chars' => mb_strlen($message),
            'history_messages' => count($messages) - 2, 'redactions' => $redactor->counts(),
        ]);

        $ctx = new ToolContext($companyId, $userId);
        $restricted = false;
        $proposals = [];
        $toolNames = [];
        $tokens = 0;
        $answer = null;
        $maxOut = (int) $limits['max_output_tokens'];

        for ($round = 0; $round < (int) $limits['max_tool_iterations']; $round++) {
            try {
                $this->budget->assertCanSpend($companyId, $limit, AiBudget::estimate($messages, $maxOut));
            } catch (AiBudgetExceeded $e) {
                $this->blocked($companyId, $userId, $requestId, 'budget');
                throw $e;
            }

            try {
                $response = $this->provider->chat($messages, $this->tools->specs(! $restricted), ['max_tokens' => $maxOut]);
            } catch (AiUnavailable $e) {
                $this->blocked($companyId, $userId, $requestId, 'provider_unavailable');
                throw $e;
            }
            $this->budget->record($companyId, $userId, 'chat', $this->provider->name(), $response->model, $response->promptTokens, $response->completionTokens);
            $tokens += $response->totalTokens();

            if (! $response->toolCalls) {
                $answer = (string) $response->content;
                break;
            }

            $messages[] = ['role' => 'assistant', 'content' => $response->content, 'tool_calls' => array_map(function ($c) {
                return ['id' => $c['id'], 'type' => 'function', 'function' => ['name' => $c['name'], 'arguments' => json_encode($c['arguments'] ?: new \stdClass())]];
            }, $response->toolCalls)];

            foreach ($response->toolCalls as $call) {
                [$content, $proposalId, $flagged] = $this->runTool($ctx, $requestId, $call, $redactor, $restricted, count($proposals));
                $toolNames[] = $call['name'];
                if ($proposalId) {
                    $proposals[] = $proposalId;
                }
                if ($flagged && ! $restricted) {
                    $restricted = true;
                    $this->audit->record('status_changed', $companyId, $userId, 'AiRequest', $requestId, 'Possible prompt injection in tool data; write tools withheld', ['tool' => $call['name']], ['restricted']);
                }
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $content];
            }
        }

        $answer = $answer === null ? 'I could not complete this request. Please try a narrower question.' : $redactor->restore($answer);

        $this->audit->record('updated', $companyId, $userId, 'AiRequest', $requestId, 'AI chat request finished', [
            'tokens' => $tokens, 'rounds' => $round + 1, 'tools' => $toolNames, 'proposals' => $proposals, 'restricted' => $restricted,
            'redactions' => $redactor->counts(), 'answer_chars' => mb_strlen($answer),
        ], ['tokens']);

        return [
            'answer' => $answer, 'proposals' => $proposals, 'tools' => $toolNames, 'restricted' => $restricted,
            'usage' => $this->budget->status($companyId, $limit), 'request_id' => $requestId,
        ];
    }

    /** @return array{0:string,1:?int,2:bool} message content for the model, proposal id if one was made, injection flag */
    protected function runTool(ToolContext $ctx, string $requestId, array $call, Redactor $redactor, bool $restricted, int $proposalsSoFar): array
    {
        $name = (string) ($call['name'] ?? '');
        $tool = $this->tools->get($name);
        $args = $redactor->restoreArray((array) ($call['arguments'] ?? []));
        $summary = mb_substr($redactor->redact((string) json_encode($args, JSON_UNESCAPED_UNICODE), true), 0, 300);
        $result = null;
        $proposalId = null;
        $status = 'ok';

        if (! $tool) {
            $status = 'unknown_tool';
            $result = ['error' => 'unknown_tool', 'message' => 'That tool does not exist.'];
        } elseif ($tool->isWrite() && ($restricted || $proposalsSoFar >= (int) config('ai.limits.max_proposals_per_turn'))) {
            $status = 'withheld';
            $result = ['error' => 'write_withheld', 'message' => 'Write proposals are not available in this conversation. Tell the user to make the change themselves.'];
        } else {
            $validator = Validator::make($args, $tool->rules());
            if ($validator->fails()) {
                $status = 'invalid_arguments';
                $result = ['error' => 'invalid_arguments', 'details' => $validator->errors()->toArray()];
            } else {
                try {
                    $result = $tool->run($ctx, $validator->validated());
                    $proposalId = isset($result['proposal_id']) ? (int) $result['proposal_id'] : null;
                } catch (\Throwable $e) {
                    Log::warning('[ai] tool '.$name.' failed: '.get_class($e).': '.$e->getMessage());
                    $status = 'failed';
                    $result = ['error' => 'tool_failed', 'message' => 'The tool failed; nothing was changed.'];
                }
            }
        }

        $json = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $flagged = PromptGuard::flagged($json);
        $max = (int) config('ai.limits.max_tool_result_chars');
        if (mb_strlen($json) > $max) {
            $json = mb_substr($json, 0, $max).'... [truncated]';
        }

        $this->audit->record('created', $ctx->companyId, $ctx->userId, 'AiToolCall', $requestId.':'.$name, 'AI tool call: '.$name, [
            'request_id' => $requestId, 'tool' => $name, 'write' => $tool ? $tool->isWrite() : null, 'status' => $status,
            'arguments' => $summary, 'result_chars' => mb_strlen($json), 'proposal_id' => $proposalId, 'injection_suspected' => $flagged,
        ]);

        return [PromptGuard::wrap($redactor->redact($json, true), 'tool:'.$name), $proposalId, $flagged];
    }

    /** History comes from the client: capped and PII-redacted like the live message (roles were already restricted). */
    protected function clientText(string $role, string $content, Redactor $redactor): string
    {
        $content = mb_substr($content, 0, (int) config('ai.limits.max_message_chars'));

        return $redactor->redact($content);
    }

    protected function blocked(int $companyId, int $userId, string $requestId, string $reason): void
    {
        $this->audit->record('status_changed', $companyId, $userId, 'AiRequest', $requestId, 'AI request blocked: '.$reason, ['feature' => 'chat', 'blocked' => $reason], ['blocked']);
    }
}
