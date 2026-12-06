<?php

use App\Http\Middleware\AuthenticateFarmAgent;
use App\Http\Middleware\EnsureAnonymousSession;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureFeature;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSalesperson;
use App\Http\Middleware\ForwardEvents;
use App\Http\Middleware\GuardModelFile;
use App\Http\Middleware\IntakeHandoff;
use App\Http\Middleware\LegacyRedirects;
use App\Http\Middleware\RecordMissing;
use App\Http\Middleware\RecordVisit;
use App\Http\Middleware\RememberReferral;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ToolGate;
use App\Models\AnonymousSession;
use App\Support\Consent;
use App\Support\Locales;
use App\Support\Track;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // farm-agent API and payment webhooks: stateless, outside the web group
        then: fn () => Route::middleware(SubstituteBindings::class)->group(__DIR__.'/../routes/agent.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SetLocale::class,
            EnsureAnonymousSession::class,
            RememberReferral::class,
            ToolGate::class,
            IntakeHandoff::class,     // a tool's page opened from the home page's router with ?intake=<token> (docs/AN.md §22)
            RecordVisit::class,
            ForwardEvents::class,
            SecurityHeaders::class,   // Permissions-Policy and the Content-Security-Policy (config/security.php)
        ]);
        // addresses of the old site are answered before routing (config/legacy.php)
        $middleware->prepend(LegacyRedirects::class);
        // what neither the old nor the new site answers to is collected for a decision (admin: statistics)
        $middleware->append(RecordMissing::class);
        // written by the cookie bar in the browser: a plain value
        $middleware->encryptCookies(except: [Consent::COOKIE]);
        // mp_sid is a plain random token (never encrypted) so the value survives across app-key rotations and tests
        $middleware->encryptCookies(except: [AnonymousSession::COOKIE]);
        // the language must be known before "auth" sends a guest to the login page of that language
        $middleware->prependToPriorityList(AuthenticatesRequests::class, SetLocale::class);
        // lang_seen only says "this browser has been here": a plain value, readable without the app key
        $middleware->encryptCookies(except: [Locales::SEEN_COOKIE]);
        // mp_test=1 marks our own test runs (TODO #10, docs/AJ.md): set by scripts and by hand, so a plain value
        $middleware->encryptCookies(except: [Track::TEST_COOKIE]);
        $middleware->alias(['role' => EnsureRole::class, 'farm.agent' => AuthenticateFarmAgent::class, 'feature' => EnsureFeature::class, 'verified.email' => EnsureEmailVerified::class, 'file' => GuardModelFile::class, 'sales' => EnsureSalesperson::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        // JSON API used by the calculator page (same-origin, cookie session); CSRF is enforced by SameSite cookies.
        $middleware->validateCsrfTokens(except: ['api/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // an address nothing answers to never reached SetLocale: the "not found" page still speaks the language of its prefix
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $request->route()) {
                app()->setLocale(Locales::fromPath($request->path()));
            }

            return null;
        });
    })->create();
