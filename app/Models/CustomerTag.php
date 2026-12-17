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

    protected $fillable = ['name', 'color', 'description'];

    public function customers(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'customer_customer_tag')->withTimestamps();
    }
}
