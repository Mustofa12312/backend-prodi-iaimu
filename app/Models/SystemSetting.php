<?php

namespace App\Models;

use App\Models\Concerns\Auditable;

class SystemSetting extends BaseModel
{
    use Auditable;

    protected $casts = ['value' => 'array'];

    public const DEFAULT_WEIGHTS = [
        'program' => 25, 'timeliness' => 15, 'indicator' => 25, 'document' => 15, 'follow_up' => 10, 'budget' => 10,
    ];

    public static function read(string $key, mixed $default = null): mixed
    {
        return static::query()->where('key', $key)->first()?->value ?? $default;
    }
}
