<?php

namespace App\Domain\Generation;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\InsufficientCredit;
use App\Domain\Farm\Wallet;
use App\Domain\Intake\IntakeDesign;
use App\Engines\Contracts\ModelGenerator;
use App\Jobs\GenerateModel;
use App\Jobs\RenderScadDesign;
use App\Models\AnonymousSession;
use App\Models\GenerationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Starts generations with daily quotas (count per day, never money) and reuses results for identical inputs. */
final class GenerationService
{
    /** The admin tries the tools all day: a daily count that is never reached, the global cost cap does not hold them either. */
    public const ADMIN_DAILY = 1000;

    public function __construct(private readonly ModelGenerator $generator) {}

    public function enabled(): bool
    {
        return $this->generator->name() !== 'null';
    }

    /** @return array{allowed: bool, reason: ?string, used: int, limit: int} */
    public function quota(?string $ip, ?AnonymousSession $session, ?User $user): array
    {
        $limit = $this->limitFor($user);
        $used = GenerationRequest::usedToday($ip, $session?->id, $user?->id);
        $global = GenerationRequest::where('created_at', '>=', now()->startOfDay())->whereIn('type', ['image', 'text'])->whereNotNull('external_id')->count();
        if ($global >= (int) config('ai.daily_limits.generate_global') && ! $user?->isAdmin()) {
            return ['allowed' => false, 'reason' => 'global_limit', 'used' => $used, 'limit' => $limit];
        }

        return ['allowed' => $used < $limit, 'reason' => $used < $limit ? null : 'daily_limit', 'used' => $used, 'limit' => $limit];
    }

    /** Daily count of generations: guest < account < printer < admin. */
    public function limitFor(?User $user): int
    {
        if ($user?->isAdmin()) {
            return self::ADMIN_DAILY;
        }

        return (int) config(match (true) {
            $user === null => 'ai.daily_limits.generate_guest',
            $user->isPrinter() => 'ai.daily_limits.generate_printer',
            default => 'ai.daily_limits.generate_user',
        });
    }

    public function fromDescribe(GenerationRequest $describe, int $targetMm, ?string $ip, ?AnonymousSession $session, ?User $user): GenerationRequest
    {
        $abs = Storage::disk('local')->path((string) $describe->image_path);
        $sha = is_file($abs) ? hash_file('sha256', $abs) : null;

        $req = $this->make('image', $ip, $session, $user, [
            'image_path' => $describe->image_path,
            'image_sha256' => $sha,
            'prompt' => $describe->description['name_en'] ?? null,
            'description' => $describe->description,
            'target_mm' => $targetMm,
            'source_request_id' => $describe->id,
        ]);

        return $this->reuseOrDispatch($req, fn ($q) => $q->where('type', 'image')->where('image_sha256', $sha));
    }

    /**
     * Figure / bust from a personal photo. No result sharing between visitors (no cache key) and the photo is
     * deleted as soon as the generation ends; consent is recorded with the request.
     *
     * @param  array<string, string>  $views  extra sides of the same subject (left|back|right → relative path)
     * @param  array<string, mixed>  $more  what else belongs to the order (a pet figurine: its style and roughness)
     */
    public function fromPhoto(string $imageRelPath, string $kind, int $targetMm, ?string $ip, ?AnonymousSession $session, ?User $user, array $pedestal = [], array $views = [], array $more = []): GenerationRequest
    {
        $req = $this->make('image', $ip, $session, $user, [
            'image_path' => $imageRelPath,
            'views' => array_filter(array_intersect_key($views, array_flip(['left', 'back', 'right']))) ?: null,
            'image_sha256' => null,
            'prompt' => $kind,
            'description' => ['kind' => $kind, 'name_en' => ['bust' => 'bust', 'pet' => 'pet figurine'][$kind] ?? 'figure', 'delete_photo' => true, 'consent_at' => now()->toIso8601String()] + array_filter([
                'pedestal' => $pedestal['type'] ?? null, 'pedestal_name' => $pedestal['name'] ?? null, 'pedestal_dedication' => $pedestal['dedication'] ?? null,
            ]) + array_filter($more, fn ($v) => $v !== null),
            'target_mm' => $targetMm,
        ]);

        return $this->reuseOrDispatch($req, fn ($q) => $q->whereRaw('1 = 0'));
    }

