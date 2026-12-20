<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerCategory extends Model
{
    use HasFactory;

    /** Id of the "Grand Public" category (customers of the Global Transports platform). */
    public const GRAND_PUBLIC_ID = 3;

    protected $table = 'customer_categories';

    public $timestamps = false;

    protected $fillable = ['name', 'abrv', 'comments'];

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }
}
