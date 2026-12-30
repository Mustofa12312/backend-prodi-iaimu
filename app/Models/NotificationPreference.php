<?php

namespace App\Models;

class NotificationPreference extends BaseModel
{
    protected $casts = ['in_app' => 'boolean', 'email' => 'boolean'];
}
