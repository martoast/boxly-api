<?php

namespace App\Console\Commands;

use App\Models\OrderBoxPhoto;
use App\Services\BoxPhotoImages;
use App\Services\BoxPhotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Makes the JPEG of the box photos that have none (it failed when they arrived), from the original. One that cannot be read is tried 5 times. */
class BoxPhotoCopiesCommand extends Command
{
    protected $signature = 'boxly:box-photo-copies';

    protected $description = 'Make the missing JPEG copies of box photos';

    const TRIES = 5;

    private static function due()
    {
        return OrderBoxPhoto::withTrashed()->whereNull('display_path')->where('copies_tried', '<', self::TRIES)->where('created_at', '<=', now()->subMinutes(2));
    }

    public static function waiting(): bool
    {
        return Schema::hasTable('order_box_photos') && self::due()->exists();
    }

    public function handle(BoxPhotoImages $images, BoxPhotos $photos): int
    {
        if (! self::waiting()) return self::SUCCESS;
        $disk = Storage::disk('spaces');
        foreach (self::due()->orderBy('copies_tried')->orderBy('id')->limit(10)->get() as $p) {
            $tmp = tempnam(sys_get_temp_dir(), 'boxphoto');
            try {
                file_put_contents($tmp, $disk->exists($p->path) ? $disk->get($p->path) ?? throw new \RuntimeException('not read') : '');
                $made = filesize($tmp) ? $images->copies($tmp, $p->mime) : ['display' => null, 'thumb' => null];
            } catch (\Throwable $e) {
                Log::error('box-photo-copies: the storage does not answer', ['photo' => $p->id, 'error' => $e->getMessage()]);

                return self::FAILURE; // not the photo's fault: all of them wait for the next run
            } finally {
                @unlink($tmp);
            }
            if (! $made['display']) {
                OrderBoxPhoto::withTrashed()->whereKey($p->id)->increment('copies_tried');
                $this->line("[box-photo-copies] {$p->id}: could not be made");
                continue;
            }
            $folder = dirname($p->path);
            if (! BoxPhotoImages::put("{$folder}/photo.jpg", $made['display'], 'image/jpeg')) return self::FAILURE;
            $thumb = $made['thumb'] && BoxPhotoImages::put("{$folder}/thumb.jpg", $made['thumb'], 'image/jpeg') ? "{$folder}/thumb.jpg" : null;
            OrderBoxPhoto::withTrashed()->whereKey($p->id)->whereNull('display_path')->update(['display_path' => "{$folder}/photo.jpg", 'thumb_path' => $thumb]
                + array_filter(['width' => $p->width ?? $made['width'], 'height' => $p->height ?? $made['height']]));
            $photos->touch($p->order_id); // the customer sees one photo more
            $this->line("[box-photo-copies] {$p->id}: made");
        }

        return self::SUCCESS;
    }
}
