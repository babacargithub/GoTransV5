<?php

namespace App\Models;

use App\Enums\AccountTransactionCategory;
use App\Enums\AccountTransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountTransaction extends Model
{
    protected $fillable = [
        'account_id',
        'user_id',
        'amount',
        'transaction_type',
        'category',
        'expense_type_id',
        'accounting_date',
        'label',
        'reference_type',
        'reference_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'accounting_date' => 'date',
            'transaction_type' => AccountTransactionType::class,
            'category' => AccountTransactionCategory::class,
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function expenseType(): BelongsTo
    {
        return $this->belongsTo(ExpenseType::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * French month this entry counts for, only when it differs from the month it was recorded in.
     */
    public function otherAccountingMonthLabel(): ?string
    {
        if ($this->accounting_date === null || $this->accounting_date->isSameMonth($this->created_at, true)) {
            return null;
        }

        return $this->accounting_date->locale('fr')->translatedFormat('F Y');
    }

    /**
     * Returns the signed effective amount: positive for credits (money in),
     * negative for debits (money out).
     */
    public function getEffectiveAmountAttribute(): int
    {
        return $this->transaction_type === AccountTransactionType::Credit
            ? $this->amount
            : -$this->amount;
    }
}
