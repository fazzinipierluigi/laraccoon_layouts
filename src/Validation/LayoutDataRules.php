<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Validation;

use Closure;
use Illuminate\Validation\Rule;

/**
 * Structure and size rules for the layout_data payload of v2 requests.
 */
class LayoutDataRules
{
    // D: "$" must not match before a trailing newline.
    public const KEY_REGEX = '/^[A-Za-z0-9._:-]{1,40}$/D';

    private const SIGNS = [
        '=', '!=', '==', '!==', '>', '<', '>=', '<=', 'a_', '_a',
        'regex', 'empty', '!empty', '+', '-', 'in', 'T', 'F',
    ];

    private const TOP_LEVEL_KEYS = ['columns', 'sort', 'filters', 'pagination', 'rowGroups'];

    private const ITEM_KEYS = [
        'columns' => ['id', 'hidden', 'width', 'pinned'],
        'sort' => ['columnId', 'dir'],
        'filters' => ['columnId', 'value', 'sign'],
    ];

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = 'layout_data'): array
    {
        return [
            $prefix => [
                function (string $attribute, $value, Closure $fail) {
                    $json = json_encode($value);
                    $max = (int) config('raccoon_layouts.max_layout_bytes');

                    if ($json === false || strlen($json) > $max) {
                        $fail("The {$attribute} field must not be greater than {$max} bytes.");
                    }
                },
            ],

            "{$prefix}.columns" => ['required', 'array', self::listRule(), 'max:500'],
            "{$prefix}.columns.*" => ['array'],
            "{$prefix}.columns.*.id" => ['required', 'string', 'max:191'],
            "{$prefix}.columns.*.hidden" => ['boolean'],
            "{$prefix}.columns.*.width" => ['numeric', 'between:0,10000'],
            "{$prefix}.columns.*.pinned" => ['nullable', Rule::in(['left', 'right'])],

            "{$prefix}.sort" => ['nullable', 'array', self::listRule(), 'max:50'],
            "{$prefix}.sort.*" => ['array'],
            "{$prefix}.sort.*.columnId" => ['required', 'string'],
            "{$prefix}.sort.*.dir" => ['required', Rule::in(['ASC', 'DESC'])],

            "{$prefix}.filters" => ['nullable', 'array', self::listRule(), 'max:100'],
            "{$prefix}.filters.*" => ['array'],
            "{$prefix}.filters.*.columnId" => ['required', 'string'],
            "{$prefix}.filters.*.sign" => ['required', Rule::in(self::SIGNS)],

            "{$prefix}.pagination" => ['nullable', 'array'],
            "{$prefix}.pagination.page" => ['integer', 'min:1'],
            "{$prefix}.pagination.pageSize" => ['integer', 'between:1,10000'],

            "{$prefix}.rowGroups" => ['nullable', 'array', self::listRule(), 'max:50'],
            "{$prefix}.rowGroups.*" => ['string'],
        ];
    }

    /**
     * "array" also accepts JSON objects: these must be JSON arrays (array_is_list() needs PHP 8.1).
     */
    private static function listRule(): Closure
    {
        return function (string $attribute, $value, Closure $fail) {
            if (is_array($value) && array_values($value) !== $value) {
                $fail("The {$attribute} field must be a list.");
            }
        };
    }

    /**
     * Drop every key that is not part of the layout structure.
     */
    public static function sanitize(array $data): array
    {
        $data = self::only($data, self::TOP_LEVEL_KEYS);

        foreach (self::ITEM_KEYS as $key => $allowed) {
            if (is_array($data[$key] ?? null)) {
                $data[$key] = array_map(
                    fn ($item) => is_array($item) ? self::only($item, $allowed) : $item,
                    $data[$key]
                );
            }
        }

        if (is_array($data['pagination'] ?? null)) {
            $data['pagination'] = self::only($data['pagination'], ['page', 'pageSize']);
        }

        return $data;
    }

    private static function only(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }
}
