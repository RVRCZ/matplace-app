<?php

namespace App\Jobs;

use App\Domain\Demands\DemandOffers;
use App\Domain\Farm\FarmSettings;
use App\Mail\DemandAlert;
use App\Models\Demand;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * The offer for a demand that came by mail (docs/AY.md §2), made off the mailbox watch's pass: three calls of the
 * assistant, then one mail to the owner with the offer, so a post in a group reaches a phone within minutes. A mail
 * that turned out to be no demand tells nobody.
 */
class MakeDemandOffer implements ShouldQueue
{
    use Queueable;

    /** Under the queue's retry_after (90 s): each of the three calls has 25 s (config/ai.php kind_timeouts). */
    public int $timeout = 85;

    public int $tries = 1;

    public function __construct(public readonly int $demandId, public readonly bool $alert = false) {}

    public function handle(DemandOffers $offers, FarmSettings $settings): void
    {
        $demand = Demand::find($this->demandId);
        if (! $demand || $demand->status !== Demand::STATUS_NEW) {
            return;
        }
        $offers->make($demand);
        $to = (string) $settings->get('alert_email');
        // a failed offer is told too: the post may be a real demand nobody would see otherwise
        if ($this->alert && $to !== '' && in_array($demand->status, [Demand::STATUS_OFFERED, Demand::STATUS_FAILED], true) && $demand->alerted_at === null) {
            Mail::to($to)->queue(new DemandAlert($demand->id));
            $demand->forceFill(['alerted_at' => now()])->save();
        }
    }
}
