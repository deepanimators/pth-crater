<?php

namespace Modules\AiAssistant\Services\Providers;

use Modules\AiAssistant\Contracts\OcrProvider;
use Modules\AiAssistant\Services\AiUnavailable;

/** Default: no OCR/vision provider integrated yet, so extraction fails closed. */
class UnconfiguredOcrProvider implements OcrProvider
{
    public function extract(array $document): array
    {
        throw new AiUnavailable('No OCR provider is configured on this server.');
    }
}
