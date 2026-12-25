<?php

return [
    // Ledger posting from document saves requires write access to the `accounting` module (ModuleGate, AGENTS.md).
    // Companies 1 and 2 are grandfathered by the marketplace kernel. Set ACCOUNTING_GATE_POSTING=false to switch the
    // gate off (emergency kill switch if the entitlement lookup misbehaves); removal events are never gated.
    'gate_posting' => (bool) env('ACCOUNTING_GATE_POSTING', true),
];
