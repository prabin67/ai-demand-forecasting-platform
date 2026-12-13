<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReorderRule extends Model
{
    use BelongsToOrganization;

    protected $fillable = ['service_level', 'cover_weeks'];

    protected function casts(): array
    {
        return [
            'service_level' => 'float',
            'cover_weeks' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
