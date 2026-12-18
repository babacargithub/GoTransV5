<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Free tickets handed to an agent by a supervisor. The agent's stock is the sum of their batches minus the
 * free tickets they offered and that did not come back.
 */
class FreeTicketBatch extends Model
{
    protected $fillable = [
        'agent_user_id',
        'quantity',
        'granted_by_user_id',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_user_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }
}
