<?php

namespace App\Domain\Maty;

use App\Models\AiCall;
use App\Models\Event;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\MatyMessage;
use App\Models\MatyTalk;
use Carbon\CarbonInterface;

/**
 * Maty in numbers for a period (docs/AN.md §30.5): how often she was shown and opened, the talks and the messages, how far
 * the visitors who talked to her got (a photo sent, a figurine made, an order, a payment), the second looks at refused
 * photos, the steps of the guide, the signals, and what she cost by day. The admin's page and the weekly digest read it.
 * The staff's and the tests' talks and events are left out everywhere.
 */
final class MatyNumbers
{
    /** @return array<string, mixed> */
    public function compute(CarbonInterface $from, ?CarbonInterface $to = null): array
    {
        $to ??= now();
        $events = fn (string $type) => Event::where('type', $type)->whereBetween('created_at', [$from, $to])->whereNull('meta->staff')->whereNull('meta->bot');
        $talks = MatyTalk::where('staff', false)->whereBetween('created_at', [$from, $to])->get(['id', 'anonymous_session_id', 'user_id', 'messages', 'cost_czk', 'page', 'farm_order_id']);
        $who = fn (?int $user, ?int $session): ?string => $user ? 'u'.$user : ($session ? 's'.$session : null);
        $visitors = $talks->map(fn (MatyTalk $t) => $who($t->user_id, $t->anonymous_session_id))->filter()->unique()->flip();
        $sessions = $talks->pluck('anonymous_session_id')->filter()->unique()->values();
        $users = $talks->pluck('user_id')->filter()->unique()->values();

        // how far the visitors who talked to her got, in the same period (a visitor counts once in each line)
        $reached = ['photo' => [], 'model' => [], 'order' => [], 'paid' => []];
        if ($visitors->isNotEmpty()) {
            GenerationRequest::where('created_at', '>=', $from)->where('created_at', '<=', $to)
                ->where(fn ($q) => $q->whereIn('anonymous_session_id', $sessions)->orWhereIn('owner_user_id', $users))
                ->get(['owner_user_id', 'anonymous_session_id', 'status'])
                ->each(function (GenerationRequest $g) use (&$reached, $who, $visitors) {
                    $key = $who($g->owner_user_id, $g->anonymous_session_id);
                    if ($key !== null && $visitors->has($key)) {
                        $reached['photo'][$key] = true;
                        if ($g->status === 'done') {
                            $reached['model'][$key] = true;
                        }
                    }
                });
            FarmOrder::where('created_at', '>=', $from)->where('created_at', '<=', $to)
                ->where(fn ($q) => $q->whereIn('anonymous_session_id', $sessions)->orWhereIn('user_id', $users))
                ->get(['user_id', 'anonymous_session_id', 'paid_at'])
                ->each(function (FarmOrder $o) use (&$reached, $who, $visitors) {
                    // an order of a guest keeps his browser's session beside the account made at the payment
                    foreach (array_filter([$who($o->user_id, null), $who(null, $o->anonymous_session_id)]) as $key) {
                        if ($visitors->has($key)) {
                            $reached['order'][$key] = true;
                            if ($o->paid_at !== null) {
                                $reached['paid'][$key] = true;
                            }
                        }
                    }
                });
        }

        $tally = function (string $type, string $key) use ($events): array {
            $out = [];
            foreach ($events($type)->orderByDesc('id')->limit(20000)->get(['meta']) as $e) {
                $v = (string) (((array) $e->meta)[$key] ?? '');
                if ($v !== '') {
                    $out[$v] = ($out[$v] ?? 0) + 1;
                }
            }
            arsort($out);

            return $out;
        };

        $signals = MatyMessage::whereIn('maty_talk_id', $talks->pluck('id'))->whereNotNull('signal_kind')->where('signal_kind', '!=', 'none')
            ->selectRaw('signal_kind, count(*) as n')->groupBy('signal_kind')->orderByDesc('n')->pluck('n', 'signal_kind')->map(fn ($n) => (int) $n)->all();

        $rate = max(0.01, (float) config('ai.prices.usd_czk', 23));
        $spend = [];
        foreach (AiCall::whereIn('kind', [Maty::KIND, Maty::KIND_PHOTO, Maty::KIND_DIGEST])->whereBetween('created_at', [$from, $to])
            ->selectRaw('date(created_at) as day, kind, sum(cost_czk) as czk, count(*) as calls')->groupBy('day', 'kind')->orderByDesc('day')->get() as $row) {
            $spend[(string) $row->day][(string) $row->kind] = ['czk' => round((float) $row->czk, 2), 'usd' => round((float) $row->czk / $rate, 3), 'calls' => (int) $row->calls];
        }
        $cost = (float) $talks->sum('cost_czk');
        $recheck = $tally('photo_recheck', 'code');

        return [
            'seen' => $events('maty_seen')->count(),
            'opened' => $events('maty_open')->count(),
            'opened_by' => $tally('maty_open', 'code'),
            'talks' => $talks->count(),
            'talks_order' => $talks->whereNotNull('farm_order_id')->count(),
            'messages' => (int) $talks->sum('messages'),
            'visitors' => $visitors->count(),
            'reached' => array_map('count', $reached),
            'guide' => $tally('maty_guide', 'step'),
            'actions' => $tally('maty_action', 'code'),
            'recheck' => ['passed' => (int) ($recheck['passed'] ?? 0), 'refused' => (int) ($recheck['refused'] ?? 0)],
            'signals' => $signals,
            'cost_czk' => round($cost, 2),
            'cost_per_talk_czk' => $talks->count() ? round($cost / $talks->count(), 2) : null,
            'spend' => $spend,
        ];
    }
}
