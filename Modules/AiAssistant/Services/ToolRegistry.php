<?php

namespace Modules\AiAssistant\Services;

use Modules\AiAssistant\Services\Tools\ExplainLedgerBalanceTool;
use Modules\AiAssistant\Services\Tools\ProposeBillDraftTool;
use Modules\AiAssistant\Services\Tools\SearchCustomersTool;
use Modules\AiAssistant\Services\Tools\SearchInvoicesTool;
use Modules\AiAssistant\Services\Tools\TaxContextTool;
use Modules\AiAssistant\Services\Tools\Tool;

/** The complete, fixed tool set. Read tools first (ADR-010); the single write tool only makes proposals. */
class ToolRegistry
{
    /** @var array<string,Tool> */
    protected $tools = [];

    public function __construct()
    {
        foreach ([new SearchInvoicesTool(), new SearchCustomersTool(), new ExplainLedgerBalanceTool(), new TaxContextTool(), new ProposeBillDraftTool()] as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /** Specs offered to the model; write tools are included only when $allowWrite. */
    public function specs(bool $allowWrite): array
    {
        $out = [];
        foreach ($this->tools as $tool) {
            if ($allowWrite || ! $tool->isWrite()) {
                $out[] = $tool->spec();
            }
        }

        return $out;
    }
}
