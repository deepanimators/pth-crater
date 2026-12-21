<?php

namespace Crater\Http\Requests;

use Crater\Models\FileDisk;
use Illuminate\Foundation\Http\FormRequest;

class DiskEnvironmentRequest extends FormRequest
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
        $rules = [];
        switch ($this->get('driver')) {
            case 's3':
                $rules = [
                    'credentials.key' => [
                        'required',
                        'string',
                    ],
                    'credentials.secret' => [
                        'required',
                        'string',
                    ],
                    'credentials.region' => [
                        'required',
                        'string',
                    ],
                    'credentials.bucket' => [
                        'required',
                        'string',
                    ],
                    'credentials.root' => [
                        'required',
                        'string',
                    ],
                ];

                break;

            case 'doSpaces':
                $rules = [
                    'credentials.key' => [
                        'required',
                        'string',
                    ],
                    'credentials.secret' => [
                        'required',
                        'string',
                    ],
                    'credentials.region' => [
                        'required',
                        'string',
                    ],
                    'credentials.bucket' => [
                        'required',
                        'string',
                    ],
                    'credentials.endpoint' => [
                        'required',
                        'string',
                    ],
                    'credentials.root' => [
                        'required',
                        'string',
                    ],
                ];

                break;

            case 'r2':
                $rules = [
                    'credentials.account_id' => [
                        'nullable',
                        'string',
                        'regex:/^[a-fA-F0-9]{32}$/',
                    ],
                    // https only, and never a private/internal address (SSRF guard)
                    'credentials.endpoint' => [
                        'required_without:credentials.account_id',
                        'nullable',
                        'string',
                        function ($attribute, $value, $fail) {
                            if (! FileDisk::endpointIsSafe((string) $value)) {
                                $fail('The endpoint must be a public https URL (for example https://<account-id>.r2.cloudflarestorage.com).');
                            }
                        },
                    ],
                    'credentials.key' => [
                        'required',
                        'string',
                    ],
                    'credentials.secret' => [
                        'required',
                        'string',
                    ],
                    'credentials.bucket' => [
                        'required',
                        'string',
                        'regex:/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/',
                    ],
                    'credentials.region' => [
                        'nullable',
                        'string',
                        'max:32',
                    ],
                    'credentials.root' => [
                        'nullable',
                        'string',
                        'max:255',
                        'not_regex:/\.\./',
                    ],
                    'credentials.url' => [
                        'nullable',
                        'url',
                        'starts_with:https://',
                    ],
                    'credentials.use_path_style_endpoint' => [
                        'nullable',
                        'boolean',
                    ],
                ];

                break;

            case 'dropbox':
                $rules = [
                    'credentials.token' => [
                        'required',
                        'string',
                    ],
                    'credentials.key' => [
                        'required',
                        'string',
                    ],
                    'credentials.secret' => [
                        'required',
                        'string',
                    ],
                    'credentials.app' => [
                        'required',
                        'string',
                    ],
                    'credentials.root' => [
                        'required',
                        'string',
                    ],
                ];

                break;
        }

        $defaultRules = [
            'name' => [
                'required',
            ],
            'driver' => [
                'required',
                'in:local,s3,doSpaces,r2,dropbox',
            ],
        ];

        return array_merge($rules, $defaultRules);
    }
}
