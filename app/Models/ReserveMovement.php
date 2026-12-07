<?php

namespace App\Models;

use App\Enums\ReserveMovementType;
use Database\Factories\ReserveMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line of the profit reserve ledger. Rows are never edited or deleted: a mistake is fixed
 * by a return, which stays visible. See ProfitReserveService.
 */
class ReserveMovement extends Model
{
    /** @use HasFactory<ReserveMovementFactory> */
    use HasFactory;

    protected $fillable = [
        'movement_type',
        'month',
        'amount',
        'location',
        'caisse_breakdown',
        'reason',
        'returned_from_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'movement_type' => ReserveMovementType::class,
            'month' => 'date',
            'amount' => 'integer',
            'caisse_breakdown' => 'array',
        ];
    }

    /** @return HasMany<self, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(self::class, 'returned_from_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** How much of a set-aside is still kept in reserve. */
    public function remainingAmount(): int
    {
        return $this->amount - (int) $this->returns->sum('amount');
    }
}
