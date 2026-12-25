<?php

namespace Crater\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = [
            'name' => [
                'required',
            ],
            'email' => [
                'required',
                'email',
                Rule::unique('users'),
            ],
            'phone' => [
                'nullable',
            ],
            'password' => [
                'required',
                new \Crater\Rules\StrongPassword(),
            ],
            'companies' => [
                'required',
            ],
            'companies.*.id' => [
                'required',
                Rule::exists('companies', 'id')->where('owner_id', optional($this->user())->id),
            ],
            'companies.*.role' => [
                'required',
                function ($attribute, $value, $fail) {
                    $index = explode('.', $attribute)[1] ?? null;
                    $companyId = $this->input("companies.$index.id");

                    if (! \Silber\Bouncer\Database\Role::where('scope', $companyId)->where('name', $value)->exists()) {
                        $fail('The selected role is not valid for this company.');
                    }
                },
            ],
        ];

        if ($this->getMethod() == 'PUT') {
            $rules['email'] = [
                'required',
                'email',
                Rule::unique('users')->ignore($this->user),
            ];
            $rules['password'] = [
                'nullable',
                new \Crater\Rules\StrongPassword(),
            ];
        }

        return $rules;
    }

    public function getUserPayload()
    {
        return collect($this->validated())
            ->merge([
                'creator_id' => $this->user()->id,
            ])
            ->toArray();
    }
}
