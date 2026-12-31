<?php

namespace App\Support;

use App\Models\DesignerModel;
use App\Models\DesignerProfile;
use App\Models\Event;
use App\Models\FarmOrder;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as MatchedRoute;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Our own statistics, written to `events`. First-party and without any extra cookie: a visitor is the anonymous
 * session every visitor already has. Recording never breaks the page that calls it. What the numbers mean: docs/O.md.
 *
 * People only:
 *   robots   are no visitors: a page they fetch is one `crawl` (which robot, which page), nothing else (App\Support\Bots);
 *   a visit  is a person's once the browser confirmed it — the page's script called home (`meta.js`), or the
 *            visitor did something only a person does (`meta.act`); a robot dressed as a browser does neither;
 *   staff    a browser an admin signed in from is left out for good, signed in or not; so is a browser that says it
 *            runs our test (cookie mp_test=1 or header X-Matplace-Test: our scripts, a tester's own browser, docs/AJ.md).
 *
 * What an event keeps (`meta`) is numbers and codes only, never a text somebody typed, a photo or an address
 * (self::META): anything else is dropped before the line is written.
 *
 * Where a visit came from is decided once per browser session (first page) and remembered in the PHP session:
 *   designer  — arrived through a designer's ?ref= link (the cookie `ref` lasts 30 days)
 *   google | seznam | bing | facebook | instagram | youtube — by utm_source or the referring site
 *   chatgpt | claude | gemini | perplexity | copilot | ai_other — the same, from an AI chat (self::CHATS)
 *   direct    — no referrer        other — any other site
 */
final class Track
{
    public const REF_COOKIE = 'ref';

    /** Session key: events of a request that ended in a redirect, waiting for the next page. */
    public const OUTBOX = 'track.outbox';

    /**
     * Events the browser hears about as well, to pass them on to Google Analytics and the Meta pixel when the
     * visitor allowed it (resources/js/site/measure.ts). Page views are not among them: those tools count their own.
     */
    public const SHARED = ['upload', 'generate', 'calculation', 'download', 'order_created', 'order_paid', 'register', 'designer_enabled', 'designer_file_uploaded', 'ref_visit', 'search', 'share'];

    /** What of an event's details may leave the server: numbers and codes, never a text somebody typed. */
    private const SHARED_META = ['kind', 'tool', 'value', 'currency', 'order', 'results', 'event_id'];

    public const REF_DAYS = 30;

    /** The marker of our own test runs: this cookie set to 1, or the header with any value. */
    public const TEST_COOKIE = 'mp_test';

    public const TEST_HEADER = 'X-Matplace-Test';

    /**
     * The keys an event's `meta` may have. Values are numbers, true/false, or short codes; `path` is an address of
     * ours already masked (self::pathOf). The markers bot/staff/js/act are set by this class itself.
     */
    public const META = ['kind', 'tool', 'value', 'currency', 'order', 'results', 'event_id', 'path', 'printer', 'step', 'code', 'host', 'bot', 'staff', 'js', 'act',
        'route', 'confidence', 'ms', 'tokens', 'has_text', 'wants_shape', 'from', 'to', 'hint', 'edited'];   // host: the site an embedded calculator was shown on; route … to: the home page's router (docs/AN.md §22, from/to: §22.11 reroute; hint, edited: the example a wish began with, §23.4)

    /** The AI chats as sources of visits: key → name. ChatGPT marks its links itself (utm_source=chatgpt.com). */
    public const CHATS = ['chatgpt' => 'ChatGPT', 'claude' => 'Claude', 'gemini' => 'Gemini', 'perplexity' => 'Perplexity', 'copilot' => 'Copilot', 'ai_other' => 'Jiné AI chaty'];

    /** The chats stand first: gemini.google.com is no visit from Google's search. */
    private const SITES = [
        'chatgpt' => ['chatgpt.com', 'chat.openai.com'], 'claude' => ['claude.ai', 'claude.com'], 'gemini' => ['gemini.google.'],
        'perplexity' => ['perplexity.ai'], 'copilot' => ['copilot.microsoft.', 'copilot.com', 'copilot.cloud.microsoft'],
        'ai_other' => ['grok.com', 'chat.mistral.ai', 'chat.deepseek.com', 'www.meta.ai'],
        'google' => ['google.'], 'seznam' => ['seznam.cz'], 'bing' => ['bing.com'],
        'facebook' => ['facebook.com', 'fb.com', 'fb.me'], 'instagram' => ['instagram.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
    ];

    /** What only a person does. One of these makes the visit a person's even when its script never called home. */
    public const ACTIONS = ['upload', 'generate', 'calculation', 'order_created', 'order_paid', 'topup_started', 'topup', 'register', 'search', 'designer_enabled', 'designer_import', 'designer_file_uploaded', 'share', 'intake_submitted'];

    /** Pages whose address names public content; any other address with a parameter is kept as its pattern (/c/{calculation}): private links carry tokens. */
    private const PUBLIC_PAGES = ['printers.show', 'designers.show', 'collections.show', 'blog.show', 'models.show', 'catalog.category', 'catalog.show'];

    /** Session keys: the id of this browser session's `visit`, and how it was confirmed already. */
    private const VISIT = 'visit_id';

    private const CONFIRMED = 'visit_confirmed';

    /** @param  array<string, mixed>  $meta */
    public static function event(string $type, ?Model $subject = null, array $meta = [], ?string $subjectType = null): ?Event
    {
        try {
            $request = request();
            if (self::staff($request)) {
                return null;
            }
            $meta = self::clean($meta);
            $origin = self::origin($request);
            if (in_array($type, self::ACTIONS, true)) {
                self::confirm($request, 'act');
            }
            if (in_array($type, self::SHARED, true)) {
                $request->attributes->set('track.fired', array_merge((array) $request->attributes->get('track.fired', []), [
                    ['type' => $type, 'meta' => array_intersect_key($meta, array_flip(self::SHARED_META))],
                ]));
            }

            return Event::create([
                'session_id' => $request->attributes->get('anon_session')?->id,
                'user_id' => $request->user()?->id,
                'locale' => Locales::current(),
                'type' => $type,
                'subject_type' => $subjectType ?? ($subject ? self::typeOf($subject) : null),
                'subject_id' => $subject?->getKey(),
                'source' => $origin['source'],
                'ref_slug' => $origin['ref'],
                'utm' => $origin['utm'] ?: null,
                'meta' => $meta ?: null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Event was not recorded', ['type' => $type, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The first page of a browser session: one `visit` with where it landed. The funnels of the admin start here.
     * Robots, scripts and requests without a session are not visits.
     */
    public static function visit(Request $request, ?string $tool = null): ?Event
    {
        if (! $request->isMethod('GET') || $request->expectsJson() || Bots::is($request) || ! $request->hasSession() || $request->session()->has('visited')) {
            return null;
        }
        $request->session()->put('visited', now()->timestamp);
        $visit = self::event(Event::VISIT, null, array_filter(['path' => self::pathOf($request), 'tool' => $tool]));
        if ($visit) {
            $request->session()->put(self::VISIT, $visit->id);
        }

        return $visit;
    }

    /** A page a robot fetched: which robot and which page, no session and nothing about the machine behind it. */
    public static function crawl(Request $request, string $bot): ?Event
    {
        try {
            return Event::create(['type' => Event::CRAWL, 'source' => mb_substr($bot, 0, 20), 'locale' => Locales::current(), 'meta' => ['path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 190)]]);
        } catch (\Throwable $e) {
            Log::warning('Crawl was not recorded', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The page's script called home (resources/js/site/measure.ts → POST /api/seen): a browser really showed the
     * page. The visit of this session is confirmed as a person's, and the page counts as one page view (`page`),
     * at most once per address in a row.
     */
    public static function seen(Request $request, string $address): void
    {
        try {
            if (Bots::byAgent($request->userAgent()) !== null || ! $request->hasSession() || self::staff($request)) {
                return;
            }
            $path = self::pathOfAddress($address);
            self::confirm($request, 'js', $path);
            if ($request->session()->get('page_last') !== $path) {
                $request->session()->put('page_last', $path);
                self::event(Event::PAGE, null, ['path' => $path], 'page');
            }
        } catch (\Throwable $e) {
            Log::warning('Page view was not recorded', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Marks this session's visit as a person's: `js` = its script ran, `act` = the visitor did something.
     * A script that calls home in a session without a visit (the session began before visits were confirmed, or its
     * first page was not counted) is the visit itself.
     */
    private static function confirm(Request $request, string $by, ?string $path = null): void
    {
        if (! $request->hasSession() || in_array($by, (array) $request->session()->get(self::CONFIRMED, []), true)) {
            return;
        }
        $session = $request->session();
        $anon = $request->attributes->get('anon_session')?->id;
        $visit = $session->has(self::VISIT) ? Event::find($session->get(self::VISIT)) : null;
        $visit ??= $anon ? Event::where('session_id', $anon)->where('type', Event::VISIT)->where('created_at', '>', now()->subDay())->latest('id')->first() : null;
        if (! $visit && $by === 'js') {
            $session->put('visited', now()->timestamp);
            $visit = self::event(Event::VISIT, null, array_filter(['path' => $path]));
        }
        if (! $visit) {
            return;
        }
        $visit->forceFill(['meta' => [$by => true] + (array) $visit->meta])->save();
        $session->put(self::VISIT, $visit->id);
        $session->push(self::CONFIRMED, $by);
    }

    /**
     * True for a browser of the staff. The first time an admin is seen in a browser, the browser is remembered
     * (anonymous_sessions.staff) and what it did in the last 30 days is marked `meta.staff`, so it leaves the numbers.
     */
    public static function staff(Request $request): bool
    {
        $anon = $request->attributes->get('anon_session');
        if ($anon?->staff) {
            return true;
        }
        if (! self::test($request) && ! $request->user()?->isAdmin()) {
            return false;
        }
        if ($anon) {
            $anon->forceFill(['staff' => true])->saveQuietly();
            foreach (Event::where('session_id', $anon->id)->where('created_at', '>', now()->subDays(30))->get() as $event) {
                $event->forceFill(['meta' => ['staff' => true] + (array) $event->meta])->save();
            }
        }

        return true;
    }

    /** The request says it is one of our test runs (TODO #10): it is left out like the staff. */
    public static function test(Request $request): bool
    {
        return $request->cookie(self::TEST_COOKIE) === '1' || (string) $request->headers->get(self::TEST_HEADER, '') !== '';
    }

    /**
     * What a visitor was just shown as the result of something they started (their model is ready, their price is
     * computed, it failed): written once per subject and only for its owner, so polling and a shared link add nothing.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function outcome(string $type, Model $subject, array $meta = []): ?Event
    {
        try {
            $request = request();
            $anon = $request->attributes->get('anon_session')?->id;
            $user = $request->user()?->id;
            $session = $subject->getAttribute('anonymous_session_id');
            $owner = $subject->getAttribute('owner_user_id');
            if (! (($anon && $session === $anon) || ($user && $owner === $user))) {
                return null;
            }
            $done = Event::where('type', $type)->where('subject_type', self::typeOf($subject))->where('subject_id', $subject->getKey())
                ->when(isset($meta['step']), fn ($q) => $q->where('meta->step', $meta['step']))->exists();

            return $done ? null : self::event($type, $subject, $meta);
        } catch (\Throwable $e) {
            Log::warning('Outcome was not recorded', ['type' => $type, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * An order paid by card: the bank's webhook confirmed the money and the order was paid from it (OrderFlow::payFromCard).
     * The webhook is no visitor's request, so the line joins the visit that created the order. An order without its
     * `order_created` was made by the staff or by a test run, and is not counted now either.
     */
    public static function paidByCard(FarmOrder $order): ?Event
    {
        try {
            $created = Event::where('type', 'order_created')->where('meta->order', $order->id)->latest('id')->first();
            if (! $created || Event::where('type', 'order_paid')->where('meta->order', $order->id)->exists()) {
                return null;
            }
            $subject = $order->designer_model_id ? $order->designerModel : $order->modelFile;

            return Event::create([
                'session_id' => $created->session_id, 'user_id' => $order->user_id, 'locale' => $created->locale, 'type' => 'order_paid',
                'subject_type' => $subject ? self::typeOf($subject) : null, 'subject_id' => $subject?->getKey(),
                'source' => $created->source, 'ref_slug' => $created->ref_slug, 'utm' => $created->utm,
                'meta' => self::clean(array_filter(['order' => $order->id, 'value' => (float) $order->price_total, 'currency' => (string) $order->currency, 'kind' => 'card',
                    'tool' => $order->modelFile?->origin === 'tool' ? $order->modelFile->kind() : null, 'event_id' => 'order-'.$order->id])),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Card payment was not recorded', ['order' => $order->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * An account made by a guest's card payment (App\Domain\Farm\GuestCheckout): a `register` of kind `checkout`, in the
     * visit that made the order (the webhook is no visitor's request). Once per account.
     */
    public static function registeredAtCheckout(User $user, FarmOrder $order): ?Event
    {
        try {
            $id = 'register-'.$user->id;
            if (Event::where('type', 'register')->where('meta->event_id', $id)->exists()) {
                return null;
            }
            $created = Event::where('type', 'order_created')->where('meta->order', $order->id)->latest('id')->first();

            return Event::create([
                'session_id' => $created?->session_id, 'user_id' => $user->id, 'locale' => $created?->locale ?? Locales::current(), 'type' => 'register',
                'subject_type' => self::typeOf($user), 'subject_id' => $user->id,
                'source' => $created?->source ?? 'direct', 'ref_slug' => $created?->ref_slug, 'utm' => $created?->utm,
                'meta' => self::clean(['kind' => 'checkout', 'order' => $order->id, 'event_id' => $id]),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Registration at checkout was not recorded', ['user' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Money went back to the card (App\Domain\Farm\CardRefunds, docs/AO.md §2): one `refund` with the amount, in the
     * visit that created the order when there was one. Not a person's action: the statistics read it as money back.
     * `kind` is the reason (print_failed, cancelled, cancelled_running, not_paid, admin).
     */
    public static function refunded(PaymentRefund $refund): ?Event
    {
        try {
            $id = 'refund-'.$refund->id;
            if (Event::where('type', 'refund')->where('meta->event_id', $id)->exists()) {
                return null;
            }
            $created = $refund->farm_order_id ? Event::where('type', 'order_created')->where('meta->order', $refund->farm_order_id)->latest('id')->first() : null;

            return Event::create([
                'session_id' => $created?->session_id, 'user_id' => $refund->payment?->user_id, 'locale' => $created?->locale ?? Locales::current(), 'type' => 'refund',
                'source' => $created?->source ?? 'direct', 'ref_slug' => $created?->ref_slug, 'utm' => $created?->utm,
                'meta' => self::clean(array_filter(['order' => $refund->farm_order_id, 'value' => (float) $refund->amount, 'currency' => (string) $refund->currency, 'kind' => $refund->reason, 'event_id' => $id], fn ($v) => $v !== null)),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Refund was not recorded', ['refund' => $refund->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Credit arrived from the gateway (the webhook, no visitor behind it): one `topup` with the amount, in the visit
     * that started it (`topup_started` with the same event_id) when there was one. A webhook delivered twice writes it
     * once. `kind` says whether the money was asked for by an order's page (order) or on the credit page (topup).
     */
    public static function toppedUp(Payment $payment): ?Event
    {
        try {
            $id = 'topup-'.$payment->id;
            if (Event::where('type', 'topup')->where('meta->event_id', $id)->exists()) {
                return null;
            }
            $started = Event::where('type', 'topup_started')->where('meta->event_id', $id)->latest('id')->first();

            return Event::create([
                'session_id' => $started?->session_id, 'user_id' => $payment->user_id, 'locale' => $started?->locale ?? Locales::current(), 'type' => 'topup',
                'source' => $started?->source ?? 'direct', 'ref_slug' => $started?->ref_slug, 'utm' => $started?->utm,
                'meta' => self::clean(['value' => (float) $payment->amount, 'currency' => (string) $payment->currency, 'event_id' => $id, 'kind' => $payment->purpose === Payment::PURPOSE_ORDER ? 'order' : 'topup']),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Top-up was not recorded', ['payment' => $payment->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * An event's details as they may be kept (self::META): numbers, true/false and short codes. A key or a value of any
     * other shape (a text, an address, an array) is dropped.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function clean(array $meta): array
    {
        $out = [];
        foreach (array_intersect_key($meta, array_flip(self::META)) as $key => $value) {
            $ok = match (true) {
                is_int($value), is_float($value), is_bool($value) => true,
                is_string($value) && $key === 'path' => (bool) preg_match('#^/\S{0,189}$#u', $value),
                is_string($value) => (bool) preg_match('/^[A-Za-z0-9_.:\-]{1,64}$/', $value),
                default => false,
            };
            if ($ok) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** The address of the page being shown, as the statistics keep it. */
    public static function pathOf(Request $request): string
    {
        return self::masked($request->route(), '/'.ltrim($request->path(), '/'));
    }

    /** The same for an address the browser reported. */
    public static function pathOfAddress(string $address): string
    {
        $path = '/'.trim((string) parse_url($address, PHP_URL_PATH), '/');
        try {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
        } catch (\Throwable) {
            return '/?';   // no page of ours
        }

        return self::masked($route, $path);
    }

    /**
     * One page = one line in every language (the language is the event's `locale`), and no private token: an address
     * with parameters is kept as written only for public content, otherwise as its pattern.
     */
    private static function masked(?MatchedRoute $route, string $path): string
    {
        $first = explode('/', ltrim($path, '/'))[0];
        if (in_array($first, Locales::PREFIXED, true)) {
            $path = '/'.ltrim(substr(ltrim($path, '/'), strlen($first)), '/');
        }
        if ($route && array_diff($route->parameterNames(), ['locale']) && ! in_array(Locales::baseName($route->getName()), self::PUBLIC_PAGES, true)) {
            $path = '/'.ltrim((string) preg_replace('#^\{locale\}/?#', '', $route->uri()), '/');
        }

        return mb_substr($path, 0, 190);
    }

    /**
     * Somebody opened a tool's page: at most once per visitor, tool and half hour (like a page view of a model).
     */
    public static function tool(string $tool): ?Event
    {
        $request = request();
        if (Bots::is($request)) {
            return null;
        }
        $session = $request->attributes->get('anon_session')?->id;
        if ($session && Event::where('session_id', $session)->where('type', Event::VIEW)->where('subject_type', 'tool')->where('meta->tool', $tool)->where('created_at', '>', now()->subMinutes(30))->exists()) {
            return null;
        }

        return self::event(Event::VIEW, null, ['tool' => $tool], 'tool');
    }

    /**
     * Shared events recorded during this request so far.
     *
     * @return list<array{type: string, meta: array<string, mixed>}>
     */
    public static function fired(?Request $request = null): array
    {
        return array_values((array) ($request ?? request())->attributes->get('track.fired', []));
    }

    /**
     * What the page being rendered tells its scripts: the events of this request and those a redirect left behind.
     * Handing them over empties both, so nothing is reported twice.
     *
     * @return list<array{type: string, meta: array<string, mixed>}>
     */
    public static function forBrowser(): array
    {
        try {
            $request = request();
            $waiting = $request->hasSession() ? (array) $request->session()->pull(self::OUTBOX, []) : [];
            $now = self::fired($request);
            $request->attributes->set('track.fired', []);

            return array_values(array_merge($waiting, $now));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * A page view, at most once per visitor, subject and half hour (reloads and back-button visits do not count twice).
     */
    public static function view(Model $subject): ?Event
    {
        if (Bots::is(request())) {
            return null;
        }
        $session = request()->attributes->get('anon_session')?->id;
        if ($session && Event::where('session_id', $session)->where('type', Event::VIEW)->where('subject_type', self::typeOf($subject))
            ->where('subject_id', $subject->getKey())->where('created_at', '>', now()->subMinutes(30))->exists()) {
            return null;
        }

        return self::event(Event::VIEW, $subject);
    }

    public static function typeOf(Model $subject): string
    {
        return match (true) {
            $subject instanceof DesignerProfile => 'designer',
            $subject instanceof DesignerModel => 'designer_model',
            default => Str::snake(class_basename($subject)),
        };
    }

    /** The designer whose link brought this visitor (this request's ?ref=, else the cookie). */
    public static function ref(?Request $request = null): ?string
    {
        $request ??= request();
        $ref = $request->attributes->get('ref_slug') ?? $request->cookie(self::REF_COOKIE);

        return is_string($ref) && preg_match('/^[a-z0-9-]{1,140}$/', $ref) ? $ref : null;
    }

    /** @return array{source: string, ref: ?string, utm: array<string, string>} */
    public static function origin(Request $request): array
    {
        $ref = self::ref($request);
        $stored = $request->hasSession() ? $request->session()->get('origin') : null;
        if (! is_array($stored)) {
            $utm = array_filter(array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 80) : null, $request->only(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'])));
            $stored = ['source' => self::classify((string) ($utm['utm_source'] ?? ''), (string) $request->headers->get('referer'), $request->getHost()), 'utm' => $utm];
            if ($request->hasSession()) {
                $request->session()->put('origin', $stored);
            }
        }

        return ['source' => $ref ? 'designer' : $stored['source'], 'ref' => $ref, 'utm' => (array) ($stored['utm'] ?? [])];
    }

    public static function classify(string $utmSource, string $referer, string $ownHost): string
    {
        $utmSource = strtolower($utmSource);
        if ($utmSource === 'embed') {   // a link out of the calculator another site embedded (EmbedController, docs/AN.md §12)
            return 'embed';
        }
        foreach (array_keys(self::SITES) as $name) {
            if ($utmSource !== '' && str_contains($utmSource, $name)) {
                return $name;
            }
        }
        $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
        if ($host === '' || $host === strtolower($ownHost)) {
            return $utmSource !== '' ? 'other' : 'direct';
        }
        foreach (self::SITES as $name => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($host, $needle)) {
                    return $name;
                }
            }
        }

        return 'other';
    }
}
