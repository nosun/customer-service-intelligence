<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductQuestionAgentRun extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function question(): BelongsTo
    {
        return $this->belongsTo(ProductQuestion::class, 'product_question_id');
    }

    protected function casts(): array
    {
        return ['input_snapshot' => 'array', 'candidate' => 'array', 'review' => 'array',
            'confirmation_questions' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
