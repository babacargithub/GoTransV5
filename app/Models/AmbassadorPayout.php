<?php

namespace App\Models;

use App\Enums\AmbassadorPayoutStatus;
use Database\Factories\AmbassadorPayoutFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * The reference that groups the approved earnings paid together in one Wave transfer. Earnings are attached
 * to it internally first; only then is Wave called, with this record's idempotency key, so a retry can never
 * pay twice. The amount is the sum of the attached earnings, snapshotted at creation.
 */
class AmbassadorPayout extends Model
{
    /** @use HasFactory<AmbassadorPayoutFactory> */
    use HasFactory;

    public const MAX_ATTEMPTS = 5;

    protected $fillable = [
        'ambassador_id',
        'amicale_id',
        'amount',
        'wave_phone_number',
        'payment_reason',
        'status',
        'is_manual',
        'caisse_id',
        'debited_account_id',
        'payment_reference',
        'payment_note',
        'idempotency_key',
        'provider_payout_id',
        'failure_reason',
        'attempts_count',
        'last_attempted_at',
        'requested_by_user_id',
        'paid_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AmbassadorPayoutStatus::class,
            'amount' => 'integer',
            'is_manual' => 'boolean',
            'attempts_count' => 'integer',
            'last_attempted_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /**
     * A payout belongs either to an ambassador or to an amicale, never both and never neither (see AmbassadorEarning).
     */
    protected static function booted(): void
    {
        static::saving(function (AmbassadorPayout $payout): void {
            if (($payout->ambassador_id === null) === ($payout->amicale_id === null)) {
                throw new LogicException('A payout belongs to exactly one of an ambassador or an amicale.');
            }
        });
    }

    public function ambassador(): BelongsTo
    {
        return $this->belongsTo(Ambassador::class);
    }

    public function amicale(): BelongsTo
    {
        return $this->belongsTo(Amicale::class);
    }

    /**
     * For a manual payout: the caisse the money left from.
     */
    public function caisse(): BelongsTo
    {
        return $this->belongsTo(Caisse::class);
    }

    /**
     * For a manual payout: the account debited.
     */
    public function debitedAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'debited_account_id');
    }

    /**
     * Who the payout was paid to, whichever kind of beneficiary it is.
     */
    public function beneficiaryName(): string
    {
        return $this->ambassador?->full_name ?? $this->amicale?->name ?? '—';
    }

    public function earnings(): HasMany
    {
        return $this->hasMany(AmbassadorEarning::class);
    }

    /**
     * Whether Wave may be called for this payout: not settled, not past MAX_ATTEMPTS, and not already
     * accepted by Wave.
     */
    public function canBeSent(): bool
    {
        // Manual payouts and amicale payouts are paid outside the app: Wave must never be called for them.
        if ($this->is_manual || $this->amicale_id !== null) {
            return false;
        }

        if ($this->attempts_count >= self::MAX_ATTEMPTS) {
            return false;
        }

        return match ($this->status) {
            AmbassadorPayoutStatus::Failed => true,
            // A pending payout holding a Wave id was accepted but not settled yet: resending would be pointless.
            AmbassadorPayoutStatus::Pending => $this->provider_payout_id === null,
            AmbassadorPayoutStatus::Success => false,
        };
    }
}
