<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\SoftDeletes;

class AcademicPeriod extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = [
        'is_active' => 'boolean', 'starts_at' => 'date:Y-m-d', 'ends_at' => 'date:Y-m-d',
        'report_opens_at' => 'date:Y-m-d', 'report_due_at' => 'date:Y-m-d',
    ];
}
