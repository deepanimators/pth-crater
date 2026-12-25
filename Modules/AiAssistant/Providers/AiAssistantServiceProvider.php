<?php

namespace Modules\AiAssistant\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\AiAssistant\Contracts\AiProvider;
use Modules\AiAssistant\Contracts\AuditSink;
use Modules\AiAssistant\Contracts\OcrProvider;
use Modules\AiAssistant\Services\AuditServiceSink;
use Modules\AiAssistant\Services\Providers\FakeOcrProvider;
use Modules\AiAssistant\Services\Providers\FakeProvider;
use Modules\AiAssistant\Services\Providers\GatewayProvider;
use Modules\AiAssistant\Services\Providers\UnconfiguredOcrProvider;
use Modules\AiAssistant\Services\Providers\UnconfiguredProvider;

/** Bindings only (cheap, booted on every request). With no AI_PROVIDER / AI_OCR_PROVIDER every call fails closed. */
class AiAssistantServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(AuditSink::class, AuditServiceSink::class);

        $this->app->singleton(AiProvider::class, function () {
            switch (config('ai.provider')) {
                case 'gateway':
                    return new GatewayProvider();
                case 'fake':
                    return new FakeProvider();
                default:
                    return new UnconfiguredProvider();
            }
        });

        $this->app->singleton(OcrProvider::class, function () {
            return config('ai.ocr_provider') === 'fake' ? new FakeOcrProvider() : new UnconfiguredOcrProvider();
        });
    }
}
