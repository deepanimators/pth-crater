<?php

namespace Modules\GstCompliance\EInvoice;

/** The invoice cannot be sent to the IRP (or the action is not allowed). `errors` is a list of [field, code, message]. */
class EInvoiceException extends \DomainException
{
    /** @var array<int,array{field:string,code:string,message:string}> */
    public $errors;

    public function __construct(array $errors, ?string $message = null)
    {
        $this->errors = $errors;
        parent::__construct($message ?: implode('; ', array_map(function ($e) {
            return $e['code'].' ('.$e['field'].')';
        }, $errors)));
    }

    public static function one(string $field, string $code, string $message): self
    {
        return new self([['field' => $field, 'code' => $code, 'message' => $message]], $message);
    }
}
