<?php

namespace App\Domain\Generation;

use App\Http\Controllers\Api\GenerationController;
use App\Models\AnonymousSession;
use App\Models\GenerationPass;
use App\Models\GenerationRequest;
use App\Models\User;
use App\Support\Locales;
use App\Support\Track;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The texts of every pass through the model tools, kept so the tools can be tuned (the owner, 5 Dec 2026: five refusals in a
 * row and nothing on the server said why). One row of `generation_passes` for every attempt and every step after it:
 * what was typed, what the reader made of it, the check's own words, what the customer was told, how long it took.
 * The admin's own attempts are kept too (they are not in `events`), marked `is_admin`.
 *
 * Never kept: the photo, the IP address, an e-mail (one typed into a text is blotted out). Texts are cut at self::MAX.
 * Writing never breaks the request: a failure is one warning in the log. A refusal is one warning line as well, because
 * production keeps nothing below that level. docs/X.md §11.
 */
final class PassLog
{
    /** The longest text kept, in characters. */
    public const MAX = 2000;

    /** What of a request's choices is kept as they came (codes and numbers; the typed texts have columns of their own). */
    private const OPTIONS = ['kind', 'style', 'faces', 'roughness', 'pedestal', 'pedestal_h', 'name_side', 'with_person', 'sex', 'subjects', 'target_mm', 'tool', 'page', 'describe', 'pay'];

    /** What of a generation's description goes to the row of its result. */
    private const KEPT = ['kind', 'style', 'faces', 'roughness', 'pedestal', 'pedestal_h', 'name_side', 'with_person', 'sex', 'subjects', 'trophy', 'stage', 'clean_failed', 'wish_unread', 'intake'];

    /** @var array<string, mixed> */
    private array $row;

    /** @var array<string, int> */
    private array $timings = [];

    /** @var array<string, mixed> */
    private array $options = [];

    private float $began;

    private bool $written = false;

