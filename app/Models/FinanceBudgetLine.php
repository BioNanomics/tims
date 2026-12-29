<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One planned income or expense in a team's season budget (#298).
 */
class FinanceBudgetLine extends Model
{
    public const TYPE_INCOME = 'income';

    public const TYPE_EXPENSE = 'expense';

    protected $fillable = [
        'season',
        'finance_category_id',
        'finance_account_id',
        'type',
        'description',
        'quantity',
        'unit_cost',
        'expected_on',
        'consumable',
    ];

    protected $casts = [
        'season' => 'integer',
        'quantity' => 'integer',
        'unit_cost' => 'decimal:4',
        'expected_on' => 'date',
        'consumable' => 'boolean',
    ];

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function financeCategory(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class);
    }

    public function financeAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class);
    }

    /**
     * Quantity × unit cost in whole cents. Rounded per line, so totals added up from these
     * always match the lines on screen.
     */
    public function totalCents(): int
    {
        return (int) round(Transfer::roundTotal($this->quantity * (float) $this->unit_cost) * 100);
    }
}
