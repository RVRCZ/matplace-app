<?php

namespace App\Domain\Tools;

use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Generation\PedestalChanger;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;

/**
 * A series of trophies with names (/tools/trophy, docs/AX.md): the figure is made once, every name is a base of its own from the
 * same closed figure (no new generation). The page makes the pieces one by one (piece()), asks the price of the whole
 * (quote()) and then either opens the orders (orders()) or, when the computed price is not lower than the fixed prices of the
 * size, sends the operator an inquiry (inquiry()).
 *
 * One piece = one model file with its coloured twin; every distinct name is one order whose copies are the pieces with that name
 * ("series" fallback of docs/AX.md: a part of an order is one filament, a piece with three colours is no part). The orders of a
 * series share `series_token` in the note and the file's tool_params.
 */
final class TrophySeries
{
    public const MAX_PIECES = 50;

    /** The conservative width of one character of the name in the font (Montserrat bold, em ≈ cap height / 0.7, average advance 0.62 em). */
    private const CHAR_PER_CAP = 0.886;

    /** The smallest capital height the engine sets a line in (pet_kind.MIN_CAP): under it the line is a smudge. */
    private const MIN_CAP_MM = 3.0;

    public function __construct(private readonly TrophyMaker $maker, private readonly PedestalChanger $changer, private readonly OrderService $orders, private readonly OrderFlow $flow) {}

