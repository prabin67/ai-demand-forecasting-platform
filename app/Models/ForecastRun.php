<?php

namespace App\Models;

use App\Enums\ForecastRunStatus;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ForecastRun extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'status',
        'granularity',
        'horizon_periods',
        'holdout_periods',
        'history_start',
        'history_end',
        'products_forecasted',
        'products_skipped',
        'parameters',
        'metrics',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ForecastRunStatus::class,
            'history_start' => 'date',
            'history_end' => 'date',
            'parameters' => 'array',
            'metrics' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(ForecastRunProduct::class);
    }

    public function forecasts(): HasMany
    {
        return $this->hasMany(DemandForecast::class);
    }
}
