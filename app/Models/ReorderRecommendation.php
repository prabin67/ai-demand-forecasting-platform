<?php

namespace App\Models;

use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ReorderRecommendation extends Model
{
    use BelongsToOrganization;

    // Written by the planner and updated by explicit approve/reject actions only.
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => RecommendationStatus::class,
            'risk_level' => StockRisk::class,
            'lead_time_assumed' => 'boolean',
            'on_hand' => 'float',
            'reserved' => 'float',
            'on_order' => 'float',
            'inventory_position' => 'float',
            'weekly_demand' => 'float',
            'demand_std' => 'float',
            'lead_time_days' => 'float',
            'lead_time_std_days' => 'float',
            'service_level' => 'float',
            'lead_time_demand' => 'float',
            'safety_stock' => 'float',
            'reorder_point' => 'float',
            'order_up_to_level' => 'float',
            'stockout_risk' => 'float',
            'days_of_cover' => 'float',
            'recommended_quantity' => 'float',
            'economic_order_quantity' => 'float',
            'order_cost' => 'float',
            'holding_cost_rate' => 'float',
            'annual_ordering_cost' => 'float',
            'annual_holding_cost' => 'float',
            'decided_at' => 'datetime',
            'explained_at' => 'datetime',
        ];
    }

    public function forecastRun(): BelongsTo
    {
        return $this->belongsTo(ForecastRun::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function purchaseOrder(): HasOne
    {
        return $this->hasOne(PurchaseOrder::class, 'reorder_recommendation_id');
    }
}
