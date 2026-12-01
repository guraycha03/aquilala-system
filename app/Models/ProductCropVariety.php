<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductCropVariety extends Model
{
    protected $fillable = [
        'product_id',
        'crop_type',
        'variety_key',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
