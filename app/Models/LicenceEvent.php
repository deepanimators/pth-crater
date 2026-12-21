<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class LicenceEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'detail' => 'array',
        'at' => 'datetime',
    ];

    /** Never throws: logging must not break a request (table may not be migrated yet). */
    public static function record(string $type, ?string $slug = null, array $detail = [], ?int $companyId = null): void
    {
        try {
            static::create([
                'at' => now(),
                'type' => $type,
                'slug' => $slug,
                'company_id' => $companyId,
                'detail' => $detail ?: null,
            ]);
        } catch (\Throwable $e) {
            // ignore
        }
    }
}
