<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    */

    // the LOCAL label reader (2026-12-08): shadow reads only until the shadow report says otherwise
    'label_reader' => [
        'url' => env('LABEL_READER_URL'),
        'token' => env('LABEL_READER_TOKEN'),
        'shadow' => env('LABEL_READER_SHADOW', false),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    /**
     * ScraperAPI — bypasses Cloudflare on protected store pages so the stock-check
     * cron can still reach .json/.js endpoints on stores like YoungLA, Gymshark, Alo.
     */
    'scraperapi' => [
        'key' => env('SCRAPERAPI_KEY'),
        // Seconds a live search will WAIT on the structured-shopping fallback
        // when it would otherwise return an empty gallery. Env-tunable because
        // the ceiling isn't ours: the Nuxt route calling us runs as a hosted
        // function with its own limit, so if searches start failing outright
        // instead of coming back slow, lower this rather than redeploying code.
        // 0 disables the wait and reverts to background-prime-only.
        'deadend_wait' => (int) env('SCRAPERAPI_DEADEND_WAIT', 25),
        // Retry heavily-protected retailers (Foot Locker, Nordstrom…) on the
        // ultra premium pool when the standard one 403s asking for it. ~20x the
        // credits, but only ever spent on a request that already failed.
        'ultra' => env('SCRAPERAPI_ULTRA', true),
        // Delivery ZIP for retailer pricing/stock (Amazon/Walmart structured).
        // Defaults to the San Ysidro / San Diego receiving warehouse.
        'zip' => env('SEARCH_ZIP', '92173'),
    ],

    /**
     * SerpAPI — Google Shopping / organic results. No longer the chat's product search (since 2026-09-28 the
     * live store gallery searches the stores' own sites); still used by the Shopper panel (/products/search,
     * /products/web-search, /products/details, WarmProductIndex), the admin campaign ideas and the New Balance
     * variant read (/catalog/feed-product).
     */
    'serpapi' => [
        'key' => env('SERPAPI_KEY'),
        // City-level location for Google Shopping — pinned to the San Diego
        // warehouse area so prices/availability match where goods land.
        'location' => env('SEARCH_LOCATION', 'San Diego, California, United States'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL') . '/auth/google/callback'),
    ],
    
    'gohighlevel' => [
        'webhook_url' => env('GOHIGHLEVEL_WEBHOOK_URL', 'https://services.leadconnectorhq.com/hooks/2Pr7Q71krQMxeqK7aWJl/webhook-trigger/cf022b90-d43b-478b-b08e-de4367dd4142'),
        'order_placed_webhook_url' => env('GOHIGHLEVEL_ORDER_PLACED_WEBHOOK_URL'),
    ],

    'aftership' => [
        'api_key' => env('AFTERSHIP_API_KEY'),
        'base_url' => env('AFTERSHIP_BASE_URL', 'https://api.aftership.com/tracking/2025-07'),
    ],

    'exchange_rate' => [
        'usd_to_mxn' => env('EXCHANGE_RATE_USD_TO_MXN', 18.00),
    ],

    /**
     * Boxly's default commission percentage applied per-item on
     * store-source PRs. The Velonie review form pre-fills this so
     * she just hits "available" for normal items; she can override
     * for premium / discounted items.
     */
    /*
     * THE ORDER FLOW (Alex 2026-11-30). 'team' (default): the shopper builds the Boxly box in the AI search and sends it
     * ("Solicitar cotización"); it becomes a purchase request for the personal-shopping team, who add the real shipping,
     * taxes and commission and send the Stripe invoice (POST /admin/purchase-requests/{id}/quote). Nothing runs on its own
     * after the send. 'automated': the flow built in Sep-Nov 2026, kept for coming back to: live store checkouts
     * (CartQuotes) → verified totals → the Stripe invoice sent automatically.
     */
    'order_flow' => env('BOXLY_ORDER_FLOW', 'team') === 'automated' ? 'automated' : 'team',

    'commission' => [
        'default_percent' => env('BOXLY_COMMISSION_PERCENT', 15),
    ],

    /**
     * In-person shopping at Las Americas — flat per-store service charge
     * applied at quote time by AdminPurchaseRequestController::createQuote.
     * Shown to the customer on the store-picker step and itemized in the
     * Stripe invoice description.
     */
    'in_person' => [
        'per_store_fee_usd' => env('BOXLY_IN_PERSON_PER_STORE_FEE_USD', 10),
        // Hourly reservations (shopping_slots): $30 first hour up front, then hours + 10% of the spend.
        'hourly_rate_usd' => env('BOXLY_IN_PERSON_HOURLY_RATE_USD', 30),
        'commission_percent' => env('BOXLY_IN_PERSON_COMMISSION_PERCENT', 10),
        'max_hours' => env('BOXLY_IN_PERSON_MAX_HOURS', 6),
        'whatsapp' => env('BOXLY_IN_PERSON_WHATSAPP', '16194937969'),
        'timezone' => env('BOXLY_IN_PERSON_TIMEZONE', 'America/Los_Angeles'),
    ],

    'nu_bank' => [
        'beneficiary_name' => env('NU_BENEFICIARY_NAME'),
        'bank_name' => env('NU_BANK_NAME'),
        'account_number' => env('NU_ACCOUNT_NUMBER'),
    ],

    'hsbc' => [
        'beneficiary_name' => env('HSBC_BENEFICIARY_NAME'),
        'bank_name' => env('HSBC_BANK_NAME'),
        'account_number' => env('HSBC_ACCOUNT_NUMBER'),
        'clave' => env('HSBC_CLAVE'),
    ],

    /**
     * Second Stripe account — used exclusively for the Boxly Store /
     * Purchase Request payment flow. Keeps the shopping books separate
     * from the main shipping/box account (which Cashier owns).
     */
    'stripe_shopping' => [
        'key'            => env('STRIPE_SHOPPING_KEY'),
        'secret'         => env('STRIPE_SHOPPING_SECRET'),
        'webhook_secret' => env('STRIPE_SHOPPING_WEBHOOK_SECRET'),
    ],


    /**
     * Live Shopping engine — the remote browser/streaming service that drives a
     * live, conversation-attached shopping session (P1: one store, view-only).
     *
     * Laravel is the CONTROL PLANE only: it never proxies, terminates or sees
     * video. Env-only, no defaults — an unset value must mean "off", never a
     * half-configured deployment pointed at nothing.
     *
     * `enabled` is advisory; LiveShoppingEngine::configured() is the authority,
     * and it is false unless base_url AND service_secret are both present.
     *
     * The engine owns the callback destination: it maps the fixed callback_id
     * to its own configured HTTPS webhook URL. Laravel never builds one, which
     * is why there is no callback_base here.
     */
    'live_shopping_engine' => [
        'enabled'         => (bool) env('LIVE_SHOPPING_ENABLED', false),
        'base_url'        => env('LIVE_SHOPPING_BASE_URL'),
        'service_secret'  => env('LIVE_SHOPPING_SERVICE_SECRET'),
        // Which service key signs our OUTBOUND requests, so the engine can
        // rotate our credential without a flag day.
        'service_key_id'  => env('LIVE_SHOPPING_SERVICE_KEY_ID'),
        // Inbound webhook secrets, keyed by X-Boxly-Key-Id so a secret can be
        // rotated without a flag day: LIVE_SHOPPING_WEBHOOK_KEYS="k1:secret1,k2:secret2"
        'webhook_keys'    => env('LIVE_SHOPPING_WEBHOOK_KEYS'),
        'timeout'         => (int) env('LIVE_SHOPPING_TIMEOUT', 8),
        'skew'            => (int) env('LIVE_SHOPPING_SKEW', 300),
        'expiry_grace'    => (int) env('LIVE_SHOPPING_EXPIRY_GRACE', 60),
        'drain_grace'     => (int) env('LIVE_SHOPPING_DRAIN_GRACE', 30),
        // How long a terminal delivery may arrive before its own session row is
        // visible (the engine can be faster than our create round-trip).
        'orphan_horizon'  => (int) env('LIVE_SHOPPING_ORPHAN_HORIZON', 300),
        // callback_id is NOT configurable: it is the frozen literal
        // LiveShoppingEngine::CALLBACK_ID.
        // C3: mirror Boxly cart adds into the customer's real store cart through
        // an engine `cart` session. Off by default: with it off the cart (C2)
        // behaves exactly as before and no sync job is ever dispatched.
        // On by default: every customer's box is mirrored into the real store carts (the product since 2026-09-28).
        'cart_sync'       => (bool) env('LIVE_SHOPPING_CART_SYNC', true),
        // Alex 2026-10-03: an add is instant (the line waits in the Boxly cart); every store cart is built at Finalizar.
        // true = the old flow (each add filled the store's cart at once, with its live video).
        'cart_sync_on_add' => (bool) env('LIVE_SHOPPING_CART_SYNC_ON_ADD', false),
        // Finalizar builds and checks out up to this many stores at once (one machine serves the live site too).
        'quote_parallel'   => (int) env('LIVE_SHOPPING_QUOTE_PARALLEL', 2),
        // A real queue: SyncStoreCartJob's busy-engine release() is a silent no-op on `sync`.
        'cart_sync_connection' => env('LIVE_SHOPPING_CART_SYNC_CONNECTION', 'database'),
        // C5: at Finalizar, the engine takes a checkout quote per store and the
        // invoice goes out automatically once every store is verified.
        'cart_quotes'     => (bool) env('LIVE_SHOPPING_CART_QUOTES', true),
        // Guard rails on automatic invoices during the internal test (USD).
        'quote_max_store_usd' => (float) env('LIVE_SHOPPING_QUOTE_MAX_STORE_USD', 1500),
        'quote_max_order_usd' => (float) env('LIVE_SHOPPING_QUOTE_MAX_ORDER_USD', 3000),
    ],

    'catalog' => [
        'url' => env('CATALOG_API_URL', 'https://catalog.fullstacklabs.org'),
    ],

    // The AI search health check (boxly:assistant-health, every 6 hours): one message to the live assistant, an email when it fails
    // (Alex 2026-11-09, after a 3-day silent outage: the model provider's credits ran out).
    'assistant_health' => [
        'url' => env('ASSISTANT_HEALTH_URL', 'https://boxly.mx/api/assistant'),
        'email' => env('ASSISTANT_HEALTH_EMAIL', 'alexmartos96@gmail.com'),
    ],

    // Claude's own production test account: its test orders never alert the shopping team (Alex, 2026-09-24).
    // (The Boxly Lab gate that lived beside it — BOXLY_LAB_CODE / BOXLY_BETA_EMAILS — is gone since 2026-09-28.)
    'test_accounts' => [
        'quiet_emails' => ['alexmartos96+boxlylab@gmail.com'],
    ],

];