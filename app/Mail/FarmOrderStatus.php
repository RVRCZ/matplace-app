<?php

namespace App\Mail;

use App\Domain\Farm\CardRefunds;
use App\Domain\Farm\FarmState;
use App\Models\FarmOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The customer's farm order changed its status. The status is fixed at send time: a later change gets its own mail. */
class FarmOrderStatus extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Not a status: the print failed and is printed again on its own (OrderFlow::fail), the money stays where it is. */
    public const REPRINT = 'reprint';

    public function __construct(public FarmOrder $order, public string $status) {}

    /**
     * A print that leaves as a parcel has its own texts: finished = "we are packing it" (nobody comes for it),
     * handed to the carrier = "on its way", with the link to follow it.
     */
    private function key(): string
    {
        if ($this->status === FarmOrder::STATUS_DONE && $this->order->isParcel()) {
            return 'done_parcel';
        }
        // an ordinary letter: posted without a number, so the mail promises no link to follow it
        if ($this->order->isLetter() && in_array($this->status, [FarmOrder::STATUS_DONE, FarmOrder::STATUS_HANDED_OVER], true)) {
            return $this->status === FarmOrder::STATUS_DONE ? 'done_letter' : 'letter_sent';
        }
        // a delivery agreed with the operator: nobody comes to a counter, we hand it over as agreed
        if ($this->status === FarmOrder::STATUS_DONE && $this->order->isIndividual()) {
            return 'done_individual';
        }
        // paid by card: the money goes back to the card, not to the credit (CardRefunds; a mail of its own follows)
        if (in_array($this->status, [FarmOrder::STATUS_FAILED, FarmOrder::STATUS_CANCELLED], true) && app(CardRefunds::class)->goesToCard($this->order)) {
            return $this->status.'_card';
        }

        // the farm is paused or closed (FarmState): the order is accepted and waits, the mail says from when it may print
        if ($this->status === FarmOrder::STATUS_QUEUED && FarmState::holds($this->order)) {
            return FarmState::isClosed() ? 'queued_closed' : 'queued_pause';
        }

        return $this->status === FarmOrder::STATUS_HANDED_OVER && $this->order->tracking_url ? 'shipped' : $this->status;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('farm.mail.'.$this->key().'.subject', ['number' => $this->order->number]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.farm_order_status', with: [
            'order' => $this->order,
            // not `status`: a public property of the mail wins over a value of the same name given here
            'text' => $this->key(),
            'url' => route('farm.orders.show', $this->order),
            'trackingUrl' => $this->key() === 'shipped' ? $this->order->tracking_url : null,
            // a stopped print keeps its reason for the operator; the customer's sentence about it is the mail's own body
            // (the texts of farm.error.* say the money went back, which is not true while the order waits)
            'reason' => $this->order->error && $this->status !== FarmOrder::STATUS_STOPPED ? CardRefunds::errorText($this->order) : null,
            'pause' => in_array($this->key(), ['queued_pause', 'queued_closed'], true) ? FarmState::holdLine() : null,
        ]);
    }
}
