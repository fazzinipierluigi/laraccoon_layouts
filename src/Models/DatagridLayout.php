<?php

namespace Fazzinipierluigi\LaraccoonLayouts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatagridLayout extends Model
{
    protected $table = 'datagrid_layouts';

    protected $fillable = [
        'user_id',
        'page_key',
        'name',
        'layout_data',
        'is_public',
        'is_default',
    ];

    protected $casts = [
        'layout_data' => 'array',
        'is_public' => 'boolean',
        'is_default' => 'boolean',
    ];

    protected $appends = ['is_owner'];

    // Added by the optional unique indexes migration.
    protected $hidden = ['default_marker'];

    /**
     * $base if the user has no layout with that name under the key, otherwise "$base (2)", "$base (3)", ...
     * The result never exceeds the 255 characters of the name column.
     */
    public static function uniqueName(int $userId, string $pageKey, string $base): string
    {
        $name = mb_substr($base, 0, 255);

        for ($n = 2; self::where('user_id', $userId)->where('page_key', $pageKey)->where('name', $name)->exists(); $n++) {
            $suffix = " ($n)";
            $name = mb_substr($base, 0, 255 - mb_strlen($suffix)) . $suffix;
        }

        return $name;
    }

    public function getIsOwnerAttribute(): bool
    {
        return (int) $this->user_id === (int) auth()->id();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('raccoon_layouts.user_model'));
    }
}
