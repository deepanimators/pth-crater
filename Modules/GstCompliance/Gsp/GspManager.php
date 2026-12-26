<?php

namespace Modules\GstCompliance\Gsp;

use Modules\GstCompliance\Gsp\Adapters\ClearTaxAdapter;
use Modules\GstCompliance\Gsp\Adapters\FakeGsp;
use Modules\GstCompliance\Gsp\Adapters\HubGsp;
use Modules\GstCompliance\Gsp\Adapters\MastersIndiaAdapter;

/** Resolves a provider name to its adapter. Tests register a FakeGsp instance with `extend()`. */
class GspManager
{
    /** @var array<string,GspClient> */
    private $instances = [];

    public function extend(string $provider, GspClient $client): void
    {
        $this->instances[$provider] = $client;
    }

    public function client(string $provider): GspClient
    {
        if (isset($this->instances[$provider])) {
            return $this->instances[$provider];
        }

        switch ($provider) {
            case 'cleartax':
                return $this->instances[$provider] = new ClearTaxAdapter();
            case 'mastersindia':
                return $this->instances[$provider] = new MastersIndiaAdapter();
            case 'hub':
                return $this->instances[$provider] = new HubGsp();
            case 'fake':
                if (! app()->environment(['local', 'testing']) && ! config('gst_compliance.allow_fake')) {
                    throw new GspException(GspException::PERMANENT, 'The fake GSP is only available in local/testing environments.');
                }

                return $this->instances[$provider] = new FakeGsp();
        }

        throw new GspException(GspException::PERMANENT, 'Unknown GSP provider: '.$provider);
    }

    public function providers(): array
    {
        return ['cleartax', 'mastersindia'];
    }
}
