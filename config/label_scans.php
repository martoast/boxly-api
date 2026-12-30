<?php

return [
    /* The first day (YYYY-MM-DD, Tijuana) whose packages without a customer are asked about on the warehouse home (Alex, 2026-12-30: no old backlog). */
    'ask_from' => env('LABEL_SCANS_ASK_FROM', '2026-12-30'),
];
