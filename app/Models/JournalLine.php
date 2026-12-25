<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Crater\Models\Concerns\ImmutableRecords;
use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    use BelongsToTenant;
    use ImmutableRecords;

    protected $guarded = ['id'];

    /** Lines are only ever inserted together with their entry (mirrors journal_lines_guard trigger). */
    protected function violatesImmutability(?array $dirty, array $original): ?string
    {
        return 'posted journal lines cannot be changed or deleted; post a reversal entry instead.';
    }

    protected $casts = [
        'debit' => 'integer',
        'credit' => 'integer',
        'line_no' => 'integer',
    ];

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
