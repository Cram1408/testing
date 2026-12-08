<?php

return [
    // BUG-033 judgement calls (documented in the payments fix report):
    // an unpaid online order holds stock for 30 minutes, long enough to
    // complete a UPI/card payment but short enough that abandoned or
    // scripted checkouts cannot drain inventory. A COD order that is
    // still merely "pending" (never moved to processing by an admin)
    // after 72 hours is treated as abandoned/fake and cancelled with
    // stock released. Ram can tune both via .env without a code change.
    'online_order_expiry_minutes' => max(5, (int) env('ORDER_ONLINE_EXPIRY_MINUTES', 30)),
    'cod_order_expiry_hours' => max(1, (int) env('ORDER_COD_EXPIRY_HOURS', 72)),

    // BUG-023/033: a guest contact (email or phone) may hold at most
    // this many still-open guest orders at once. This bounds fake COD
    // orders placed under someone else's contact details.
    'guest_open_order_limit' => max(1, (int) env('GUEST_OPEN_ORDER_LIMIT', 3)),
];
