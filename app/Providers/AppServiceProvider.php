<?php

namespace App\Providers;

use App\Domain\Calculation\MaterialCatalog;
use App\Domain\Calculation\PriceEngine;
use App\Domain\Calculation\RoughEstimator;
use App\Domain\Calculation\ShapeRange;
use App\Domain\Designer\DesignerProfiles;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\FarmState;
use App\Domain\Farm\Palette;
use App\Domain\Mail\Outbox;
use App\Domain\Maty\MatyTalks;
use App\Domain\Tools\ToolVisibility;
use App\Events\AccountErasing;
use App\Models\Event as Visit;
use App\Routing\LocalizedUrlGenerator;
use App\Support\ClosedTranslator;
use App\Support\RegisterGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MaterialCatalog::class, fn () => new MaterialCatalog(config('materials')));
        $this->app->singleton(PriceEngine::class, fn () => new PriceEngine(config('pricing')));
        $this->app->singleton(RoughEstimator::class, fn ($app) => new RoughEstimator(config('pricing.rough'), $app->make(MaterialCatalog::class)));
        $this->app->singleton(ShapeRange::class, fn () => new ShapeRange(config('pricing.rough.range')));
        // scoped: the admin's overrides are read once per request / queue job, never kept across them
        $this->app->scoped(FarmSettings::class);
        // the colour catalogue is read once per request: a page with twenty swatch fields asks it twenty times
        $this->app->scoped(Palette::class);
        // which tools the admin switched off: read once per request (the catalogue asks for every tool)
        $this->app->scoped(ToolVisibility::class);

        // a closed farm says its texts without prices and without the print to visitors who are not admins: the "<key>.closed"
        // variant wherever one exists (App\Support\ClosedTranslator, PricesShown; docs/AL.md §23.9)
        $this->app->extend('translator', function (Translator $t) {
            $closed = new ClosedTranslator($t->getLoader(), $t->getLocale());
            $closed->setFallback($t->getFallback());

            return $closed;
        });

        // route() follows the language of the page (App\Support\Locales): the framework's generator is swapped for ours
        $this->app->extend('url', function (UrlGenerator $url, $app) {
            $localized = new LocalizedUrlGenerator($app['router']->getRoutes(), $url->getRequest(), $app['config']['app.asset_url']);
            $localized->setSessionResolver(fn () => $app['session'] ?? null);
            $localized->setKeyResolver(fn () => [$app['config']->get('app.key'), ...($app['config']->get('app.previous_keys') ?? [])]);

            return $localized;
        });
    }

    /** The admin's switches from farm_settings over the config: the marketplace, the farm's state and visibility, the AI limits. */
    private function applySwitches(): void
    {
        try {
            if (Schema::hasTable('farm_settings')) {
                $s = $this->app->make(FarmSettings::class);
                // the state of the service (open / paused / closed, FarmState): `farm.open` stays what the gate reads
                $state = FarmState::fromSettings($s);
                config([
                    'features.marketplace' => (bool) $s->get('marketplace'), 'farm.public' => (bool) $s->get('farm_public'),
                    'farm.open' => $state !== FarmState::CLOSED, 'farm.state' => $state,
                    'farm.pause_until' => (string) $s->get('farm_pause_until'), 'farm.pause_note' => (array) $s->get('farm_pause_note'),
                ]);
                // the spare-part inquiry is the marketplace's tool: on offer when the marketplace is, by the same switch
                // (its page would answer 404 to the visitors of a marketplace switched on here and not in .env: ToolGate)
                config(['tools.spare.available' => (bool) $s->get('marketplace')]);
                // the daily AI limits the admin set at /admin/ai (config/ai.php holds the defaults)
                $s->applyAiLimits();
            }
        } catch (\Throwable) {
            // no database yet (first install, artisan key:generate…): the .env defaults stand
        }
    }

    public function boot(): void
    {
        // Anonymous use is unlimited by design; these limits only stop abuse of the heavy endpoints.
        // Staging safety: real people were imported from the legacy site. Until launch every outgoing mail goes to one inbox.
        if ($to = config('mail.always_to')) {
            Mail::alwaysTo($to);
        }

        // product switches live in farm_settings so the admin flips them at /admin/farm/settings; .env is only the default
        $this->applySwitches();
        // a queue worker lives for hours: before every job it reads the switches again, or a pause set meanwhile would
        // not hold an order the worker puts into the queue (PrepareFarmOrder → Dispatcher) and its mails would not say it.
        // Not for the sync queue, which runs inside the request that has just read them (and inside the tests' own config)
        Event::listen(function (JobProcessing $job) {
            if ($job->connectionName !== 'sync') {
                $this->applySwitches();
            }
        });

        // an account being deleted takes its designer profile down with it and leaves the statistics without a person
        Event::listen(function (AccountErasing $erasing) {
            $this->app->make(DesignerProfiles::class)->eraseFor($erasing->user);
            Visit::where('user_id', $erasing->user->id)->update(['user_id' => null]);
        });

        // @money($order->total()) prints a Money as it is; @money(149) a price defined in crowns, in the visitor's
        // currency; @money(12.5, 'EUR') an amount in a named currency. No template writes "Kč" by itself.
        Blade::directive('money', fn (string $expression) => "<?php echo e(\\App\\Support\\Money::show({$expression})); ?>");

        // every mail that leaves is listed in /admin/emails as sent; one an admin approved there is in the list already
        Event::listen(function (MessageSent $sent) {
            if ($sent->message->getHeaders()->has('X-Matplace-Outgoing')) {
                return;
            }
            $to = implode(', ', array_map(fn ($a) => $a->getAddress(), $sent->message->getTo()));
            Outbox::logSent($to, (string) $sent->message->getSubject(), (string) ($sent->message->getTextBody() ?? strip_tags((string) $sent->message->getHtmlBody())), app()->getLocale());
        });

        // the admin tries the tools in bursts and is not counted
        RateLimiter::for('uploads', fn (Request $r) => $r->user()?->isAdmin() ? Limit::none() : Limit::perMinute(20)->by($r->ip()));
        RateLimiter::for('calculations', fn (Request $r) => $r->user()?->isAdmin() ? Limit::none() : Limit::perMinute(60)->by($r->ip()));
        // the home page's router (docs/AN.md §22): five decisions an hour per browser session and per address, twenty a day per address (config/home.php); the admin tries freely
        RateLimiter::for('intake', fn (Request $r) => $r->user()?->isAdmin() ? Limit::none() : [
            Limit::perHour(max(1, (int) config('home.intake.limits.per_hour', 5)))->by('intake-s:'.($r->attributes->get('anon_session')?->id ?? $r->ip())),
            Limit::perHour(max(1, (int) config('home.intake.limits.per_hour', 5)))->by('intake-ip:'.$r->ip()),
            // a robot that waits out the hour still meets the day (config/home.php, docs/AN.md §23.2)
            Limit::perDay(max(1, (int) config('home.intake.limits.per_day', 20)))->by('intake-day:'.$r->ip()),
        ]);
        // Maty's messages (docs/AN.md §30): the talks themselves are counted by MatyTalks (20 messages a talk, 3 talks a day, answered
        // with a sentence); this is the wall behind them for a script that ignores the page
        RateLimiter::for('maty', fn (Request $r) => $r->user()?->isAdmin() ? Limit::none() : [
            Limit::perMinute(12)->by('maty-m:'.($r->attributes->get('anon_session')?->id ?? $r->ip())),
            Limit::perDay(MatyTalks::MAX_TALKS * MatyTalks::MAX_MESSAGES + 20)->by('maty-d:'.($r->attributes->get('anon_session')?->id ?? $r->ip())),
            Limit::perDay(400)->by('maty-ip:'.$r->ip()),
        ]);
        // registrations from one address (IPv6 by its /64): 3 an hour, 5 a day. Only a registration that made an account
        // counts (a typo in the password is no registration); over the limit the form says so, as a page (docs/AH.md §10)
        RateLimiter::for('register', function (Request $r) {
            $ip = RegisterGuard::ipKey($r);
            $made = fn () => Auth::check();
            $page = function (Request $request, array $headers) {
                $request->session()->flashInput($request->except(['password', '_token', 't']));   // the form stays filled in

                return response()->view('auth.register', ['limited' => true], 429, $headers);
            };

            return [
                Limit::perHour(RegisterGuard::PER_HOUR)->by('register-h:'.$ip)->after($made)->response($page),
                Limit::perDay(RegisterGuard::PER_DAY)->by('register-d:'.$ip)->after($made)->response($page),
            ];
        });
    }
}
