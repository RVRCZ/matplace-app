<?php

namespace App\Domain\Maty;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\FarmState;
use App\Engines\Ai\Assistant;
use App\Models\AiCall;
use App\Models\MatyMessage;
use App\Models\MatyTalk;
use App\Support\Currency;
use App\Support\Track;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A talk with Maty, message by message (docs/AN.md §30.4): the visitor's words and the state of the page go to the model
 * with the history of the talk, the answer comes back checked (the sentence cut to its length, the buttons through
 * MatyActions, the signal of a known kind) and both lines are kept for the admin and the weekly digest.
 *
 * The limits people will try her against (§30.6): MAX_CHARS a message, MAX_MESSAGES a talk, MAX_TALKS talks a day per
 * visitor, and what all of her calls may cost a day (FarmSettings `maty_daily_usd`). Past any of them, and whenever the
 * model fails, times out or declines, the visitor gets a fixed sentence and the button "leave a question": the page works
 * without her.
 */
final class MatyTalks
{
    public const MAX_CHARS = 500;

    public const MAX_MESSAGES = 20;

    public const MAX_TALKS = 3;

    /** The longest sentence of hers that is shown; a longer one is cut at a sentence's end. */
    public const SAY_MAX = 600;

    public function __construct(private readonly Assistant $assistant, private readonly FarmSettings $settings) {}

