<?php

namespace App\Domain\Demands;

use App\Domain\Mail\MailboxWatch;
use App\Engines\Mail\Mailbox;
use App\Jobs\MakeDemandOffer;
use App\Models\Demand;

/**
 * Demands that come by mail (docs/AY.md §2): Facebook mails every new post of a group to a member who asked for it,
 * and those mails are forwarded to the shared mailbox. The mailbox watch hands each unread message here first; a
 * message from one of the senders of config/watch.php `demands.senders` becomes a Demand, its offer is made on the
 * queue and the message leaves the inbox. What the mail really is (a post that asks for something, or a digest, or
 * somebody showing a print) is decided by the assistant when the offer is made, not here.
 */
final class DemandInbox
{
    public function __construct(private readonly Mailbox $mailbox) {}

    /** Whether the mail watch should hand this message over at all: the switch, the sender, the subject. */
    public static function wants(string $from, string $subject): bool
    {
        if (! config('watch.demands.enabled')) {
            return false;
        }
        $from = mb_strtolower(trim($from));
        $subject = mb_strtolower(trim($subject));
        $is = fn (string $haystack, array $needles) => collect($needles)->contains(fn ($n) => is_string($n) && $n !== '' && str_contains($haystack, mb_strtolower($n)));

        return $is($from, (array) config('watch.demands.senders')) && ! $is($subject, (array) config('watch.demands.skip_subjects'));
    }

    /**
     * One message of Mailbox::recent(). True = it was a demand's mail and is dealt with (stored, queued, out of the
     * inbox, or seen before); false = not ours, the watch sorts it as it always did.
     *
     * @param  array<string, mixed>  $m
     */
    public function take(array $m): bool
    {
        if (! self::wants((string) ($m['from'] ?? ''), (string) ($m['subject'] ?? ''))) {
            return false;
        }
        $id = (string) $m['id'];
        // a mail older than the window is left where it is: switching this on must not read weeks of old notifications
        $when = MailboxWatch::when($m['date'] ?? null);
        if ($when === null || $when->lt(now()->subHours(max(1, (int) config('watch.demands.max_age_hours', 24))))) {
            return false;
        }
        if (! Demand::where('source_ref', $id)->exists()) {
            $message = $this->mailbox->message($id);
            if ($message === null) {
                return true;
            }
            $raw = trim('Předmět: '.(string) $message['subject']."\n\n".(string) $message['text']);
            $demand = Demand::create([
                'source' => Demand::SOURCE_MAIL, 'source_ref' => $id, 'raw' => mb_substr($raw, 0, DemandOffers::RAW_MAX),
                'status' => Demand::STATUS_NEW, 'received_at' => $when,
            ]);
            MakeDemandOffer::dispatch($demand->id, true);
        }
        $this->mailbox->archive($id);

        return true;
    }
}
