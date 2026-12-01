<?php

namespace Tests\Feature;

use App\Models\EmailCampaign;
use App\Models\User;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Tests\LiveShoppingTestCase;

/**
 * ONE PHP BOOT A MINUTE (2026-11-30): the per-minute jobs run INSIDE schedule:run, not as `php artisan` subprocesses, and
 * the supervisor loop runs only schedule:run. Before: four boots a minute on the 1 vCPU box that kept restarting.
 */
class SchedulerTest extends LiveShoppingTestCase
{
    private const PER_MINUTE = ['boxly:campaigns-scheduled', 'boxly:live-shopping-reconcile', 'boxly:live-shopping-drain'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['database/migrations/2026_03_03_000000_create_email_campaigns_tables.php', 'database/migrations/2026_11_17_000000_add_scheduled_at_to_email_campaigns.php'] as $path) {
            $this->artisan('migrate', ['--path' => $path, '--force' => true]);
        }
        Queue::fake();
    }

    private function event(string $name): ?Event
    {
        return collect(app(Schedule::class)->events())->first(fn (Event $e) => $e->description === $name);
    }

    public function test_the_per_minute_jobs_run_in_process_once_a_minute_without_overlapping(): void
    {
        foreach (self::PER_MINUTE as $name) {
            $e = $this->event($name);
            $this->assertNotNull($e, "$name is scheduled");
            $this->assertInstanceOf(CallbackEvent::class, $e, "$name runs inside schedule:run (no new PHP process)");
            $this->assertSame('* * * * *', $e->expression, "$name every minute");
            $this->assertTrue($e->withoutOverlapping, "$name never runs twice at once");
        }
        // nothing per minute is still started as its own `php artisan …` process
        $spawned = collect(app(Schedule::class)->events())->filter(fn (Event $e) => ! $e instanceof CallbackEvent && $e->expression === '* * * * *');
        $this->assertCount(0, $spawned, 'no per-minute subprocess left: ' . $spawned->pluck('command')->implode(', '));
    }

    public function test_the_supervisor_loop_runs_only_schedule_run(): void
    {
        $conf = file_get_contents(base_path('supervisord.conf'));
        preg_match('/\[program:scheduler\].*?^command=(.*)$/ms', $conf, $m);
        $this->assertNotEmpty($m, 'the scheduler program exists');
        $this->assertStringContainsString('artisan schedule:run', $m[1]);
        $this->assertStringNotContainsString('campaigns-scheduled;', $m[1], 'campaigns are not a second runner beside schedule:run');
        $this->assertSame(1, substr_count($m[1], 'artisan schedule:run'));
    }

    public function test_live_shopping_upkeep_is_skipped_when_the_feature_is_off(): void
    {
        config(['services.live_shopping_engine.enabled' => false]);
        foreach (['boxly:live-shopping-reconcile', 'boxly:live-shopping-drain'] as $name) {
            $this->assertFalse($this->event($name)->filtersPass($this->app), "$name skipped while live shopping is off");
        }
        config(['services.live_shopping_engine.enabled' => true, 'services.live_shopping_engine.base_url' => 'https://engine.test', 'services.live_shopping_engine.service_secret' => 's']);
        if (app(\App\Services\LiveShoppingEngine::class)->enabled()) {
            $this->assertTrue($this->event('boxly:live-shopping-drain')->filtersPass($this->app), 'runs when the feature is on');
        }
        $this->assertTrue($this->event('boxly:campaigns-scheduled')->filtersPass($this->app), 'campaigns always run');
    }

    public function test_a_due_campaign_starts_through_schedule_run_and_says_so(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        User::factory()->count(2)->createQuietly();
        $due = EmailCampaign::create(['created_by' => $admin->id, 'name' => 'BF', 'subject' => 's', 'body' => 'b', 'audience' => 'all', 'batch_size' => 50, 'batch_delay_seconds' => 0, 'status' => EmailCampaign::STATUS_DRAFT, 'scheduled_at' => now()->subMinute()->toDateTimeString()]);

        $this->artisan('schedule:run')->expectsOutputToContain('[campaigns-scheduled] started ' . $due->id)->assertSuccessful();
        $this->assertSame(EmailCampaign::STATUS_SENDING, $due->fresh()->status);
    }
}
