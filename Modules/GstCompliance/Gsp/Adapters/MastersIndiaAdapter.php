<?php

namespace Modules\GstCompliance\Gsp\Adapters;

/** Vendor adapter skeleton (see AbstractHttpGspAdapter). Config: gst_compliance.providers.mastersindia. */
class MastersIndiaAdapter extends AbstractHttpGspAdapter
{
    protected function name(): string
    {
        return 'mastersindia';
    }
}
