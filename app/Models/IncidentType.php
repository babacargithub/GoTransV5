<?php

namespace App\Models;

use Database\Factories\IncidentTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A category of incident (trip cancelled, delay, breakdown...), managed from the back office.
 */
class IncidentType extends Model
{
    /** @use HasFactory<IncidentTypeFactory> */
    use HasFactory;

    protected $fillable = ['name'];

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }
}
