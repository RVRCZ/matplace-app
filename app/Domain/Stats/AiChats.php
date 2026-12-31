<?php

namespace App\Domain\Stats;

use App\Models\Event;
use App\Support\Track;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the AI chats bring (plan of 23 Dec 2026, stage 4): the people who came from ChatGPT, Claude and the others
 * (Track::CHATS), what they went on to do and which pages the chats send them to; and the same for everybody who
 * opened the page /print-ai-model, whatever way they came. People are visits of people (Event::people(), docs/O.md);
 * a step belongs to the people of the period and counts from the first moment of the period on.
 */
final class AiChats
{
    public const STEPS = ['upload' => 'Nahráli model', 'calculation' => 'Spočítali cenu', 'order_created' => 'Založili zakázku', 'order_paid' => 'Zaplatili'];

    public const PAGE = '/print-ai-model';

    /**
     * @return array{rows: array<string, array{people: int, before: int, steps: array<string, int>}>, page: array{people: int, before: int, steps: array<string, int>}, landing: array<string, int>}
     */
    public function compute(Carbon $from, Carbon $until, Carbon $before): array
    {
        $now = $this->visits($from, $until);
        $then = $this->visits($before, $from);
        $rows = [];
        foreach (array_keys(Track::CHATS) as $chat) {
            $people = $now->where('source', $chat)->pluck('session_id')->unique();
            $earlier = $then->where('source', $chat)->pluck('session_id')->unique()->count();
            if ($people->isNotEmpty() || $earlier > 0) {
                $rows[$chat] = ['people' => $people->count(), 'before' => $earlier, 'steps' => $this->steps($people, $from, $until)];
            }
        }
        uasort($rows, fn (array $a, array $b) => $b['people'] <=> $a['people'] ?: $b['before'] <=> $a['before']);
        $page = $this->readers($from, $until);

        return [
            'rows' => $rows,
            'page' => ['people' => $page->count(), 'before' => $this->readers($before, $from)->count(), 'steps' => $this->steps($page, $from, $until)],
            'landing' => $now->groupBy(fn (Event $e) => (string) ($e->meta['path'] ?? '/?'))->map(fn (Collection $g) => $g->pluck('session_id')->unique()->count())->sortDesc()->take(8)->all(),
        ];
    }

    /** @return Collection<int, Event> */
    private function visits(Carbon $from, Carbon $until): Collection
    {
        return Event::people()->whereIn('source', array_keys(Track::CHATS))->whereNotNull('session_id')
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)->get(['session_id', 'source', 'meta'])->toBase();
    }

    /** The visitors a browser showed the page to: page views are reported by the browser, so they are people's. */
    private function readers(Carbon $from, Carbon $until): Collection
    {
        return Event::where('type', Event::PAGE)->where('meta->path', self::PAGE)->whereNull('meta->staff')->whereNotNull('session_id')
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)->distinct()->pluck('session_id');
    }

    /** @return array<string, int> how many of the visitors did each step */
    private function steps(Collection $sessions, Carbon $from, Carbon $until): array
    {
        $out = array_fill_keys(array_keys(self::STEPS), 0);
        foreach ($sessions->chunk(1000) as $chunk) {
            $rows = Event::whereIn('session_id', $chunk->values()->all())->whereIn('type', array_keys(self::STEPS))->where('created_at', '>=', $from)->where('created_at', '<', $until)
                ->whereNull('meta->staff')->selectRaw('type, COUNT(DISTINCT session_id) as n')->groupBy('type')->pluck('n', 'type');
            foreach ($rows as $type => $n) {
                $out[$type] += (int) $n;
            }
        }

        return $out;
    }

    /**
     * The same in words, for the weekly e-mail.
     *
     * @param  array<string, mixed>  $chats
     * @return list<string>
     */
    public static function lines(array $chats): array
    {
        $said = function (string $name, array $row): string {
            $steps = array_map(fn (string $key) => mb_strtolower(self::STEPS[$key]).' '.$row['steps'][$key], array_keys(self::STEPS));

            return sprintf('%s: %d%s, z toho %s', $name, $row['people'], WeeklyReport::change($row['people'], $row['before']), implode(', ', $steps));
        };
        $lines = [];
        foreach ($chats['rows'] as $key => $row) {
            $lines[] = $said(Track::CHATS[$key], $row);
        }
        $lines = $lines ?: ['Z žádného chatu nikdo nepřišel.'];
        if ($chats['landing']) {
            $lines[] = 'Kam je posílají: '.implode(', ', array_map(fn (string $path) => $path.' ('.$chats['landing'][$path].')', array_slice(array_keys($chats['landing']), 0, 5)));
        }
        $lines[] = $said('Stránka Tisk modelu z AI (odkudkoli)', $chats['page']);

        return $lines;
    }
}
