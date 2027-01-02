<?php

namespace App\Http\Controllers\Api;

use App\Domain\Design\ScadDesigner;
use App\Domain\Generation\BustStyles;
use App\Domain\Generation\GenerationService;
use App\Domain\Generation\KeptPhotos;
use App\Domain\Generation\PassLog;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Generation\PhotoPrep;
use App\Domain\Generation\QuotaExceeded;
use App\Domain\Generation\Refusals;
use App\Domain\Generation\WishReader;
use App\Domain\Intake\IntakeDesign;
use App\Domain\Maty\PhotoRecheck;
use App\Domain\Tools\TrophyMaker;
use App\Engines\Exceptions\EngineException;
use App\Engines\Vision\VisionDescriber;
use App\Http\Controllers\Controller;
use App\Models\GenerationRequest;
use App\Support\Money;
use App\Support\Sms;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Rough 3D model from a photo (after /api/describe) or from text. Free, limited per day by count. */
class GenerationController extends Controller
{
    /**
     * The looks of a pet figurine: as the generator makes it, grown and smoothed like modelled clay (our own step), or
     * made of the photo redrawn as a cartoon figure first (the generator's image model, then its model).
     */
    public const PET_STYLES = ['realistic', 'miniature', 'cartoon', 'lowpoly'];

    /** The looks of a bust or a standing figure: as the generator made it (smooth), or faceted like cut from paper (lowpoly, docs/AF.md). */
    public const FIGURE_STYLES = ['smooth', 'lowpoly'];

    /** The largest photo taken, in MB: the page says it at the field and checks it before sending (resources/js/calc/photo.ts). */
    public const PHOTO_MB = 12;

    /** A refused photo in the visitor's language, never Laravel's English sentence ("The image field must not be greater than…"). */
    public static function photoMessages(): array
    {
        $big = __('photo.too_big', ['mb' => self::PHOTO_MB]);
        $out = [];
        foreach (['image', 'image_left', 'image_back', 'image_right'] as $field) {
            $out += [$field.'.max' => $big, $field.'.uploaded' => $big, $field.'.image' => __('photo.not_image')];
        }

        return $out;
    }

    /**
     * POST /api/generate {describe: token, target_mm?} | {prompt, target_mm?} | {image, kind, …}
     *
     * Every attempt leaves a row with its texts (PassLog, docs/X.md §11), the refused ones too; an answer that refuses says why
     * and what to do next in the words of the page that asked (Refusals: `code`, `title`, `message`).
     */
    public function store(Request $request, GenerationService $service): JsonResponse
    {
        $pass = PassLog::begin($request);
        try {
            $response = $this->attempt($request, $service, $pass);
        } catch (ValidationException $e) {
            $response = self::invalid($e, Refusals::page($request->only(['page', 'tool', 'kind', 'with_person'])));
        } catch (\Throwable $e) {
            $pass->crashed($e);
            throw $e;
        }
        $pass->close($response);

        return $response;
    }

    /**
     * A field the request did not pass, as the page's sentence (Laravel's own is English: "The consent field must be accepted.");
     * `errors` stay as they were for anybody who reads them.
     */
    public static function invalid(ValidationException $e, string $page): JsonResponse
    {
        $failed = $e->validator->failed();
        $field = (string) array_key_first($failed);
        $rules = array_keys($failed[$field] ?? []);
        $code = match (true) {
            $field === 'consent' => 'consent',
            str_starts_with($field, 'image') => in_array('Image', $rules, true) ? 'not_image' : 'too_big',
            $field === 'prompt' => 'prompt',
            $field === 'wish' => 'wish_long',
            in_array($field, ['pedestal_name', 'pedestal_dedication'], true) => 'name_long',
            default => 'validation',
        };

        return response()->json(['error' => 'validation', 'field' => $field, 'errors' => $e->errors()] + Refusals::answer($page, $code), 422);
    }

