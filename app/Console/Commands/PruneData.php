<?php

namespace App\Console\Commands;

use App\Domain\Account\ModelLibrary;
use App\Domain\Farm\OrderFiles;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderPictures;
use App\Domain\Generation\KeptPhotos;
use App\Domain\Generation\SourcePhotos;
use App\Domain\Intake\IntakeService;
use App\Domain\Tools\Artwork;
use App\Jobs\BuildFarmTimelapse;
use App\Mail\GenerationReady;
use App\Models\FarmOrder;
use App\Models\GenerationPass;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Retention: what nobody claimed does not stay forever.
 *  - identification photos older than 1 day (the description stays, the picture goes),
 *  - model files + calculations older than N days that nothing refers to (ModelLibrary::unordered, docs/AL.md §16.5),
 *  - leftover slicer gcode older than 7 days,
 *  - farm orders of big models whose customer never asked for the exact price (awaiting_choices for a week),
 *  - guests' farm orders nobody paid within a week (docs/AO.md),
 *  - print files of farm orders closed for farm.files_retention_days (docs/AL.md §16),
 *  - photos of the home page's router older than 30 days (docs/AN.md §22),
 *  - the texts of the passes through the model tools older than 90 days (GenerationPass::KEEP_DAYS, docs/X.md §11).
 */
class PruneData extends Command
{
    protected $signature = 'matplace:prune {--dry-run}';

    protected $description = 'Delete unclaimed anonymous uploads, old photos and temporary engine files';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $photos = 0;
        $files = 0;

        GenerationRequest::where(fn ($q) => $q->whereNotNull('image_path')->orWhereNotNull('views'))->where('created_at', '<', now()->subDay())->each(function (GenerationRequest $r) use (&$photos, $dry) {
            $photos += count($r->photoPaths());
            if (! $dry) {
                $r->forgetPhotos();
            }
        });

        $models = Storage::disk(ModelFile::DISK);
        $found = ['account' => 0, 'anonymous' => 0];
        $sizes = ['account' => 0, 'anonymous' => 0];
        foreach (app(ModelLibrary::class)->unordered() as $f) {
            $who = $f->owner_user_id ? 'account' : 'anonymous';
            $found[$who]++;
            if ($dry) {
                $sizes[$who] += array_sum(array_map(fn ($file) => $models->size($file), $models->allFiles($f->dir())));

                continue;
            }
            // an order that goes with the file (model_file_id cascades) leaves nobody to clean its folder later
            FarmOrder::where('model_file_id', $f->id)->get()->each(fn (FarmOrder $o) => Storage::disk(config('farm.disk'))->deleteDirectory($o->dir()));
            $models->deleteDirectory($f->dir());
            $f->delete(); // calculations cascade
        }
        $files = $found['account'] + $found['anonymous'];
        $this->line($dry
            ? sprintf('model files nothing holds: with an account %d (%.2f GB), without %d (%.2f GB)', $found['account'], $sizes['account'] / 1073741824, $found['anonymous'], $sizes['anonymous'] / 1073741824)
            : sprintf('model files nothing holds removed: with an account %d, without %d', $found['account'], $found['anonymous']));

        // raw generator output (tens of MB each) is only a short safety net
        // Od 22. 11. 2026 nese raw.glb texturu (~60 MB/kus) a disk má jen 75 GB, proto je lhůta 3 dny
        // (env AI_RAW_KEEP_DAYS, config engines.raw_keep_days), dřív bylo napevno 7.
        $rawKeepDays = max(1, (int) config('engines.raw_keep_days', 3));
        $raws = 0;
        foreach (glob(Storage::disk(ModelFile::DISK)->path('files').'/*/raw.*') ?: [] as $raw) {
            if (filemtime($raw) < now()->subDays($rawKeepDays)->getTimestamp()) {
                $raws++;
                if (! $dry) {
                    @unlink($raw);
                }
            }
        }
        $this->line("raw generator files removed: {$raws}");

        $gcodeDir = rtrim((string) config('engines.orca.work_dir'), '/').'/gcode';
        $gcodes = 0;
        foreach (glob($gcodeDir.'/*.gcode') ?: [] as $g) {
            if (filemtime($g) < time() - 7 * 86400) {
                $gcodes++;
                if (! $dry) {
                    @unlink($g);
                }
            }
        }

        // farm time-lapse frames: kept a while after the videos are built, so they can be built again
        $frameDirs = 0;
        $farm = Storage::disk(config('farm.disk'));
        foreach (array_merge(glob($farm->path('orders').'/*/frames') ?: [], glob($farm->path('orders').'/*/frames_layer') ?: []) as $dir) {
            if (filemtime($dir) < time() - BuildFarmTimelapse::KEEP_FRAMES_DAYS * 86400) {
                $frameDirs++;
                if (! $dry) {
                    $farm->deleteDirectory(substr($dir, strlen($farm->path(''))));
                    // the source photo of the order goes at the same moment as its frames (once both frame folders are gone)
                    if (! is_dir(dirname($dir).'/frames') && ! is_dir(dirname($dir).'/frames_layer')) {
                        array_map('unlink', glob(dirname($dir).'/source.*') ?: []);
                    }
                }
            }
        }
        $this->line("farm frame folders removed: {$frameDirs}");

