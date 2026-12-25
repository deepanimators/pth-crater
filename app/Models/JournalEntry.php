<?php

namespace Crater\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Crater\Models\Concerns\ImmutableRecords;
use Illuminate\Database\Eloquent\Model;

class JournalEntry extends Model
{
    use BelongsToTenant;
    use ImmutableRecords;

    protected $guarded = ['id'];

    /** Same rules as the journal_entries_guard trigger: no delete; only status posted -> void, memo and updated_at may change. */
    protected function violatesImmutability(?array $dirty, array $original): ?string
    {
        if ($dirty === null) {
            return 'journal entries cannot be deleted; post a reversal entry instead.';
        }

        $frozen = ['company_id', 'entry_date', 'number', 'source_type', 'source_id', 'reverses_entry_id', 'creator_id', 'total_debit', 'total_credit'];
        if ($changed = array_intersect($frozen, array_keys($dirty))) {
            return 'column(s) '.implode(', ', $changed).' are frozen once posted.';
        }

        if (array_key_exists('status', $dirty) && ! (($original['status'] ?? null) === 'posted' && $dirty['status'] === 'void')) {
            return 'status may only move posted -> void.';
        }

        return null;
    }

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
        'total_debit' => 'integer',
        'total_credit' => 'integer',
    ];

    public function lines()
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    public function reversesEntry()
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    public function reversedBy()
    {
        return $this->hasOne(self::class, 'reverses_entry_id')->where('status', 'posted');
    }

    public function scopeWhereCompany($query)
    {
        $query->where('journal_entries.company_id', request()->header('company'));
    }

    public function scopeApplyFilters($query, array $filters)
    {
        $filters = collect($filters);

        if ($filters->get('from_date')) {
            $query->where('journal_entries.entry_date', '>=', $filters->get('from_date'));
        }

        if ($filters->get('to_date')) {
            $query->where('journal_entries.entry_date', '<=', $filters->get('to_date'));
        }

        if ($filters->get('source_type')) {
            $query->where('journal_entries.source_type', $filters->get('source_type'));
        }

        if ($filters->get('status')) {
            $query->where('journal_entries.status', $filters->get('status'));
        }

        if ($filters->get('account_id')) {
            $accountId = (int) $filters->get('account_id');
            $query->whereExists(function ($q) use ($accountId) {
                $q->selectRaw('1')
                    ->from('journal_lines')
                    ->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id')
                    ->where('journal_lines.account_id', $accountId);
            });
        }

        if ($filters->get('search')) {
            $term = '%'.$filters->get('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('journal_entries.number', like_op(), $term)
                    ->orWhere('journal_entries.memo', like_op(), $term);
            });
        }

        $query->orderBy('journal_entries.entry_date', 'desc')->orderBy('journal_entries.id', 'desc');
    }

    public function scopePaginateData($query, $limit)
    {
        if ($limit == 'all') {
            return $query->get();
        }

        return $query->paginate($limit);
    }
}
