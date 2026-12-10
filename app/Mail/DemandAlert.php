<?php

namespace App\Mail;

use App\Models\Demand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * The owner hears about a demand seen in a group (docs/AY.md §2): what was asked, what we would offer, for how much,
 * the words of the reply ready to copy, and the links to the post and to the offer in the admin. The subject starts
 * with "[farm]", so a copy that lands in the shared mailbox is filed away as our own notification.
 */
class DemandAlert extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $demandId) {}

    public function envelope(): Envelope
    {
        $d = Demand::find($this->demandId);
        $what = $d?->status === Demand::STATUS_FAILED ? 'nabídka se nepovedla' : trim(($d?->tool_key ? __('tools.'.$d->tool_key.'.title', [], 'cs') : 'bez nástroje').' '.$d?->priceLine());

        return new Envelope(subject: mb_substr('[farm] Poptávka: '.Str::limit((string) $d?->words(), 70).' → '.$what, 0, 180));
    }

    public function content(): Content
    {
        $d = Demand::findOrFail($this->demandId);

        return new Content(markdown: 'mail.demand_alert', with: ['d' => $d, 'url' => route('admin.demands.show', $d)]);
    }
}
