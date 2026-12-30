<?php

namespace App\Models;

class BudgetAllocation extends BaseModel
{
    protected $casts = ['amount' => 'float'];
}
