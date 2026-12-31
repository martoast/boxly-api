<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderItemController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\AdminOrderController;
use App\Http\Controllers\AdminOrderItemController;
use App\Http\Controllers\AdminQuoteController;
use App\Http\Controllers\AdminCustomerController;
use App\Http\Controllers\AdminOrderManagementController;
use App\Http\Controllers\OperationsBoardController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\Auth\AuthSocialRedirectController;
use App\Http\Controllers\Auth\AuthSocialCallbackController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\FunnelCaptureController;
use App\Http\Controllers\AdminBusinessExpenseController;
use App\Http\Controllers\AdminWarChestController;
use App\Http\Controllers\UnifiedAdminDashboardController;
use App\Http\Controllers\ShipmentTrackingController;
use App\Http\Controllers\PurchaseRequestController;
use App\Http\Controllers\AdminPurchaseRequestController;
use App\Http\Controllers\AdminOrderBoxController;
use App\Http\Controllers\AffiliateController;
use App\Http\Controllers\AdminAffiliateController;
use App\Http\Controllers\AdminCampaignController;
use App\Http\Controllers\CampaignTrackingController;
use App\Http\Controllers\EmployeeOrderController;
use App\Http\Controllers\ShoppingTripsController;
use App\Http\Controllers\Admin\AdminShoppingTripsController;
use App\Http\Controllers\Admin\AdminStoreController;
use App\Http\Controllers\Admin\AdminStarterPromptController;
use App\Http\Controllers\Admin\AdminCategoryController;
use App\Http\Controllers\Admin\AdminKnowledgeController;
use App\Http\Controllers\Admin\AdminPurchasedProductController;
use App\Http\Controllers\Admin\AdminTokenController;
use App\Http\Controllers\Admin\AdminDropOffReceiptController;
use App\Http\Controllers\Admin\AdminLabelScanController;
use App\Http\Controllers\Admin\AdminMailboxCheckController;
use App\Http\Controllers\Admin\AdminBoxPhotoController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle']);
Route::post('/webhooks/stripe-shopping', [StripeWebhookController::class, 'handleShopping']);

// Public live FX rate (USD→MXN). 10-min cached, used by the storefront
// for the "approx in pesos" hint and by the cost-breakdown UI on
// Velonie's PR review screen.
Route::get('/fx-rate', [\App\Http\Controllers\FxRateController::class, 'show']);

// Public Affiliate Routes
Route::get('/affiliate/validate/{code}', [AffiliateController::class, 'validateCode']);

Route::get('/', function () {
    return response()->json(['status' => 'ok']);
});

// Public Product Routes (Stripe boxes)
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{priceId}', [ProductController::class, 'show']); // Added this

Route::get('/user-types', function () {
    return response()->json([
        'success' => true,
        'data' => [
            [
                'value' => 'expat',
                'label' => 'Expat',
                'description' => 'Foreign nationals living in Mexico',
                'icon' => 'globe',
            ],
            [
                'value' => 'business',
                'label' => 'Business',
                'description' => 'Companies needing B2B solutions',
                'icon' => 'briefcase',
            ],
            [
                'value' => 'shopper',
                'label' => 'Online Shopper',
                'description' => 'Shop from US/international online stores',
                'icon' => 'shopping-cart',
            ],
        ]
    ]);
});

Route::post('/track', [TrackingController::class, 'track']);
Route::get('/track', [TrackingController::class, 'form']);

Route::prefix('shipment-tracking')->group(function () {
    Route::post('/track', [ShipmentTrackingController::class, 'track']);
    Route::get('/carriers', [ShipmentTrackingController::class, 'carriers']);
    Route::get('/carriers/search', [ShipmentTrackingController::class, 'searchCarrier']);
});

Route::post('/funnel-capture', [FunnelCaptureController::class, 'store']);

// Page views on boxly.mx, sent by the site's server route (it adds the country) — the Telemetry page's Visitors
Route::post('/track/visit', [\App\Http\Controllers\SiteVisitController::class, 'store'])->middleware('throttle:1200,1,track-visit');
Route::post('/track/event', [\App\Http\Controllers\SiteEventController::class, 'store'])->middleware('throttle:1200,1,track-event');

// Campaign Tracking (public)
Route::get('/campaign/pixel/{token}', [CampaignTrackingController::class, 'pixel']);
Route::get('/campaign/click/{token}', [CampaignTrackingController::class, 'click']);
Route::get('/campaign/unsubscribe/{token}', [CampaignTrackingController::class, 'unsubscribe']);
Route::post('/campaign/unsubscribe/{token}', [CampaignTrackingController::class, 'unsubscribed']);

// Public product extraction for the AI shopping assistant (rate-limited).
Route::post('/products/extract', [\App\Http\Controllers\ProductExtractController::class, 'extract'])
    ->middleware('throttle:30,1,products-extract');
Route::post('/products/search', [\App\Http\Controllers\ProductExtractController::class, 'search'])
    ->middleware('throttle:30,1,products-search');

// Product index — the resolved-product cache behind the Shopper panel.
// Server-to-server ONLY (shared secret, checked in the controller): this one
// WRITES what every shopper on a product then sees, unlike the read-only
// /products/* routes above.
Route::post('/products/index/get', [\App\Http\Controllers\ProductIndexController::class, 'show'])
    ->middleware('throttle:300,1,products-index-get');
Route::post('/products/index/put', [\App\Http\Controllers\ProductIndexController::class, 'store'])
    ->middleware('throttle:300,1,products-index-put');
Route::post('/products/web-search', [\App\Http\Controllers\ProductExtractController::class, 'webSearch'])
    ->middleware('throttle:30,1,products-web-search');
Route::post('/products/details', [\App\Http\Controllers\ProductExtractController::class, 'details'])
    ->middleware('throttle:60,1,products-details');
Route::post('/products/page', [\App\Http\Controllers\ProductExtractController::class, 'page'])
    ->middleware('throttle:60,1,products-page');
// Full product detail WITH variants (options/sizes/colors) for a pasted URL — the
// assisted-purchase form uses this to pre-fill the item + let the customer pick a
// variant. Heavier than /extract (may hit ScraperAPI structured endpoints).
Route::post('/products/scrape', [\App\Http\Controllers\ProductExtractController::class, 'scrape'])
    ->middleware('throttle:30,1,products-scrape');

// AI-search usage analytics — best-effort logging from the search UI.
Route::post('/search-events', [\App\Http\Controllers\SearchEventController::class, 'store'])
    ->middleware('throttle:120,1,search-events');

// Knowledge wiki for the AI assistant — published articles, read-only. Consumed
// by the Nuxt assistant server (no DB there) to answer business questions.
Route::get('/knowledge', [\App\Http\Controllers\KnowledgeController::class, 'index'])
    ->middleware('throttle:120,1,knowledge');

// Starter prompt cards for the shopping assistant empty state (read-only, public).
Route::get('/starter-prompts', [\App\Http\Controllers\StarterPromptController::class, 'index'])
    ->middleware('throttle:120,1,starter-prompts');

Route::middleware(['web'])->group(function () {
    Route::get('/auth/{provider}/redirect', AuthSocialRedirectController::class)
        ->whereIn('provider', ['google', 'facebook']);
    Route::get('/auth/{provider}/callback', AuthSocialCallbackController::class)
        ->whereIn('provider', ['google', 'facebook']);

    // Public inline account creation from the chat assistant. In the web group
    // so Auth::login sets the SPA session cookie. Rate-limited.
    Route::post('/auth/chat-register', [\App\Http\Controllers\Auth\ChatRegisterController::class, 'store'])
        ->middleware('throttle:10,1,auth-chat-register');
});

/*
|--------------------------------------------------------------------------
| Authenticated Customer Routes
|--------------------------------------------------------------------------
*/
// Live Shopping terminal delivery from the engine. Authenticated by HMAC over
// the request, NOT Sanctum — see LiveShoppingWebhookController. 404 when the
// feature is off, so nothing half-registers.
Route::post('/live-shopping/webhook', [\App\Http\Controllers\LiveShoppingWebhookController::class, 'handle'])
    ->middleware('throttle:120,1,live-shopping-webhook');

