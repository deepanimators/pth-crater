<?php

namespace Crater\Rules;

use Crater\Support\Gst\Gstin;
use Illuminate\Contracts\Validation\Rule;

/** 15-character GSTIN with a known state code and a correct mod-36 check character. */
class GstinRule implements Rule
{
    public function passes($attribute, $value)
    {
        return $value === null || $value === '' || Gstin::isValid($value);
    }

    public function message()
    {
        return 'Enter a valid 15-character GSTIN (for example 33ABCDE1234F1Z5); the state code or check character is wrong.';
    }
}
