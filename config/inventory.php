<?php

return [
    // Target probability of not stocking out during a replenishment cycle.
    'default_service_level' => 0.95,

    // Weeks of demand to buy beyond the reorder point when an order is placed.
    'default_cover_weeks' => 4,

    // Used only when a product has no active supplier. Flagged on the recommendation.
    'default_lead_time_days' => 14,

    // Used when a supplier has no recorded variability (std dev as a share of lead time).
    'default_lead_time_variation' => 0.2,

    // Positions up to this multiple of the reorder point show as "watch".
    'watch_threshold' => 1.25,

    // At or above this stockout probability a product is "critical".
    'critical_risk' => 0.5,
];