    /** @param  array<string, mixed>  $about  what else is kept with the request (the trophy page: the words as the visitor typed them, `trophy_words`) */
    public function fromText(string $prompt, int $targetMm, ?string $ip, ?AnonymousSession $session, ?User $user, ?int $sourceRequestId = null, array $about = []): GenerationRequest
    {
        $prompt = trim($prompt);
        $req = $this->make('text', $ip, $session, $user, ['prompt' => $prompt, 'image_sha256' => hash('sha256', 'text:'.mb_strtolower($prompt)), 'target_mm' => $targetMm, 'source_request_id' => $sourceRequestId]
            + ($about ? ['description' => $about] : []));

        return $this->reuseOrDispatch($req, fn ($q) => $q->where('type', 'text')->where('image_sha256', $req->image_sha256));
    }

    /**
     * A free design from the home page (App\Domain\Intake\IntakeDesign, docs/AN.md §24.4): from the words, or from a
     * photo of the thing itself with the words as a hint. `description.intake` marks it: such a run (and every "change
     * it in words" after it) is counted by the home page's own limits, not by the daily quota of the other tools.
     */
    public function fromIntake(string $intakeToken, string $prompt, ?string $imageRelPath, int $targetMm, ?string $ip, ?AnonymousSession $session, ?User $user, bool $pay = false): GenerationRequest
    {
        $prompt = mb_substr(trim($prompt), 0, 500);
        $about = ['intake' => $intakeToken, 'name_en' => $prompt];
        if ($imageRelPath !== null) {
            $req = $this->make('image', $ip, $session, $user, ['image_path' => $imageRelPath, 'image_sha256' => null, 'prompt' => $prompt, 'description' => $about + ['delete_photo' => true], 'target_mm' => $targetMm]);

            return $this->reuseOrDispatch($req, fn ($q) => $q->whereRaw('1 = 0'), $pay);
        }
        $req = $this->make('text', $ip, $session, $user, ['prompt' => $prompt, 'image_sha256' => hash('sha256', 'text:'.mb_strtolower($prompt)), 'description' => $about, 'target_mm' => $targetMm]);

        return $this->reuseOrDispatch($req, fn ($q) => $q->where('type', 'text')->where('image_sha256', $req->image_sha256), $pay);
    }

    /**
     * A technical part from the home page (App\Domain\Design\ScadDesigner, docs/AV.md): the model writes an OpenSCAD script
     * from the visitor's words and answers. Goes through the home page's own gate like a free design (a first design and a
     * change in words count, the sliders' renders do not); never scaled (`target_mm` null: the dimensions are the part's).
     *
     * @param  array<int|string, string|int|float>  $answers  the answers to the router's questions, by the question's number; from the tool page of a part the dimensions by their keys
     * @param  array<string, string>  $photos  the tool page's photos of the part (role → relative path on the local disk): the run's own copies, the job deletes them when it ends
     */
    public function fromIntakeScad(string $intakeToken, string $text, array $answers, string $locale, ?string $ip, ?AnonymousSession $session, ?User $user, bool $pay = false, array $photos = []): GenerationRequest
    {
        $photos = array_filter($photos);
        $roles = array_keys($photos);
        $req = $this->make('scad', $ip, $session, $user, ['prompt' => mb_substr(trim($text), 0, 500), 'image_sha256' => null, 'target_mm' => null,
            // image_path and views carry the files the way a bust's do (GenerationRequest::forgetPhotos); `photos` says which is which
            'image_path' => $photos ? array_shift($photos) : null, 'views' => $photos ?: null,
            'description' => ['kind' => 'scad', 'intake' => $intakeToken, 'answers' => $answers, 'name_en' => 'part', 'attempts' => 0, 'locale' => $locale]
                + ($roles ? ['photo_roles' => $roles, 'delete_photo' => true, 'consent_at' => now()->toIso8601String()] : [])]);
        $req->engine = 'openscad';

        return $this->admitScad($req, $pay);
    }

