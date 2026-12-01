<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailSpamForward extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['forwarded_at' => 'datetime'];
    }
}
