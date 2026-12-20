<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CustomerTag extends Model
{
    use HasFactory;

    /** Colour given to a tag when none is picked (hex, zinc-500). */
    public const DEFAULT_COLOR = '#71717a';

    /** Tag of the UGB P37 student cohort. */
    public const P37_NAME = 'P37';

    /** Colour given to the P37 tag when it is first created (violet-600); editable afterwards in the tag list. */
    public const P37_COLOR = '#7c3aed';

    /** Existing loyalty tag, spelled as already created in the back office. */
    public const LOYAL_CUSTOMER_NAME = 'Clients fidèle';

    /** Number of ticketed bookings after which a customer becomes a loyal customer. */
    public const LOYAL_CUSTOMER_BOOKINGS_THRESHOLD = 5;

    protected $fillable = ['name', 'color', 'description'];

    public function customers(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'customer_customer_tag')->withTimestamps();
    }
}
