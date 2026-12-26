<?php

namespace Modules\AiAssistant\Services\Providers;

use Crater\Support\Modules\HubCredentialClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Services\AiResponse;
use Modules\AiAssistant\Services\AiUnavailable;

/**
 * OpenAI-compatible chat-completions client (AI Gateway style): POST {base_url}/chat/completions with a bearer key.
 * The key and URL come from server config only (ADR-012); the base URL must be https (http only for local dev);
 * provider error bodies are logged by status only, never returned to clients. NOT exercised against a real
 * endpoint in this repo's tests (Http is faked) - see docs/enterprise-platform/18-inventory-and-ai.md.
 */
class GatewayProvider implements AiProvider
{
    public function name(): string
    {
        return 'gateway';
    }

    private function companyId(): ?int
    {
        $id = (int) request()->header('company');

        return $id > 0 ? $id : null;
    }

    public function chat(array $messages, array $tools = [], array $options = []): AiResponse
    {
        $base = rtrim((string) config('ai.gateway.base_url'), '/');
        $key = (string) config('ai.gateway.api_key');
        // Hub-managed credential first (MARKETPLACE_CREDENTIALS_ENABLED); otherwise the env gateway above.
        $hub = app(HubCredentialClient::class);
        if ($hub->enabled() && ($hubUrl = $hub->proxyUrl('ai')) && ($hubToken = $hub->token('ai-assistant', $options['company_id'] ?? $this->companyId(), ['chat']))) {
            $base = $hubUrl;
            $key = $hubToken;
        }
        $model = $options['model'] ?? config('ai.models.chat');

        if ($base === '' || $key === '' || ! $model) {
            throw new AiUnavailable('The AI provider is not configured.');
        }
        if (stripos($base, 'https://') !== 0 && ! app()->environment('local', 'testing')) {
            throw new AiUnavailable('The AI provider URL must use https.');
        }

        $body = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => (int) ($options['max_tokens'] ?? config('ai.limits.max_output_tokens')),
            'temperature' => 0,
        ];
        if ($tools) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }
        $providerOptions = $options['provider_options'] ?? json_decode((string) config('ai.gateway.provider_options'), true);
        if (is_array($providerOptions) && $providerOptions) {
            $body['providerOptions'] = $providerOptions;
        }

        try {
            $response = Http::withToken($key)->acceptJson()->asJson()
                ->timeout((int) config('ai.gateway.timeout', 60))->withoutRedirecting()
                ->post($base.'/chat/completions', $body);
        } catch (\Throwable $e) {
            Log::warning('[ai] gateway request failed: '.get_class($e));
            throw new AiUnavailable();
        }

        if (! $response->successful()) {
            Log::warning('[ai] gateway answered HTTP '.$response->status());
            throw new AiUnavailable();
        }

        $json = $response->json();
        $message = $json['choices'][0]['message'] ?? null;
        if (! is_array($message)) {
            throw new AiUnavailable('The AI service returned an unexpected answer.');
        }

        $calls = [];
        foreach ((array) ($message['tool_calls'] ?? []) as $i => $call) {
            $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
            $calls[] = [
                'id' => (string) ($call['id'] ?? 'call_'.$i),
                'name' => (string) ($call['function']['name'] ?? ''),
                'arguments' => is_array($args) ? $args : [],
            ];
        }

        return new AiResponse(
            isset($message['content']) ? (string) $message['content'] : null,
            $calls,
            (int) ($json['usage']['prompt_tokens'] ?? 0),
            (int) ($json['usage']['completion_tokens'] ?? 0),
            (string) ($json['model'] ?? $model)
        );
    }
}
