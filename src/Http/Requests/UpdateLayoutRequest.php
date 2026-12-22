<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Http\Requests;

use Fazzinipierluigi\LaraccoonLayouts\Models\DatagridLayout;
use Fazzinipierluigi\LaraccoonLayouts\RaccoonLayouts;
use Fazzinipierluigi\LaraccoonLayouts\Validation\LayoutDataRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLayoutRequest extends FormRequest
{
    private ?DatagridLayout $layout = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The layout being updated: 404 unless it belongs to the current user.
     */
    public function layout(): DatagridLayout
    {
        if ($this->layout === null) {
            // The last parameter covers host routes that do not call it {id}.
            $parameters = $this->route()->parameters();

            $this->layout = DatagridLayout::where('id', (int) ($parameters['id'] ?? end($parameters)))
                ->where('user_id', auth()->id())
                ->firstOrFail();
        }

        return $this->layout;
    }

    public function rules(): array
    {
        // Looked up before validating, so that other users' layouts are a 404 and not a 422.
        $layout = $this->layout();

        if (! RaccoonLayouts::isV2($this)) {
            return [
                'name' => 'sometimes|string|max:255',
                'layout_data' => 'sometimes|array',
                'is_public' => 'sometimes|boolean',
            ];
        }

        $rules = [];

        // Nested rules such as "columns required" must not apply when layout_data is not sent.
        if ($this->exists('layout_data')) {
            $rules = LayoutDataRules::rules();
            $rules['layout_data'] = array_merge(['required', 'array'], $rules['layout_data']);
        }

        return array_merge($rules, [
            'name' => [
                'bail', 'sometimes', 'required', 'string', 'max:255',
                // Closures: a string value such as "NULL" or "!x" would be read as an operator by older Laravel versions.
                Rule::unique('datagrid_layouts', 'name')
                    ->where(fn ($q) => $q->where('user_id', $layout->user_id))
                    ->where(fn ($q) => $q->where('page_key', $layout->page_key))
                    ->ignore($layout->id),
            ],
            'is_public' => ['sometimes', 'boolean'],
        ]);
    }

    protected function prepareForValidation(): void
    {
        if (RaccoonLayouts::isV2($this) && is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }
}
