<?php

namespace App\Models;

use App\Enums\OrangeMoneyRefundStatus;
use Database\Factories\OrangeMoneyRefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Money sent back to a customer by Orange Money cash-in. Rows are never deleted. See OrangeMoneyRefundService.
 */
class OrangeMoneyRefund extends Model
{
    /** @use HasFactory<OrangeMoneyRefundFactory> */
    use HasFactory;

    protected $fillable = [
        'booking_id',
        'ticket_id',
        'original_transaction_id',
        'recipient_phone_number',
        'amount',
        'reference',
        'status',
        'cash_in_transaction_id',
        'failure_reason',
        'requested_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrangeMoneyRefundStatus::class,
            'amount' => 'integer',
        ];
    }
}
