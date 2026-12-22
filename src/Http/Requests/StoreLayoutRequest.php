<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Http\Requests;

use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\Validation\LayoutDataRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        if (! RaccoonLayouts::isV2($this)) {
            return [
                'name' => 'required|string|max:255',
                'page_key' => 'required|string|max:40',
                'layout_data' => 'required|array',
                'is_public' => 'boolean',
            ];
        }

        $pageKey = $this->input('page_key');

        $rules = LayoutDataRules::rules();
        $rules['layout_data'] = array_merge(['required', 'array'], $rules['layout_data']);

        return array_merge($rules, [
            'name' => [
                'bail', 'required', 'string', 'max:255',
                Rule::unique('datagrid_layouts', 'name')
                    ->where('user_id', auth()->id())
                    ->where('page_key', is_string($pageKey) ? $pageKey : ''),
            ],
            'page_key' => ['bail', 'required', 'string', 'regex:' . LayoutDataRules::KEY_REGEX],
            'is_public' => ['boolean'],
        ]);
    }

    protected function prepareForValidation(): void
    {
        if (RaccoonLayouts::isV2($this) && is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }
}
