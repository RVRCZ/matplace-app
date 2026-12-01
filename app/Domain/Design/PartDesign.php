<?php

namespace App\Domain\Design;

use App\Domain\Intake\IntakeDesign;
use App\Domain\Intake\IntakeService;
use App\Engines\Vision\VisionDescriber;
use App\Models\Intake;
use App\Models\IntakeRequest;
use App\Support\Track;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The tool page of a technical part (/tools/part, docs/AV.md round 2): the same intake as the home page's router keeps
 * the wish, so the counts, the admin and the activity stream see one thing. The page's photos (up to three, each with its
 * meaning) live with the intake for the 30 days every intake photo does; the run gets copies of its own that are deleted
 * when it ends (IntakeDesign::startParam, RenderScadDesign), as a bust's are.
 */
final class PartDesign
{
    /** Role → the name of the upload field. */
    public const FIELDS = ['part' => 'image', 'place' => 'image_place', 'ruler' => 'image_ruler'];

    public function __construct(private readonly ScadDesigner $designer) {}

    /**
     * The intake of this page's visit: the one the token names (the router's, or the one the first question made), else a new one.
     * The words are the customer's sentence as it is now.
     */
    public function intake(Request $request, ?string $token, string $text): Intake
    {
        $intake = is_string($token) && preg_match('/^[A-Za-z0-9]{24}$/', $token) ? Intake::where('token', $token)->first() : null;
        if ($intake && ($intake->status === Intake::STATUS_SPAM || $intake->route === Intake::ROUTE_FILE)) {
            $intake = null;
        }
        $text = mb_substr(trim($text), 0, IntakeService::TEXT_MAX);
        if ($intake) {
            if ($text !== '' && $text !== (string) $intake->text) {
                $intake->forceFill(['text' => $text])->save();
            }

            return $intake;
        }

        return Intake::create([
            'token' => Intake::newToken(), 'anonymous_session_id' => $request->attributes->get('anon_session')?->id, 'user_id' => $request->user()?->id,
            'kind' => Intake::KIND_TEXT, 'text' => $text !== '' ? $text : null, 'locale' => app()->getLocale(),
            'route' => Intake::ROUTE_TOOL, 'tool_key' => 'part', 'confidence' => 1.0, 'status' => Intake::STATUS_NEW,
        ]);
    }

    /**
     * Stores the photos that came with the request (each screened as the bust's are) beside the intake's own. Returns null when all
     * went well, else which place's photo was refused and why: nothing of that one is kept.
     *
     * @return array{view: string, reason: string}|null
     */
    public function photos(Intake $intake, Request $request): ?array
    {
        $disk = Storage::disk(IntakeService::DISK);
        $answer = (array) $intake->answer;
        $kept = (array) ($answer['part_photos'] ?? []);
        $changed = false;
        foreach (self::FIELDS as $role => $field) {
            if (! $request->hasFile($field)) {
                continue;
            }
            $file = $request->file($field);
            $rel = $intake->dir().'/part_'.$role.'.'.(strtolower((string) $file->getClientOriginalExtension()) ?: 'jpg');
            $disk->put($rel, (string) file_get_contents($file->getRealPath()));
            $check = app(VisionDescriber::class)->moderate($disk->path($rel), 'front', 'part');
            if (! $check['ok']) {
                $disk->delete($rel);
                // the reason is the only trace of why a photo was not used; production keeps no info lines, so it is an event of ours
                Track::event('photo_rejected', null, array_filter(['step' => $role, 'code' => \App\Http\Controllers\Api\GenerationController::reasonCode((string) $check['reason']), 'kind' => 'part']));

                return ['view' => $role, 'reason' => (string) $check['reason']];
            }
            if (isset($kept[$role]) && $kept[$role] !== $rel) {
                $disk->delete((string) $kept[$role]);
            }
            $kept[$role] = $rel;
            $changed = true;
        }
        if ($changed) {
            $first = collect(IntakeDesign::PART_ROLES)->map(fn ($r) => $kept[$r] ?? null)->first();
            // the intake shows its first photo to the admin and to the tool pages like any other; the designer is told what each one is
            $intake->forceFill(['kind' => Intake::KIND_PHOTO, 'photo_path' => $first, 'photo_model_path' => null, 'photos_pruned_at' => null,
                'answer' => ['photo' => 'object', 'part_photos' => $kept] + $answer])->save();
        }

        return null;
    }

