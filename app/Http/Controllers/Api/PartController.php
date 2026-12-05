<?php

namespace App\Http\Controllers\Api;

use App\Domain\Design\PartDesign;
use App\Domain\Farm\OrderService;
use App\Domain\Generation\PassLog;
use App\Domain\Generation\Refusals;
use App\Domain\Intake\IntakeDesign;
use App\Domain\Intake\IntakeService;
use App\Http\Controllers\Controller;
use App\Models\GenerationRequest;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The tool page of a technical part (/tools/part, docs/AV.md round 2): a question about the two or three dimensions the part
 * cannot be made without (with an estimate to confirm), the design itself, the part's colour and "write to me when it can be done".
 * The photos are screened as the bust's are; the intake of the home page's router is the one record of the wish.
 */
class PartController extends Controller
{
    /** The fields every call may carry: the sentence, the intake of this visit and the three photos. */
    private function rules(Request $request): array
    {
        $photo = ['nullable', 'image', 'max:'.(GenerationController::PHOTO_MB * 1024)];
        $any = $request->hasFile('image') || $request->hasFile('image_place') || $request->hasFile('image_ruler');

        return [
            'text' => ['nullable', 'string', 'max:'.IntakeService::TEXT_MAX], 'intake' => ['nullable', 'string', 'max:24'],
            'image' => $photo, 'image_place' => $photo, 'image_ruler' => $photo,
            // the box must be ticked once for a photo; a signed-in customer who ticked it before needs no tick again
            'consent' => $any && ! $request->user()?->photo_consent_at ? ['accepted'] : ['nullable'],
        ];
    }

    private function unavailable(): ?JsonResponse
    {
        return IntakeDesign::paramEnabled() ? null : response()->json(['error' => 'unavailable', 'message' => __('part.unavailable')], 503);
    }

    /** What stops a call at once: no words and no photo. */
    private function needInput(Request $request): ?JsonResponse
    {
        $words = mb_strlen(trim((string) $request->input('text'))) >= 3;
        $photo = $request->hasFile('image') || $request->hasFile('image_place') || $request->hasFile('image_ruler') || (bool) $request->input('intake');

        return $words || $photo ? null : response()->json(['error' => 'need_input', 'message' => __('part.need_input')], 422);
    }

    /** A signed-in customer's ticked box is remembered with the account, as the bust's page does. */
    private function rememberConsent(Request $request): void
    {
        if ($request->user() && $request->boolean('consent') && ($request->hasFile('image') || $request->hasFile('image_place') || $request->hasFile('image_ruler'))) {
            $request->user()->forceFill(['photo_consent_at' => now()])->save();
        }
    }

    /**
     * The call with its texts kept (PassLog, docs/X.md §11): the sentence as typed, what was asked back or why it was refused.
     *
     * @param  \Closure(): JsonResponse  $run
     */
    private function logged(Request $request, string $step, \Closure $run): JsonResponse
    {
        $pass = PassLog::begin($request, $step)->page('part', 'scad');
        try {
            $response = $run();
        } catch (\Throwable $e) {
            $pass->crashed($e);
            throw $e;
        }
        $body = (array) $response->getData(true);
        if ($step === 'part_ask' && $response->isSuccessful()) {
            $pass->understood(array_intersect_key($body, array_flip(['ok', 'why', 'questions', 'note'])));
        }
        $pass->option('intake', $body['intake'] ?? null)->close($response);

        return $response;
    }

    /** A refused photo in the words of this page (Refusals): the part itself, its place, the part beside a ruler. */
    private static function photoRefused(array $refused, string $intake): JsonResponse
    {
        return response()->json(['error' => 'photo_rejected', 'reason' => $refused['reason'], 'view' => $refused['view'], 'intake' => $intake]
            + Refusals::answer('part', Refusals::photoCode((string) $refused['reason'])), 422);
    }

    /** POST /api/part/ask {text?, intake?, image?, image_place?, image_ruler?, consent?} → the questions with estimates */
    public function ask(Request $request, PartDesign $part): JsonResponse
    {
        return $this->logged($request, 'part_ask', fn () => $this->asked($request, $part));
    }

    private function asked(Request $request, PartDesign $part): JsonResponse
    {
        if ($off = $this->unavailable()) {
            return $off;
        }
        $request->validate($this->rules($request), GenerationController::photoMessages());
        if ($none = $this->needInput($request)) {
            return $none;
        }
        $this->rememberConsent($request);
        $intake = $part->intake($request, $request->input('intake'), (string) $request->input('text'));
        if ($refused = $part->photos($intake, $request)) {
            return self::photoRefused($refused, $intake->token);
        }
        $clean = $part->ask($intake->refresh());

        return response()->json(['intake' => $intake->token] + PartDesign::forPage($clean, app()->getLocale()));
    }

