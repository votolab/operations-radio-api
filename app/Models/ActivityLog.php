<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use HasFactory;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'endpoint',
        'params',
        'email',
        'name',
        'ip_address',
        'user_agent',
        'status',
        'status_code',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'params' => 'array',
    ];
}
