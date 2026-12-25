<?php

namespace Modules\AiAssistant\Contracts;

/** Document to structured data (bill / receipt OCR). Runs WITHOUT tools; its output is untrusted data. */
interface OcrProvider
{
    /**
     * @param array $document file_key (private storage key), mime, company_id
     * @return array{pages?:int, vendor_name?:?string, vendor_gstin?:?string, bill_number?:?string, bill_date?:?string, due_date?:?string,
     *               currency?:?string, lines?:array, subtotal?:?int, tax_total?:?int, total?:?int}
     */
    public function extract(array $document): array;
}
