<?php

namespace Modules\Privacy\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One line of the append-only consent log (a grant or a withdrawal). The current state is the latest line per subject and purpose. */
class PrivacyConsent extends Model
{
    use BelongsToTenant;

    protected $table = 'privacy_consents';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
