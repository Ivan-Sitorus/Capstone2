<?php

/*
 | Stock reservation runtime knobs.
 |
 | The reservation TTL itself stays in `limits.stock_reservation_ttl_minutes`.
 | This file only controls the opportunistic expiry release that runs on the
 | request path when no scheduler daemon exists (Vercel Hobby, Android).
 |
 | `enabled` can be turned off without a deploy-time code change if the
 | release ever misbehaves. `interval_seconds` is a per-process throttle, not
 | a correctness lock: the underlying UPDATE is conditional, so two processes
 | racing on the same rows still release each row exactly once.
 */
return [
    'opportunistic_release' => [
        'enabled' => (bool) env('STOCK_OPPORTUNISTIC_RELEASE_ENABLED', true),
        'interval_seconds' => max(0, (int) env('STOCK_OPPORTUNISTIC_RELEASE_INTERVAL_SECONDS', 60)),
        'limit' => max(1, (int) env('STOCK_OPPORTUNISTIC_RELEASE_LIMIT', 200)),
    ],
];
