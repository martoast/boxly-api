<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Product index upkeep — stages 3 and 4 of app/tasks/product-index.md.
 *
 * ── DISABLED 2026-08-06 — it was burning the SerpAPI plan ──────────────────
 *
 * Measured on the live account with nobody on the site: 45 searches in an hour.
 * The plan is 5,000/month; this alone is ~1,080/day. It ate most of a month's
 * credits in the ~2.5 days since it shipped (dab8334, 2026-08-03).
 *
 * Three compounding faults, all in WarmProductIndex — see api/tasks/todo.md:
 *
 *   1. warmUpstream() runs UNCONDITIONALLY, before the panel is asked whether it
 *      even needs a resolve. Three SerpAPI searches per product are already paid
 *      by the time the panel answers `cached: true`, which the summary then
 *      reports as "already fresh (free)". It was not free. That is why the spend
 *      never showed up in the logs.
 *   2. The warm stage never filters the work list against ProductIndex, so it
 *      re-warms the SAME most-recent purchase-request products every single
 *      hour, forever.
 *   3. The SerpAPI result cache is 30 minutes, so an HOURLY job is guaranteed to
 *      miss on every pass.
 *
 * Re-enable only after 1 and 2 are fixed and the cadence is comfortably longer
 * than the cache TTL. Uncommenting this as-is will exhaust the plan again.
 */
// Schedule::command('boxly:index-warm --limit=25 --max-age=6')
//     ->hourly()
//     ->withoutOverlapping()
//     ->runInBackground();

/*
 * ONE PHP BOOT A MINUTE (Alex 2026-11-30: "we need to be efficient with the api and workers and things scheduled"). The
 * per-minute jobs run INSIDE schedule:run (Schedule::call + Artisan::call), not as a new `php artisan` process each:
 * before, every minute booted PHP four times (the campaigns loop, schedule:run, and these two as subprocesses), ~5,800
 * boots a day on the 1 vCPU box that kept restarting. The supervisor loop now runs only schedule:run (supervisord.conf).
 * A job's own output goes to stdout = the app log (schedule:run's output is piped there).
 */
$inProcess = function (string $command): Closure {
    return function () use ($command) {
        Artisan::call($command);
        $out = trim(Artisan::output());
        if ($out !== '') {
            echo $out . PHP_EOL;
        }
    };
};

/*
 * Live Shopping upkeep — skipped without even starting when the feature is off (the commands are no-ops then anyway).
 * reconcile — releases the one-active-session slot for sessions past the engine's deadline.
 * drain — dispatches processing for durable inbox receipts whose job never ran.
 */
$liveShoppingOn = fn () => app(\App\Services\LiveShoppingEngine::class)->enabled();
Schedule::call($inProcess('boxly:live-shopping-reconcile'))->name('boxly:live-shopping-reconcile')->everyMinute()->withoutOverlapping()->when($liveShoppingOn);
Schedule::call($inProcess('boxly:live-shopping-drain'))->name('boxly:live-shopping-drain')->everyMinute()->withoutOverlapping()->when($liveShoppingOn);

/*
 * AI search health (Alex 2026-11-09): every 6 hours one message to the live assistant; an email to services.assistant_health.email
 * when it does not answer, and once when it answers again.
 */
Schedule::command('boxly:assistant-health')->everySixHours()->withoutOverlapping();

// Draft email campaigns with a scheduled time start sending then (2026-11-17). SINGLE RUNNER: only here (the supervisor loop no
// longer runs it beside schedule:run — two runners could start one draft twice), and withoutOverlapping keeps a slow minute
// from starting it again. Its "[campaigns-scheduled] started …" lines still reach the app log.
Schedule::call($inProcess('boxly:campaigns-scheduled'))->name('boxly:campaigns-scheduled')->everyMinute()->withoutOverlapping();

// The admin Telemetry page's figures, rebuilt every 10 minutes so the page reads them at once (Alex 2026-12-22: "takes forever to
// load"; a build takes ~8 s)
Schedule::call(fn () => \App\Http\Controllers\AdminTelemetryController::refresh())->name('boxly:telemetry-cache')->everyTenMinutes()->withoutOverlapping();

// PO box check (Alex 2026-12-28): an email when a pickup is missing packages or its receipt, or the PO box's notices or receipts stop.
// Once each (table mailbox_alerts); its very first run only remembers what is already there.
Schedule::call($inProcess('boxly:mailbox-alerts'))->name('boxly:mailbox-alerts')->everyTenMinutes()->withoutOverlapping();

// A box marked "puede que no se pueda enviar" (Alex 2026-12-29): one mail to the team, within a minute, tried again when it fails
Schedule::call($inProcess('boxly:box-hold-mails'))->name('boxly:box-hold-mails')->everyMinute()->withoutOverlapping()->when(fn () => \App\Console\Commands\BoxHoldMailsCommand::waiting());

// Customers are not getting the WhatsApp about their finished boxes (Alex 2026-12-29): one mail per stop, one when it works again. Only while
// box_photos.messages_on
Schedule::call($inProcess('boxly:box-photo-alarm'))->name('boxly:box-photo-alarm')->everyTenMinutes()->withoutOverlapping();

// Box photos whose JPEG could not be made or stored: made again from the original (the customer never gets the original)
Schedule::call($inProcess('boxly:box-photo-copies'))->name('boxly:box-photo-copies')->everyTenMinutes()->withoutOverlapping()->when(fn () => \App\Console\Commands\BoxPhotoCopiesCommand::waiting());
