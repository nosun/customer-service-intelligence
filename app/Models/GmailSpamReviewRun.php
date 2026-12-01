<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailSpamReviewRun extends Model
{
    protected $guarded = [];

    public function needsNotification(): bool
    {
        if ($this->status !== 'completed' || $this->error || ! is_array($this->report)) {
            return true;
        }

        foreach (['customer', 'uncertain', 'restored', 'awaiting_restore', 'failed',
            'forwarded', 'forward_failed', 'forward_unknown', 'forward_skipped'] as $key) {
            if (($this->report[$key] ?? 0) > 0) {
                return true;
            }
        }

        return ! empty($this->report['findings']);
    }

    public function isStartupFailure(): bool
    {
        if ($this->status !== 'failed' || ! $this->error || ! is_array($this->report)) {
            return false;
        }
        foreach (['listed', 'analyzed', 'cached', 'customer', 'spam', 'uncertain', 'restored',
            'awaiting_restore', 'skipped', 'failed', 'forwarded', 'forward_failed', 'forward_unknown', 'forward_skipped'] as $key) {
            if (($this->report[$key] ?? 0) > 0) {
                return false;
            }
        }

        return empty($this->report['findings']);
    }

    protected function casts(): array
    {
        return ['report' => 'array', 'finished_at' => 'datetime', 'notified_at' => 'datetime'];
    }
}
