<?php

namespace App\Console\Commands;

use App\Mail\BoxHoldMail;
use App\Models\OrderBoxHold;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/** One mail per "no se puede enviar" to config box_photos.hold_email: claimed before it is sent, so two runs never send it twice, and tried again when it fails. */
class BoxHoldMailsCommand extends Command
{
    protected $signature = 'boxly:box-hold-mails';

    protected $description = 'Email the team about boxes marked as "puede que no se pueda enviar"';

    const RETRY_MINUTES = 10; // after a failure
    const STUCK_MINUTES = 60; // a claim this old was cut off in the middle (a deploy)

    /** Holds whose mail is due. Also the scheduler's cheap question, every minute. */
    public static function due()
    {
        return OrderBoxHold::where(fn ($q) => $q->where('email_status', 'pending')
            ->orWhere(fn ($q) => $q->where('email_status', 'failed')->where('email_claimed_at', '<=', now()->subMinutes(self::RETRY_MINUTES)))
            ->orWhere(fn ($q) => $q->where('email_status', 'sending')->where('email_claimed_at', '<=', now()->subMinutes(self::STUCK_MINUTES))));
    }

    public static function waiting(): bool
    {
        return config('box_photos.hold_email') && Schema::hasTable('order_box_holds') && self::due()->exists();
    }

    public function handle(): int
    {
        if (! self::waiting()) return self::SUCCESS;
        $failed = 0;
        foreach (self::due()->orderBy('id')->limit(20)->pluck('id') as $id) {
            if (! self::due()->whereKey($id)->update(['email_status' => 'sending', 'email_claimed_at' => now(), 'email_attempts' => DB::raw('email_attempts + 1')])) continue; // another run has it
            try {
                Mail::to(config('box_photos.hold_email'))->send(new BoxHoldMail(OrderBoxHold::find($id)));
                OrderBoxHold::whereKey($id)->update(['email_status' => 'sent', 'email_sent_at' => now()]);
                $this->line("[box-hold-mails] sent {$id}");
            } catch (\Throwable $e) {
                $failed++;
                OrderBoxHold::whereKey($id)->update(['email_status' => 'failed']);
                Log::error('box-hold-mails: the mail could not be sent', ['hold' => $id, 'error' => $e->getMessage()]);
                $this->line("[box-hold-mails] failed {$id}, tried again in " . self::RETRY_MINUTES . ' minutes');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
