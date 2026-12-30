<?php

namespace App\Models;

class ProgramTarget extends BaseModel
{
    protected $casts = ['target_value' => 'float', 'realized_value' => 'float'];
}
