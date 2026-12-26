<?php

namespace App\Jobs;

use App\Domain\Calculation\BigModel;
use App\Engines\Mesh\ThinSection;
use App\Models\ModelFile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The thinnest carrying place of a customer's own file (a leg under a body, a neck under a head, a post under a roof), measured after
 * the file is ready so the price never waits for it. Written to `mesh_report.carry`; the check at the order reads it (ModelCheck) and
 * only advises. `carry.mm` null = tried and not known: nobody waits for it any more.
 */
class MeasureCarry implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly int $fileId) {}

    /** Is this file measured at all: a customer's upload, ready, not a model of millions of triangles, the advice switched on. */
    public static function wanted(ModelFile $file): bool
    {
        return (float) config('farm.upload_carry_advice_mm') > 0 && $file->origin === 'upload' && $file->isReady() && ! BigModel::is($file)
            && ! array_key_exists('carry', (array) $file->mesh_report);
    }

    public function handle(ThinSection $thin): void
    {
        $file = ModelFile::find($this->fileId);
        if (! $file || ! self::wanted($file)) {
            return;
        }
        $found = $thin->measure($file->absoluteStlPath(), 0.0);
        // the report is read again: the file may have been touched while the measuring ran
        $file->refresh();
        $file->mesh_report = (array) $file->mesh_report + ['carry' => $found ?? ['mm' => null]];
        $file->save();
    }
}
