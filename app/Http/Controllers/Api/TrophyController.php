<?php

namespace App\Http\Controllers\Api;

use App\Domain\Farm\FarmGate;
use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\OrderService;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophyGallery;
use App\Domain\Tools\TrophyMaker;
use App\Domain\Tools\TrophySeries;
use App\Domain\Tools\TrophySideRefused;
use App\Http\Controllers\Controller;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The API of /tools/trophy (docs/AX.md): a trophy from a ready-made figure or the customer's own model (make), another base
 * name or height (base), the price of one piece or of a series against the fixed prices of the size (quote), the pieces of a series
 * and its orders (series*). The photo way is the figure generator's own API; its files come here only for base, quote and series.
 * The domain is App\Domain\Tools\TrophyMaker and TrophySeries.
 */
class TrophyController extends Controller
{
    /** GET /trophy/figure/{key}.png → the picture of a ready-made figure (the tile of the window) */
    public function figure(string $key): BinaryFileResponse
    {
        $path = TrophyGallery::previewPath($key);
        abort_unless($path !== null, 404);

        return response()->file($path, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400']);
    }

    /**
     * GET /api/trophy/fit?target_mm=&names=&name=&dedication=&count=&pedestal= → whether every line fits a plaque, by the real width of the text in the font
     * of the models, and how wide the plaque has to be (`plaque_w`, to send with the piece). The lines are those of the textarea (one line one piece,
     * "Jan Novák; Hráč sezóny"); with none, the name and the second line of the tiles stand for the pieces. `pedestal` is the base: the plate of
     * the round plinth and the face of the hexagon are narrower than the square plinth's (TrophySeries::faceMax, docs/AX.md §12).
     *
     * A line may carry its placing and colour ("Jan Novák; kapitán; 1. místo", docs/AX.md §18): `place_side` is the side the placings are
     * lettered on, the front unless said (`lines[i].place` says whether each fits), `colors` which of gold, silver and bronze the farm has a spool for now.
     */
    public function fit(Request $request, TrophySeries $series): JsonResponse
    {
        $data = $request->validate(['target_mm' => ['nullable', 'numeric', 'min:10', 'max:1000'], 'names' => ['nullable', 'string', 'max:6000'], 'name' => ['nullable', 'string', 'max:24'], 'dedication' => ['nullable', 'string', 'max:40'], 'count' => ['nullable', 'integer', 'min:1', 'max:'.TrophySeries::MAX_PIECES], 'pedestal' => ['nullable', 'string', 'max:20'], 'place_side' => ['nullable', 'in:'.implode(',', TrophySeries::PLACE_SIDES)]] + $this->sideRules(200));
        $rows = TrophySeries::parse((string) ($data['names'] ?? ''), (int) ($data['count'] ?? 1));
        $rows = array_map(fn ($r) => ['name' => $r['name'] ?? ($data['name'] ?? ''), 'dedication' => $r['dedication'] ?? ($data['dedication'] ?? ''), 'place' => $r['place'] ?? ''], array_slice($rows, 0, TrophySeries::MAX_PIECES));

        // the lettering of the other sides (`sides[back][]=…`): the back grows the base like a piece's lines, a side line no face holds is refused
        $sides = TrophyMaker::cleanSides($data['sides'] ?? null, (string) ($data['pedestal'] ?? TrophyMaker::DEFAULT_TYPE));
        foreach ((array) ($data['sides'] ?? []) as $side => $two) {
            // what the cleaning would cut is said as too long, not cut in silence
            if (isset($sides[$side]) && (mb_strlen(trim((string) ($two[0] ?? ''))) > 24 || mb_strlen(trim((string) ($two[1] ?? ''))) > 40)) {
                $sides[$side] = [trim((string) ($two[0] ?? '')), trim((string) ($two[1] ?? ''))];
            }
        }

        return response()->json($series->plan($rows, (float) ($data['target_mm'] ?? TrophyMaker::DEFAULT_MM), $data['pedestal'] ?? null, $sides, $data['place_side'] ?? TrophySeries::DEFAULT_PLACE_SIDE)
            + ['max_pieces' => TrophySeries::MAX_PIECES, 'pieces' => count($rows), 'colors' => TrophyColors::offer(), 'others' => TrophyColors::others()]);
    }

    /**
     * POST /api/trophy/make {figure|file|generation, pedestal?, pedestal_h?, name?, dedication?, style?, faces?, target_mm?} → 201 {file}: a ready-made figure,
     * the customer's model, or a figure made from a description (the token of its finished text generation) with a base
     */
    public function make(Request $request, TrophyMaker $maker): JsonResponse
    {
        $data = $request->validate(array_merge(['figure' => ['required_without_all:file,generation', 'nullable', 'in:'.implode(',', TrophyGallery::accepted())], 'file' => ['required_without_all:figure,generation', 'nullable', 'uuid'],
            'generation' => ['required_without_all:figure,file', 'nullable', 'string', 'max:16']], $this->optionRules())) + $this->sidesSaid($request);
        // looked up before the try: a missing file is a 404, not a failed make (ModelNotFoundException is a RuntimeException)
        $described = empty($data['figure']) && empty($data['file']) ? GenerationRequest::where('token', $data['generation'])->where('status', 'done')->firstOrFail() : null;
        // the generation says "done" a second or two before its model is measured and ready: the page asks at once and got a 404
        // ("spadlo to", the owner 3 Dec 2026, twice: only a second try with the same words worked). Wait for the model here.
        for ($i = 0; $described !== null && TrophyMaker::isTextFigure($described) && $i < 2 * (int) config('tools.trophy_ready_wait_s', 30); $i++) {
            $model = $described->resultFile?->refresh();
            if (! $model || $model->isReady() || $model->status === ModelFile::STATUS_FAILED) {
                break;
            }
            usleep(500_000);
        }
        abort_unless($described === null || (TrophyMaker::isTextFigure($described) && $described->resultFile?->isReady()), 404);
        $upload = empty($data['figure']) && $described === null ? ModelFile::where('uuid', $data['file'])->firstOrFail() : null;
        abort_unless($upload === null || ($upload->isReady() && $this->owns($request, $upload)), 404);
        try {
            if (! empty($data['figure']) || $described !== null) {
                $session = $this->session($request);
                abort_unless($request->user() || $session, 403);
                $owner = ['owner_user_id' => $request->user()?->id, 'anonymous_session_id' => $request->user() ? null : $session->id];
                // the token of a generation is its secret (as for its state and its result): whoever has it may make a trophy of the figure
                $file = $described !== null ? $maker->fromGeneration($described, $owner, $data) : $maker->fromGallery((string) TrophyGallery::resolve($data['figure']), $owner, $data);
            } else {
                $file = $maker->fromFile($upload, $data);
            }
        } catch (TrophySideRefused $e) {
            return $this->sideRefused($e);
        } catch (\RuntimeException $e) {
            Log::warning('Trophy could not be made', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'trophy_failed', 'message' => __('trophy.error.failed')], 422);
        }
        Track::event('trophy_made', $file, ['figure' => $data['figure'] ?? ($described !== null ? 'text' : 'upload')]);

        return response()->json(['file' => UploadController::describe($file)], 201);
    }