    /** "Change it in words" on a part: a new script from the old one and the instruction. Counts as a design. */
    public function refineScad(GenerationRequest $src, string $instruction, ?string $ip, ?AnonymousSession $session, ?User $user, bool $pay = false): GenerationRequest
    {
        $d = (array) $src->description;
        $req = $this->make('scad', $ip, $session, $user, ['prompt' => $src->prompt, 'image_sha256' => null, 'target_mm' => null, 'source_request_id' => $src->id,
            'description' => ['kind' => 'scad', 'intake' => $d['intake'] ?? null, 'answers' => $d['answers'] ?? [], 'name_en' => $d['name_en'] ?? 'part', 'attempts' => 0,
                'locale' => $d['locale'] ?? app()->getLocale(), 'instruction' => mb_substr(trim($instruction), 0, 300), 'from' => $src->token]]);
        $req->engine = 'openscad';

        return $this->admitScad($req, $pay);
    }

    /**
     * The sliders: the same script with other values, no model and no count (only the render). The same values as a finished
     * render of this part (or the part itself) give that render back.
     *
     * @param  array<string, int|float>  $values  every parameter of the script, already checked
     */
    public function paramsScad(GenerationRequest $src, array $values, ?string $ip, ?AnonymousSession $session, ?User $user): GenerationRequest
    {
        $d = (array) $src->description;
        $same = fn (array $a, array $b) => self::normalised($a) === self::normalised($b);
        if ($same((array) ($d['values'] ?? []), $values)) {
            return $src;
        }
        $twin = GenerationRequest::where('type', 'scad')->where('source_request_id', $src->id)->where('engine', 'openscad+params')
            ->where('status', 'done')->whereNotNull('result_model_file_id')->latest('id')->get()
            ->first(fn (GenerationRequest $c) => $same((array) ($c->description['values'] ?? []), $values));
        if ($twin) {
            return $twin;
        }
        // what the customer changed against the parent is theirs now (`source = given`, the slider is stretched to a value beyond its range);
        // the others keep where they came from
        $before = self::normalised((array) ($d['values'] ?? []));
        $now = self::normalised($values);
        $params = array_map(function ($p) use ($before, $now) {
            $k = $p['key'];
            if (isset($now[$k]) && ($before[$k] ?? null) !== $now[$k]) {
                $p['source'] = 'given';
                $p['value'] = $now[$k];
                $p['min'] = min((float) $p['min'], $now[$k]);
                $p['max'] = max((float) $p['max'], $now[$k]);
            }

            return $p;
        }, (array) ($d['params'] ?? []));
        $req = $this->make('scad', $ip, $session, $user, ['prompt' => $src->prompt, 'image_sha256' => null, 'target_mm' => null, 'source_request_id' => $src->id,
            'description' => ['values' => $values, 'params' => $params, 'attempts' => 0, 'from' => $src->token] + array_diff_key($d, array_flip(['values', 'params', 'attempts', 'instruction', 'from']))]);
        $req->engine = 'openscad+params';
        $req->save();
        RenderScadDesign::dispatch($req->id);

        return $req->refresh();
    }

    /** @param  array<string, mixed>  $v */
    private static function normalised(array $v): array
    {
        $out = array_map(fn ($x) => round((float) $x, 6), $v);
        ksort($out);

        return $out;
    }

    private function admitScad(GenerationRequest $req, bool $pay): GenerationRequest
    {
        IntakeDesign::admit($req, $pay);
        $req->save();
        RenderScadDesign::dispatch($req->id);

        return $req->refresh();
    }

    /**
     * What the first generation was about, in words; null when it was a personal photo (likeness cannot be described).
     * A free design of the home page made from a photo of a thing still has its words.
     */
    public function basePrompt(GenerationRequest $src): ?string
    {
        if (! empty($src->description['delete_photo']) && empty($src->description['intake'])) {
            return null;
        }
        $base = $src->type === 'text' ? (string) $src->prompt : (string) ($src->description['name_en'] ?? $src->prompt ?? '');

        return trim($base) !== '' ? trim($base) : null;
    }