// THE 5 PM ARRIVAL WHATSAPP (Suite, 2026-11-25): the day's San Diego arrivals grouped by customer. Its own token ability
// ('label-scans:arrivals') or an admin; outside the group below so a limited token reaches this and nothing else.
Route::middleware(['auth:sanctum', 'arrivals.reader'])->get('/label-scans/arrivals', [AdminLabelScanController::class, 'arrivals']);

// PO BOX NOTICES (Suite, 2026-12-28): its own token ability ('mailbox:ingest') or an admin; outside the group below for the same reason.
Route::middleware(['auth:sanctum', 'mailbox.ingest'])->post('/admin/mailbox-check/notices/ingest', [AdminMailboxCheckController::class, 'ingest']);
// …and the PO box's emailed Square receipts (its flat $1 per package IS the count).
Route::middleware(['auth:sanctum', 'mailbox.ingest'])->post('/admin/mailbox-check/receipts/ingest', [AdminMailboxCheckController::class, 'ingestReceipts']);
Route::middleware(['auth:sanctum', 'mailbox.ingest'])->post('/admin/mailbox-check/notices/ingest-web', [AdminMailboxCheckController::class, 'ingestWeb']);

// BOX CONTENT PHOTOS for the customer's WhatsApp (Suite, 2026-12-29): its own token ability ('box-photos:updates') or an admin; outside the
// group below for the same reason.
Route::middleware(['auth:sanctum', 'box-photos.updates'])->prefix('box-photos/updates')->group(function () {
    Route::get('/', [AdminBoxPhotoController::class, 'updates']);
    Route::post('/told', [AdminBoxPhotoController::class, 'told']);
});

