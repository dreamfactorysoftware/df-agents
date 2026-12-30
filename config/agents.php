<?php

return [
    // Semantic activity ledger (agent_activity_ledger table). It records every
    // /api/v2 data-plane request, agent or not, so it needs a retention bound.
    'ledger' => [
        // Days of rows to keep. agents:prune-ledger is scheduled daily and
        // deletes anything older; 0 keeps rows forever (nothing is scheduled).
        'retention_days' => (int) env('DF_AGENTS_LEDGER_RETENTION_DAYS', 90),

        // Keep the caller's network address with each row.
        'client_ip' => filter_var(env('DF_AGENTS_LEDGER_CLIENT_IP', true), FILTER_VALIDATE_BOOLEAN),

        // A call that takes this many milliseconds or more gets a line in the application log; 0 for none.
        'slow_ms' => (int) env('DF_AGENTS_LEDGER_SLOW_MS', 5000),
    ],
];
