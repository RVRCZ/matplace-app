<?php

namespace App\Domain\Maty;

use App\Engines\Ai\Assistant;
use App\Engines\Vision\VisionDescriber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A second opinion on a pet photo the quick check refused (docs/prompts/maty-kolo1.md §5): the visitor says "there is an
 * animal on the photo, try again", the page sends the same photo once more with the ticket it got with the refusal, and a
 * stronger model looks at it by the very same rules (VisionDescriber::rules). Never for a photo refused for its content.
 *
 * One second opinion per photo (the ticket is used up, and the photo's fingerprint is remembered for the day) and
 * PER_DAY per visitor. Off unless FEATURE_PHOTO_RECHECK is on.
 */
final class PhotoRecheck
{
    /** The refusals a second look may overturn (Refusals::ON_PAGE['pet'] without `content` and `unknown`). */
    public const CODES = ['no_animal', 'cropped', 'pose', 'unclear', 'several'];

    /** The modes of the photo check that belong to a pet (GenerationController). */
    public const MODES = ['pet', 'pet_any', 'pet_owner'];

    public const PER_DAY = 3;

    private const TICKET_MINUTES = 30;

    public function __construct(private readonly Assistant $assistant) {}

    public static function on(): bool
    {
        // with Maty's preview (her switch still off) the second look is shown too: the preview is what a visitor gets with both on
        return (bool) config('features.photo_recheck') || (! config('features.maty') && Maty::previewed());
    }

    /**
     * The ticket for one second opinion, given with the first refusal; null when none is offered (the switch is off, the
     * refusal is not one a second look may change, the day's three are used, or this very photo had its second look).
     */
    public static function offer(Request $request, ?string $mode, string $code, ?string $fingerprint): ?string
    {
        if (! self::on() || ! in_array($mode, self::MODES, true) || ! in_array($code, self::CODES, true) || self::usedToday($request) >= self::PER_DAY) {
            return null;
        }
        if ($fingerprint !== null && Cache::has(self::photoKey($request, $fingerprint))) {
            return null;
        }
        $ticket = Str::random(32);
        Cache::put('maty:recheck:'.$ticket, ['who' => self::who($request), 'code' => $code], now()->addMinutes(self::TICKET_MINUTES));

        return $ticket;
    }

    /**
     * Takes the ticket (it works once, for the visitor who got it) and counts the second opinion into the day.
     *
     * @return string|null the code of the first refusal, null when there is no valid ticket
     */
    public static function claim(Request $request, mixed $ticket, ?string $fingerprint): ?string
    {
        if (! self::on() || ! is_string($ticket) || ! preg_match('/^[A-Za-z0-9]{32}$/', $ticket)) {
            return null;
        }
        $held = Cache::pull('maty:recheck:'.$ticket);
        if (! is_array($held) || ($held['who'] ?? null) !== self::who($request) || self::usedToday($request) >= self::PER_DAY) {
            return null;
        }
        Cache::put(self::dayKey($request), self::usedToday($request) + 1, now()->endOfDay());
        if ($fingerprint !== null) {
            Cache::put(self::photoKey($request, $fingerprint), 1, now()->endOfDay());
        }

        return (string) $held['code'];
    }

    public static function usedToday(Request $request): int
    {
        return (int) Cache::get(self::dayKey($request), 0);
    }

    /**
     * The stronger model's own look, in the shape of VisionDescriber::moderate. When it cannot be asked (no key, an error,
     * a picture too large to send) the photo stays refused for the first reason: a second opinion never fails open.
     *
     * @return array{ok: bool, subject: string, reason: string, coat?: string}
     */
    public function second(string $path, string $mode, string $first): array
    {
        $refused = ['ok' => false, 'subject' => 'unknown', 'reason' => $first];
        if (! $this->assistant->available() || ! is_file($path) || filesize($path) > 4_500_000) {
            return $refused;
        }
        try {
            $answer = $this->assistant->ask(Maty::KIND_PHOTO, VisionDescriber::rules('front', $mode), 'Screen this photo.', self::schema(), [$path], ['subject_type' => 'photo_recheck']);
        } catch (\Throwable $e) {
            Log::warning('maty: the second opinion on a photo failed', ['error' => $e->getMessage()]);

            return $refused;
        }
        $ok = (bool) ($answer['ok'] ?? false);
        $coat = VisionDescriber::coat($answer['coat'] ?? null);

        return ['ok' => $ok, 'subject' => (string) ($answer['subject'] ?? 'other'), 'reason' => $ok ? '' : ((string) ($answer['reason'] ?? '') ?: $first)]
            + ($coat !== '' ? ['coat' => $coat] : []);
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['ok', 'subject', 'reason', 'coat'],
            'properties' => [
                'ok' => ['type' => 'boolean'],
                'subject' => ['type' => 'string', 'enum' => ['person', 'pet', 'object', 'character', 'other']],
                'reason' => ['type' => 'string', 'description' => 'Empty when ok is true; else exactly one of the reason words the rules name, or a short English reason for a content refusal.'],
                'coat' => ['type' => 'string', 'enum' => [...VisionDescriber::COATS, ''], 'description' => 'The main colour of the animal\'s coat, empty when there is no animal or it cannot be told.'],
            ],
        ];
    }

    private static function who(Request $request): string
    {
        $user = $request->user();
        $session = $request->attributes->get('anon_session');

        return $user ? 'u'.$user->id : ($session?->id ? 's'.$session->id : 'i'.sha1((string) $request->ip()));
    }

    private static function dayKey(Request $request): string
    {
        return 'maty:recheck:day:'.now()->toDateString().':'.self::who($request);
    }

    private static function photoKey(Request $request, string $fingerprint): string
    {
        return 'maty:recheck:photo:'.self::who($request).':'.$fingerprint;
    }
}