    /**
     * The question about dimensions: the model's answer under the page's rules, kept with the intake (`answer.part_ask`).
     * A model that cannot be reached is no reason to stop: the page then simply asks for nothing and the designer works with its own defaults.
     *
     * @return array{ok: bool, why: array<string, string>, kind_en: string, questions: list<array<string, mixed>>, note: ?array<string, string>, failed?: bool}
     */
    public function ask(Intake $intake): array
    {
        $photos = IntakeDesign::paramPhotos($intake);
        try {
            $answer = $this->designer->askDimensions([
                'locale' => (string) $intake->locale, 'text' => (string) $intake->text, 'images' => array_values($photos), 'roles' => array_keys($photos),
            ], ['subject_type' => 'intake', 'subject_id' => $intake->id, 'user_id' => $intake->user_id, 'session_id' => $intake->anonymous_session_id]);
            $clean = ScadDesigner::validateAsk($answer);
        } catch (\Throwable $e) {
            Log::warning('Part dimensions question failed', ['intake' => $intake->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $clean = ['ok' => true, 'why' => ['cs' => '', 'en' => '', 'es' => ''], 'kind_en' => '', 'questions' => [], 'note' => null, 'failed' => true];
        }
        $intake->forceFill(['answer' => ['part_ask' => $clean + ['at' => now()->toIso8601String()]] + (array) $intake->answer])->save();

        return $clean;
    }

    /**
     * The question's answer for the page, in the visitor's language.
     *
     * @param  array<string, mixed>  $clean
     * @return array<string, mixed>
     */
    public static function forPage(array $clean, string $locale): array
    {
        return [
            'ok' => (bool) $clean['ok'],
            'why' => ScadDesigner::pick((array) $clean['why'], $locale),
            'kind' => (string) $clean['kind_en'],
            'note' => $clean['note'] ? ScadDesigner::pick((array) $clean['note'], $locale) : null,
            'failed' => ! empty($clean['failed']),
            'questions' => array_map(fn (array $q) => [
                'key' => $q['key'], 'label' => ScadDesigner::pick((array) $q['label'], $locale), 'estimate' => (float) $q['estimate'], 'unit' => $q['unit'],
                'min' => (float) $q['min'], 'max' => (float) $q['max'], 'step' => (float) $q['step'], 'source' => $q['source'],
            ], (array) $clean['questions']),
        ];
    }

    /**
     * The dimensions the page sent, kept to the keys that were asked (and a number each): `{key: value}` as the designer gets them.
     *
     * @param  array<string, mixed>  $sent
     * @return array<string, float>
     */
    public static function answers(Intake $intake, array $sent): array
    {
        $asked = collect((array) ($intake->answer['part_ask']['questions'] ?? []))->pluck('key')->all();
        $out = [];
        foreach ($sent as $key => $value) {
            if (is_string($key) && in_array($key, $asked, true) && is_numeric($value) && is_finite((float) $value) && abs((float) $value) < 1e6) {
                $out[$key] = round((float) $value, 4);
            }
        }

        return $out;
    }

    /**
     * "Write to me when it can be done": the e-mail and the consent are kept as a request that says `later`: nothing is sent to the
     * customer (a mail would promise hours) and nobody is promised, the admin finds it in the activity stream and on the intake.
     */
    public function later(Intake $intake, string $email): IntakeRequest
    {
        $made = IntakeRequest::updateOrCreate(['intake_id' => $intake->id], [
            'email' => strtolower(trim($email)), 'name' => null, 'phone' => null, 'consent_at' => now(), 'wants_shape' => false,
            'status' => IntakeRequest::STATUS_LATER, 'locale' => $intake->locale,
        ]);
        // once for a person and an address: a second press of the same button is no second line in the stream
        if ($made->wasRecentlyCreated || $made->wasChanged('email')) {
            Track::event('intake_later', $intake, []);
        }

        return $made;
    }
}
