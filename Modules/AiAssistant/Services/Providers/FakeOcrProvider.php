<?php

namespace Modules\AiAssistant\Services\Providers;

use Modules\AiAssistant\Contracts\OcrProvider;

/** Returns a scripted extraction; never reads the file. For tests and demos (AI_OCR_PROVIDER=fake). */
class FakeOcrProvider implements OcrProvider
{
    /** @var array */
    public $result;

    /** @var array<int,array> */
    public $requests = [];

    public function __construct(?array $result = null)
    {
        $this->result = $result ?? [
            'pages' => 1,
            'vendor_name' => 'Sample Supplies Pvt Ltd',
            'vendor_gstin' => null,
            'bill_number' => 'SS-0001',
            'bill_date' => date('Y-m-d'),
            'currency' => 'INR',
            'lines' => [['description' => 'Sample item', 'quantity' => 2, 'unit_price' => 50000, 'amount' => 100000]],
            'subtotal' => 100000,
            'tax_total' => 18000,
            'total' => 118000,
        ];
    }

    public function extract(array $document): array
    {
        $this->requests[] = $document;

        return $this->result;
    }
}
