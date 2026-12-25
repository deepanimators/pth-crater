<?php

namespace Modules\GstCompliance\Gsp\Adapters;

/** Vendor adapter skeleton (see AbstractHttpGspAdapter). Config: gst_compliance.providers.cleartax. */
class ClearTaxAdapter extends AbstractHttpGspAdapter
{
    protected function name(): string
    {
        return 'cleartax';
    }
}