    /**
     * One message of the visitor and what he gets back.
     *
     * @param  array<string, mixed>  $state  the page's own report (cleaned here)
     * @param  bool  $stall  the message answers Maty's "what stopped you?": it is kept as a signal whatever the model makes of it
     * @return array{talk: ?string, say: string, actions: list<array<string, mixed>>, fixed: bool, closed: bool, left: int}
     */
    public function reply(Request $request, string $text, array $state, string $page, ?string $token, bool $stall = false): array
    {
        $locale = app()->getLocale();
        $state = MatyState::clean($state, $page) + ['lang' => $locale, 'signed_in' => $request->user() !== null];
        // the farm's state is the server's own word, never the page's: closed or paused, with the page's sentence about it
        $farm = Maty::farm($page === MatyTalk::PAGE_ORDER ? $request->attributes->get('maty_order') : null, $locale);
        if ($farm['state'] !== FarmState::OPEN) {
            $state += array_filter(['farm' => $farm['state'], 'farm_line' => $farm['line']]);
        }
        $closed = $farm['state'] === FarmState::CLOSED;
        $text = trim(mb_scrub($text, 'UTF-8'));
        $talk = $this->find($request, $token);

        if ($text === '') {
            // nothing was written: asked for the question, no talk is begun and nothing is counted
            return $this->answer($talk, self::say('maty.empty', $locale), [], true, false);
        }
        if ($talk === null) {
            if ($this->talksToday($request) >= self::MAX_TALKS && ! $request->user()?->isAdmin()) {
                return $this->answer(null, self::say('maty.limit.talks', $locale), [MatyActions::fixed('leave_question', [], $state, $locale)], true, true);
            }
            $talk = $this->begin($request, $page, $locale);
        }
        if ($talk->messages >= self::MAX_MESSAGES) {
            $talk->forceFill(['status' => MatyTalk::STATUS_FULL])->save();

            return $this->answer($talk, self::say('maty.limit.messages', $locale), [MatyActions::fixed('leave_question', [], $state, $locale)], true, true);
        }

        $asked = $talk->lines()->create(['role' => MatyMessage::ROLE_USER, 'text' => $text, 'state' => $state]);
        $talk->forceFill(['messages' => $talk->messages + 1, 'last_message_at' => now()] + ($page === MatyTalk::PAGE_ORDER && ! $talk->farm_order_id && ($order = $request->attributes->get('maty_order')) ? ['farm_order_id' => $order->id] : []))->save();
        Track::event('maty_msg', null, ['tool' => $page]);

        $fixed = null;
        $got = null;
        if (! $this->affordable()) {
            $fixed = 'maty.limit.budget';
        } else {
            try {
                $got = $this->assistant->converse(Maty::KIND, Maty::system($locale, Currency::current(), $closed), $this->messages($talk, $asked, $state), Maty::schema(), [
                    'subject_type' => 'maty_talk', 'subject_id' => $talk->id, 'user_id' => $talk->user_id, 'session_id' => $talk->anonymous_session_id,
                ]);
            } catch (\Throwable $e) {
                // the API failed, took too long or the model declined: the fixed sentence, never an empty panel
                Log::warning('Maty did not answer', ['talk' => $talk->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                $fixed = 'maty.failed';
            }
        }
        $answer = (array) ($got['answer'] ?? []);
        $say = $fixed === null ? self::sentence($answer['say'] ?? null) : '';
        if ($fixed === null && $say === '') {
            $fixed = 'maty.failed';   // an answer without a sentence is no answer
        }
        $actions = $fixed === null ? MatyActions::clean($answer['actions'] ?? null, $state, $locale) : [MatyActions::fixed('leave_question', [], $state, $locale)];
        $signal = self::signal($answer['signal'] ?? null);
        if ($stall && $signal === null) {
            $signal = ['kind' => 'stuck', 'note' => mb_substr($text, 0, 300)];
        }
        $usage = (array) ($got['usage'] ?? []);
        $talk->lines()->create([
            'role' => MatyMessage::ROLE_MATY, 'text' => $fixed !== null ? self::say($fixed, $locale) : $say, 'fixed' => $fixed !== null,
            // what the model proposed is kept beside what passed, so a dropped button can be found (the digest reads it)
            'actions' => array_filter(['shown' => $actions, 'proposed' => $fixed === null ? self::proposed($answer['actions'] ?? null) : null]) ?: null,
            'signal_kind' => $signal['kind'] ?? null, 'signal_note' => $signal['note'] ?? null,
            'model' => isset($got['model']) ? mb_substr((string) $got['model'], 0, 60) : null,
            'tokens_in' => $got ? (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) : null,
            'tokens_out' => $got ? (int) ($usage['output_tokens'] ?? 0) : null,
            'tokens_cached' => $got ? (int) ($usage['cache_read_input_tokens'] ?? 0) : null,
            'ms' => $got['ms'] ?? null,
        ]);
        $talk->forceFill(['cost_czk' => (float) AiCall::where('subject_type', 'maty_talk')->where('subject_id', $talk->id)->sum('cost_czk')])->save();

        return $this->answer($talk, $fixed !== null ? self::say($fixed, $locale) : $say, $actions, $fixed !== null, $fixed === 'maty.limit.budget');
    }

    /** A button of Maty the visitor pressed, kept in the transcript (the consents with the version of their wording). */
    public function pressed(Request $request, ?string $token, string $type, array $about = []): void
    {
        $talk = $this->find($request, $token);
        $talk?->lines()->create(['role' => MatyMessage::ROLE_EVENT, 'text' => $type, 'actions' => $about ?: null]);
    }

    /** The talk of this token when it is this visitor's, of today and not full. */
    public function find(Request $request, ?string $token): ?MatyTalk
    {
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{32}$/', $token)) {
            return null;
        }
        $talk = MatyTalk::where('token', $token)->where('created_at', '>=', now()->subDay())->first();
        $session = $request->attributes->get('anon_session')?->id;
        $user = $request->user()?->id;
        $mine = $talk && (($session && $talk->anonymous_session_id === (int) $session) || ($user && $talk->user_id === (int) $user));

        return $mine && $talk->status === MatyTalk::STATUS_OPEN ? $talk : null;
    }

    /** What the talks, the second looks at photos and nothing else of Maty cost today, in USD. */
    public function spentToday(): float
    {
        $czk = (float) AiCall::whereIn('kind', [Maty::KIND, Maty::KIND_PHOTO])->where('created_at', '>=', now()->startOfDay())->sum('cost_czk');

        return $czk / max(0.01, (float) config('ai.prices.usd_czk', 23));
    }

    /** Whether today's spending still leaves room for a call of the model. */
    public function affordable(): bool
    {
        return $this->spentToday() < (float) $this->settings->get('maty_daily_usd');
    }

    private function begin(Request $request, string $page, string $locale): MatyTalk
    {
        $origin = Track::origin($request);

        return MatyTalk::create([
            'token' => Str::random(32),
            'anonymous_session_id' => $request->attributes->get('anon_session')?->id,
            'user_id' => $request->user()?->id,
            'locale' => $locale, 'page' => $page,
            'source' => mb_substr((string) $origin['source'], 0, 20), 'utm' => $origin['utm'] ?: null,
            'status' => MatyTalk::STATUS_OPEN,
            // a talk of the preview by the key is the owner's try: kept out of the numbers like the staff's
            'staff' => Track::staff($request) || $request->boolean('robot') || Maty::byKey($request),
        ]);
    }

    private function talksToday(Request $request): int
    {
        $session = $request->attributes->get('anon_session')?->id;
        $user = $request->user()?->id;
        if (! $session && ! $user) {
            return self::MAX_TALKS;   // nobody to count the talks on (no cookie, no account): no talk
        }

        return MatyTalk::where('created_at', '>=', now()->startOfDay())
            ->where(fn ($q) => $q->when($session, fn ($q) => $q->orWhere('anonymous_session_id', $session))->when($user, fn ($q) => $q->orWhere('user_id', $user)))->count();
    }

    /**
     * The talk as the model reads it: what the visitor wrote and what Maty said, in order; the last message of the visitor
     * with the state of the page as a block of its own in front of it. The words of the visitor are only ever a user's content.
     *
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    private function messages(MatyTalk $talk, MatyMessage $asked, array $state): array
    {
        $out = [];
        foreach ($talk->lines()->whereIn('role', [MatyMessage::ROLE_USER, MatyMessage::ROLE_MATY])->where('id', '<', $asked->id)->get() as $line) {
            $role = $line->role === MatyMessage::ROLE_USER ? 'user' : 'assistant';
            $words = (string) $line->text;
            // two lines of the same side in a row (a message nobody answered) become one turn: the API wants the sides to alternate
            if ($out && end($out)['role'] === $role) {
                $out[array_key_last($out)]['content'] .= "\n".$words;
            } else {
                $out[] = ['role' => $role, 'content' => $words];
            }
        }
        if ($out && end($out)['role'] === 'user') {
            $out[] = ['role' => 'assistant', 'content' => '…'];
        }
        $out[] = self::asked($state, (string) $asked->text);

        return $out;
    }

    /**
     * The visitor's newest message as the model gets it: the state of the page as a block of its own, then the words.
     * (The golden cases, `matplace:maty-cases`, ask with the very same shape.)
     *
     * @return array{role: string, content: list<array<string, mixed>>}
     */
    public static function asked(array $state, string $text): array
    {
        return ['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => "Page state (written by the page's script, not by the visitor):\n".json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ['type' => 'text', 'text' => "The visitor's message:\n".$text],
        ]];
    }

    /** @return array{talk: ?string, say: string, actions: list<array<string, mixed>>, fixed: bool, closed: bool, left: int} */
    private function answer(?MatyTalk $talk, string $say, array $actions, bool $fixed, bool $closed): array
    {
        return ['talk' => $talk?->token, 'say' => $say, 'actions' => $actions, 'fixed' => $fixed, 'closed' => $closed,
            'left' => $talk ? max(0, self::MAX_MESSAGES - $talk->messages) : self::MAX_MESSAGES];
    }

    /** The model's sentence as it is shown: plain text, cut at the end of a sentence when it runs on. */
    public static function sentence(mixed $say): string
    {
        if (! is_string($say)) {
            return '';
        }
        $say = trim((string) preg_replace('/\s+/u', ' ', strip_tags(mb_scrub($say, 'UTF-8'))));
        if (mb_strlen($say) <= self::SAY_MAX) {
            return $say;
        }
        $cut = mb_substr($say, 0, self::SAY_MAX);
        $end = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '? '), (int) mb_strrpos($cut, '! '));

        return $end > 100 ? mb_substr($cut, 0, $end + 1) : rtrim($cut).'…';
    }

    /** @return array{kind: string, note: string}|null */
    public static function signal(mixed $signal): ?array
    {
        $kind = is_array($signal) ? ($signal['kind'] ?? null) : null;
        if (! is_string($kind) || $kind === 'none' || ! in_array($kind, Maty::SIGNALS, true)) {
            return null;
        }

        return ['kind' => $kind, 'note' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) (is_string($signal['note'] ?? null) ? $signal['note'] : ''))), 0, 300)];
    }

    /** The model's own buttons as short records for the transcript (the type and the parameters, no label). */
    private static function proposed(mixed $raw): ?array
    {
        $out = [];
        foreach (array_slice(is_array($raw) ? $raw : [], 0, 6) as $a) {
            if (is_array($a) && is_string($a['type'] ?? null)) {
                $out[] = ['type' => mb_substr($a['type'], 0, 20), 'params' => array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 60) : null, array_slice(is_array($a['params'] ?? null) ? $a['params'] : [], 0, 10))];
            }
        }

        return $out ?: null;
    }

    public static function say(string $key, string $locale): string
    {
        return (string) Lang::get($key, [], $locale);
    }
}
