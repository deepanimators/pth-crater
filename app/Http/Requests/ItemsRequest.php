<?php

namespace Crater\Http\Requests;

use Crater\Support\Gst\GstSchema;
use Illuminate\Foundation\Http\FormRequest;

class ItemsRequest extends FormRequest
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
            'price' => [
                'required',
            ],
            'unit_id' => [
                'nullable',
            ],
            'description' => [
                'nullable',
            ],
        ];

        if (GstSchema::has('items', 'hsn_sac')) {
            $rules['hsn_sac'] = ['nullable', 'regex:/^[0-9]{4,8}$/'];
            $rules['gst_rate'] = ['nullable', 'numeric', 'min:0', 'max:100'];
        }

        return $rules;
    }
}
