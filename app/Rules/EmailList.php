<?php

namespace Crater\Rules;

use Crater\Support\Recipients;
use Illuminate\Contracts\Validation\Rule;

class EmailList implements Rule
{
    private $invalid = [];

    public function passes($attribute, $value)
    {
        $this->invalid = Recipients::invalid($value);

        return empty($this->invalid) && ! empty(Recipients::parse($value));
    }

    public function message()
    {
        return $this->invalid
            ? 'Invalid email address: '.implode(', ', $this->invalid)
            : 'At least one valid email address is required.';
    }
}
