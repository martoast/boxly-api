<?php

namespace App\Console\Commands;

use App\Services\MailboxAlerts;
use App\Services\MailboxVisits;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Emails config mailbox.alert_email about the PO box check: see App\Services\MailboxAlerts. Quiet when there is nothing to tell. */
class MailboxAlertsCommand extends Command
{
    protected $signature = 'boxly:mailbox-alerts {--dry-run : Print what would be sent; send and store nothing}';

    protected $description = 'Email the team about PO box pickups that do not add up, and when its notices or receipts stop arriving';

    public function handle(MailboxAlerts $alerts): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $dry && MailboxVisits::ready()) app(MailboxVisits::class)->closeOld(); // a guided pickup nobody finished
        if (! config('mailbox.alert_email') && ! $dry) return self::SUCCESS;
        if (! Schema::hasTable('mailbox_alerts')) return self::SUCCESS; // deployed a moment before its migration

        $r = $alerts->run($dry);
        if ($r['first_run']) {
            $this->line('[mailbox-alerts] first run: ' . count($r['alerts']) . ($dry ? ' would only be remembered, nothing sent' : ' remembered, nothing sent'));
        } elseif ($dry && ! $r['alerts']) {
            $this->line('[mailbox-alerts] nothing to send');
        }
        foreach ($r['alerts'] as $a) {
            if ($a['status'] !== 'taken') $this->line("[mailbox-alerts] {$a['status']} {$a['key']}: {$a['subject']}");
            if ($dry) {
                foreach ($a['alert']['counts'] ?? [] as $label => $n) $this->line("    {$label}: {$n}");
                foreach ([...$a['alert']['lines'], ...$a['alert']['receipts'], ...$a['alert']['missing'], $a['alert']['url']] as $line) $this->line("    {$line}");
            }
        }

        return array_filter($r['alerts'], fn ($a) => $a['status'] === 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