    private function attempt(Request $request, GenerationService $service, PassLog $pass): JsonResponse
    {
        $page = Refusals::page($request->only(['page', 'tool', 'kind', 'with_person']));
        if (! $service->enabled()) {
            return response()->json(['error' => 'generator_unavailable'] + Refusals::answer($page, 'unavailable'), 503);
        }
        $data = $request->validate([
            'describe' => ['nullable', 'string', 'max:16', 'required_without_all:prompt,image'],
            'prompt' => ['nullable', 'string', 'min:3', 'max:500', 'required_without_all:describe,image'],
            'image' => ['nullable', 'image', 'max:'.(self::PHOTO_MB * 1024)],
            // more sides of the same subject (optional): the model then matches the likeness from all of them
            'image_left' => ['nullable', 'image', 'max:'.(self::PHOTO_MB * 1024)],
            'image_back' => ['nullable', 'image', 'max:'.(self::PHOTO_MB * 1024)],
            'image_right' => ['nullable', 'image', 'max:'.(self::PHOTO_MB * 1024)],
            'kind' => ['nullable', 'in:bust,figure,pet', 'required_with:image'],
            // a pet figurine: how it is to look, and how much clay the miniature gets (see engines/python/pet_kind.py)
            // a bust or a figure: smooth | lowpoly (the faceted look); `faces` is how coarse the faceted one is
            'style' => ['nullable', 'in:'.implode(',', array_unique([...self::PET_STYLES, ...self::FIGURE_STYLES]))],
            'faces' => ['nullable', 'integer', 'min:'.PedestalChanger::FACES_MIN, 'max:'.PedestalChanger::FACES_MAX],
            'roughness' => ['nullable', 'integer', 'min:1', 'max:3'],
            // the height of the base in mm (0 or nothing: the automatic one, PedestalChanger::heightRange)
            'pedestal_h' => ['nullable', 'numeric', 'min:0', 'max:'.PedestalChanger::HEIGHT_MAX],
            'name_side' => ['nullable', Rule::in(PedestalChanger::PET_NAME_SIDES)],
            // a pet figurine together with its owner: "1" (the animal alone is the default, "0" or nothing)
            'with_person' => ['nullable', 'in:0,1'],
            // a pet: a boy or a girl, as the owner says (Roman, 14 Dec 2026: the generator made a male of the female Meggy); nothing = not said
            'sex' => ['nullable', Rule::in(PhotoPrep::SEXES)],
            // who of the photo is to be on the statuette (PhotoPrep, docs/X.md §10): "ask" from a page that can show the question,
            // then its answer (pet | main = the one subject, all = everybody on the photo); nothing = never asked, the one subject
            'subjects' => ['nullable', Rule::in(PhotoPrep::ANSWERS)],
            // a bust style the owner has hidden (BustStyles, /admin/ai) is not made anew
            'pedestal' => ['nullable', Rule::in([...app(BustStyles::class)->allowed(), ...PedestalChanger::PET_TYPES, 'round_plate'])],
            'pedestal_name' => ['nullable', 'string', 'max:24'],
            'pedestal_dedication' => ['nullable', 'string', 'max:40'],
            'target_mm' => ['nullable', 'integer', 'min:5', 'max:1000'],
            // the page that asks, when it changes what is made: the trophy page (docs/AX.md §8) gets a statuette from the words
            // (TrophyMaker::textPrompt) and, from a photo of a person, its square plinth with the two lines
            'tool' => ['nullable', 'in:trophy'],
            // the page that asks, when nothing else tells it (the giant statue sends a plain figure): only for the words of a refusal and the pass log
            'page' => ['nullable', 'in:giant'],
            // what the customer wants changed on the photo (docs/AU.md §9): read by the assistant before anything is stored
            'wish' => ['nullable', 'string', 'max:'.WishReader::MAX],
            // Maty (docs/AN.md §30): the ticket of a second opinion on a refused pet photo (PhotoRecheck), and a consent that was
            // given by a tap in her talk, with the version of the wording it was given to
            'recheck' => ['nullable', 'string', 'max:32'],
            'consent_via' => ['nullable', 'in:maty'],
            'consent_version' => ['nullable', 'regex:/^[a-f0-9]{8}$/'],
            // the box must be ticked; a signed-in customer who ticked it before (users.photo_consent_at) needs no tick again, except for a
            // photo with a person in it (the pet with its owner), whose consent is a different one and is given every time
            'consent' => $request->hasFile('image') && ! ($request->user()?->photo_consent_at && ! ($request->input('kind') === 'pet' && $request->input('with_person') === '1')) ? ['accepted'] : ['nullable'],
        ], self::photoMessages());
        $session = $request->attributes->get('anon_session');
        $user = $request->user();
        // a ticked box of a signed-in customer is remembered with the account (not for a person's photo: that consent is not a general one)
        if ($user && $request->hasFile('image') && $request->boolean('consent') && ! (($data['kind'] ?? null) === 'pet' && ($data['with_person'] ?? '0') === '1')) {
            $user->forceFill(['photo_consent_at' => now()])->save();
        }

        // the wish first: a refused one costs the customer no photo check and no generation
        $wish = [];
        if (isset($data['wish'])) {
            $data['wish'] = mb_scrub((string) $data['wish'], 'UTF-8');   // broken bytes were a 500 in the assistant's JSON (27 Nov 2026)
        }
        if ($request->hasFile('image') && trim((string) ($data['wish'] ?? '')) !== '') {
            $since = microtime(true);
            try {
                $read = app(WishReader::class)->read((string) $data['wish'], (string) $data['kind'], app()->getLocale(), $request->file('image')->getRealPath() ?: null);
                $pass->took('wish', $since)->understood($read);
                if (! $read['ok']) {
                    // the reader's own sentence when it wrote one, else the page's; the photo and the choices stay on the page (`advice`)
                    return response()->json(['error' => 'wish_rejected', 'message' => $read['reason'] !== '' ? $read['reason'] : Refusals::message($page, 'wish'),
                        'code' => 'wish', 'title' => Refusals::title('wish'), 'advice' => __('refusal.any.wish_keep')], 422);
                }
                $wish = ['wish' => trim((string) $data['wish']), 'wish_en' => $read['instruction']];
            } catch (EngineException $e) {
                // the assistant is down: the model is made as before, the words stay with the request for the admin
                $pass->took('wish', $since)->understood(['unread' => true])->serviceError('wish reader', $e->getMessage());
                Log::warning('The wish could not be read, the model is made without it', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                $wish = ['wish' => trim((string) $data['wish']), 'wish_unread' => true];
            }
        }

        try {
            if ($request->hasFile('image')) {
                $withPerson = ($data['kind'] ?? null) === 'pet' && ($data['with_person'] ?? '0') === '1';
                // a page that asks who is to be on the statuette may send a photo with several people or animals: the photo check
                // does not refuse it for that (the clean picture keeps who was chosen)
                $subjects = PhotoPrep::applies($data['kind'] ?? null) ? ($data['subjects'] ?? null) : null;
                // every photo is stored and moderated; a refused front photo stops the request,
                // a refused side is left out and the model is made from the rest
                $disk = Storage::disk('local');
                $stored = [];
                $skipped = [];
                $coat = null;
                foreach (['front' => 'image', 'left' => 'image_left', 'back' => 'image_back', 'right' => 'image_right'] as $view => $field) {
                    if (! $request->hasFile($field)) {
                        continue;
                    }
                    $rel = 'photos/figures/'.Str::uuid().'.'.(strtolower($request->file($field)->getClientOriginalExtension()) ?: 'jpg');
                    $disk->put($rel, file_get_contents($request->file($field)->getRealPath()));
                    // the front photo as it came, kept a short time for the admin, whatever happens to it next (KeptPhotos)
                    if ($view === 'front' && ($kept = app(KeptPhotos::class)->keep($disk->path($rel), $data['kind'] ?? null))) {
                        $pass->option('kept_photo', $kept);
                    }
                    $since = microtime(true);
                    $mode = match ($data['kind'] ?? null) {
                        'pet' => $subjects !== null ? 'pet_any' : ($withPerson ? 'pet_owner' : 'pet'), 'figure' => $subjects !== null ? 'figure_any' : 'figure', 'bust' => 'bust', default => null
                    };
                    // a second opinion on a pet photo the quick check refused (PhotoRecheck, docs/AN.md §30): the visitor sent the same
                    // photo again with the ticket of the refusal, and a stronger model judges it by the same rules. Only for a visitor
                    // who may still have a figurine made today: the second look is part of a creation, not a thing of its own
                    $print = $view === 'front' && PhotoRecheck::on() ? sha1_file($disk->path($rel)) ?: null : null;
                    $mayMake = $view === 'front' && PhotoRecheck::on() && $service->quota($request->ip(), $session, $user)['allowed'];
                    $first = $mayMake && ($data['recheck'] ?? null) !== null ? PhotoRecheck::claim($request, $data['recheck'], $print) : null;
                    $check = $first !== null
                        ? app(PhotoRecheck::class)->second($disk->path($rel), (string) $mode, $first)
                        : app(VisionDescriber::class)->moderate($disk->path($rel), $view, $mode);
                    $pass->took('check', $since)->checked($view, $check);
                    if ($first !== null) {
                        Track::event('photo_recheck', null, ['code' => $check['ok'] ? 'passed' : 'refused', 'from' => $first, 'to' => $check['ok'] ? 'ok' : Refusals::photoCode((string) $check['reason']), 'kind' => $data['kind'] ?? null]);
                    }
                    if ($check['ok']) {
                        $stored[$view] = $rel;
                        if ($view === 'front') {
                            $coat = $check['coat'] ?? null;
                        }

                        continue;
                    }
                    $disk->delete($rel);
                    // the reason is the only trace of why a photo was not used
                    Log::info('figure photo rejected', ['view' => $view, 'subject' => $check['subject'], 'reason' => $check['reason'], 'kind' => $data['kind'] ?? null, 'with_person' => $withPerson]);
                    // …and production keeps no info lines: the reason as a short code in our events, for the admin's
                    // activity stream (Roman, 28 Nov 2026: "why were some photos refused?"). The photo itself is gone.
                    Track::event('photo_rejected', null, array_filter(['step' => $view, 'code' => self::reasonCode((string) $check['reason']), 'kind' => $withPerson ? 'pet_owner' : ($data['kind'] ?? null)]));
                    if ($view === 'front') {
                        $code = Refusals::photoCode((string) $check['reason']);
                        // the first refusal of a pet photo carries the ticket of its one second opinion; the second refusal says it was one
                        // (not to a visitor whose free statues of the day are used up: his ticket would never be taken, and the
                        // button came back with every press. 12 Dec 2026, a guest on the limit pressed it four times)
                        $again = $first === null && $mayMake ? PhotoRecheck::offer($request, $mode, $code, $print) : null;

                        return response()->json(['error' => 'photo_rejected', 'reason' => $check['reason'], 'view' => $view]
                            + ($again !== null ? ['recheck' => $again] : []) + ($first !== null ? ['rechecked' => true] : [])
                            + Refusals::answer($page, $code), 422);
                    }
                    $skipped[] = $view;
                }
                if ($subjects === 'ask') {
                    // one cheap look at the front photo: more than one subject = the page asks who is to be on the statuette and
                    // sends the photo again with the answer. Nothing is kept and nothing is counted until then
                    $since = microtime(true);
                    $question = PhotoPrep::question((string) $data['kind'], app(PhotoPrep::class)->subjects($disk->path($stored['front'])));
                    $pass->took('count', $since)->option('question', $question);
                    if ($question !== null) {
                        $disk->delete(array_values($stored));

                        return response()->json(['error' => 'ask_subjects', 'question' => $question], 409);
                    }
                    $subjects = null;
                }
                try {
                    $pet = $data['kind'] === 'pet';
                    // with the owner only the realistic look: the miniature thickens everything (a face too) and the cartoon
                    // redraws the animal alone (docs/X.md, the pet with its owner)
                    $style = $pet ? ($withPerson || ! in_array($data['style'] ?? 'realistic', self::PET_STYLES, true) ? 'realistic' : ($data['style'] ?? 'realistic')) : null;
                    // a bust or a figure names a style only when it is the faceted one; the smooth one is what was always made
                    $figureStyle = ! $pet && ($data['style'] ?? null) === 'lowpoly' ? 'lowpoly' : null;
                    $faces = ($pet ? $style : $figureStyle) === 'lowpoly' ? (int) (round(($data['faces'] ?? PedestalChanger::FACES_DEFAULT) / 100) * 100) : null;
                    $faces = $faces !== null ? max(PedestalChanger::FACES_MIN, min(PedestalChanger::FACES_MAX, $faces)) : null;
                    $baseHeight = ($data['pedestal_h'] ?? 0) > 0 ? round((float) $data['pedestal_h'], 1) : null;
                    // a miniature stands on its disc; every base of a pet carries the name, only the plinth a dedication
                    $base = $pet ? ($style === 'miniature' ? 'round' : (in_array($data['pedestal'] ?? '', PedestalChanger::PET_TYPES, true) ? $data['pedestal'] : 'plaque')) : null;
                    // a bust that names no base gets the style the bust page starts with (the owner's choice, BustStyles);
                    // a standing figure the plain round base
                    $plain = in_array($data['pedestal'] ?? '', PedestalChanger::TYPES, true) ? $data['pedestal'] : ($data['kind'] === 'bust' ? app(BustStyles::class)->default() : 'round');
                    // a figure for a trophy: its plinth holds the whole figure and every base carries the lines too (PedestalChanger::lined)
                    $trophy = ! $pet && $data['kind'] === 'figure' && ($data['tool'] ?? null) === 'trophy';
                    // the round plinth with a flat plate is a base of the trophy page only (docs/AX.md §12); anywhere else it is the plain round one
                    $plain = $trophy && ($data['pedestal'] ?? '') === 'round_plate' ? 'round_plate' : $plain;
                    $req = $service->fromPhoto($stored['front'], $data['kind'], (int) ($data['target_mm'] ?? config('ai.default_target_mm', 80)), $request->ip(), $session, $user, $pet ? [
                        'type' => $base, 'name' => $data['pedestal_name'] ?? null, 'dedication' => $base === 'plaque' ? ($data['pedestal_dedication'] ?? null) : null,
                    ] : [
                        'type' => $plain,
                        'name' => in_array($plain, PedestalChanger::NAMED, true) || PedestalChanger::lined($plain, $trophy) ? ($data['pedestal_name'] ?? null) : null,
                        'dedication' => PedestalChanger::lined($plain, $trophy) ? ($data['pedestal_dedication'] ?? null) : null,
                    ], array_diff_key($stored, ['front' => 1]), ($pet ? ['style' => $style, 'roughness' => $style === 'miniature' ? (int) ($data['roughness'] ?? 2) : null, 'name_side' => ($data['name_side'] ?? 'auto') !== 'auto' ? $data['name_side'] : null,
                        // the consent of this request is the one for a person in the figure (what the page showed with the choice)
                        'with_person' => $withPerson ? true : null, 'consent_kind' => $withPerson ? 'person' : null, 'faces' => $faces, 'pedestal_h' => $baseHeight,
                        'sex' => $data['sex'] ?? null]
                        : ['style' => $figureStyle, 'faces' => $faces, 'pedestal_h' => $baseHeight, 'trophy' => $trophy ? true : null]) + $wish
                        // the answer to "who is to be on the statuette": only "all" changes what the clean picture keeps
                        + ['subjects' => $subjects === 'all' ? 'all' : null, 'page' => ($data['page'] ?? null) === 'giant' ? 'giant' : null]
                        // the coat colour the check saw on a pet (the order's page advises colours by it), and a consent given in Maty's talk
                        + ['coat' => $pet ? ($coat ?? null) : null, 'consent_via' => $data['consent_via'] ?? null, 'consent_version' => ($data['consent_via'] ?? null) ? ($data['consent_version'] ?? null) : null]);
                } catch (QuotaExceeded $e) {
                    $disk->delete(array_values($stored));
                    throw $e;
                }
            } elseif (! empty($data['describe'])) {
                $describe = GenerationRequest::where('token', $data['describe'])->where('type', 'describe')->where('status', 'done')->firstOrFail();
                $bbox = $describe->description['bbox_mm'] ?? null;
                $target = (int) ($data['target_mm'] ?? ($bbox ? max($bbox['x'], $bbox['y'], $bbox['z']) : config('ai.default_target_mm', 80)));
                $req = $service->fromDescribe($describe, max(5, $target), $request->ip(), $session, $user);
            } else {
                // the trophy page's "describe the figure": the same text generation, the words led by the trophy statuette
                // (in English: the description is translated first by the app's translator, TrophyMaker::english; the words as typed stay with the request)
                $trophy = ($data['tool'] ?? null) === 'trophy';
                $words = $trophy ? TrophyMaker::textPrompt(TrophyMaker::english($data['prompt'])) : $data['prompt'];
                $req = $service->fromText($words, (int) ($data['target_mm'] ?? config('ai.default_target_mm', 80)), $request->ip(), $session, $user, null,
                    $trophy ? ['trophy_words' => mb_substr(trim($data['prompt']), 0, TrophyMaker::TEXT_MAX)] : []);
            }
        } catch (QuotaExceeded $e) {
            return response()->json(self::quotaAnswer($e, $request, $page), 429);
        }

        // the generation is the subject: the admin's activity stream links its model (ActivityStream)
        Track::event('generate', $req, ['kind' => $req->type]);

        return response()->json(['generation' => self::describe($req), 'skipped_views' => $skipped ?? []], 201);
    }

    /** Why a generation was not started; with the price and what is missing as texts in the account's currency. */
    private static function quotaAnswer(QuotaExceeded $e, Request $request, ?string $page = null): array
    {
        $answer = [
            'error' => $e->reason, 'limit' => $e->limit, 'login_limit' => (int) config('ai.daily_limits.generate_user'),
            'price' => Money::of($e->price, $e->currency)->format(), 'missing' => Money::of($e->missing, $e->currency)->format(),
            'topup_url' => $request->user() ? route('account.credit', ['need' => ceil($e->missing * 10) / 10]) : null,
        ];

        // the sentence of the limit for the pages that show the answer's own words (the trophy, the giant statue)
        return $page === null ? $answer : $answer + Refusals::limit($page, $e->reason, $e->limit, $answer['login_limit'], $request->user() === null, $answer['price'], $answer['missing']);
    }

    /**
     * The moderation's reason as an event's code: its own words as they are ("cropped", "no_animal"), a sentence of the
     * content rules as its words joined ("no_clear_single_subject_is_visible"), at most 64 characters.
     */
    public static function reasonCode(string $reason): string
    {
        $code = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($reason)), '_');