// Every route below takes a full token or a session only (a limited token is refused: FullAccessToken).
Route::middleware(['auth:sanctum', 'full.token'])->group(function () {
    // Self-issued Sanctum token for the Chrome extension. Any authenticated
    // user (admin, shopping, or customer) can mint one for themselves —
    // no admin intervention needed. Used by the extension's web-based
    // connect flow to skip the manual copy/paste of a token.
    Route::post('/me/extension-token', [\App\Http\Controllers\ExtensionTokenController::class, 'issue']);

    // Self-issued Sanctum token for the Boxly MCP server — lets a customer
    // connect their account to their own AI (Claude Code / Desktop). Distinct
    // token name from the extension so the two connections don't clobber each
    // other. Revoke disconnects the AI.
    Route::post('/me/mcp-token', [\App\Http\Controllers\McpTokenController::class, 'issue']);
    Route::delete('/me/mcp-token', [\App\Http\Controllers\McpTokenController::class, 'revoke']);
    // Ephemeral token for the in-app AI chat (separate from the MCP token).
    Route::post('/me/chat-token', [\App\Http\Controllers\McpTokenController::class, 'chatToken']);

    // Self-serve API keys. A key IS a Sanctum personal access token, so it
    // reaches exactly what its owner reaches in the app — the admin surface
    // below is already auth:sanctum + admin. Admin-only for now; customer keys
    // are a later pass. Full-access (`*`): scopes are not implemented yet.
    // Admins and shopping managers (Alex 2026-10-01): 'shopping' admits both. A key is the owner's own
    // token, so a shopping manager's key reaches the shopping routes and never /admin/*.
    Route::middleware('shopping')->group(function () {
        Route::get('/me/api-keys',[\App\Http\Controllers\ApiKeyController::class, 'index']);
        Route::post('/me/api-keys', [\App\Http\Controllers\ApiKeyController::class, 'store']);
        Route::delete('/me/api-keys/{id}', [\App\Http\Controllers\ApiKeyController::class, 'destroy']);
    });
    // The routes the caller's key can reach (admins: admin + shopping; shopping managers: shopping).
    Route::middleware('shopping')->get('/me/api-docs', [\App\Http\Controllers\ApiDocsController::class, 'show']);

    // AI shopping assistant — chat threads (history sidebar + resume)
    Route::prefix('conversations')->group(function () {
        Route::get('/', [\App\Http\Controllers\ConversationController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\ConversationController::class, 'store']);
        Route::post('/claim', [\App\Http\Controllers\ConversationController::class, 'claim']);
        Route::get('/{conversation}', [\App\Http\Controllers\ConversationController::class, 'show']);
        Route::patch('/{conversation}', [\App\Http\Controllers\ConversationController::class, 'update']);
        Route::delete('/{conversation}', [\App\Http\Controllers\ConversationController::class, 'destroy']);
        Route::post('/{conversation}/messages', [\App\Http\Controllers\ConversationController::class, 'addMessages']);
        // Per-chat rolling memory (read by the chat backend each turn; written by its summarizer).
        Route::get('/{conversation}/context', [\App\Http\Controllers\ConversationController::class, 'context']);
        Route::patch('/{conversation}/summary', [\App\Http\Controllers\ConversationController::class, 'updateSummary']);
    });

    // AI shopping assistant — learned shopping profile (cross-chat memory)
    Route::get('/me/shopping-profile', [\App\Http\Controllers\ShoppingProfileController::class, 'show']);
    Route::put('/me/shopping-profile', [\App\Http\Controllers\ShoppingProfileController::class, 'update']);
    // the AI chat saves the signed-in customer's OWN WhatsApp when they ask (old number kept in phone_changes)
    Route::post('/me/phone', [ProfileController::class, 'updatePhone'])->middleware('throttle:10,1,me-phone');

    // Boxly Shopper (customer Chrome extension) adoption heartbeat. The web app
    // fires this when the extension announces itself, throttled to once a day
    // per browser. Distinct from /me/extension-token, which serves the ADMIN
    // Product Capturer.
    Route::post('/me/shopper-extension', [\App\Http\Controllers\ShopperExtensionController::class, 'heartbeat']);
    // Token for the SHOPPER extension. Distinct name from /me/extension-token
    // (the admin capturer) so connecting one never signs the other out.
    Route::post('/me/shopper-extension/token', [\App\Http\Controllers\ShopperExtensionController::class, 'token']);
    // One step of the extension funnel. No URL, no store — see the migration.
    Route::post('/me/shopper-extension/event', [\App\Http\Controllers\ShopperExtensionController::class, 'event']);

    // The box. One order in `collecting`, one purchase request per store.
    Route::get('/me/box', [\App\Http\Controllers\ShopperBoxController::class, 'show']);
    Route::post('/me/box/items', [\App\Http\Controllers\ShopperBoxController::class, 'addItem']);
    Route::delete('/me/box/items/{item}', [\App\Http\Controllers\ShopperBoxController::class, 'removeItem']);

    Route::get('/user', function (Request $request) {
        $user = $request->user();
        $response = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_type' => $user->user_type,
            'preferred_language' => $user->preferred_language,
            'role' => $user->role,
            'team' => $user->team,
            'warehouse_location' => $user->isWarehouseEmployee() ? $user->warehouseLocation() : null,
            'sees_all_warehouses' => $user->seesAllWarehouses(),
            'email_verified_at' => $user->email_verified_at,
            'created_at' => $user->created_at,
            'is_affiliate' => $user->isAffiliate(),
            'total_orders' => $user->orders()->count(),
            'form_1583_completed_at' => $user->form_1583_completed_at,
            'terms_version' => $user->terms_version,
            'terms_accepted_at' => $user->terms_accepted_at,
            'current_terms_version' => \App\Models\User::TERMS_VERSION,
        ];

        // Include affiliate data if user is an affiliate
        if ($user->isAffiliate()) {
            $affiliate = $user->affiliate;
            $response['affiliate'] = [
                'id' => $affiliate->id,
                'affiliate_code' => $affiliate->affiliate_code,
                'referral_link' => $affiliate->referral_link,
                'status' => $affiliate->status,
                'total_earnings' => (float) $affiliate->total_earnings,
                'pending_earnings' => $affiliate->pending_earnings,
            ];
        }

        return $response;
    });

    // Affiliate Portal Routes
    Route::prefix('affiliate')->group(function () {
        Route::post('/become', [AffiliateController::class, 'become']);
        Route::get('/dashboard', [AffiliateController::class, 'dashboard']);
        Route::get('/referrals', [AffiliateController::class, 'referrals']);
        Route::get('/conversions', [AffiliateController::class, 'conversions']);
        Route::get('/payouts', [AffiliateController::class, 'payouts']);
        Route::put('/profile', [AffiliateController::class, 'updateProfile']);
    });

    Route::prefix('profile')->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::put('/', [ProfileController::class, 'update']);
        Route::get('/dashboard', [ProfileController::class, 'dashboard']);
    });

    Route::prefix('payment-methods')->group(function () {
        Route::get('/', [PaymentMethodController::class, 'index']);
        Route::post('/setup-session', [PaymentMethodController::class, 'createSetupSession']);
        Route::post('/setup-intent', [PaymentMethodController::class, 'createSetupIntent']);
        Route::post('/', [PaymentMethodController::class, 'store']);
        Route::delete('/{paymentMethodId}', [PaymentMethodController::class, 'destroy']);
        Route::put('/{paymentMethodId}/default', [PaymentMethodController::class, 'setDefault']);
    });
    
    Route::prefix('purchase-requests')->group(function () {
        Route::get('/', [PurchaseRequestController::class, 'index']);
        Route::post('/', [PurchaseRequestController::class, 'store']);
        // New: in-person shopping flow — customer schedules a Boxly team
        // member to physically shop at Las Americas Outlets on their behalf.
        // No payment at submission; quote happens after the trip.
        Route::post('/in-person', [PurchaseRequestController::class, 'storeInPerson']);
        Route::get('/{purchaseRequest}', [PurchaseRequestController::class, 'show']);
        Route::put('/{purchaseRequest}', [PurchaseRequestController::class, 'update']);
        // Re-issue a Stripe Checkout URL for an in-person PR still in
        // awaiting_deposit (customer cancelled or session expired).
        Route::post('/{purchaseRequest}/deposit-checkout', [PurchaseRequestController::class, 'createDepositCheckout']);
    });

    // The Boxly cart: one open, multi-store cart per customer, fed by the chat's box (and the live store
    // browser), mirrored into each store's real cart by the agent and finalized into ONE purchase request with
    // live checkout quotes and an automatic invoice. Every signed-in customer's since 2026-09-28 (it was the
    // Boxly Lab's, behind an opt-in code, until Alex made the Lab flow the product).
    Route::prefix('cart')->group(function () {
        Route::get('/', [\App\Http\Controllers\CartController::class, 'show']);
        Route::post('/items', [\App\Http\Controllers\CartController::class, 'addItem']);
        Route::patch('/items/{id}', [\App\Http\Controllers\CartController::class, 'updateItem'])->whereNumber('id');
        Route::delete('/items/{id}', [\App\Http\Controllers\CartController::class, 'destroyItem'])->whereNumber('id');
        Route::post('/finalize', [\App\Http\Controllers\CartController::class, 'finalize']);
    });

    // In-person flow read-only endpoints — open trips for the calendar
    // picker, mall-flagged stores for the store-multiselect.
    Route::prefix('shopping-trips')->group(function () {
        Route::get('/availability', [ShoppingTripsController::class, 'availability']);
        Route::get('/in-person-stores', [ShoppingTripsController::class, 'inPersonStores']);
        Route::get('/categories', [ShoppingTripsController::class, 'categories']);
        Route::post('/book', [\App\Http\Controllers\ShoppingTripBookingController::class, 'store']);
    });

    // In-person hourly reservations (customer): open hours, reserve + pay the first hour, read it back.
    Route::prefix('in-person')->group(function () {
        Route::get('/availability', [\App\Http\Controllers\InPersonReservationController::class, 'availability']);
        Route::post('/reservations', [\App\Http\Controllers\InPersonReservationController::class, 'store']);
        Route::get('/reservations', [\App\Http\Controllers\InPersonReservationController::class, 'index']);
        Route::get('/reservations/{number}', [\App\Http\Controllers\InPersonReservationController::class, 'show']);
    });

    Route::prefix('orders')->group(function () {
        Route::get('/', [OrderController::class, 'index']);
        Route::post('/', [OrderController::class, 'create']);
        Route::get('/unpaid', [OrderController::class, 'unpaidWithQuotes']);
        Route::get('/{order}', [OrderController::class, 'show']);
        Route::put('/{order}', [OrderController::class, 'update']);
        Route::delete('/{order}', [OrderController::class, 'destroy']);

        Route::get('/{order}/box-photos', [AdminBoxPhotoController::class, 'customer'])->whereNumber('order'); // what went into their boxes

        Route::put('/{order}/complete', [OrderController::class, 'complete']);
        Route::put('/{order}/reopen', [OrderController::class, 'reopen']);
        
        Route::get('/{order}/tracking', [OrderController::class, 'tracking']);
        Route::get('/{order}/quote', [OrderController::class, 'viewQuote']);
        Route::post('/{order}/pay-quote', [OrderController::class, 'payQuote']);
        
        Route::post('/{order}/items', [OrderItemController::class, 'store']);
        Route::put('/{order}/items/{item}', [OrderItemController::class, 'update']);
        Route::delete('/{order}/items/{item}', [OrderItemController::class, 'destroy']);
        Route::get('/{order}/items/{item}/proof', [OrderItemController::class, 'viewProof']);

        // Order-level proof of purchase (multiple files for the whole order)
        Route::post('/{order}/proofs', [OrderController::class, 'uploadProofs']);
        Route::delete('/{order}/proofs/{index}', [OrderController::class, 'deleteProof'])->where('index', '[0-9]+');
    });
    
    /*
    |--------------------------------------------------------------------------
    | Authenticated Admin Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware('admin')->prefix('admin')->group(function () {

        // Order-status outbox: cursor feed of every status transition
        // (consumed by Jarvis's CRM sync — see OrderStatusEventController).
        Route::get('/order-events', [\App\Http\Controllers\OrderStatusEventController::class, 'index']);

        // Stripe account migration: re-point users.stripe_id old→new
        // (see StripeRelinkController; dormant unless called).
        Route::post('/stripe/relink', [\App\Http\Controllers\StripeRelinkController::class, 'relink']);

        // AI search usage analytics dashboard
        // Boxly Shopper (customer Chrome extension) adoption
        Route::get('/shopper-extension/stats', [\App\Http\Controllers\ShopperExtensionController::class, 'stats']);

        Route::get('/ai-search/stats', [\App\Http\Controllers\SearchEventController::class, 'stats']);
        Route::get('/ai-search/queries', [\App\Http\Controllers\SearchEventController::class, 'queries']);
        Route::get('/ai-search/events', [\App\Http\Controllers\SearchEventController::class, 'events']);
        Route::get('/ai-search/conversations', [\App\Http\Controllers\SearchEventController::class, 'conversations']);
        Route::get('/ai-search/funnel', [\App\Http\Controllers\SearchEventController::class, 'funnel']);
        Route::get('/ai-search/export', [\App\Http\Controllers\SearchEventController::class, 'export']);
        Route::get('/ai-search/thread/{conversation}', [\App\Http\Controllers\SearchEventController::class, 'thread'])->withTrashed();

        Route::get('/telemetry', [\App\Http\Controllers\AdminTelemetryController::class, 'index']); // the Telemetry page
        Route::post('/meta/ingest', [\App\Http\Controllers\AdminMetaAdsController::class, 'ingest']); // Suite's Meta feeds (boxly-meta-sync)
        Route::get('/dashboard', [UnifiedAdminDashboardController::class, 'index']);
        Route::get('/dashboard/time-series', [UnifiedAdminDashboardController::class, 'timeSeries']);
        Route::get('/dashboard/v3/overview', [UnifiedAdminDashboardController::class, 'v3Overview']);
        Route::get('/dashboard/v3/week', [UnifiedAdminDashboardController::class, 'v3Week']);
        Route::get('/dashboard/v3/revenue-series', [UnifiedAdminDashboardController::class, 'v3RevenueSeries']);
        Route::get('/dashboard/v3/geographic', [UnifiedAdminDashboardController::class, 'v3Geographic']);
        Route::post('/dashboard/manual-metrics', [UnifiedAdminDashboardController::class, 'updateManualMetrics']);
        Route::get('/dashboard/manual-metrics', [UnifiedAdminDashboardController::class, 'getManualMetrics']);
        Route::delete('/admin/dashboard/manual-metrics', [UnifiedAdminDashboardController::class, 'deleteManualMetrics']);

        // Weekly Operations Board — warehouse source of truth
        Route::get('/operations-board', [OperationsBoardController::class, 'index']);
        Route::get('/operations-board/warehouse-list', [OperationsBoardController::class, 'warehouseList']);

        Route::prefix('purchase-requests')->group(function () {
            Route::get('/', [AdminPurchaseRequestController::class, 'index']);
            Route::post('/', [AdminPurchaseRequestController::class, 'store']);

            Route::delete('/bulk', [AdminPurchaseRequestController::class, 'bulkDestroy']);
            Route::put('/bulk-status', [AdminPurchaseRequestController::class, 'bulkUpdateStatus']);
            Route::post('/merge', [AdminPurchaseRequestController::class, 'mergePurchaseRequests']);
            Route::get('/{purchaseRequest}', [AdminPurchaseRequestController::class, 'show']);

            Route::put('/{purchaseRequest}', [AdminPurchaseRequestController::class, 'update']);
            Route::delete('/{purchaseRequest}', [AdminPurchaseRequestController::class, 'destroy']);

            Route::post('/{purchaseRequest}/quote', [AdminPurchaseRequestController::class, 'createQuote']);
            Route::post('/{purchaseRequest}/mark-purchased', [AdminPurchaseRequestController::class, 'markAsPurchased']);
            Route::put('/{purchaseRequest}/reject', [AdminPurchaseRequestController::class, 'reject']);

            // Per-item stock verification — Velonie marks each line available/unavailable
            // before quoting a store-source PR. Available items get billed via Stripe;
            // unavailable items stay visible on the PR but are excluded from the invoice.
            Route::put('/{purchaseRequest}/items/{item}/stock-status', [AdminPurchaseRequestController::class, 'updateItemStockStatus']);

            // Per-item cost breakdown — Velonie enters tax + shipping + commission %
            // (in USD, what the source store actually charged her at checkout).
            // Marking via this endpoint also flips the item to "available".
            Route::put('/{purchaseRequest}/items/{item}/cost-breakdown', [AdminPurchaseRequestController::class, 'updateItemCostBreakdown']);

            // Unified per-item edit (price, quantity, stock_status, notes),
            // add, and delete — the redesigned detail page uses these
            // instead of the older stock-status / cost-breakdown endpoints
            // above. All three are gated up through `paid` so admins can
            // adjust the line-up if the customer substitutes after payment;
            // once `purchased` the items have become an Order and are locked.
            Route::post('/{purchaseRequest}/items', [AdminPurchaseRequestController::class, 'addItem']);
            Route::put('/{purchaseRequest}/items/{item}', [AdminPurchaseRequestController::class, 'updateItem']);
            Route::delete('/{purchaseRequest}/items/{item}', [AdminPurchaseRequestController::class, 'deleteItem']);
        });

        // In-person shopping trip schedule — admin CRUD that powers the
        // customer-facing date picker on /shop/in-person.
        Route::prefix('shopping-trips')->group(function () {
            Route::get('/', [AdminShoppingTripsController::class, 'index']);
            Route::post('/', [AdminShoppingTripsController::class, 'store']);
            Route::get('/{shoppingTrip}', [AdminShoppingTripsController::class, 'show']);
            Route::put('/{shoppingTrip}', [AdminShoppingTripsController::class, 'update']);
            Route::delete('/{shoppingTrip}', [AdminShoppingTripsController::class, 'destroy']);
        });

        // In-person hourly reservations: the team publishes open hours, sees who booked, cancels/completes.
        Route::prefix('in-person')->group(function () {
            Route::get('/slots', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'slots']);
            Route::put('/slots', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'updateSlots']);
            Route::post('/slots/copy-week', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'copyWeek']);
            Route::get('/reservations', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'reservations']);
            Route::get('/reservations/pending-refunds', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'pendingRefunds']);
            Route::post('/reservations/{id}/mark-refunded', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'markRefunded'])->whereNumber('id');
            Route::post('/reservations/{id}/waive-refund', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'waiveRefund'])->whereNumber('id');
            Route::post('/reservations/{id}/cancel', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'cancel'])->whereNumber('id');
            Route::post('/reservations/{id}/complete', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'complete'])->whereNumber('id');
            Route::get('/reservations/{id}', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'reservation'])->whereNumber('id');
            Route::post('/reservations/{id}/final-invoice', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'finalInvoice'])->whereNumber('id');
            Route::post('/reservations/{id}/retry-final-invoice', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'retryFinalInvoice'])->whereNumber('id');
        });

        Route::prefix('management')->group(function () {
            Route::post('/orders', [AdminOrderManagementController::class, 'createOrder']);
            Route::put('/orders/{order}', [AdminOrderManagementController::class, 'updateOrder']);
            Route::delete('/orders/{order}', [AdminOrderManagementController::class, 'deleteOrder']);
            
            Route::post('/orders/{order}/items', [AdminOrderManagementController::class, 'addItem']);
            Route::put('/orders/{order}/items/{item}', [AdminOrderManagementController::class, 'updateItem']);
            Route::delete('/orders/{order}/items/{item}', [AdminOrderManagementController::class, 'deleteItem']);
        });
        
        Route::prefix('orders')->group(function () {
            Route::get('/', [AdminOrderController::class, 'index']);
            Route::get('/export', [AdminOrderController::class, 'export']);
            Route::get('/ready-to-process', [AdminOrderController::class, 'readyToProcess']);
            Route::get('/ready-to-ship', [AdminOrderController::class, 'readyToShip']);
            Route::get('/ready-for-quote', [AdminQuoteController::class, 'ordersReadyForQuote']);

            Route::delete('/bulk', [AdminOrderController::class, 'bulkDestroy']);
            Route::post('/merge', [AdminOrderController::class, 'mergeOrders']);

            Route::get('/{order}', [AdminOrderController::class, 'show']);
            Route::put('/{order}/status', [AdminOrderController::class, 'updateStatus']);
            Route::delete('/{order}', [AdminOrderController::class, 'destroy']);
            
            Route::put('/{order}/process', [AdminQuoteController::class, 'markAsProcessing']);
            Route::post('/{order}/prepare-quote', [AdminQuoteController::class, 'prepareQuote']);
            
            Route::post('/{order}/send-invoice', [AdminQuoteController::class, 'sendInvoice']);
            Route::post('/{order}/send-quote', [AdminQuoteController::class, 'sendInvoice']);
            Route::post('/{order}/resend-invoice', [AdminQuoteController::class, 'resendInvoice']);
            Route::post('/{order}/resend-quote', [AdminQuoteController::class, 'resendInvoice']);
            Route::post('/{order}/cancel-invoice', [AdminQuoteController::class, 'cancelInvoice']);
            Route::post('/{order}/cancel-quote', [AdminQuoteController::class, 'cancelInvoice']);

            Route::post('/{order}/consolidate', [AdminOrderController::class, 'consolidateOrder']);
            Route::post('/{order}/cancel-consolidation', [AdminOrderController::class, 'cancelConsolidation']);
            Route::post('/{order}/proofs', [AdminOrderController::class, 'uploadProofs']);
            Route::delete('/{order}/proofs/{index}', [AdminOrderController::class, 'deleteProof'])->where('index', '[0-9]+');
            // Operations Board reschedule — set/clear ship date on a consolidated order
            Route::post('/{order}/ship-date', [OperationsBoardController::class, 'updateShipDate']);
            Route::post('/{order}/mark-consolidation-paid', [AdminOrderController::class, 'markConsolidationPaid']);
            Route::post('/{order}/ship', [AdminOrderController::class, 'shipOrder']);
            Route::get('/{order}/gia', [AdminOrderController::class, 'viewGia']);
            Route::post('/{order}/arrival-image', [AdminOrderController::class, 'uploadArrivalImage']);
            Route::post('/{order}/split', [AdminOrderController::class, 'splitOrder']);

            Route::put('/{order}/items/mark-all-arrived', [AdminOrderItemController::class, 'markAllArrived']);
            Route::put('/{order}/items/{item}/arrived', [AdminOrderItemController::class, 'markArrived']);
        });
        
        Route::prefix('packages')->group(function () {
            Route::get('/', [AdminOrderItemController::class, 'index']);
            Route::get('/pending', [AdminOrderItemController::class, 'pending']);
            Route::get('/missing-weight', [AdminOrderItemController::class, 'missingWeight']);
            Route::get('/expected-today', [AdminOrderItemController::class, 'expectedToday']);
            Route::get('/overdue', [AdminOrderItemController::class, 'overdue']);
            Route::get('/arriving-soon', [AdminOrderItemController::class, 'arrivingSoon']);
            
            Route::get('/{item}', [AdminOrderItemController::class, 'show']);
            Route::put('/{item}', [AdminOrderItemController::class, 'update']);
            Route::get('/{item}/proof', [AdminOrderItemController::class, 'viewProof']);
        });
        
        Route::prefix('customers')->group(function () {
            Route::get('/', [AdminCustomerController::class, 'index']);
            Route::get('/export', [AdminCustomerController::class, 'export']);
            Route::post('/', [AdminCustomerController::class, 'store']);
            Route::get('/{customer}', [AdminCustomerController::class, 'show']);
            Route::put('/{customer}', [AdminCustomerController::class, 'update']);
            Route::get('/{customer}/orders', [AdminCustomerController::class, 'orders']);
            Route::get('/{customer}/collecting-orders', [AdminCustomerController::class, 'collectingOrders']);
        });

        // Box prep in one shot (2026-12-08): one idempotent call per customer — order choice, arrived, boxes, invoice (AdminBoxPrepController)
        Route::post('/box-prep/bill', [\App\Http\Controllers\AdminBoxPrepController::class, 'bill']);
        Route::post('/customers/match', [\App\Http\Controllers\AdminCustomerMatchController::class, 'match']);
        Route::post('/customers/match-many', [\App\Http\Controllers\AdminCustomerMatchController::class, 'matchMany']); // ≤25 people in one call (Suite box prep)

        Route::prefix('expenses')->group(function () {
            Route::get('/', [AdminBusinessExpenseController::class, 'index']);
            Route::post('/', [AdminBusinessExpenseController::class, 'store']);
            Route::get('/categories', [AdminBusinessExpenseController::class, 'categories']);
            Route::post('/bulk-import', [AdminBusinessExpenseController::class, 'bulkImport']);
            Route::get('/{expense}', [AdminBusinessExpenseController::class, 'show']);
            Route::put('/{expense}', [AdminBusinessExpenseController::class, 'update']);
            Route::delete('/{expense}', [AdminBusinessExpenseController::class, 'destroy']);
        });

        Route::prefix('war-chest')->group(function () {
            Route::get('/', [AdminWarChestController::class, 'index']);
            Route::post('/', [AdminWarChestController::class, 'store']);
            Route::get('/{account}', [AdminWarChestController::class, 'show']);
            Route::put('/{account}', [AdminWarChestController::class, 'update']);
            Route::delete('/{account}', [AdminWarChestController::class, 'destroy']);
            Route::get('/{account}/transactions', [AdminWarChestController::class, 'transactions']);
            Route::post('/{account}/transactions', [AdminWarChestController::class, 'storeTransaction']);
            Route::delete('/{account}/transactions/{transaction}', [AdminWarChestController::class, 'destroyTransaction']);
        });

        Route::prefix('boxes')->group(function () {
            Route::get('/', [AdminOrderBoxController::class, 'index']);
            Route::get('/{box}', [AdminOrderBoxController::class, 'show']);
            Route::put('/{box}', [AdminOrderBoxController::class, 'update']);
        });

        // Team emails: plain text to Boxly staff only (AdminTeamEmailController)
        Route::get('/team-email/staff', [\App\Http\Controllers\Admin\AdminTeamEmailController::class, 'index']);
        Route::post('/team-email', [\App\Http\Controllers\Admin\AdminTeamEmailController::class, 'send'])->middleware('throttle:30,60,team-email');

        // Sanctum personal access tokens — for CLI / service auth
        Route::get('/users/{user}/cli-tokens',           [AdminTokenController::class, 'index']);
        Route::post('/users/{user}/cli-tokens',          [AdminTokenController::class, 'store']);
        Route::delete('/users/{user}/cli-tokens/{tokenId}', [AdminTokenController::class, 'destroy']);

        Route::prefix('affiliates')->group(function () {
            Route::get('/', [AdminAffiliateController::class, 'index']);
            Route::post('/', [AdminAffiliateController::class, 'store']);
            Route::get('/{affiliate}', [AdminAffiliateController::class, 'show']);
            Route::put('/{affiliate}', [AdminAffiliateController::class, 'update']);
            Route::delete('/{affiliate}', [AdminAffiliateController::class, 'destroy']);
            Route::get('/{affiliate}/conversions', [AdminAffiliateController::class, 'conversions']);
            Route::get('/{affiliate}/payouts', [AdminAffiliateController::class, 'payouts']);
            Route::post('/{affiliate}/record-payout', [AdminAffiliateController::class, 'recordPayout']);
        });

        // In-person shopping — stores the team can visit at Las Americas
        Route::prefix('stores')->group(function () {
            Route::get('/', [AdminStoreController::class, 'index']);
            Route::post('/', [AdminStoreController::class, 'store']);
            Route::get('/{store}', [AdminStoreController::class, 'show']);
            Route::put('/{store}', [AdminStoreController::class, 'update']);
            Route::delete('/{store}', [AdminStoreController::class, 'destroy']);
            Route::post('/{store}/logo', [AdminStoreController::class, 'uploadLogo']);
        });

        // Label scans — packages arrived at the warehouse, read off label photos.
        // Mirrored under /employee so the warehouse can upload them.
        Route::prefix('label-scans')->group(function () {
            Route::get('/', [AdminLabelScanController::class, 'index']);
            Route::get('/stats', [AdminLabelScanController::class, 'stats']);
            Route::get('/customers', [AdminLabelScanController::class, 'customers']); // name, city, id: searched on the phone
            Route::get('/to-ask', [AdminLabelScanController::class, 'toAsk']); // nobody has said whose they are
            Route::post('/rematch', [AdminLabelScanController::class, 'rematch']);
            Route::post('/', [AdminLabelScanController::class, 'store']);
            Route::post('/photo', [AdminLabelScanController::class, 'photo']); // the photo after the reading (weak signal)
            Route::put('/{labelScan}', [AdminLabelScanController::class, 'update']);
            Route::post('/match-text', [AdminLabelScanController::class, 'matchText']);
            Route::post('/reader-model', [AdminLabelScanController::class, 'storeReaderModel']);
            Route::get('/reader-model/{name}', [AdminLabelScanController::class, 'readerModel']);
            Route::post('/{labelScan}/candidates', [AdminLabelScanController::class, 'candidates']);
            Route::delete('/{labelScan}', [AdminLabelScanController::class, 'destroy']);
        });

        // PO box check ("Cuadre del buzón") — what the PO box announced and charged against what San Diego scanned. Mirrored under /employee.
        Route::prefix('mailbox-check')->group(function () {
            Route::get('/', [AdminMailboxCheckController::class, 'index']);
            Route::get('/flags', [AdminMailboxCheckController::class, 'flags']);
            Route::post('/pickups', [AdminMailboxCheckController::class, 'storePickup']);
            Route::put('/pickups/{pickup}', [AdminMailboxCheckController::class, 'updatePickup']);
            Route::delete('/pickups/{pickup}', [AdminMailboxCheckController::class, 'destroyPickup']);
            Route::post('/resolutions', [AdminMailboxCheckController::class, 'storeResolution']);
            Route::delete('/resolutions/{resolution}', [AdminMailboxCheckController::class, 'destroyResolution']);
            Route::post('/import', [AdminMailboxCheckController::class, 'import']);
            Route::get('/visits/current', [AdminMailboxCheckController::class, 'visit']); // the guided pickup
            Route::post('/visits', [AdminMailboxCheckController::class, 'startVisit']);
            Route::patch('/visits/{visit}', [AdminMailboxCheckController::class, 'stepVisit']);
            Route::post('/visits/{visit}/finish', [AdminMailboxCheckController::class, 'finishVisit']);
            Route::get('/{key}', [AdminMailboxCheckController::class, 'show'])->where('key', 'open|[sp][0-9]+');
        });

        // Box content photos ("Fotos de la caja") — what went into each box of an order. Mirrored under /employee.
        Route::get('/box-photos/day', [AdminBoxPhotoController::class, 'day']);
        Route::get('/box-photos/orders', [AdminBoxPhotoController::class, 'search']);
        Route::patch('/box-photos/{photo}', [AdminBoxPhotoController::class, 'update'])->whereNumber('photo');
        Route::delete('/box-photos/{photo}', [AdminBoxPhotoController::class, 'destroy'])->whereNumber('photo');
        Route::post('/box-photos/{photo}/restore', [AdminBoxPhotoController::class, 'restore'])->whereNumber('photo');
        Route::get('/orders/{order}/box-photos', [AdminBoxPhotoController::class, 'show'])->whereNumber('order');
        Route::post('/orders/{order}/box-photos', [AdminBoxPhotoController::class, 'store'])->whereNumber('order');
        Route::post('/orders/{order}/box-photos/confirm', [AdminBoxPhotoController::class, 'confirm'])->whereNumber('order');
        Route::patch('/orders/{order}/box-photos/settings', [AdminBoxPhotoController::class, 'settings'])->whereNumber('order');
        Route::post('/orders/{order}/box-photos/holds', [AdminBoxPhotoController::class, 'hold'])->whereNumber('order');
        Route::patch('/box-photos/holds/{hold}', [AdminBoxPhotoController::class, 'resolveHold'])->whereNumber('hold'); // admins only: a person decides

        // Drop-off receipts — proof we received something handed over in person.
        // Mirrored under /employee below so Mau can create them at the warehouse.
        Route::prefix('drop-off-receipts')->group(function () {
            Route::get('/', [AdminDropOffReceiptController::class, 'index']);
            Route::post('/', [AdminDropOffReceiptController::class, 'store']);
            Route::get('/{dropOffReceipt}', [AdminDropOffReceiptController::class, 'show']);
            Route::put('/{dropOffReceipt}', [AdminDropOffReceiptController::class, 'update']);
            Route::delete('/{dropOffReceipt}', [AdminDropOffReceiptController::class, 'destroy']);
            Route::post('/{dropOffReceipt}/images', [AdminDropOffReceiptController::class, 'uploadImages']);
            Route::delete('/{dropOffReceipt}/images', [AdminDropOffReceiptController::class, 'deleteImage']);
            Route::post('/{dropOffReceipt}/send-email', [AdminDropOffReceiptController::class, 'sendEmail']);
        });

        // In-person shopping — category taxonomy for the store picker
        Route::prefix('categories')->group(function () {
            Route::get('/', [AdminCategoryController::class, 'index']);
            Route::post('/', [AdminCategoryController::class, 'store']);
            Route::get('/{category}', [AdminCategoryController::class, 'show']);
            Route::put('/{category}', [AdminCategoryController::class, 'update']);
            Route::delete('/{category}', [AdminCategoryController::class, 'destroy']);
        });

        // Knowledge wiki for the AI assistant (business Q&A)
        Route::prefix('knowledge')->group(function () {
            Route::get('/', [AdminKnowledgeController::class, 'index']);
            Route::post('/', [AdminKnowledgeController::class, 'store']);
            Route::get('/{knowledge}', [AdminKnowledgeController::class, 'show']);
            Route::put('/{knowledge}', [AdminKnowledgeController::class, 'update']);
            Route::delete('/{knowledge}', [AdminKnowledgeController::class, 'destroy']);
        });

        // Starter prompt cards shown on the shopping assistant empty state
        Route::prefix('starter-prompts')->group(function () {
            Route::get('/', [AdminStarterPromptController::class, 'index']);
            Route::post('/', [AdminStarterPromptController::class, 'store']);
            Route::get('/{starterPrompt}', [AdminStarterPromptController::class, 'show']);
            Route::put('/{starterPrompt}', [AdminStarterPromptController::class, 'update']);
            Route::delete('/{starterPrompt}', [AdminStarterPromptController::class, 'destroy']);
            Route::post('/{starterPrompt}/image', [AdminStarterPromptController::class, 'uploadImage']);
        });

        Route::prefix('campaigns')->group(function () {
            Route::get('/', [AdminCampaignController::class, 'index']);
            Route::post('/', [AdminCampaignController::class, 'store']);
            Route::get('/preview-audience', [AdminCampaignController::class, 'previewAudience']);
            Route::get('/calendar', [AdminCampaignController::class, 'calendar']);
            Route::get('/{campaign}', [AdminCampaignController::class, 'show']);
            Route::put('/{campaign}', [AdminCampaignController::class, 'update']);
            Route::delete('/{campaign}', [AdminCampaignController::class, 'destroy']);
            Route::post('/{campaign}/start', [AdminCampaignController::class, 'start']);
            Route::post('/{campaign}/pause', [AdminCampaignController::class, 'pause']);
            Route::post('/{campaign}/resume', [AdminCampaignController::class, 'resume']);
            Route::post('/{campaign}/cancel', [AdminCampaignController::class, 'cancel']);
            Route::get('/{campaign}/recipients', [AdminCampaignController::class, 'recipients']);
            Route::get('/{campaign}/preview-recipients', [AdminCampaignController::class, 'previewRecipients']);
        });

    });

    /*
    |--------------------------------------------------------------------------
    | Employee Routes (Mauricio — warehouse operations)
    |--------------------------------------------------------------------------
    */
    Route::middleware('employee')->prefix('employee')->group(function () {
        Route::get('/orders', [EmployeeOrderController::class, 'index']);
        Route::get('/orders/{order}', [EmployeeOrderController::class, 'show']);
        Route::post('/orders/{order}/arrival-images', [EmployeeOrderController::class, 'uploadArrivalImages']);

        // The customer map (counts only, no money) — the operator's full-screen map page.
        Route::get('/map', [UnifiedAdminDashboardController::class, 'operatorGeographic']);

        // Label scans — packages arrived at the warehouse, read off label photos. Same controller as /admin/label-scans.
        Route::prefix('label-scans')->group(function () {
            Route::get('/', [AdminLabelScanController::class, 'index']);
            Route::get('/stats', [AdminLabelScanController::class, 'stats']);
            Route::get('/customers', [AdminLabelScanController::class, 'customers']); // name, city, id: searched on the phone
            Route::get('/to-ask', [AdminLabelScanController::class, 'toAsk']); // nobody has said whose they are
            Route::post('/', [AdminLabelScanController::class, 'store']);
            Route::post('/photo', [AdminLabelScanController::class, 'photo']); // the photo after the reading (weak signal)
            Route::put('/{labelScan}', [AdminLabelScanController::class, 'update']);
            Route::post('/match-text', [AdminLabelScanController::class, 'matchText']);
            Route::get('/reader-model/{name}', [AdminLabelScanController::class, 'readerModel']);
            Route::post('/{labelScan}/candidates', [AdminLabelScanController::class, 'candidates']);
            Route::delete('/{labelScan}', [AdminLabelScanController::class, 'destroy']);
        });

        // PO box check ("Cuadre del buzón") — what the PO box announced and charged against what San Diego scanned. Same controller as /admin/mailbox-check.
        Route::prefix('mailbox-check')->group(function () {
            Route::get('/', [AdminMailboxCheckController::class, 'index']);
            Route::get('/flags', [AdminMailboxCheckController::class, 'flags']);
            Route::get('/overview', [AdminMailboxCheckController::class, 'overview']); // San Diego in one look, without amounts
            Route::post('/pickups', [AdminMailboxCheckController::class, 'storePickup']);
            Route::put('/pickups/{pickup}', [AdminMailboxCheckController::class, 'updatePickup']);
            Route::delete('/pickups/{pickup}', [AdminMailboxCheckController::class, 'destroyPickup']);
            Route::post('/resolutions', [AdminMailboxCheckController::class, 'storeResolution']);
            Route::delete('/resolutions/{resolution}', [AdminMailboxCheckController::class, 'destroyResolution']);
            Route::get('/visits/current', [AdminMailboxCheckController::class, 'visit']); // the guided pickup
            Route::post('/visits', [AdminMailboxCheckController::class, 'startVisit']);
            Route::patch('/visits/{visit}', [AdminMailboxCheckController::class, 'stepVisit']);
            Route::post('/visits/{visit}/finish', [AdminMailboxCheckController::class, 'finishVisit']);
            Route::get('/{key}', [AdminMailboxCheckController::class, 'show'])->where('key', 'open|[sp][0-9]+');
        });

        // Box content photos ("Fotos de la caja") — what went into each box of an order. Same controller as /admin.
        Route::get('/box-photos/day', [AdminBoxPhotoController::class, 'day']);
        Route::get('/box-photos/orders', [AdminBoxPhotoController::class, 'search']);
        Route::patch('/box-photos/{photo}', [AdminBoxPhotoController::class, 'update'])->whereNumber('photo');
        Route::delete('/box-photos/{photo}', [AdminBoxPhotoController::class, 'destroy'])->whereNumber('photo');
        Route::post('/box-photos/{photo}/restore', [AdminBoxPhotoController::class, 'restore'])->whereNumber('photo');
        Route::get('/orders/{order}/box-photos', [AdminBoxPhotoController::class, 'show'])->whereNumber('order');
        Route::post('/orders/{order}/box-photos', [AdminBoxPhotoController::class, 'store'])->whereNumber('order');
        Route::post('/orders/{order}/box-photos/confirm', [AdminBoxPhotoController::class, 'confirm'])->whereNumber('order');
        Route::patch('/orders/{order}/box-photos/settings', [AdminBoxPhotoController::class, 'settings'])->whereNumber('order');
        Route::post('/orders/{order}/box-photos/holds', [AdminBoxPhotoController::class, 'hold'])->whereNumber('order');

        // Drop-off receipts — same controller as /admin/drop-off-receipts.
        Route::prefix('drop-off-receipts')->group(function () {
            Route::get('/', [AdminDropOffReceiptController::class, 'index']);
            Route::post('/', [AdminDropOffReceiptController::class, 'store']);
            Route::get('/{dropOffReceipt}', [AdminDropOffReceiptController::class, 'show']);
            Route::put('/{dropOffReceipt}', [AdminDropOffReceiptController::class, 'update']);
            Route::delete('/{dropOffReceipt}', [AdminDropOffReceiptController::class, 'destroy']);
            Route::post('/{dropOffReceipt}/images', [AdminDropOffReceiptController::class, 'uploadImages']);
            Route::delete('/{dropOffReceipt}/images', [AdminDropOffReceiptController::class, 'deleteImage']);
            Route::post('/{dropOffReceipt}/send-email', [AdminDropOffReceiptController::class, 'sendEmail']);
        });

        // Customer lookup for the drop-off form. Read-only; full customer CRUD
        // stays admin-only under /admin/customers (mirrors /shopping/customers).
        Route::get('/customers', [AdminCustomerController::class, 'index']);
    });

    /*
    |--------------------------------------------------------------------------
    | Shopping Team Routes (Velonie — PR fulfillment + in-person store/category mgmt)
    | Mounts the existing admin controllers; gated so admins (full visibility)
    | and shopping employees both pass.
    |--------------------------------------------------------------------------
    */
    Route::middleware('shopping')->prefix('shopping')->group(function () {

        // The shopping manager's dashboard: what needs her now, her numbers, her schedule.
        Route::get('/dashboard', [\App\Http\Controllers\Admin\ShoppingDashboardController::class, 'show']);
        // The same money-free customer map the warehouse operator has.
        Route::get('/map', [UnifiedAdminDashboardController::class, 'operatorGeographic']);

        Route::prefix('purchase-requests')->group(function () {
            Route::get('/', [AdminPurchaseRequestController::class, 'index']);
            Route::post('/', [AdminPurchaseRequestController::class, 'store']);

            // In-person Las Americas visits started by the shopping team.
            // Step 1 of two — creates the PR in awaiting_deposit and returns a
            // $10/store Payment Link to send the customer. Declared before
            // /{purchaseRequest} so "in-person" isn't read as an id.
            Route::get('/in-person/per-store-fee', [AdminPurchaseRequestController::class, 'inPersonPerStoreFee']);
            Route::post('/in-person', [AdminPurchaseRequestController::class, 'storeInPerson']);

            Route::delete('/bulk', [AdminPurchaseRequestController::class, 'bulkDestroy']);
            Route::put('/bulk-status', [AdminPurchaseRequestController::class, 'bulkUpdateStatus']);
            Route::post('/merge', [AdminPurchaseRequestController::class, 'mergePurchaseRequests']);
            Route::get('/{purchaseRequest}', [AdminPurchaseRequestController::class, 'show']);

            Route::put('/{purchaseRequest}', [AdminPurchaseRequestController::class, 'update']);
            Route::delete('/{purchaseRequest}', [AdminPurchaseRequestController::class, 'destroy']);

            Route::post('/{purchaseRequest}/quote', [AdminPurchaseRequestController::class, 'createQuote']);
            Route::post('/{purchaseRequest}/mark-purchased', [AdminPurchaseRequestController::class, 'markAsPurchased']);
            Route::put('/{purchaseRequest}/reject', [AdminPurchaseRequestController::class, 'reject']);

            // Remint the deposit link when the first one got lost.
            Route::post('/{purchaseRequest}/deposit-link', [AdminPurchaseRequestController::class, 'createDepositLink']);

            // Per-item stock verification — Velonie marks each line available/unavailable
            // before quoting a store-source PR. Available items get billed via Stripe;
            // unavailable items stay visible on the PR but are excluded from the invoice.
            Route::put('/{purchaseRequest}/items/{item}/stock-status', [AdminPurchaseRequestController::class, 'updateItemStockStatus']);

            // Per-item cost breakdown — Velonie enters tax + shipping + commission %
            // (in USD, what the source store actually charged her at checkout).
            // Marking via this endpoint also flips the item to "available".
            Route::put('/{purchaseRequest}/items/{item}/cost-breakdown', [AdminPurchaseRequestController::class, 'updateItemCostBreakdown']);

            // Unified per-item edit, add, and delete (redesigned detail page).
            Route::post('/{purchaseRequest}/items', [AdminPurchaseRequestController::class, 'addItem']);
            Route::put('/{purchaseRequest}/items/{item}', [AdminPurchaseRequestController::class, 'updateItem']);
            Route::delete('/{purchaseRequest}/items/{item}', [AdminPurchaseRequestController::class, 'deleteItem']);
        });

        Route::prefix('stores')->group(function () {
            Route::get('/', [AdminStoreController::class, 'index']);
            Route::post('/', [AdminStoreController::class, 'store']);
            Route::get('/{store}', [AdminStoreController::class, 'show']);
            Route::put('/{store}', [AdminStoreController::class, 'update']);
            Route::delete('/{store}', [AdminStoreController::class, 'destroy']);
            Route::post('/{store}/logo', [AdminStoreController::class, 'uploadLogo']);
        });

        Route::prefix('categories')->group(function () {
            Route::get('/', [AdminCategoryController::class, 'index']);
            Route::post('/', [AdminCategoryController::class, 'store']);
            Route::get('/{category}', [AdminCategoryController::class, 'show']);
            Route::put('/{category}', [AdminCategoryController::class, 'update']);
            Route::delete('/{category}', [AdminCategoryController::class, 'destroy']);
        });

        Route::prefix('purchased-products')->group(function () {
            Route::get('/', [AdminPurchasedProductController::class, 'index']);
            Route::post('/', [AdminPurchasedProductController::class, 'store']);
            Route::get('/{purchasedProduct}', [AdminPurchasedProductController::class, 'show']);
            Route::put('/{purchasedProduct}', [AdminPurchasedProductController::class, 'update']);
            Route::delete('/{purchasedProduct}', [AdminPurchasedProductController::class, 'destroy']);
        });

        // In-person shopping trip schedule — the same CRUD as
        // /admin/shopping-trips, mounting the same controller so the admin
        // view and the shopping view can never drift. Full write access is
        // deliberate: Velonie runs the Las Américas visits, so she owns the
        // calendar — opening, editing and closing dates, and reading each
        // trip's confirmed bookings.
        Route::prefix('shopping-trips')->group(function () {
            Route::get('/', [AdminShoppingTripsController::class, 'index']);
            Route::post('/', [AdminShoppingTripsController::class, 'store']);
            Route::get('/{shoppingTrip}', [AdminShoppingTripsController::class, 'show']);
            Route::put('/{shoppingTrip}', [AdminShoppingTripsController::class, 'update']);
            Route::delete('/{shoppingTrip}', [AdminShoppingTripsController::class, 'destroy']);
        });

        // In-person hourly reservations: the team publishes open hours, sees who booked, cancels/completes.
        Route::prefix('in-person')->group(function () {
            Route::get('/slots', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'slots']);
            Route::put('/slots', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'updateSlots']);
            Route::post('/slots/copy-week', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'copyWeek']);
            Route::get('/reservations', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'reservations']);
            Route::get('/reservations/pending-refunds', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'pendingRefunds']);
            Route::post('/reservations/{id}/mark-refunded', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'markRefunded'])->whereNumber('id');
            Route::post('/reservations/{id}/waive-refund', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'waiveRefund'])->whereNumber('id');
            Route::post('/reservations/{id}/cancel', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'cancel'])->whereNumber('id');
            Route::post('/reservations/{id}/complete', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'complete'])->whereNumber('id');
            Route::get('/reservations/{id}', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'reservation'])->whereNumber('id');
            Route::post('/reservations/{id}/final-invoice', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'finalInvoice'])->whereNumber('id');
            Route::post('/reservations/{id}/retry-final-invoice', [\App\Http\Controllers\Admin\AdminInPersonController::class, 'retryFinalInvoice'])->whereNumber('id');
        });

        // Customer lookup — needed by the "create PR for customer" form.
        // Read-only; full customer CRUD remains admin-only under /admin/customers.
        Route::get('/customers', [AdminCustomerController::class, 'index']);

        // AI concierge analytics — same read-only dashboard as /admin/ai-search.
        // The shopping team needs to see what customers are asking for; nothing
        // here writes, so it mounts the identical controller.
        Route::get('/ai-search/stats', [\App\Http\Controllers\SearchEventController::class, 'stats']);
        Route::get('/ai-search/events', [\App\Http\Controllers\SearchEventController::class, 'events']);
        Route::get('/ai-search/export', [\App\Http\Controllers\SearchEventController::class, 'export']);
        Route::get('/ai-search/thread/{conversation}', [\App\Http\Controllers\SearchEventController::class, 'thread'])->withTrashed();

        Route::prefix('campaigns')->group(function () {
            Route::get('/', [AdminCampaignController::class, 'index']);
            Route::post('/', [AdminCampaignController::class, 'store']);
            Route::get('/preview-audience', [AdminCampaignController::class, 'previewAudience']);
            Route::get('/calendar', [AdminCampaignController::class, 'calendar']);
            Route::get('/{campaign}', [AdminCampaignController::class, 'show']);
            Route::put('/{campaign}', [AdminCampaignController::class, 'update']);
            Route::delete('/{campaign}', [AdminCampaignController::class, 'destroy']);
            Route::post('/{campaign}/start', [AdminCampaignController::class, 'start']);
            Route::post('/{campaign}/pause', [AdminCampaignController::class, 'pause']);
            Route::post('/{campaign}/resume', [AdminCampaignController::class, 'resume']);
            Route::post('/{campaign}/cancel', [AdminCampaignController::class, 'cancel']);
            Route::get('/{campaign}/recipients', [AdminCampaignController::class, 'recipients']);
            Route::get('/{campaign}/preview-recipients', [AdminCampaignController::class, 'previewRecipients']);
        });
    });

    // Live Shopping — control plane for a conversation-attached remote
    // shopping session (P1: one store, view-only). Laravel never proxies,
    // terminates or sees video. Ships dark: honest 503 until configured.
    Route::prefix('live-shopping')->group(function () {
        // Throttled explicitly: create is an engine round-trip that claims the
        // customer's one active slot, and ticket mints a short-lived media
        // credential. Neither should be spammable.
        // EACH LIMIT HAS ITS OWN COUNTER (the third parameter): unnamed, Laravel keys every `throttle:N,1` on the user alone,
        // so the chat's status polls and video tickets used up "create"'s 10 a minute — prod 2026-10-14, a shopper's search
        // started 26 s after watching another was refused 429 before it reached the engine.
        Route::post('/sessions', [\App\Http\Controllers\LiveShoppingController::class, 'store'])
            ->middleware('throttle:10,1,live-create');
        // The engine's store catalog: read-only, cached briefly server-side, and
        // the only list the assistant may route a live session to.
        Route::get('/stores', [\App\Http\Controllers\LiveShoppingController::class, 'stores'])
            ->middleware('throttle:60,1,live-stores');
        // The picker opened: pre-open the customer's cart browser for that store (best-effort, always 202).
        Route::post('/preopen', [\App\Http\Controllers\LiveShoppingController::class, 'preopen'])
            ->middleware('throttle:20,1,live-preopen');
        Route::get('/sessions/{session}', [\App\Http\Controllers\LiveShoppingController::class, 'show'])
            ->middleware('throttle:60,1,live-show');
        // POST, not GET: minting a ticket is state-changing and issues a
        // credential, so it must never be cached, prefetched or replayed from a
        // link.
        Route::post('/sessions/{session}/ticket', [\App\Http\Controllers\LiveShoppingController::class, 'ticket'])
            ->middleware('throttle:30,1,live-ticket');
        // C4: pause the agent's store browser and take control / hand it back (cart sessions).
        Route::post('/sessions/{session}/control', [\App\Http\Controllers\LiveShoppingController::class, 'control'])
            ->middleware('throttle:30,1,live-control');
    });

});

Route::fallback(function () {
    return response()->json([
        'success' => false,
        'message' => 'Endpoint not found'
    ], 404);
});

// The chat's size/colour picker reads a product page live through the catalog service's browser (the app calls
// the service directly; this route is the same read for API-side callers). The catalog SEARCH and SerpAPI gallery
// routes (/catalog/search, curate, collection, live-grab, google-shop, amazon, web-search, serp-diag,
// google-product, amazon-product) were removed 2026-09-28: the live store gallery replaced them.
Route::post('/catalog/product-variants', [\App\Http\Controllers\CatalogController::class, 'productVariants'])->middleware('throttle:60,1,catalog-product-variants');
// Variants for a store whose own page we cannot read (New Balance answers every
// server fetch with 403 and exposes no accessibility tree to the browser).
Route::post('/catalog/feed-product', [\App\Http\Controllers\CatalogController::class, 'feedProduct'])->middleware('throttle:60,1,catalog-feed-product');
