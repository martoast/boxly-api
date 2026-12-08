<?php

namespace App\Console\Commands;

use App\Services\CustomerNameMatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ONE-TIME BACKFILL (2026-12-08): old profiles hold MX phones without +52 ("6641234567"), which silently blocks arrival WhatsApps
 * (the feed needs E.164). New saves are normalized by User::setPhoneAttribute; this fixes the rest. Lists only, unless --apply.
 */
class NormalizePhones extends Command
{
    protected $signature = 'boxly:normalize-phones {--apply : write the changes (default: list them only)}';

    protected $description = 'Normalize customer phones to E.164 (+52…) — dry run unless --apply';

    public function handle(): int
    {
        $changes = [];
        foreach (DB::table('users')->whereNotNull('phone')->where('phone', '!=', '')->orderBy('id')->get(['id', 'name', 'phone']) as $u) {
            $new = CustomerNameMatch::normalizePhone($u->phone);
            if ($new !== $u->phone) $changes[] = [$u->id, $u->name, $u->phone, $new];
        }
        foreach ($changes as [$id, $name, $old, $new]) $this->line("#{$id} {$name}: {$old} → {$new}");
        if (! $this->option('apply')) {
            $this->info(count($changes) . ' phone(s) would change (dry run; --apply writes them)');
            return self::SUCCESS;
        }
        foreach ($changes as [$id, , , $new]) DB::table('users')->where('id', $id)->update(['phone' => $new]);
        $this->info(count($changes) . ' phone(s) normalized');
        return self::SUCCESS;
    }
}