    /** POST /api/part/design {text?, intake?, answers?: {key: number}, images…, pay?} → 201 {generation, intake} */
    public function design(Request $request, PartDesign $part, IntakeDesign $design): JsonResponse
    {
        return $this->logged($request, 'part_design', fn () => $this->designed($request, $part, $design));
    }

    private function designed(Request $request, PartDesign $part, IntakeDesign $design): JsonResponse
    {
        if ($off = $this->unavailable()) {
            return $off;
        }
        $request->validate($this->rules($request) + ['answers' => ['nullable', 'array', 'max:5'], 'answers.*' => ['nullable', 'numeric'], 'pay' => ['nullable', 'boolean']], GenerationController::photoMessages());
        if ($none = $this->needInput($request)) {
            return $none;
        }
        $this->rememberConsent($request);
        $intake = $part->intake($request, $request->input('intake'), (string) $request->input('text'));
        if ($refused = $part->photos($intake, $request)) {
            return self::photoRefused($refused, $intake->token);
        }
        $intake->refresh();
        $reason = $design->startParam($intake, PartDesign::answers($intake, (array) $request->input('answers', [])), $request->ip(), $request->attributes->get('anon_session'), $request->user(), $request->boolean('pay'), 'part');
        if ($reason !== null) {
            if (in_array($reason, IntakeDesign::TOLD, true)) {
                $e = $design->last;

                return response()->json([
                    'error' => $reason, 'intake' => $intake->token, 'message' => IntakeDesign::sentence($reason, $intake->locale, $e), 'can_pay' => $reason === IntakeDesign::PAY,
                    'login_url' => $reason === IntakeDesign::GUEST_LIMIT ? route('login') : null,
                ], 429);
            }

            return response()->json(['error' => $reason, 'intake' => $intake->token, 'message' => $reason === IntakeDesign::OFF ? __('part.unavailable') : IntakeDesign::sentence($reason, $intake->locale)], $reason === IntakeDesign::OFF ? 503 : 422);
        }
        $generation = GenerationRequest::where('token', (string) $intake->refresh()->answer['design']['generation'])->firstOrFail();
        Track::event('generate', $generation, ['kind' => 'scad']);

        return response()->json(['generation' => GenerationController::describe($generation), 'intake' => $intake->token], 201);
    }

    /**
     * POST /api/part/later {intake?, text?, email, consent}: "write to me when it can be done" after the machine could not. Nothing is sent
     * to the customer and no person is promised.
     */
    public function later(Request $request, PartDesign $part): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'], 'consent' => ['accepted'], 'intake' => ['nullable', 'string', 'max:24'], 'text' => ['nullable', 'string', 'max:'.IntakeService::TEXT_MAX],
        ], ['email.required' => __('router.request.need_email'), 'email.email' => __('router.request.need_email'), 'consent.accepted' => __('router.request.need_consent')]);
        $intake = $part->intake($request, $data['intake'] ?? null, (string) ($data['text'] ?? ''));
        $part->later($intake, $data['email']);

        return response()->json(['ok' => true, 'message' => __('part.later.sent')]);
    }

    /**
     * GET /api/part/{generation}/quote?copies=&material=: the binding price the waiting order of this part would show at once
     * (OrderService::quoteForFile, docs/AN.md §27), in crowns, so the page can say "Objednat za X Kč" before the order exists;
     * `quote` is null when the farm does not price before the slice or has no machine for the part (the page keeps its range).
     */
    public function quote(Request $request, GenerationRequest $generation, OrderService $orders): JsonResponse
    {
        abort_unless($generation->type === 'scad' && $generation->status === 'done' && $generation->resultFile, 404);
        $data = $request->validate(['copies' => ['nullable', 'integer', 'min:1', 'max:1000'], 'material' => ['nullable', 'string', 'max:40']]);
        try {
            $quote = $orders->quoteForFile($generation->resultFile, $request->user(), $request->attributes->get('anon_session'), (int) ($data['copies'] ?? 1), $data['material'] ?? null);
        } catch (\Throwable $e) {
            // a price the page cannot get is no failure of the page: it keeps the range from the estimate
            Log::warning('Part quote failed', ['generation' => $generation->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            $quote = null;
        }

        return response()->json(['quote' => $quote]);
    }

    /**
     * POST /api/part/{generation}/color {hex}: the colour the customer picked for the part. It goes on the part's file the way a
     * tool's one colour does, and the order opens on the spool nearest to it. The token of the generation is the secret.
     */
    public function color(Request $request, GenerationRequest $generation): JsonResponse
    {
        abort_unless($generation->type === 'scad' && $generation->status === 'done' && $generation->resultFile, 404);
        $data = $request->validate(['hex' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        $hex = strtolower($data['hex']);
        $file = $generation->resultFile;
        $params = (array) $file->tool_params;
        $params['part_colors'] = ['body' => ['code' => $hex, 'hex' => $hex]];
        $file->forceFill(['tool_params' => $params])->save();

        return response()->json(['ok' => true]);
    }
}