        // the customer's front photo of a bust or a pet (SourcePhotos): held a day beside the model, then with the order exactly
        // as long as the frames: it goes with them, or (an order that never had frames) after the same number of days
        $sources = 0;
        foreach (glob(Storage::disk(ModelFile::DISK)->path('files').'/*/source_hold.*') ?: [] as $held) {
            if (filemtime($held) < time() - SourcePhotos::HOLD_HOURS * 3600) {
                $sources++;
                $dry || @unlink($held);
            }
        }
        foreach (glob($farm->path('orders').'/*/source.*') ?: [] as $copy) {
            $dir = dirname($copy);
            if (! is_dir($dir.'/frames') && ! is_dir($dir.'/frames_layer') && filemtime($copy) < time() - BuildFarmTimelapse::KEEP_FRAMES_DAYS * 86400) {
                $sources++;
                $dry || @unlink($copy);
            }
        }
        $this->line("source photos removed: {$sources}");
        // the customer's own photos kept for the admin (KeptPhotos): after AI_PHOTO_KEEP_DAYS days, all of them when it is 0
        $this->line('kept photos removed: '.app(KeptPhotos::class)->prune($dry));
        // a contact left under the viewer waits OFFER_DAYS days for the farm's offer, then it is wiped (App\Mail\GenerationReady)
        $contacts = GenerationRequest::where(fn ($q) => $q->whereNotNull('notify_email')->orWhereNotNull('notify_phone'))
            ->where('created_at', '<', now()->subDays(GenerationReady::OFFER_DAYS));
        $this->line('notify contacts wiped: '.($dry ? $contacts->count() : $contacts->update(['notify_email' => null, 'notify_phone' => null])));

        // uploaded artwork and half-built tool previews live for a day (a created model keeps its own copy)
        $temp = 0;
        foreach (array_merge(glob(storage_path('app/tmp/artwork/*')) ?: [], glob(storage_path('app/tmp/param/*')) ?: []) as $t) {
            if (is_file($t) && filemtime($t) < time() - 86400) {
                $temp++;
                if (! $dry) {
                    @unlink($t);
                }
            }
        }

        // pictures uploaded into the tools stay 30 days ("my pictures")
        $temp += Artwork::prune($dry);

        // photos of the home page's router stay 30 days too (docs/AN.md §22); the rows with the words and the decision stay
        $intakes = app(IntakeService::class)->prunePhotos($dry);
        $this->line("router photos removed: {$intakes}");

        // the texts typed into the model tools and the reasons of refusals (PassLog): 90 days, as the privacy page says
        $old = GenerationPass::where('created_at', '<', now()->subDays(GenerationPass::KEEP_DAYS));
        $passes = $dry ? $old->count() : $old->delete();
        $this->line("tool pass texts removed: {$passes}");

        // a big model's order waits for the customer's choices (docs/AL.md §11); one nobody came back to is closed
        // like any unpaid order the customer walked away from: cancelled, nothing was held
        $waitingDays = max(1, (int) config('farm.big_model.waiting_days', 7));
        $flow = app(OrderFlow::class);
        $waiting = 0;
        // (every new order waits so since docs/AN.md §26; a design sent again from its tool takes the waiting order's
        // place and the order counts as made then, OrderService::create)
        FarmOrder::where('status', FarmOrder::STATUS_AWAITING_CHOICES)->where('created_at', '<', now()->subDays($waitingDays))->get()
            ->each(function (FarmOrder $o) use (&$waiting, $dry, $flow, $waitingDays) {
                $waiting++;
                if (! $dry) {
                    $flow->move($o, FarmOrder::STATUS_CANCELLED, 'system', null, "no choices within {$waitingDays} days");
                }
            });
        $this->line("farm orders waiting for choices cancelled: {$waiting}");

        // a guest's order nobody paid (docs/AO.md): cancelled after a week like the waiting ones; nothing was held. The
        // file stays with the session and goes when anonymous files go (the cancelled order with it)
        $guestDays = max(1, (int) config('farm.guest.unpaid_days', 7));
        $guests = 0;
        FarmOrder::whereNull('user_id')->whereNull('paid_at')->where('kind', '!=', FarmOrder::KIND_PIECE)->where('created_at', '<', now()->subDays($guestDays))
            ->whereIn('status', [FarmOrder::STATUS_AWAITING_CHOICES, FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_SLICED, FarmOrder::STATUS_FAILED])->get()
            ->each(function (FarmOrder $o) use (&$guests, $dry, $flow, $guestDays) {
                $guests++;
                if (! $dry) {
                    $flow->move($o, FarmOrder::STATUS_CANCELLED, 'system', null, "guest order not paid within {$guestDays} days");
                }
            });
        $this->line("unpaid guest orders cancelled: {$guests}");

        $orderFiles = app(OrderFiles::class);
        $pruned = 0;
        $bytes = 0;
        $pictures = app(OrderPictures::class);
        $drawn = 0;
        foreach ($orderFiles->closed() as $order) {
            // the small pictures first (docs/AU.md §8): the model is drawn from the print STL that is about to go
            if (! $dry && ! $order->filesPruned()) {
                $pictures->all($order, render: $drawn++ < 40);
            }
            $size = $orderFiles->prune($order, $dry);
            if ($size === null) {
                continue;
            }
            $pruned++;
            $bytes += $size;
            if ($dry) {
                $this->line(sprintf('  %s %s: %.1f MB', $order->number ?: $order->token, $order->status, $size / 1048576));
            }
        }
        $this->line(sprintf('farm order files removed: %d orders, %.1f MB', $pruned, $bytes / 1048576));

        $this->info(($dry ? '[dry-run] ' : '')."photos={$photos} files={$files} gcodes={$gcodes} temp={$temp}");

        return self::SUCCESS;
    }
}
