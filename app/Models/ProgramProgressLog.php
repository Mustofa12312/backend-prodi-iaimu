<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProgramProgressLog extends BaseModel
{
    protected $casts = ['progress_before' => 'float', 'progress_after' => 'float'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProgramTask::class, 'program_task_id')->withTrashed();
    }
}