    private function __construct(string $step, Request $request)
    {
        $this->began = microtime(true);
        $this->row = ['step' => $step, 'page' => 'home'];
        try {
            $this->row += [
                'anonymous_session_id' => $request->attributes->get('anon_session')?->id,
                'user_id' => $request->user()?->id,
                'is_admin' => Track::staff($request),
                'locale' => Locales::current(),
            ];
            $this->input($request->only([...self::OPTIONS, 'wish', 'prompt', 'instruction', 'text', 'pedestal_name', 'pedestal_dedication']));
        } catch (\Throwable $e) {
            Log::warning('Pass log: the request was not read', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    public static function begin(Request $request, string $step = 'request'): self
    {
        return new self($step, $request);
    }

    /**
     * What the request sent: the page, the kind, the choices and the texts as typed.
     *
     * @param  array<string, mixed>  $in
     */
    private function input(array $in): void
    {
        $this->row['page'] = Refusals::page($in);
        $this->row['kind'] = is_string($in['kind'] ?? null) ? $in['kind'] : null;
        foreach (['wish' => 'wish', 'prompt' => 'prompt', 'instruction' => 'prompt', 'text' => 'prompt', 'pedestal_name' => 'pedestal_name', 'pedestal_dedication' => 'pedestal_dedication'] as $field => $column) {
            if (is_string($in[$field] ?? null) && trim($in[$field]) !== '') {
                $this->row[$column] = $in[$field];
            }
        }
        foreach (self::OPTIONS as $key) {
            if (is_scalar($in[$key] ?? null) && (string) $in[$key] !== '') {
                $this->options[$key] = $in[$key];
            }
        }
    }

    /** The page, when the request does not say it itself (a change in words of an earlier model, the part designer). */
    public function page(string $page, ?string $kind = null): self
    {
        $this->row['page'] = $page;
        $this->row['kind'] = $kind ?? ($this->row['kind'] ?? null);

        return $this;
    }

    /** One more thing about the choices (which photos came, which side was left out and why). */
    public function option(string $key, mixed $value): self
    {
        $this->options[$key] = $value;

        return $this;
    }

    /** How long a step of the request took, from $since (microtime(true)). */
    public function took(string $what, float $since): self
    {
        $this->timings[$what.'_ms'] = ($this->timings[$what.'_ms'] ?? 0) + (int) round((microtime(true) - $since) * 1000);

        return $this;
    }

    /**
     * What the reader of the words answered (WishReader::read, PartDesign::ask), as it came.
     *
     * @param  array<string, mixed>  $answer
     */
    public function understood(array $answer): self
    {
        $this->row['understood'] = $answer;

        return $this;
    }

    /** An outside service that failed, in its own words. */
    public function serviceError(string $who, string $text): self
    {
        $this->row['service_error'] = trim(($this->row['service_error'] ?? '')."\n".$who.': '.$text);

        return $this;
    }

    /**
     * The photo check of one side: the first refusal's own words are the row's reason, every side's verdict goes to the choices.
     *
     * @param  array{ok: bool, subject: string, reason: string}  $check
     */
    public function checked(string $view, array $check): self
    {
        $this->options['checks'][$view] = array_filter(['ok' => (bool) $check['ok'], 'subject' => $check['subject'] ?? null, 'reason' => (string) ($check['reason'] ?? '') !== '' ? self::text((string) $check['reason'], 300) : null], fn ($v) => $v !== null);
        if (! $check['ok'] && $view === 'front') {
            $this->row['reason_text'] = (string) $check['reason'];
        }

        return $this;
    }

    /**
     * The answer that leaves: the row is written with what it says (once; a second call does nothing).
     * 2xx = accepted (with the generation's token), 409 = a question to the customer, 4xx = refused, 5xx = failed.
     */
    public function close(Response $response): void
    {
        if ($this->written) {
            return;
        }
        try {
            $status = $response->getStatusCode();
            $body = $response instanceof JsonResponse ? (array) $response->getData(true) : [];
            $generation = is_array($body['generation'] ?? null) ? $body['generation'] : [];
            $this->write([
                'outcome' => match (true) {
                    $status < 300 => 'accepted', $status === 409 => 'asked', $status < 500 => 'refused', default => 'failed'
                },
                'http_status' => $status,
                'error' => is_string($body['error'] ?? null) ? $body['error'] : ($status === 422 && isset($body['errors']) ? 'validation' : null),
                'reason_code' => is_string($body['code'] ?? null) ? $body['code'] : (is_string($body['reason'] ?? null) ? GenerationController::reasonCode($body['reason']) : null),
                'reason_text' => $this->row['reason_text'] ?? (is_string($body['reason'] ?? null) ? $body['reason'] : (isset($body['errors']) ? json_encode($body['errors'], JSON_UNESCAPED_UNICODE) : null)),
                'message' => trim((is_string($body['message'] ?? null) ? $body['message'] : (is_string($body['why'] ?? null) ? $body['why'] : '')).' '.(is_string($body['advice'] ?? null) ? $body['advice'] : '')) ?: null,
                'generation_token' => is_string($generation['token'] ?? null) ? $generation['token'] : null,
            ] + (isset($generation['status']) ? ['options' => $this->options + ['generation_status' => $generation['status']]] : []));
        } catch (\Throwable $e) {
            Log::warning('Pass log: the answer was not read', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** The request ended in an exception nobody answered (a 404 of an unknown description, a 500): kept, then it goes on. */
    public function crashed(\Throwable $e): void
    {
        if ($this->written) {
            return;
        }
        $status = match (true) {
            $e instanceof ValidationException => $e->status,
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            $e instanceof ModelNotFoundException => 404,
            default => 500,
        };
        $this->write([
            'reason_text' => $e instanceof ValidationException ? json_encode($e->errors(), JSON_UNESCAPED_UNICODE) : null,
            'outcome' => $status >= 500 ? 'failed' : 'refused', 'http_status' => $status, 'error' => class_basename($e),
            'service_error' => trim(($this->row['service_error'] ?? '')."\n".class_basename($e).': '.$e->getMessage()),
        ]);
    }

    /** @param  array<string, mixed>  $more */
    private function write(array $more): void
    {
        $this->written = true;
        $row = $more + $this->row + ['options' => $this->options, 'timings' => $this->timings, 'duration_ms' => (int) round((microtime(true) - $this->began) * 1000)];
        self::record($row);
    }

    /**
     * Writes one row: texts cut and blotted, the structured columns cut too. Never throws. A refusal or a failure is one
     * warning line of the log as well (code + page), because production's log starts at that level.
     *
     * @param  array<string, mixed>  $row
     */
    public static function record(array $row): ?GenerationPass
    {
        try {
            foreach (['wish', 'prompt', 'reason_text', 'message', 'service_error'] as $text) {
                $row[$text] = isset($row[$text]) && trim((string) $row[$text]) !== '' ? self::text((string) $row[$text]) : null;
            }
            $row['pedestal_name'] = isset($row['pedestal_name']) ? self::text((string) $row['pedestal_name'], 100) : null;
            $row['pedestal_dedication'] = isset($row['pedestal_dedication']) ? self::text((string) $row['pedestal_dedication'], 160) : null;
            foreach (['understood', 'options', 'prep', 'timings'] as $json) {
                $row[$json] = ! empty($row[$json]) && is_array($row[$json]) ? self::structure($row[$json]) : null;
            }
            foreach (['page' => 24, 'kind' => 16, 'step' => 24, 'outcome' => 16, 'error' => 40, 'reason_code' => 64, 'generation_token' => 40, 'locale' => 5] as $column => $width) {
                $row[$column] = isset($row[$column]) && (string) $row[$column] !== '' ? mb_substr((string) $row[$column], 0, $width) : null;
            }
            $row['locale'] ??= 'cs';
            $row['page'] ??= 'home';
            $pass = GenerationPass::create($row);
            if (in_array($pass->outcome, ['refused', 'failed'], true)) {
                Log::warning(sprintf('generation %s: %s%s on %s (%s, pass %d%s)', $pass->outcome, $pass->error ?? 'unknown', $pass->reason_code ? '/'.$pass->reason_code : '', $pass->page, $pass->step, $pass->id, $pass->is_admin ? ', admin' : ''));
            }

            return $pass;
        } catch (\Throwable $e) {
            Log::warning('Pass log: the row was not written', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
    }

    /**
     * A step or the end of a generation, seen where its row is written (GenerationRequest::booted, the model's `created` and
     * `updated`): the preparation of the photo when it changed (the clean picture, the front, the comparison, a retry), and
     * the result with the engine's own error.
     */
    public static function generationSaved(GenerationRequest $g, bool $created): void
    {
        try {
            if (! in_array($g->type, ['image', 'text', 'scad'], true)) {
                return;
            }
            $ended = in_array($g->status, ['done', 'failed'], true) && ($created || $g->wasChanged('status'));
            $prep = (array) (((array) $g->description)['prep'] ?? []);
            $before = $created ? [] : (array) (self::decoded($g->getOriginal('description'))['prep'] ?? []);
            $stepped = $prep !== [] && $prep != $before;
            if (! $ended && ! $stepped) {
                return;
            }
            $d = (array) $g->description;
            $failed = $g->status === 'failed';
            $error = $failed ? (string) ($g->error ?: 'failed') : '';
            // a short word is our own code (photo_unfit, timeout); anything longer is the engine's sentence
            $code = $failed ? (preg_match('/^[a-z_]{2,40}$/', $error) ? $error : 'engine_error') : null;
            self::record([
                'step' => $ended ? 'result' : 'prep',
                'outcome' => $ended ? ($failed ? 'failed' : 'finished') : 'step',
                'page' => Refusals::pageOf($g),
                'kind' => $d['kind'] ?? $g->type,
                'anonymous_session_id' => $g->anonymous_session_id,
                'user_id' => $g->owner_user_id,
                'is_admin' => self::staffOwns($g),
                'locale' => (string) ($g->notify_locale ?: Locales::current()),
                'error' => $code,
                'reason_code' => $prep['first_fault'] ?? (is_string($prep['check'] ?? null) && ! in_array($prep['check'], ['ok', 'skipped', 'unavailable'], true) ? $prep['check'] : null),
                'reason_text' => $prep['check_note'] ?? null,
                'wish' => $d['wish'] ?? null,
                'prompt' => $d['trophy_words'] ?? ($g->type === 'text' || $g->type === 'scad' ? $g->prompt : null),
                'pedestal_name' => $d['pedestal_name'] ?? null,
                'pedestal_dedication' => $d['pedestal_dedication'] ?? null,
                'understood' => array_filter(['instruction' => $d['wish_en'] ?? null, 'summary' => $g->type === 'scad' ? ($d['summary'] ?? null) : null, 'notes' => $g->type === 'scad' ? ($d['notes'] ?? null) : null]),
                'message' => $failed ? Refusals::message(Refusals::pageOf($g), match ($error) {
                    PhotoPrep::UNFIT => 'unfit', PhotoPrep::NOT_PREPARED => 'not_prepared', default => 'failed',
                }) : null,
                'service_error' => trim(($failed && $code === 'engine_error' ? $error : '')."\n".($prep['clean_error'] ?? '')."\n".($failed && $error === PhotoPrep::NOT_PREPARED ? (string) ($d['clean_failed'] ?? '') : '')) ?: null,
                'options' => array_filter(array_intersect_key($d, array_flip(self::KEPT)) + ['engine' => $g->engine, 'type' => $g->type, 'target_mm' => $g->target_mm, 'cost_cents' => $g->cost_cents, 'paid_credit' => $g->paid_credit], fn ($v) => $v !== null && $v !== ''),
                'prep' => $prep,
                'generation_token' => $g->token,
                'duration_ms' => $g->created_at ? (int) min(4_000_000_000, max(0, $g->created_at->diffInMilliseconds(now()))) : null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Pass log: the generation was not read', ['id' => $g->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** @return array<string, mixed> */
    private static function decoded(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    /** A generation of an admin, or of a browser an admin signed in from (the same people Track leaves out of `events`). */
    private static function staffOwns(GenerationRequest $g): bool
    {
        if ($g->owner_user_id && User::find($g->owner_user_id)?->isAdmin()) {
            return true;
        }

        return (bool) ($g->anonymous_session_id ? AnonymousSession::find($g->anonymous_session_id)?->staff : false);
    }

    /** A text as it is kept: whole characters only, cut at $max, with e-mails, IP addresses and keys in addresses blotted out. */
    public static function text(string $text, int $max = self::MAX): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[e-mail]', $text);
        $text = (string) preg_replace('/\b\d{1,3}(\.\d{1,3}){3}\b/', '[ip]', $text);
        $text = (string) preg_replace('/([?&](?:key|api_key|apikey|token|access_token)=)[^&\s"\']+/i', '$1…', $text);

        return mb_substr(trim($text), 0, $max);
    }

    /**
     * A structured answer as it is kept: every text in it cut and blotted; one that is still too long as a whole is kept as
     * the beginning of its JSON.
     *
     * @param  array<int|string, mixed>  $value
     * @return array<int|string, mixed>
     */
    public static function structure(array $value): array
    {
        array_walk_recursive($value, function (&$v) {
            if (is_string($v)) {
                $v = self::text($v);
            }
        });
        $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return mb_strlen($json) > 8 * self::MAX ? ['cut' => mb_substr($json, 0, self::MAX)] : $value;
    }
}
