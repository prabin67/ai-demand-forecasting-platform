<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReorderRule extends Model
{
    use BelongsToOrganization;

    protected $fillable = ['service_level', 'cover_weeks', 'holding_cost_rate'];

    protected function casts(): array
    {
        return [
            'service_level' => 'float',
            'cover_weeks' => 'integer',
            'holding_cost_rate' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
