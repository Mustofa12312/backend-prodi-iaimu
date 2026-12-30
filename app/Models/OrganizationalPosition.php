<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrganizationalPosition extends BaseModel
{
    use Auditable, SoftDeletes;
}
