<?php

namespace App\Http\Controllers\Api;

use App\Domain\Tools\GiantInquiries;
use App\Domain\Tools\GiantStatue;
use App\Domain\Tools\ModelEditor;
use App\Engines\Exceptions\EngineException;
use App\Http\Controllers\Controller;
use App\Models\GiantInquiry;
use App\Models\ModelFile;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The API of the giant statue page (/tools/giant, docs/AW.md): the preview's planes and the price range, the cut, the fixed price after
 * it, the visitor's earlier designs and "write to me when it can be done". The domain is App\Domain\Tools\GiantStatue.
 */
class GiantController extends Controller
{
    /** GET /api/giant/plan?source=&height_cm=&base=&material= → the planes of the cut, the pieces at most, the wall, and the price range */
    public function plan(Request $request, GiantStatue $giant, GiantInquiries $inquiries): JsonResponse
    {
        $data = $request->validate(['source' => ['required', 'uuid'], 'height_cm' => ['required', 'numeric'], 'base' => ['nullable', 'in:none,plate'], 'material' => ['nullable', 'string', 'max:40']]);
        $src = $this->source($data['source']);
        try {
            $plan = $giant->plan($src, (float) $data['height_cm'], $data['base'] ?? 'none');
        } catch (EngineException) {
            return response()->json(['error' => 'edit_failed'], 422);
        }
        // above the inquiry line the page gets no money at all, only the days, the pieces and the weight (GiantInquiries::shown)
        $range = $plan['too_many'] || $plan['too_big'] ? null : $inquiries->shown($this->safely(fn () => $giant->range($src, $plan, $data['material'] ?? null)));

        return response()->json($plan + ['range' => $range, 'machines' => $range['machines'] ?? null, 'days' => $range['days'] ?? null]);
    }

    /** GET /api/giant/mine → the earlier designs of the visitor (at most twelve) */
    public function mine(Request $request, GiantStatue $giant): JsonResponse
    {
        return response()->json(['files' => $giant->mine($request->user(), $request->attributes->get('anon_session'))]);
    }

