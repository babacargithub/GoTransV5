<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A confirmed UGB student of the P37 cohort, imported from the university list. Kept for the whole
 * list (not only students who already are customers) so a student who books later is recognised.
 */
class P37CohortMember extends Model
{
    use HasFactory;

    protected $fillable = [
        'phone_number',
        'first_names',
        'last_name',
        'field_of_study',
        'bac_region',
        'bac_city',
    ];
}
