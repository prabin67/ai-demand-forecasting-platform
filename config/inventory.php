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

    // Cost of placing one order, in the shop's currency. Leave unset to keep ordering by
    // "cover weeks"; set it (and holding cost below) to size orders by the economic order quantity.
    // A supplier can override it with its own order cost.
    'default_order_cost' => env('INVENTORY_ORDER_COST'),

    // Yearly cost of holding stock as a share of unit cost (0.20 = 20% a year).
    // A product's reorder rule can override it.
    'default_holding_rate' => env('INVENTORY_HOLDING_RATE', 0.20),

    // An economic order quantity is turned into a cycle of at least this many weeks of demand...
    'min_cycle_weeks' => 1,

    // ...and at most this many, so one odd cost cannot suggest a year of stock in one order.
    'max_cycle_weeks' => 26,

    // Positions up to this multiple of the reorder point show as "watch".
    'watch_threshold' => 1.25,

    // At or above this stockout probability a product is "critical".
    'critical_risk' => 0.5,
];
