<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalEntry extends Model
{
    protected $guarded = [];
    protected $dates = ['journal_date', 'posted_at'];

    public static function isManualEntry($entry)
    {
        return $entry->source_module === 'GL' && empty($entry->source_type) && empty($entry->source_id);
    }

    public function lines()
    {
        return $this->hasMany(JournalEntryLine::class);
    }
}
