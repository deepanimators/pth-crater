<?php

namespace Crater\Rules;

use Crater\Support\Recipients;
use Illuminate\Contracts\Validation\Rule;

class EmailListOptional implements Rule
{
    private $invalid = [];

    public function passes($attribute, $value)
    {
        $this->invalid = Recipients::invalid($value);

        return empty($this->invalid);
    }

    public function message()
    {
        return 'Invalid email address: '.implode(', ', $this->invalid);
    }
}
