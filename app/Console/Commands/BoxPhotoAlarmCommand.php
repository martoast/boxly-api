<?php

namespace App\Console\Commands;

use App\Models\MailboxAlert;
use App\Models\Order;
use App\Models\OrderBoxPhotoUpdate;
use App\Services\BoxPhotoView;
use App\Services\MailboxAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE CUSTOMERS' WHATSAPP STOPPED: a finished box that may be told and was not, 90 minutes after its order was ready. Suite sends it, so it is
 * watched from here. One mail per stop and one when it works again, claimed and tried again like the PO box alerts (table mailbox_alerts).
 * Only while box_photos.messages_on; what was ready before it was turned on never counts.
 */
class BoxPhotoAlarmCommand extends Command
{
    protected $signature = 'boxly:box-photo-alarm';

    protected $description = 'Email the team when customers stop getting the message about their finished boxes';

    const KIND = 'box_photos';
    const ON = 'box_photos_on';  // since when messages are on
    const DAYS = 14;             // older ones are not a sign of anything any more

    public function handle(MailboxAlerts $alerts, BoxPhotoView $view): int
    {
        if (! Schema::hasTable('mailbox_alerts') || ! Schema::hasTable('order_box_checks')) return self::SUCCESS; // deployed a moment before its migration
        if (! config('box_photos.messages_on')) {
            MailboxAlert::where('event_key', self::ON)->delete();

            return self::SUCCESS;
        }
        if (! $to = config('box_photos.hold_email')) return self::SUCCESS;
        MailboxAlert::insertOrIgnore(['event_key' => self::ON, 'kind' => self::ON, 'status' => 'seen', 'attempts' => 0, 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $on = MailboxAlert::where('event_key', self::ON)->first()->claimed_at->toDateTimeString();

        $late = $this->late($view, $on);
        $stop = MailboxAlert::where('kind', self::KIND)->where('event_key', 'like', 'box_photos_stopped:%')->where('created_at', '>=', $on)->orderByDesc('id')->first();
        $over = $stop && MailboxAlert::where('event_key', "box_photos_back:{$stop->id}")->where('status', 'sent')->exists();
        if ($stop && ! $over && $stop->status === 'sent') {
            // the same stop until nothing waits and one did go out
            if ($late || OrderBoxPhotoUpdate::where('created_at', '>=', $stop->sent_at)->doesntExist()) return self::SUCCESS;

            return $this->say($alerts, $to, "box_photos_back:{$stop->id}", 'Ya se avisa otra vez a los clientes de sus cajas', ['Los WhatsApp con la foto de su caja ya están saliendo. No hay que hacer nada.']);
        }
        if (! $late) return self::SUCCESS;
        $n = count($late);
        $orders = array_values(array_unique(array_column($late, 'order_number')));

        return $this->say($alerts, $to, $stop && ! $over ? $stop->event_key : 'box_photos_stopped:' . now()->getTimestamp(), 'No se está avisando a los clientes de sus cajas', [
            ($n === 1 ? 'Hay 1 caja lista y a su cliente no le ha llegado' : "Hay {$n} cajas listas y a sus clientes no les ha llegado") . ' el WhatsApp con la foto. La primera está lista desde ' . Carbon::parse(min(array_column($late, 'ready_at')))->setTimezone(BoxPhotoView::TZ)->locale('es')->isoFormat('D MMM, h:mm a') . '.',
            (count($orders) === 1 ? 'Orden: ' : 'Órdenes: ') . implode(', ', array_slice($orders, 0, 10)) . (count($orders) > 10 ? ' y ' . (count($orders) - 10) . ' más' : '') . '.',
            'Esos mensajes los manda Suite. Revisa que esté funcionando.',
        ]);
    }

    /** The boxes somebody should have been told about by now. Without a phone nobody can be: that is not a stop. */
    private function late(BoxPhotoView $view, string $on): array
    {
        $orders = Order::whereIn('id', DB::table('order_box_photo_settings')->where('ready_at', '>=', max($on, now()->subDays(self::DAYS)->toDateTimeString()))
            ->where('ready_at', '<=', now()->subMinutes(config('box_photos.alarm_minutes'))->toDateTimeString())->select('order_id'))->orderBy('id')->get();

        return $view->load($orders)->flatMap(fn ($o) => $view->messages($o))->filter(fn ($u) => $u['order_complete'] && ! $u['message_blocked'] && $u['main_photo'] && ! $u['told_at'] && $u['customer']['phone'])->values()->all();
    }

    private function say(MailboxAlerts $alerts, string $to, string $key, string $subject, array $lines): int
    {
        $status = $alerts->tell(['key' => $key, 'kind' => self::KIND, 'refs' => null, 'alert' => ['subject' => $subject, 'lines' => $lines, 'counts' => null, 'receipts' => [], 'missing' => [], 'url' => rtrim(config('app.frontend_url'), '/') . '/app/admin/box-photos', 'button' => 'Ver las cajas']], $to);
        if ($status !== 'taken') $this->line("[box-photo-alarm] {$status} {$key}: {$subject}");

        return $status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