    /**
     * The lines of the textarea as pieces. "Jan Novák; Hráč sezóny" is a name and a second line; an empty line is dropped. No
     * line at all = `$count` pieces of the figure as it stands (name null = the file's own).
     *
     * @return list<array{name: ?string, dedication: ?string}>
     */
    public static function parse(string $text, int $count = 1): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$name, $second] = array_pad(array_map('trim', explode(';', $line, 2)), 2, '');
            $rows[] = ['name' => $name, 'dedication' => $second];
        }

        return $rows ?: array_fill(0, max(1, $count), ['name' => null, 'dedication' => null]);
    }

    /**
     * How many characters a line of a plaque takes before it is set smaller than the engine's minimum, from the front of the plaque
     * (mesh_tool: 2.1 × the radius of the seat, which is at least 0.18 × the height asked for) – a conservative estimate, no Python.
     *
     * @return array{name: int, dedication: int, face_mm: float}
     */
    public static function fit(float $targetMm): array
    {
        $face = 2.1 * 0.18 * max(TrophyMaker::MIN_MM, min(TrophyMaker::MAX_MM, $targetMm));
        $chars = (int) floor(0.86 * $face / (self::MIN_CAP_MM * self::CHAR_PER_CAP));

        return ['name' => min(24, $chars), 'dedication' => min(40, $chars), 'face_mm' => round($face, 1)];
    }

    /** The first line that does not fit: [index, which, limit], or null. */
    public static function tooLong(array $rows, float $targetMm): ?array
    {
        $limit = self::fit($targetMm);
        foreach ($rows as $i => $row) {
            if (mb_strlen((string) $row['name']) > $limit['name']) {
                return [$i, 'name', $limit['name']];
            }
            if (mb_strlen((string) $row['dedication']) > $limit['dedication']) {
                return [$i, 'dedication', $limit['dedication']];
            }
        }

        return null;
    }

    /** The distinct lines with how many pieces carry each: [{name, dedication, copies}] in the order of first appearance. */
    public static function groups(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = mb_strtolower((string) $row['name']."\n".(string) $row['dedication']);
            $out[$key] ??= ['name' => $row['name'], 'dedication' => $row['dedication'], 'copies' => 0];
            $out[$key]['copies']++;
        }

        return array_values($out);
    }

    /** The file the order is made of: the coloured twin when the figure has one and it did not fail, else the file itself. */
    public static function printFile(ModelFile $f): ModelFile
    {
        return ModelPainter::twinOf($f) ?? $f;
    }

    /** The model a coloured twin was made over (a trophy's own file, or the generated figure). */
    public static function sourceOf(ModelFile $f): ModelFile
    {
        for ($hops = 0; $f->origin === 'paint' && $f->origin_ref && $hops < 5; $hops++) {
            $f = ModelFile::where('uuid', $f->origin_ref)->first() ?? $f;
            if ($f->origin !== 'paint') {
                break;
            }
        }

        return $f;
    }

    /**
     * One piece of a series: the base file with this name on its base (the figure of $base is not generated again). A name that is
     * the one $base already has is the file itself, only marked as a piece of the series.
     *
     * @throws \RuntimeException the base could not be made
     */
    public function piece(ModelFile $base, string $token, ?string $name, ?string $dedication): ModelFile
    {
        $base = self::sourceOf($base);
        $now = $this->namesOf($base);
        $same = ($name === null && $dedication === null) || ($name === $now['name'] && ($dedication ?? '') === $now['dedication']);
        if ($same && ! empty($base->tool_params['trophy_series'])) {
            // the same line twice is the same piece: one file, copies on its order
            return $base;
        }
        $piece = $same ? $base : $this->make($base, $name ?? $now['name'], $dedication ?? $now['dedication']);
        $this->mark($piece, $token, $name ?? $now['name'], $dedication ?? $now['dedication']);

        return $piece->refresh();
    }

    /** @return array{name: string, dedication: string} */
    private function namesOf(ModelFile $f): array
    {
        $own = (array) $f->tool_params;
        $state = TrophyMaker::isMade($f) ? null : ($this->changer->petState($f) ?? $this->changer->state($f));

        return ['name' => (string) ($state['name'] ?? $own['name'] ?? ''), 'dedication' => (string) ($state['dedication'] ?? $own['dedication'] ?? '')];
    }

    private function make(ModelFile $base, string $name, string $dedication): ModelFile
    {
        if (TrophyMaker::isMade($base)) {
            return $this->maker->remake($base, ['name' => $name, 'dedication' => $dedication] + TrophyMaker::state($base));
        }
        $own = (array) $base->tool_params;
        if (($pet = $this->changer->petState($base)) !== null) {
            return $this->changer->changePet($base, ['type' => $pet['type'], 'name' => $name, 'dedication' => $dedication, 'name_side' => $pet['name_side'], 'pedestal_h' => $pet['pedestal_h']]);
        }
        $fig = $this->changer->state($base);
        if ($fig === null) {
            throw new \InvalidArgumentException('not a figure');
        }

        return $this->changer->change($base, ['type' => $fig['type'], 'name' => $name, 'dedication' => $dedication, 'pedestal_h' => $fig['pedestal_h']], 'keep', (int) $fig['sink'], (bool) $fig['tidy'], (int) ($own['cut_shift'] ?? 0), (int) ($own['pitch'] ?? 0));
    }

    /** The piece and its coloured twin carry the token of the series: from then on they are priced by computation, not by the fixed price of the size. */
    private function mark(ModelFile $piece, string $token, string $name, string $dedication): void
    {
        foreach (array_filter([$piece, ModelPainter::twinOf($piece)]) as $f) {
            $f->forceFill(['tool_params' => (array) $f->tool_params + ['trophy_series' => $token, 'trophy_piece' => ['name' => $name, 'dedication' => $dedication]]])->save();
        }
    }

    /**
     * What the series costs: the computed print price of every piece (the order's own price function, docs/AN.md §27) against the fixed
     * prices of the size. One piece is the fixed price itself. Pieces with a name of their own are priced as the file at hand, one by one
     * (the names change the grams by a gram or two; the orders are priced on their own file).
     *
     * @param  list<int>  $copies  the pieces of each distinct line
     * @return array{count: int, total: float, tier_total: float, discount: float, inquiry: bool, currency: string}|null  null when the farm cannot name a price
     */
    public function quote(ModelFile $file, array $copies, ?User $user, ?AnonymousSession $session, ?string $material = null): ?array
    {
        $count = array_sum($copies);
        $file = self::printFile($file);
        if ($count < 1) {
            return null;
        }
        if ($count === 1) {
            $q = $this->orders->quoteForFile($file, $user, $session, 1, $material);

            return $q ? ['count' => 1, 'total' => (float) $q['total'], 'tier_total' => (float) $q['total'], 'discount' => 0.0, 'inquiry' => false, 'currency' => $q['currency']] : null;
        }
        $as = clone $file;
        $as->tool_params = (array) $file->tool_params + ['trophy_series' => 'quote'];
        $total = 0.0;
        $tier = 0.0;
        $inquiry = false;
        $cache = [];
        foreach ($copies as $n) {
            $q = $cache[$n] ??= $this->orders->quoteForFile($as, $user, $session, (int) $n, $material);
            if (! $q) {
                return null;
            }
            $total += (float) $q['total'];
            $tier += (float) ($q['series']['tier_total'] ?? $q['total']);
            $inquiry = $inquiry || ! empty($q['series']['inquiry']);
        }
        // the discount is the fixed prices minus the computation, over the whole series; no discount to give = the series is priced by hand
        $discount = round($tier - $total, 2);

        return ['count' => $count, 'total' => round($total, 2), 'tier_total' => round($tier, 2), 'discount' => max(0.0, $discount), 'inquiry' => $inquiry || $discount <= 0, 'currency' => 'CZK'];
    }

    /**
     * One order for every distinct line: the pieces with that name are its copies. They are made together, one request: the daily limit
     * counts a series once. The note names the series, the number of the first piece and the names.
     *
     * @param  list<array{file: ModelFile, copies: int, name: string, dedication: string}>  $items
     * @return list<FarmOrder>
     */
    public function orders(array $items, string $token, ?User $user, ?AnonymousSession $session, ?string $material = null): array
    {
        $total = array_sum(array_column($items, 'copies'));
        $made = [];
        $n = 1;
        foreach ($items as $item) {
            $line = trim($item['name'].($item['dedication'] !== '' ? '; '.$item['dedication'] : ''));
            $first = $n;
            $n += $item['copies'];
            $note = __('trophy.order.note', ['from' => $first, 'to' => $n - 1, 'of' => $total, 'names' => $line !== '' ? $line : '—', 'token' => substr($token, 0, 8)]);
            $made[] = $this->orders->create($user, self::printFile($item['file']), 'standard', 'standard', null, $item['copies'], 1.0, null, 'auto', null, null, null, null, null, $material, null, $session, ['note' => $note, 'series' => true]);
        }

        return $made;
    }

    /**
     * The series is priced by hand: the operator gets the lines and the contact, nothing is ordered and nobody pays (docs/AX.md).
     *
     * @param  list<array{file: ModelFile, copies: int, name: string, dedication: string}>  $items
     */
    public function inquiry(array $items, string $token, string $email, ?string $phone, array $quote): void
    {
        $lines = [__('trophy.inquiry.mail_contact', ['email' => $email, 'phone' => $phone ?: '—']), __('trophy.inquiry.mail_price', ['computed' => number_format((float) $quote['total'], 0, ',', ' '), 'fixed' => number_format((float) $quote['tier_total'], 0, ',', ' ')])];
        foreach ($items as $item) {
            $lines[] = $item['copies'].' × '.trim($item['name'].($item['dedication'] !== '' ? '; '.$item['dedication'] : '')).' ('.$item['file']->uuid.')';
        }
        $this->flow->alertAdmin(__('trophy.inquiry.mail_subject', ['n' => (int) $quote['count']]), null, $lines, 'problem', null, null, true);
    }
}
