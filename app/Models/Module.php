<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Module extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * Is the (bundled, licensed) module usable by this company? Gate/policy helper:
     * `Module::enabledFor($company->id, 'accounting')`.
     */
    public static function enabledFor(int $companyId, string $slug, bool $write = false): bool
    {
        return \Crater\Support\Modules\ModuleGate::allows($slug, $companyId, $write);
    }
}
