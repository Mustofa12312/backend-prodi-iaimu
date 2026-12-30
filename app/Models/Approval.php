<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Approval extends BaseModel
{
    protected $casts = ['acted_at' => 'datetime'];

    public function instance(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstance::class, 'workflow_instance_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by')->withTrashed();
    }

    public function principal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of')->withTrashed();
    }
}