    /** POST /api/trophy/{file}/base {…} → 201 {file}: another base, name or height of a trophy made here or of a figure from a photo, from the closed figure kept beside it */
    public function base(Request $request, ModelFile $modelFile, TrophyMaker $maker, PedestalChanger $changer): JsonResponse
    {
        $modelFile = TrophySeries::sourceOf($modelFile);
        abort_unless($modelFile->isReady() && $this->owns($request, $modelFile), 404);
        $data = $request->validate($this->optionRules()) + $this->sidesSaid($request);
        try {
            if (TrophyMaker::isMade($modelFile)) {
                $new = $maker->remake($modelFile, $data + TrophyMaker::state($modelFile));
            } elseif (($pet = $changer->petState($modelFile)) !== null) {
                $new = $changer->changePet($modelFile, ['type' => $data['pedestal'] ?? $pet['type'], 'name' => $data['name'] ?? null, 'dedication' => $data['dedication'] ?? null, 'name_side' => $pet['name_side'], 'pedestal_h' => $data['pedestal_h'] ?? null]);
            } elseif (($fig = $changer->state($modelFile)) !== null) {
                // the other sides: what the request says (an empty list takes them away), else what the figure has
                $new = $changer->change($modelFile, ['type' => $data['pedestal'] ?? $fig['type'], 'name' => $data['name'] ?? null, 'dedication' => $data['dedication'] ?? null, 'sides' => array_key_exists('sides', $data) ? $data['sides'] : $fig['sides'], 'pedestal_h' => $data['pedestal_h'] ?? null, 'plaque_w' => $data['plaque_w'] ?? null,
                    // the colour of the figure: what the request says (nothing said = the one the figure has)
                    'figure_color' => array_key_exists('figure_color', $data) ? $data['figure_color'] : ($modelFile->tool_params['figure_color'] ?? null),
                    // the placing in front: what the request says (nothing said = the one the figure has)
                    'place' => array_key_exists('place', $data) ? $data['place'] : ($fig['place'] ?? null),
                    // the series' taller base: what the request says (nothing said = as the figure has it)
                    'series_placed' => array_key_exists('series_placed', $data) ? (bool) $data['series_placed'] : $fig['series_placed']], 'keep', (int) $fig['sink'], (bool) $fig['tidy']);
            } else {
                abort(404);
            }
        } catch (TrophySideRefused $e) {
            return $this->sideRefused($e);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => 'trophy_failed', 'message' => __('trophy.error.failed')], 422);
        }

        return response()->json(['file' => UploadController::describe($new)], 201);
    }

    /**
     * GET /api/trophy/{file}/quote?copies=1,1,2&material= → the price of the pieces (the number of pieces of each distinct line): one piece is the
     * fixed price of its size (the statue prices), more are pieces × the band of the figure (`unit`, `total`; docs/AX.md §19); `inquiry` when the
     * farm has no band for the figure's size
     */
    public function quote(Request $request, ModelFile $modelFile, TrophySeries $series): JsonResponse
    {
        abort_unless($modelFile->isReady(), 404);
        $data = $request->validate(['copies' => ['nullable', 'string', 'max:200', 'regex:/^[0-9]{1,2}(,[0-9]{1,2})*$/'], 'material' => ['nullable', 'string', 'max:40']]);
        $copies = array_map('intval', explode(',', $data['copies'] ?? '1'));
        if (min($copies) < 1 || array_sum($copies) > TrophySeries::MAX_PIECES) {
            return response()->json(['error' => 'too_many', 'message' => __('trophy.error.too_many', ['max' => TrophySeries::MAX_PIECES])], 422);
        }
        try {
            $quote = $series->quote($modelFile, $copies, $request->user(), $this->session($request), $data['material'] ?? null);
        } catch (\Throwable $e) {
            Log::warning('Trophy quote failed', ['error' => $e->getMessage()]);
            $quote = null;
        }

        return response()->json(['quote' => $quote]);
    }

    /**
     * POST /api/trophy/series/piece {file, token, name?, dedication?, place?, place_side?, color?, series_placed?} → 201 {file, color, color_missing}: one piece of a
     * series (a base with this name from the closed figure). `place` is its placing, lettered on the side `place_side` (the front unless said:
     * the big first line over the name and the second line); `series_placed` that some piece of the series has three lines in front, so every
     * piece stands on that taller base (docs/AX.md §18.2; nothing said = as the trophy on the page was made);
     * `color` (gold, silver, bronze) the colour of its figure and lettering. A colour the farm has no spool for is not given: the piece comes in
     * the colours a trophy always had and `color_missing` names what was asked.
     */
    public function piece(Request $request, TrophySeries $series): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'uuid'], 'token' => ['required', 'regex:/^[A-Za-z0-9-]{16,64}$/'], 'name' => ['nullable', 'string', 'max:24'], 'dedication' => ['nullable', 'string', 'max:40'], 'target_mm' => ['nullable', 'numeric', 'min:10', 'max:1000'], 'plaque_w' => ['nullable', 'numeric', 'min:30', 'max:'.TrophySeries::FACE_MAX_MM],
            'place' => ['nullable', 'string', 'max:24'], 'place_side' => ['nullable', 'in:'.implode(',', TrophySeries::PLACE_SIDES)], 'color' => ['nullable', TrophyColors::rule()],
            'series_placed' => ['nullable', 'boolean'], 'own_lines' => ['nullable', 'boolean']]);
        // the pieces of a tournament set (docs/AX.md §20) say their lines as they are: an empty line is no line, never the trophy's on the page
        if ($request->boolean('own_lines')) {
            $data['name'] ??= '';
            $data['dedication'] ??= '';
        }
        $base = ModelFile::where('uuid', $data['file'])->firstOrFail();
        abort_unless($base->isReady() && $this->owns($request, TrophySeries::sourceOf($base)), 404);
        $placeSide = $data['place_side'] ?? TrophySeries::DEFAULT_PLACE_SIDE;
        $rows = [['name' => $data['name'] ?? '', 'dedication' => $data['dedication'] ?? '', 'place' => $data['place'] ?? '']];
        $source = TrophySeries::sourceOf($base);
        $target = (float) ($data['target_mm'] ?? TrophyMaker::state($source)['target_mm'] ?? TrophyMaker::DEFAULT_MM);
        // the base the piece stands on says how wide its face may be (the plate of the round plinth, the face of the hexagon)
        $type = TrophyMaker::state($source)['pedestal'] ?? $source->tool_params['pedestal'] ?? null;
        // the back of the base is common to the series and as wide as the front: the base of every piece has room for both
        $plan = $series->plan($rows, $target, $type, TrophyMaker::cleanSides(TrophyMaker::state($source)['sides'] ?? $source->tool_params['sides'] ?? null, (string) $type), $placeSide);
        if (($plan['lines'][0]['place']['fits'] ?? true) === false) {
            // the placing no face could hold: said by the name of its side (the front too), as the lettering of that side is
            return response()->json(['error' => 'side_too_long', 'side' => $placeSide, 'face_mm' => (float) $plan['face_max_mm'], 'message' => __('trophy.error.side_long', ['side' => __('trophy.side.'.$placeSide.'.on'), 'mm' => (int) $plan['face_max_mm']])], 422);
        }
        if (! $plan['fits']) {
            return response()->json(['error' => 'name_too_long', 'message' => __('trophy.error.name_too_long', ['max' => 24, 'mm' => (int) $plan['face_max_mm']])], 422);
        }
        try {
            // a row with a name and an empty second line ("Karel Dvořák; ; 2. místo": the empty field arrives as null) has no second line;
            // only a piece without a name of its own takes the file's
            $piece = $series->piece($base, $data['token'], $data['name'] ?? null, $data['dedication'] ?? (isset($data['name']) ? '' : null), isset($data['plaque_w']) ? (float) $data['plaque_w'] : $plan['plaque_w'], $data['place'] ?? null, $placeSide, $data['color'] ?? null,
                isset($data['series_placed']) ? (bool) $data['series_placed'] : null);
        } catch (TrophySideRefused $e) {
            return $this->sideRefused($e);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            Log::warning('Trophy piece failed', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'trophy_failed', 'message' => __('trophy.error.failed')], 422);
        }

        $about = (array) ($piece->tool_params['trophy_piece'] ?? []);

        return response()->json(['file' => UploadController::describe($piece), 'color' => $about['color'] ?? null, 'color_missing' => $about['color_missing'] ?? null], 201);
    }

    /**
     * POST /api/trophy/series/order {token, pieces: [{file, copies}], material?} → 201 {order, orders, quote}: ONE order for the whole series
     * (docs/AX.md §19): one price, one payment, one delivery; its pieces print as parts once it is paid. A series the farm has no band for is
     * refused here (`series_inquiry`): the page sends the inquiry instead. `orders` (the one order) is kept for a page of before.
     */
    public function order(Request $request, TrophySeries $series): JsonResponse
    {
        [$items, $copies, $token, $material] = $this->items($request);
        if (array_sum($copies) < 2) {
            return response()->json(['error' => 'not_series', 'message' => __('trophy.error.not_series')], 422);
        }
        if (! FarmGate::open($request->user())) {
            return response()->json(['error' => 'closed', 'message' => __('farm.refuse.closed')], 403);
        }
        $quote = $series->quote($items[0]['file'], $copies, $request->user(), $this->session($request), $material);
        if (! $quote || $quote['inquiry']) {
            return response()->json(['error' => 'series_inquiry', 'message' => __('trophy.inquiry.we_send')], 422);
        }
        // the same series ordered twice (a second click, the page sent again): the order that waits for its payment
        $open = FarmOrder::where('kind', FarmOrder::KIND_PRINT)->whereNull('paid_at')->where('status', FarmOrder::STATUS_AWAITING_CHOICES)->whereNotNull('series')->latest('id')
            ->when($request->user(), fn ($q) => $q->where('user_id', $request->user()->id), fn ($q) => $q->whereNull('user_id')->where('anonymous_session_id', $this->session($request)?->id))
            ->limit(20)->get()->first(fn (FarmOrder $o) => ($o->series['token'] ?? null) === $token);
        try {
            $order = $open ?? $series->order($items, $token, $request->user(), $request->user() ? null : $this->session($request), $material);
        } catch (FarmRefusal $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->text()], 422);
        }
        Track::event('trophy_series', $order->modelFile, ['pieces' => array_sum($copies), 'orders' => 1]);
        $one = ['url' => route('farm.orders.show', $order), 'copies' => array_sum($copies), 'note' => (string) $order->note, 'color' => $order->color?->displayName()];

        return response()->json(['quote' => $quote, 'order' => $one, 'orders' => [$one]], 201);
    }

    /**
     * POST /api/trophy/order {file, color?} → 201 {url, color, color_missing}: one trophy straight to its order (docs/AX.md §19.3). With a
     * colour (gold, silver, bronze) the order arrives with its spools chosen: the figure and the lettering from the farm's spool of that
     * colour, the base from the black of the same machine (TrophyColors::pick); the customer only pays. A colour the farm has no spool for
     * now (or none) leaves the colours to the order page, as for any model (`color_missing` says which was asked).
     */
    public function single(Request $request, OrderService $orders): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'uuid'], 'color' => ['nullable', TrophyColors::rule()], 'material' => ['nullable', 'string', 'max:40']]);
        $file = ModelFile::where('uuid', $data['file'])->firstOrFail();
        abort_unless($file->isReady() && $this->owns($request, TrophySeries::sourceOf($file)), 404);
        $print = TrophySeries::printFile(TrophySeries::sourceOf($file));
        abort_unless($print->isReady(), 409);
        $color = TrophyColors::known($data['color'] ?? null);
        $pick = $color !== null ? TrophyColors::pick($print, $color) : null;
        $session = $request->user() ? null : $this->session($request);
        try {
            $order = $orders->create($request->user(), $print, 'standard', 'standard', null, 1, 1.0, $pick['color'] ?? null, 'auto', null, null, null, null, $pick['parts'] ?? null, $data['material'] ?? null, null, $session);
        } catch (FarmRefusal $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->text()], 422);
        }
        Track::event('trophy_single', $print, ['color' => $color ?? 'other', 'preset' => $pick !== null]);

        return response()->json(['url' => route('farm.orders.show', $order), 'color' => $pick !== null ? $color : null, 'color_missing' => $color !== null && $pick === null ? $color : null], 201);
    }

    /** POST /api/trophy/series/inquiry {token, pieces, email, phone?, consent} → 201: no band for the figure's size, the operator prices the series by hand (mail); nothing is ordered */
    public function inquiry(Request $request, TrophySeries $series): JsonResponse
    {
        $request->validate(['email' => ['required', 'email', 'max:190'], 'phone' => ['nullable', 'string', 'max:40'], 'consent' => ['accepted']],
            ['email.required' => __('router.request.need_email'), 'email.email' => __('router.request.need_email'), 'consent.accepted' => __('router.request.need_consent')]);
        [$items, $copies, $token, $material] = $this->items($request);
        $quote = $series->quote($items[0]['file'], $copies, $request->user(), $this->session($request), $material)
            ?? ['count' => array_sum($copies), 'total' => 0.0, 'unit' => null, 'size_mm' => null, 'band_mm' => null, 'inquiry' => true, 'currency' => 'CZK'];
        $series->inquiry($items, $token, (string) $request->input('email'), $request->input('phone'), $quote);

        return response()->json(['ok' => true, 'message' => __('trophy.inquiry.sent')], 201);
    }

    /**
     * The pieces of a series order or inquiry as the request names them, every one checked: the visitor's, ready, marked with the token.
     *
     * @return array{0: list<array{file: ModelFile, copies: int, name: string, dedication: string, place: string, color: ?string}>, 1: list<int>, 2: string, 3: ?string}
     */
    private function items(Request $request): array
    {
        $data = $request->validate([
            'token' => ['required', 'regex:/^[A-Za-z0-9-]{16,64}$/'], 'material' => ['nullable', 'string', 'max:40'],
            'pieces' => ['required', 'array', 'min:1', 'max:'.TrophySeries::MAX_PIECES], 'pieces.*.file' => ['required', 'uuid'], 'pieces.*.copies' => ['required', 'integer', 'min:1', 'max:'.TrophySeries::MAX_PIECES],
        ]);
        $items = [];
        foreach ($data['pieces'] as $p) {
            $file = ModelFile::where('uuid', $p['file'])->firstOrFail();
            abort_unless($this->owns($request, $file) && ($file->tool_params['trophy_series'] ?? null) === $data['token'], 404);
            abort_unless(TrophySeries::printFile($file)->isReady(), 409);
            $items[] = ['file' => $file, 'copies' => (int) $p['copies'], 'name' => (string) ($file->tool_params['trophy_piece']['name'] ?? ''), 'dedication' => (string) ($file->tool_params['trophy_piece']['dedication'] ?? ''),
                'place' => (string) ($file->tool_params['trophy_piece']['place'] ?? ''), 'color' => TrophyColors::known($file->tool_params['trophy_piece']['color'] ?? null)];
        }
        $copies = array_column($items, 'copies');
        if (array_sum($copies) > TrophySeries::MAX_PIECES) {
            abort(response()->json(['error' => 'too_many', 'message' => __('trophy.error.too_many', ['max' => TrophySeries::MAX_PIECES])], 422));
        }

        return [$items, $copies, $data['token'], $data['material'] ?? null];
    }

    /** @return array<string, mixed> */
    private function optionRules(): array
    {
        return [
            'pedestal' => ['nullable', 'in:'.implode(',', array_unique(array_merge(TrophyMaker::TYPES, PedestalChanger::PET_TYPES)))],
            'pedestal_h' => ['nullable', 'numeric', 'min:0', 'max:'.PedestalChanger::HEIGHT_MAX], 'name' => ['nullable', 'string', 'max:24'], 'dedication' => ['nullable', 'string', 'max:40'],
            'style' => ['nullable', 'in:smooth,lowpoly'], 'faces' => ['nullable', 'integer', 'min:'.PedestalChanger::FACES_MIN, 'max:'.PedestalChanger::FACES_MAX],
            'target_mm' => ['nullable', 'numeric', 'min:'.TrophyMaker::MIN_MM, 'max:'.TrophyMaker::MAX_MM],
            'plaque_w' => ['nullable', 'numeric', 'min:30', 'max:'.TrophySeries::FACE_MAX_MM],
            // the colour of the figure and the lettering by a placing (TrophyColors); null = the colours a trophy always had
            'figure_color' => ['nullable', TrophyColors::rule()],
            // the placing as the big first line of the front over the name and the second line (docs/AX.md §18.2); null takes it away
            'place' => ['nullable', 'string', 'max:24'],
            // a series with a placing over a name and a second line in front somewhere: this trophy stands on that taller base (docs/AX.md §18.2)
            'series_placed' => ['nullable', 'boolean'],
        ] + $this->sideRules();
    }

    /**
     * The lettering of the other sides of the base: `sides: {back|left|right: [first line, second line]}` (TrophyMaker::SIDES; a side the
     * base does not have is dropped). The fit check takes longer lines (`$loose`) so that it can say they do not fit.
     *
     * @return array<string, mixed>
     */
    private function sideRules(int $loose = 0): array
    {
        $rules = ['sides' => ['nullable', 'array']];
        foreach (['back', 'left', 'right'] as $side) {
            $rules += ["sides.$side" => ['nullable', 'array', 'max:2'], "sides.$side.0" => ['nullable', 'string', 'max:'.($loose ?: 24)], "sides.$side.1" => ['nullable', 'string', 'max:'.($loose ?: 40)]];
        }

        return $rules;
    }

    /**
     * `sides` said with no line at all (an empty list: the page took the last one away) is a word too: the validator hands over only
     * the lines it checked, so an empty list would read as "not said" and the trophy would keep the sides it has.
     *
     * @return array{sides?: array<never, never>}
     */
    private function sidesSaid(Request $request): array
    {
        return $request->has('sides') ? ['sides' => []] : [];
    }

    /** 422 `side_too_long`: the lettering of one side does not fit its real width; the message names the side. */
    private function sideRefused(TrophySideRefused $e): JsonResponse
    {
        return response()->json(['error' => 'side_too_long', 'side' => $e->side, 'face_mm' => round($e->faceMm, 1), 'message' => $e->text()], 422);
    }

    private function session(Request $request): ?AnonymousSession
    {
        $session = $request->attributes->get('anon_session');

        return $session instanceof AnonymousSession && $session->exists ? $session : null;
    }

    /** The visitor's own file: their account's, or their anonymous session's. */
    private function owns(Request $request, ModelFile $file): bool
    {
        $user = $request->user();
        if ($file->owner_user_id !== null) {
            return $user !== null && ($file->owner_user_id === $user->id || $user->isAdmin());
        }

        return ($session = $this->session($request)) !== null && $file->anonymous_session_id === $session->id;
    }
}
