# AY: Demands from groups and their offers, a dry run (10 Dec 2026)

Roman, 10 Dec 2026: "dají se sledovat facebookové skupiny a pokud se objeví poptávka, tak zareagovat?", then "dělali bychom nabídky nanečisto
s kontrolou a případnými úpravami nástrojů", "pro nás", "ale ty poptávky dostávat hned".

Round 1 is internal. A post in a group becomes an offer (the tool, the price, a link that opens the tool with the wish filled in, the words of
a reply) that the owner reads and rates in `/admin/demands`. **Nothing is ever posted or sent to the person who asked**; the reply is text to
copy by hand. The verdicts say where the tools and the router need work.

## 1. Why not a robot in the groups

Meta closed the Groups API in April 2024: there is no official way to read a group, and reading or commenting by an automated browser breaks
Facebook's terms and puts the personal account at risk (the one the Meta ad account hangs on). What Facebook itself offers is the notification
e-mail: a member who sets a group's notifications to "all posts" and allows e-mail gets a mail per post. Those mails are the feed. The reply
stays a person's click on purpose.

## 2. The way in

* **By mail** (`App\Domain\Demands\DemandInbox`): the mailbox watch (`MailboxWatch::run`, docs/AU.md) hands every unread message to
  `DemandInbox::take` first. A sender containing one of `config('watch.demands.senders')` (`facebookmail.com`), with a subject that is none of
  `skip_subjects` (requests to join, security mails…) and a date within `max_age_hours` (24), becomes a `Demand` (`source mail`, `source_ref` =
  the message id, unique), the job `MakeDemandOffer` is queued and the message is archived. Anything else is sorted by the watch as before.
  `WATCH_DEMANDS=false` switches the whole way off.
* The watch runs **every minute** now (`routes/console.php`; it was five). Post → Facebook's mail → forward → watch (≤ 1 min) → three calls of
  the assistant (20–40 s) → one mail to the owner (`DemandAlert`, farm setting `alert_email`, subject `[farm] Poptávka: …`): the wish, the tool,
  the price, the reply to copy, links to the post and to the offer. A mail that turned out to be no demand tells nobody; a failed offer does.
* **By hand**: the field on `/admin/demands` (text, group, author, link, a photo for the assistant's eyes only). The offer is made at once.

What Roman has to set up once: notifications "all posts" + e-mail in the groups to watch, and a Gmail filter that forwards
`from:facebookmail.com` to the shared mailbox (an automatic forward keeps Facebook as the sender; a hand-forwarded mail would count as a person's).
Until the first real mail arrives the exact shape of Facebook's mail is unknown: the text is read by the assistant, not by a pattern, and
`skip_subjects` is a guess to be tuned on the first week's mails.

## 3. The offer (`App\Domain\Demands\DemandOffers::make`)

Three questions to the assistant (`Assistant`, a Sonnet by `ai.anthropic.kind_models`, each booked under its own kind in /admin/ai):

1. `demand_read`: is it a demand at all (somebody offering their own printing, selling a printer or showing a print is not), the wish in the
   author's words, the author, the group, the address of the post. Not a demand → status `skipped`, nothing else is asked.
2. `demand_route`: **the home page router's own question** (`IntakeRouter::system/user/schema`, then `IntakeRouter::decide` and
   `IntakePrefill::complete`), so a demand goes exactly where a visitor typing the same words would go. A tool the router does not know (the
   trophy page is not in `IntakeRouter::TOOLS` yet) cannot be offered here either: that is a finding for the verdicts, not something to patch here.
3. `demand_reply`: two to four Czech sentences from the facts it is given (the tool's public name, the router's sentence, the price line, the
   shipping, the link). It is told to name no other amount and no delivery time.

**The price** (`DemandPrice`) is never the model's: the tier of `statue_prices` for a figure or a pet and of `charm_prices` for a key ring by the
size the wish names (`fixed`); the smallest tier as "od …" when no size was named or the size is over the last tier (`from`); for other tools the
cheapest real example of `config/site.php` or the lowest price of an order (`from`); nothing when the farm is closed or not public (`none`).
A reply that names an amount the offer does not know (`DemandOffers::foreignAmounts`: not the unit, the total, a tier or the shipping) is
thrown away and the house's plain sentences are used (`plainReply`), with the reason in `note`. The same plain reply serves without a key and
when the third call fails.

**The link**: for a tool, an `Intake` of the demand's own (`answer.origin = demand`, `answer.demand = id`; made once, rewritten by "again")
behind `ToolSeo::url(tool).'?intake=<token>'`, so the page opens with the wish filled in as from the home page and the first opening is
recorded (`intake.opened_at`, event `intake_tool_opened`). Without a tool: the home page. Both carry
`utm_source=facebook&utm_medium=group&utm_campaign=poptavka&utm_content=d<id>`. The photo of a post is never handed to the tool: the customer
uploads their own.

## 4. The admin (`/admin/demands`, `Admin\DemandController`)

The list (to rate / rated / skipped / all), the score of the rated offers per verdict and per tool, the field to paste a post, the detail:
the post, the decision, the price with its basis and tiers, the link, the reply with "Zkopírovat text", five verdicts (`Demand::VERDICTS`:
good, tool, price, cannot, not_demand) with a note, and "Zkusit znovu": the offer as it stands goes to `history` with its verdict and is made
anew, to compare after a tool or a prompt changed. The nav shows how many offers wait for a verdict.

## 5. Data

`demands` (migration `2026_12_10_100000`): source, source_ref, source_url, group_name, author, raw, wish, photo_path, status
(new | offered | skipped | failed), is_demand, read, route, tool_key, params, decision, confidence, price, offer_url, intake_id, reply, note,
verdict, verdict_note, rated_by, rated_at, runs, history, error, cost_czk, duration_ms, received_at, offered_at, alerted_at. Photos pasted by
hand: disk `local`, `demands/<id>/photo.<ext>`.

## 6. Not built (next rounds)

* Sending anything: the reply stays a copy by hand until most offers are rated "good".
* A real design in the offer (a preview picture of the stamp or the sign with the customer's text) and its exact price: needs the tool run
  server-side and `OrderService::quoteForFile`.
* Trophy, stamp and the rest of the tool pages the router does not know; a quote for "I have an STL".
* A second feed (reading the groups in a signed-in browser) if Facebook's mails prove too slow or too few.
* Pruning of old demands and their photos.

Tests: `tests/Feature/DemandOffersTest.php` (10).