    /** POST /api/giant/cut {source, height_cm, base?, joint?, numbers?, wall?, finish?} → 201 {uuid}: the cut goes to the queue, the page asks /api/files/{uuid} */
    public function cut(Request $request, GiantStatue $giant, ModelEditor $editor): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'uuid'], 'height_cm' => ['required', 'numeric'], 'base' => ['nullable', 'in:none,plate'], 'joint' => ['nullable', 'in:pins,dovetail,none'],
            'numbers' => ['nullable', 'boolean'], 'wall' => ['nullable', 'numeric', 'min:0', 'max:6'], 'finish' => ['nullable', 'in:smooth,supports'],
        ]);
        $src = $this->source($data['source']);
        $session = $request->attributes->get('anon_session');
        // before anything is made: the plan says whether it can be done at all (the page checks too, this check cannot be skipped)
        try {
            $plan = $giant->plan($src, (float) $data['height_cm'], $data['base'] ?? 'none');
        } catch (EngineException) {
            return response()->json(['error' => 'edit_failed', 'message' => __('giant.error.edit_failed')], 422);
        }
        if ($plan['too_many'] || $plan['too_big']) {
            return response()->json(['error' => $plan['too_big'] ? 'too_big' : 'too_many_pieces', 'message' => __($plan['too_big'] ? 'giant.error.too_big' : 'giant.error.too_many_pieces', ['max' => $plan['max_parts']])], 422);
        }
        if (! $editor->available()) {
            return response()->json(['error' => 'edit_unavailable', 'message' => __('giant.error.unavailable')], 503);
        }
        if (! $giant->allowCut($session, $request->user())) {
            return response()->json(['error' => 'cut_limit', 'message' => __('giant.error.cut_limit')], 429);
        }
        try {
            $file = $giant->cut($src, $data + ['numbers' => $request->boolean('numbers', true)], $session, $request->user(), $editor);
        } catch (EngineException $e) {
            return response()->json(['error' => $e->getMessage(), 'message' => __('giant.error.'.($e->getMessage() === 'too_many_pieces' ? 'too_many_pieces' : 'edit_failed'), ['max' => config('farm.giant.max_parts')])], 422);
        }
        Track::event('giant_cut', $src, ['height_cm' => $plan['height_cm']]);

        return response()->json(['uuid' => $file->uuid], 201);
    }

    /** GET /api/giant/{file}/quote?material= → the fixed price of the cut (docs/AN.md §27 over the pieces); `quote` null when the farm cannot name one */
    public function quote(Request $request, ModelFile $modelFile, GiantStatue $giant, GiantInquiries $inquiries): JsonResponse
    {
        abort_unless(GiantStatue::isGiantFile($modelFile) && $modelFile->isReady(), 404);
        $data = $request->validate(['material' => ['nullable', 'string', 'max:40'], 'color' => ['nullable', 'integer']]);
        $quote = $inquiries->shown($this->safely(fn () => $giant->quote($modelFile, $request->user(), $request->attributes->get('anon_session'), $data['material'] ?? null)));

        return response()->json(['quote' => $quote]);
    }

    /**
     * POST /api/giant/{file}/inquiry {email, name?, phone?, note?, material?, consent}: a statue above the inquiry line (GiantInquiries) –
     * the operator sends an offer by e-mail. Only for the visitor's own cut file; one open inquiry per file and e-mail.
     */
    public function inquiry(Request $request, ModelFile $modelFile, GiantInquiries $inquiries): JsonResponse
    {
        abort_unless(GiantStatue::isGiantFile($modelFile) && $modelFile->isReady(), 404);
        $user = $request->user();
        $session = $request->attributes->get('anon_session');
        abort_unless($user ? (int) $modelFile->owner_user_id === (int) $user->id || $user->isAdmin() : ($session && (int) $modelFile->anonymous_session_id === (int) $session->id), 404);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'], 'name' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'], 'material' => ['nullable', 'string', 'max:40'], 'consent' => ['accepted'],
        ], ['email.required' => __('router.request.need_email'), 'email.email' => __('router.request.need_email'), 'consent.accepted' => __('router.request.need_consent')]);
        $open = GiantInquiry::where('model_file_id', $modelFile->id)->where('email', strtolower(trim($data['email'])))->where('status', GiantInquiry::STATUS_NEW)->exists();
        if (! $open) {
            $calc = $this->safely(fn () => $inquiries->calculated($modelFile, $user, $session, $data['material'] ?? null));
            $inquiries->create($modelFile, $data, $user, $session, $calc);
            Track::event('giant_inquiry', $modelFile, ['height_cm' => $modelFile->tool_params['height_cm'] ?? null]);
        }

        return response()->json(['ok' => true, 'message' => __('giant.inquiry.sent')], 201);
    }

    /**
     * POST /api/giant/{file}/color {hex}: the colour picked for the statue; it goes on the cut file the way a tool's one colour does, and the order
     * opens on the spool nearest to it (OrderController::preselect).
     */
    public function color(Request $request, ModelFile $modelFile): JsonResponse
    {
        abort_unless(GiantStatue::isGiantFile($modelFile), 404);
        $data = $request->validate(['hex' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        $hex = strtolower($data['hex']);
        $params = (array) $modelFile->tool_params;
        $params['part_colors'] = ['body' => ['code' => $hex, 'hex' => $hex]];
        $modelFile->forceFill(['tool_params' => $params])->save();

        return response()->json(['ok' => true]);
    }

    /** POST /api/giant/later {email, consent, text?}: "write to me when it can be done" after the cut failed. Nothing is sent, no person is promised. */
    public function later(Request $request, GiantStatue $giant): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190'], 'consent' => ['accepted'], 'text' => ['nullable', 'string', 'max:500']],
            ['email.required' => __('router.request.need_email'), 'email.email' => __('router.request.need_email'), 'consent.accepted' => __('router.request.need_consent')]);
        $giant->later($request, $data['email'], trim('giant statue '.($data['text'] ?? '')));

        return response()->json(['ok' => true, 'message' => __('giant.later.sent')]);
    }

    private function source(string $uuid): ModelFile
    {
        $src = ModelFile::where('uuid', $uuid)->firstOrFail();
        abort_unless($src->isReady() && $src->absoluteStlPath() && is_array($src->bbox), 404);

        return $src;
    }

    /** A price the page cannot get is no failure of the page: it keeps its range. */
    private function safely(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('Giant statue price failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }
}
