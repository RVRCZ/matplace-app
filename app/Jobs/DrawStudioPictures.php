<?php

namespace App\Jobs;

use App\Domain\YouTube\ModelPicture;
use App\Models\FarmOrder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The pictures of a paid print's video drawn right after the order (Roman, 28 Nov 2026: "a still after slicing and
 * ordering"), not first when the video is built: the sliced plate in its filament colours with the supports, in both
 * sizes, and the server's drawing of the design where the customer's browser left no still of the coloured model
 * (ModelFile::colourShot). Only with the customer's consent to the video; whatever fails is drawn again by the build.
 */
class DrawStudioPictures implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly int $orderId) {}

    public function handle(ModelPicture $pictures): void
    {
        $order = FarmOrder::with('modelFile')->find($this->orderId);
        if (! $order || ! $order->video_consent || $order->status === FarmOrder::STATUS_CANCELLED) {
            return;
        }
        foreach ([[1080, 1920], [1920, 1080]] as [$w, $h]) {
            $pictures->plate($order, $w, $h);
            if ($order->modelFile && ! $order->modelFile->colourShot($w, $h) && ! $order->modelFile->preview_path) {
                $pictures->get($order, $w, $h);
            }
        }
    }
}
