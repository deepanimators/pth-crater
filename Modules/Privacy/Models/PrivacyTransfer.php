<?php

namespace Modules\Privacy\Models;

use Crater\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Cross-border transfer register (DPDP s.16): who receives personal data outside India, why, under which safeguard. */
class PrivacyTransfer extends Model
{
    use BelongsToTenant;

    protected $table = 'privacy_transfers';

    protected $guarded = ['id'];

    protected $casts = ['started_on' => 'date', 'ended_on' => 'date'];
}
