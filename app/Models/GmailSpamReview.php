<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailSpamReview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['analysis' => 'array', 'confidence' => 'float', 'last_seen_at' => 'datetime', 'restored_at' => 'datetime'];
    }
}