        return $code === '' ? 'unknown' : rtrim(substr($code, 0, 64), '_');
    }

    /** POST /api/generate/{token}/refine {instruction} → a new generation: the same subject changed in words */
    public function refine(Request $request, GenerationRequest $generation, GenerationService $service): JsonResponse
    {
        // the words of the change and how it ended, beside the first attempt's row (PassLog)
        $pass = PassLog::begin($request, 'refine')->page(Refusals::pageOf($generation), (string) ($generation->description['kind'] ?? $generation->type))->option('source', $generation->token);
        try {
            $response = $this->refined($request, $generation, $service);
        } catch (\Throwable $e) {
            $pass->crashed($e);
            throw $e;
        }
        $pass->close($response);

        return $response;
    }

    private function refined(Request $request, GenerationRequest $generation, GenerationService $service): JsonResponse
    {
        abort_unless(in_array($generation->type, ['image', 'text', 'scad'], true), 404);
        // a technical part is changed by the AI designer (docs/AV.md), not by the model generator
        $scad = $generation->type === 'scad';
        if ($scad ? ! IntakeDesign::paramEnabled() : ! $service->enabled()) {
            return response()->json(['error' => 'generator_unavailable'], 503);
        }
        $data = $request->validate(['instruction' => ['required', 'string', 'min:3', 'max:300'], 'pay' => ['nullable', 'boolean']]);
        try {
            $req = $scad
                ? $service->refineScad($generation, $data['instruction'], $request->ip(), $request->attributes->get('anon_session'), $request->user(), $request->boolean('pay'))
                : $service->refine($generation, $data['instruction'], $request->ip(), $request->attributes->get('anon_session'), $request->user(), $request->boolean('pay'));
        } catch (\InvalidArgumentException) {
            return response()->json(['error' => 'not_refinable'], 422);
        } catch (QuotaExceeded $e) {
            // a free design of the home page has counts of its own (IntakeDesign, docs/AN.md §24.4): the sentence says which one
            // was reached and what is next (sign in, the price of a further change, nothing more for now)
            $design = ! empty($generation->description['intake']) && in_array($e->reason, IntakeDesign::TOLD, true) ? [
                'message' => IntakeDesign::sentence($e->reason, app()->getLocale(), $e),
                'can_pay' => $e->reason === IntakeDesign::PAY,
                'login_url' => $e->reason === IntakeDesign::GUEST_LIMIT ? route('login') : null,
            ] : [];

            return response()->json($design + self::quotaAnswer($e, $request), 429);
        }

        Track::event('generate', $req, ['kind' => 'refine']);

        return response()->json(['generation' => self::describe($req)], 201);
    }

    /** GET /api/generate/{token} */
    /** POST /api/photo-consent/withdraw — "change" beside the consent given: the box is asked for again the next time */
    public function withdrawConsent(Request $request): JsonResponse
    {
        $request->user()?->forceFill(['photo_consent_at' => null])->save();

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/generate/{generation}/params {values: {key: number}}: the sliders of a technical part. The same script with
     * other values is rendered, no model is asked and nothing is counted; the keys and the ranges are those of the script's
     * own parameters (the token is the secret, as for refine).
     */
    public function params(Request $request, GenerationRequest $generation, GenerationService $service): JsonResponse
    {
        abort_unless($generation->type === 'scad' && $generation->status === 'done', 404);
        $data = $request->validate(['values' => ['required', 'array', 'min:1', 'max:'.ScadDesigner::MAX_PARAMS], 'values.*' => ['required', 'numeric']]);
        $params = collect((array) ($generation->description['params'] ?? []))->keyBy('key');
        $values = (array) ($generation->description['values'] ?? []);
        foreach ($data['values'] as $key => $value) {
            $p = $params->get((string) $key);
            if ($p === null) {
                return response()->json(['error' => 'unknown_parameter', 'message' => __('ai_designer.params.unknown', ['key' => (string) $key])], 422);
            }
            // the model's min-max is only the slider's guide: the customer may type a measured value outside it (the page then stretches the
            // slider), up to ten times beyond; whether the part still fits the printer is for the mesh check, as for any file
            $min = (float) $p['min'];
            $max = (float) $p['max'];
            $low = $min > 0 ? $min / 10 : $min * 10;
            $high = $max > 0 ? $max * 10 : $max / 10;
            if ((float) $value < $low || (float) $value > $high || ($min > 0 && (float) $value <= 0)) {
                return response()->json(['error' => 'out_of_range', 'message' => __('ai_designer.params.range', ['min' => round($low, 4), 'max' => round($high, 4)])], 422);
            }
            $values[(string) $key] = (float) $value;
        }
        $child = $service->paramsScad($generation, $values, $request->ip(), $request->attributes->get('anon_session'), $request->user());

        return response()->json(['generation' => self::describe($child)]);
    }

    /** GET /api/generate/{generation}/source.scad: the script of a technical part, to take away. */
    public function source(GenerationRequest $generation): Response
    {
        $script = (string) ($generation->description['script'] ?? '');
        abort_unless($generation->type === 'scad' && $script !== '', 404);

        return response($script."\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug((string) ($generation->description['name_en'] ?? 'part')) ?: 'part').'.scad"',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function show(GenerationRequest $generation): JsonResponse
    {
        abort_unless(in_array($generation->type, ['image', 'text', 'scad'], true), 404);
        // its owner sees the generated model or the failure: measured once (docs/AJ.md)
        if ($generation->status === 'failed') {
            Track::outcome('failed', $generation, ['step' => 'generate', 'kind' => $generation->type]);
        } elseif ($generation->resultFile) {
            UploadController::measure($generation->resultFile);
        }

        return response()->json(['generation' => self::describe($generation)]);
    }

    /** The generator's coloured GLB while the printable file is made from it (GenerateModel sets description.preview_glb); null otherwise. */
    private static function previewGlb(GenerationRequest $g): ?string
    {
        if (in_array($g->status, ['done', 'failed'], true)) {
            return null;
        }
        $path = ((array) $g->description)['preview_glb'] ?? null;

        return is_string($path) && $path !== '' && is_file($path) ? $path : null;
    }

    /** GET /api/generate/{token}/preview.glb — the token is the secret, as for the state of the generation */
    public function preview(GenerationRequest $generation): StreamedResponse
    {
        $path = self::previewGlb($generation);
        abort_if($path === null, 404);

        return response()->stream(function () use ($path) {
            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                return;
            }
            while (! feof($fh)) {
                echo fread($fh, 1024 * 512);
                flush();
            }
            fclose($fh);
        }, 200, [
            'Content-Type' => 'model/gltf-binary',
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private static function scadDesign(GenerationRequest $g): array
    {
        $d = (array) $g->description;
        $locale = app()->getLocale();

        return [
            'params' => array_map(fn ($p) => ['key' => $p['key'], 'label' => ScadDesigner::pick((array) $p['label'], $locale), 'value' => (float) ($d['values'][$p['key']] ?? $p['value']),
                'min' => $p['min'], 'max' => $p['max'], 'step' => $p['step'], 'unit' => $p['unit'], 'source' => $p['source'] ?? 'default'], (array) ($d['params'] ?? [])),
            'echoes' => array_values((array) ($d['echoes'] ?? [])),
            'values' => (object) ($d['values'] ?? []),
            'summary' => ScadDesigner::pick((array) ($d['summary'] ?? []), $locale),
            'notes' => ! empty($d['notes']) ? ScadDesigner::pick((array) $d['notes'], $locale) : null,
            'source_url' => ! empty($d['script']) ? route('api.generate.source', $g->token) : null,
            // the colour picked for the part (PartController::color, kept on its file and inherited by a re-render): the page shows it again
            'color' => is_string($hex = $g->resultFile?->tool_params['part_colors']['body']['hex'] ?? null) && preg_match('/^#[0-9a-f]{6}$/i', $hex) ? strtolower($hex) : null,
        ];
    }

    public static function describe(GenerationRequest $g): array
    {
        $file = $g->result_model_file_id ? $g->resultFile : null;

        $d = (array) $g->description;

        return [
            'token' => $g->token,
            'status' => $g->status,
            'progress' => (int) $g->progress,
            'error' => $g->status === 'failed' ? (Refusals::generatorRefused($g->error) ? Refusals::GENERATOR_REFUSED : ($g->error ?: 'failed')) : null,
            'target_mm' => $g->target_mm,
            'kind' => $g->type === 'scad' ? 'scad' : null,
            // a technical part: the sliders' parameters and values, what was made and what is not promised, the script (docs/AV.md)
            'design' => $g->type === 'scad' ? self::scadDesign($g) : null,
            'file' => $file ? UploadController::describe($file) : null,
            // the coloured model is there before the printable file is: the page shows it while that is being made
            'preview_glb_url' => self::previewGlb($g) !== null ? route('api.generate.preview', $g->token) : null,
            // quarter turns about the upright axis that bring the face of the temporary colour preview to the front: Tripo hands a bust
            // over facing +X (the same 3 as front_prior in GenerateModel); the finished model is turned by the server
            // a pet or a figure whose front was found (PhotoPrep::judge): the same turn as the finished model gets, in quarter turns (a fraction)
            'preview_turns' => ($d['kind'] ?? null) === 'bust' && str_starts_with((string) $g->engine, 'tripo') ? 3
                : (is_numeric($d['prep']['front']['turn_deg'] ?? null) ? round((float) $d['prep']['front']['turn_deg'] / 90, 4) : 0),
            // what was asked for, so the tool page can show the same choices when it is opened again by its link
            'options' => isset($d['kind']) ? array_filter([
                'kind' => $d['kind'], 'style' => $d['style'] ?? null, 'faces' => $d['faces'] ?? null, 'pedestal_h' => $d['pedestal_h'] ?? null, 'roughness' => $d['roughness'] ?? null, 'pedestal' => $d['pedestal'] ?? null,
                'pedestal_name' => $d['pedestal_name'] ?? null, 'pedestal_dedication' => $d['pedestal_dedication'] ?? null, 'name_side' => $d['name_side'] ?? null,
                'with_person' => ! empty($d['with_person']) ? '1' : null, 'sex' => $d['sex'] ?? null,
                // a pet's coat colour as the photo check saw it: the order's page advises the colours of the print by it (Maty)
                'coat' => $d['coat'] ?? null,
            ], fn ($v) => $v !== null) : null,
        ];
    }

    /**
     * POST /api/generate/{generation}/notify {contact | email} — "send me the result": a model from a photo takes minutes
     * (twice as long when the first one fails its check), so the visitor may leave and get one message with the link when
     * it is done, with no account (App\Mail\GenerationReady, docs/AN.md §12.5). `contact` is an e-mail or, when the text
     * gate is set up (App\Support\Sms), a mobile number. A model already done says so, the page shows it anyway.
     */
    public function notify(Request $request, GenerationRequest $generation): JsonResponse
    {
        $contact = trim((string) ($request->input('contact') ?? $request->input('email') ?? ''));
        $phone = ! str_contains($contact, '@') && Sms::configured() ? Sms::number($contact) : null;
        if ($phone === null) {
            $request->merge(['email' => $contact]);
        }
        $data = $phone !== null ? ['email' => null] : $request->validate(['email' => ['required', 'email:rfc', 'max:190']]);
        if ($generation->status === 'done') {
            return response()->json(['done' => true]);
        }
        if ($generation->status === 'failed') {
            return response()->json(['failed' => true], 410);
        }
        $generation->forceFill(['notify_email' => $data['email'], 'notify_phone' => $phone, 'notify_locale' => app()->getLocale()])->save();
        Track::event('notify', $generation, ['kind' => 'generation', 'step' => $phone !== null ? 'sms' : 'mail']);

        return response()->json(['ok' => true]);
    }
}
