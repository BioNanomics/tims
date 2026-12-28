<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps one of a team's item categories to the finance category its spending counts toward.
 */
class FinanceCategoryMapping extends Model
{
    protected $fillable = [
        'location_id',
        'category_id',
        'finance_category_id',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function financeCategory(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class);
    }
}