    /** "Make the handle longer": a new text generation from the original subject plus the wish. Counts as a generation. */
    public function refine(GenerationRequest $src, string $instruction, ?string $ip, ?AnonymousSession $session, ?User $user, bool $pay = false): GenerationRequest
    {
        $base = $this->basePrompt($src);
        if ($base === null) {
            throw new \InvalidArgumentException('not_refinable');
        }
        $prompt = mb_substr(rtrim($base, '. ').'. '.trim($instruction), 0, 500);
        if (! empty($src->description['intake'])) {
            // a design of the home page changed in words stays under the home page's limits
            $req = $this->make('text', $ip, $session, $user, ['prompt' => $prompt, 'image_sha256' => hash('sha256', 'text:'.mb_strtolower($prompt)), 'target_mm' => (int) ($src->target_mm ?: config('ai.default_target_mm', 80)),
                'source_request_id' => $src->id, 'description' => ['intake' => $src->description['intake'], 'name_en' => $prompt]]);

            return $this->reuseOrDispatch($req, fn ($q) => $q->where('type', 'text')->where('image_sha256', $req->image_sha256), $pay);
        }

        return $this->fromText($prompt, (int) ($src->target_mm ?: config('ai.default_target_mm', 80)), $ip, $session, $user, $src->id);
    }

    private function make(string $type, ?string $ip, ?AnonymousSession $session, ?User $user, array $attrs): GenerationRequest
    {
        return new GenerationRequest([
            'token' => Str::lower(Str::random(12)), 'owner_user_id' => $user?->id, 'anonymous_session_id' => $session?->id, 'ip' => $ip,
            'type' => $type, 'engine' => $this->generator->name(), 'status' => 'queued', 'progress' => 0,
        ] + $attrs);
    }

    /** Identical input already generated → copy the result (free, instant). Otherwise queue the job. */
    private function reuseOrDispatch(GenerationRequest $req, \Closure $sameInput, bool $pay = false): GenerationRequest
    {
        $prev = $req->image_sha256
            ? $sameInput(GenerationRequest::query())->where('status', 'done')->whereNotNull('result_model_file_id')->latest('id')->first()
            : null;
        if ($prev && $prev->target_mm === $req->target_mm) {
            $req->fill(['status' => 'done', 'progress' => 100, 'result_model_file_id' => $prev->result_model_file_id, 'cost_cents' => 0, 'engine' => preg_replace('/\+cache$/', '', (string) $prev->engine).'+cache']);
            $req->save();

            return $req;
        }
        // only real (paid) generations are subject to the daily quota
        $user = $req->owner_user_id ? User::find($req->owner_user_id) : null;
        if (! empty($req->description['intake'])) {
            // the home page's free designs have counts of their own (/admin/intake/design): so many free without an account,
            // so many more with one, then paid from the credit when a price is set and the visitor pressed the paid button
            IntakeDesign::admit($req, $pay);
            $req->save();
            GenerateModel::dispatch($req->id);

            return $req->refresh();
        }
        $quota = $this->quota($req->ip, $req->anonymous_session_id ? AnonymousSession::find($req->anonymous_session_id) : null, $user);
        if (! $quota['allowed']) {
            // beyond the free quota a signed-in customer may pay for the generation from the farm credit
            $price = (float) app(FarmSettings::class)->get('generation_price');
            if ($quota['reason'] !== 'daily_limit' || ! $user || $price <= 0 || ! config('farm.enabled')) {
                throw new QuotaExceeded($quota['reason'] ?? 'daily_limit', $quota['limit']);
            }
            try {
                // the price is defined in crowns; the account pays it in its own currency
                $paid = app(Wallet::class)->charge($user, $price, 'generation '.$req->token);
            } catch (InsufficientCredit $e) {
                throw new QuotaExceeded('credit', $quota['limit'], $e->needed, $e->missing(), $e->currency);
            }
            $req->paid_credit = abs((float) $paid->amount);
        }
        $req->save();
        GenerateModel::dispatch($req->id);

        return $req->refresh();
    }
}
