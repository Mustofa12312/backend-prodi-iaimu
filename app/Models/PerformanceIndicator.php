<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PerformanceIndicator extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = ['is_active' => 'boolean'];

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class)->withTrashed();
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(StrategicGoal::class, 'strategic_goal_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(IndicatorTarget::class);
    }

    /** Persentase capaian sesuai arah penilaian indikator. */
    public static function achievement(string $direction, ?float $target, ?float $actual): ?float
    {
        if ($target === null || $actual === null) {
            return null;
        }
        if ($direction === 'lower') {
            return round($actual <= 0 ? 100 : $target / $actual * 100, 2);
        }

        return round($target == 0 ? 100 : $actual / $target * 100, 2);
    }
}
