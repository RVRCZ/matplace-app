<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\AffiliateAdminController;
use App\Http\Controllers\Admin\CatalogController as AdminCatalogController;
use App\Http\Controllers\Admin\CollectionController as AdminCollectionController;
use App\Http\Controllers\Admin\ContentController as AdminContentController;
use App\Http\Controllers\Admin\DemandController as AdminDemandController;
use App\Http\Controllers\Admin\EmailController as AdminEmailController;
use App\Http\Controllers\Admin\ExitAnswersController;
use App\Http\Controllers\Admin\FarmCatalogController;
use App\Http\Controllers\Admin\FarmFileController;
use App\Http\Controllers\Admin\FarmOrderController;
use App\Http\Controllers\Admin\FarmTestPhotoController;
use App\Http\Controllers\Admin\FarmTuningController;
use App\Http\Controllers\Admin\FilamentShopController;
use App\Http\Controllers\Admin\GenerationPassesController;
use App\Http\Controllers\Admin\GiantInquiryController;
use App\Http\Controllers\Admin\HealthController as AdminHealthController;
use App\Http\Controllers\Admin\IntakeController as AdminIntakeController;
use App\Http\Controllers\Admin\MatyAdminController;
use App\Http\Controllers\Admin\MetaController as AdminMetaController;
use App\Http\Controllers\Admin\MonumentsController;
use App\Http\Controllers\Admin\SalesAdminController;
use App\Http\Controllers\Admin\SearchConsoleController;
use App\Http\Controllers\Admin\StatsController as AdminStatsController;
use App\Http\Controllers\Admin\ToolController as AdminToolController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\VideoStudioController;
use App\Http\Controllers\Admin\YouTubeController;
use App\Http\Controllers\AffiliateController;
use App\Http\Controllers\Api\AdviceController;
use App\Http\Controllers\Api\ArtworkController;
use App\Http\Controllers\Api\CalculationController;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Controllers\Api\DesignController;
use App\Http\Controllers\Api\EditApiController;
use App\Http\Controllers\Api\ExitController;
use App\Http\Controllers\Api\GenerationController;
use App\Http\Controllers\Api\GiantController;
use App\Http\Controllers\Api\InquiryController as ApiInquiryController;
use App\Http\Controllers\Api\MapApiController;
use App\Http\Controllers\Api\MatyController;
use App\Http\Controllers\Api\ModelFileController;
use App\Http\Controllers\Api\ModelPreviewController;
use App\Http\Controllers\Api\PaintApiController;
use App\Http\Controllers\Api\PartController;
use App\Http\Controllers\Api\PlateController;
use App\Http\Controllers\Api\RefusedController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SeenController;
use App\Http\Controllers\Api\ShareController;
use App\Http\Controllers\Api\StepController;
use App\Http\Controllers\Api\ThreadController;
use App\Http\Controllers\Api\ToolsApiController;
use App\Http\Controllers\Api\TrophyController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\OAuthController;
use App\Http\Controllers\Auth\VerificationController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\CalculatorController;
use App\Http\Controllers\CollectionPageController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\Designer\BulkUploadController as DesignerBulkController;
use App\Http\Controllers\Designer\CardController as DesignerCardController;
use App\Http\Controllers\Designer\ImportController as DesignerImportController;
use App\Http\Controllers\Designer\ProfileController as DesignerProfileController;
use App\Http\Controllers\Designer\VerificationController as DesignerVerificationController;
use App\Http\Controllers\DesignerPageController;
use App\Http\Controllers\EditToolsController;
use App\Http\Controllers\EmbedController;
use App\Http\Controllers\Farm\CreditController;
use App\Http\Controllers\Farm\GuestController;
use App\Http\Controllers\Farm\OrderController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\InquiryController;
use App\Http\Controllers\InspirationController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\LocaleRedirectController;
use App\Http\Controllers\MapToolController;
use App\Http\Controllers\ModelCatalogController;
use App\Http\Controllers\ModelLeadController;
use App\Http\Controllers\OgController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaintToolController;
use App\Http\Controllers\Printer\InquiryController as PrinterInquiryController;
use App\Http\Controllers\Printer\PrinterController;
use App\Http\Controllers\Printer\QuoteController;
use App\Http\Controllers\PrinterPageController;
use App\Http\Controllers\Sales\OfferController as SalesOfferController;
use App\Http\Controllers\SalesOfferPageController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SocialVideoController;
use App\Http\Controllers\ToolsController;
use App\Support\Locales;
use Illuminate\Support\Facades\Route;

// ── Pages ────────────────────────────────────────────────────────────────────
// Everything a person opens in a browser exists in every language: Czech without a prefix, /en/… and /es/…
// (App\Support\Locales). The group below is registered twice; route() picks the twin of the language being rendered.
// Outside stay: /api/*, /admin/*, webhooks, OAuth and files of an order.
$pages = function () {
    // ── Public: the one screen ───────────────────────────────────────────────────
    Route::get('/', [CalculatorController::class, 'index'])->name('home');
    // a calculation goes with its file (matplace:prune): the address says why instead of a bare 404
    // "send me my bust": no more mails about the model (App\Models\ModelLead)
    Route::get('/keep/off/{token}', [ModelLeadController::class, 'unsubscribe'])->where('token', '[A-Za-z0-9]{40}')->name('keep.unsubscribe');
    Route::get('/c/{calculation}', [CalculatorController::class, 'share'])->name('calc.share')->missing(fn () => response()->view('calculator.gone', [], 410));
    // the home page's router (TODO #78, docs/AN.md §22): a photo, a 3D file or words → a tool, a person or the calculator;
    // the tool's page fetches the photo by the token; "a person takes it over" leaves an e-mail
    Route::post('/intake', [IntakeController::class, 'store'])->middleware('throttle:intake')->name('intake.store');
    // what a visitor did on the first screen before sending (the page shown, an example clicked, a photo added, dictation): numbers only (§23.4)
    Route::post('/intake/event', [IntakeController::class, 'event'])->middleware('throttle:60,1,intake-event')->name('intake.event');
    Route::get('/intake/{intake}/file', [IntakeController::class, 'file'])->name('intake.file');
    Route::post('/intake/{intake}/request', [IntakeController::class, 'request'])->middleware('throttle:10,60,intake-request')->name('intake.request');
    // "try it now without a designer" (round 2, §22.11): one more decision, counted in the same five an hour
    Route::post('/intake/{intake}/reroute', [IntakeController::class, 'reroute'])->middleware('throttle:intake')->name('intake.reroute');
    // one press ends on a design (docs/AN.md §24): the way back from a tool or a design ("I wanted something else") reads the
    // wish again by its token; "try a free design" starts the generator where it was not started by itself (the same five an hour)
    Route::get('/intake/{intake}', [IntakeController::class, 'show'])->middleware('throttle:60,1,intake-show')->name('intake.show');
    Route::post('/intake/{intake}/design', [IntakeController::class, 'design'])->middleware('throttle:intake')->name('intake.design');
    // the AI designer of technical parts (OpenSCAD, docs/AV.md): the visitor's own press with the answers to the questions
    Route::post('/intake/{intake}/param', [IntakeController::class, 'param'])->middleware('throttle:intake')->name('intake.param');

    // Marketplace (config/features.php): public printer pages, quotes, customer inquiries — 404 while switched off
    Route::middleware('feature:marketplace')->group(function () {
        Route::get('/printers/id/{id}', [PrinterPageController::class, 'byId'])->whereNumber('id')->name('printers.by_id');
        Route::get('/printers/{printerProfile:slug}', [PrinterPageController::class, 'show'])->name('printers.show');
        Route::get('/q/{quote}', [QuoteController::class, 'publicShow'])->name('quote.public');
        Route::get('/q/{quote}/pdf', [QuoteController::class, 'publicPdf'])->name('quote.public.pdf');
        Route::post('/q/{quote}/accept', [QuoteController::class, 'accept'])->name('quote.accept');
        Route::post('/q/{quote}/decline', [QuoteController::class, 'decline'])->middleware('throttle:20,1')->name('quote.decline');
        Route::post('/q/{quote}/change', [QuoteController::class, 'requestChange'])->middleware('throttle:10,1')->name('quote.change');
        Route::get('/i/{inquiry}', [InquiryController::class, 'show'])->name('inquiry.show');
        Route::get('/i/{inquiry}/verify/{code}', [InquiryController::class, 'verify'])->name('inquiry.verify');
        Route::post('/i/{inquiry}/accept/{quote}', [InquiryController::class, 'accept'])->name('inquiry.accept');
        Route::post('/i/{inquiry}/done', [InquiryController::class, 'done'])->name('inquiry.done');
        Route::post('/i/{inquiry}/cancel', [InquiryController::class, 'cancel'])->name('inquiry.cancel');
        Route::post('/i/{inquiry}/rate', [InquiryController::class, 'rate'])->name('inquiry.rate');
    });

    // Designers: the public portfolio (the designer's own pages are under /account/designer below)
    Route::get('/d/{designer}', [DesignerPageController::class, 'show'])->name('designers.show');

    // Models the farm prints (designers' cards with a file)
    // Collections: hand-picked sets of models from both catalogues
    Route::get('/collections', [CollectionPageController::class, 'index'])->name('collections.index');
    Route::get('/collections/{collection}', [CollectionPageController::class, 'show'])->name('collections.show');

    // The blog (old addresses kept) and the static pages
    Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/{post}', [BlogController::class, 'show'])->name('blog.show');
    // addresses of the old matplace.cz that people and search engines still type (Z.md N17): somewhere useful, not a 404
    foreach (['/signup' => '/login', '/signin' => '/login', '/dashboard' => '/login', '/info' => '/about', '/wp' => '/blog'] as $old => $new) {
        Route::redirect($old, $new, 301);
    }
    Route::get('/wp/{any}', fn () => redirect('/blog', 301))->where('any', '.*');
    Route::get('/materials', [PageController::class, 'materials'])->name('materials');
    // the calculator other sites embed: the page with the code, and the small page inside the frame (docs/AN.md §12)
    Route::get('/embed', [EmbedController::class, 'index'])->name('embed');
    // RSS of new articles and verified tools in this language (docs/AN.md §12.5)
    Route::get('/feed', FeedController::class)->name('feed');
    Route::get('/embed/calc', [EmbedController::class, 'calc'])->name('embed.calc');
    foreach (PageController::PAGES as $page => $path) {
        Route::get('/'.$path, PageController::class)->defaults('page', $page)->name(PageController::routeName($page));
    }

    Route::get('/models', [ModelCatalogController::class, 'index'])->name('models.index');
    Route::get('/models/{designerModel}', [ModelCatalogController::class, 'show'])->name('models.show');
    // The inspiration catalogue of the old site, at its old addresses: models that live elsewhere
    Route::get('/model', [InspirationController::class, 'index'])->name('catalog.index');
    Route::get('/model/kategorie/{category}', [InspirationController::class, 'index'])->name('catalog.category');
    Route::get('/model/{catalogModel}', [InspirationController::class, 'show'])->name('catalog.show');

    // Tools menu (everything that is not the one main screen)
    Route::get('/tools', [ToolsController::class, 'index'])->name('tools');
    Route::get('/gifts', [ToolsController::class, 'gifts'])->name('tools.gifts');
    Route::get('/tools/figure', [ToolsController::class, 'figure'])->name('tools.figure');
    // a technical part from photos and a sentence, designed by the AI as an OpenSCAD script (docs/AV.md, round 2); the page says so when the designer is off
    Route::get('/tools/part', [ToolsController::class, 'part'])->name('tools.part');
    // a giant statue of a photo, a figure or a file: up to 3 m, cut into numbered pieces, priced by its pieces (docs/AW.md)
    Route::get('/tools/giant', [ToolsController::class, 'giant'])->name('tools.giant');
    // a trophy: a figure (photo, ready-made or the customer's model) on a base with a name, also a series with names (docs/AX.md)
    Route::get('/tools/trophy', [ToolsController::class, 'trophy'])->name('tools.trophy');
    Route::get('/tools/trophy/figure/{key}.png', [TrophyController::class, 'figure'])->where('key', '[a-z0-9_]+')->name('trophy.figure');
    Route::get('/tools/pet-figurine', [ToolsController::class, 'pet'])->name('tools.pet');
    Route::get('/tools/sign', [ToolsController::class, 'param'])->defaults('kind', 'sign')->name('tools.sign');
    Route::get('/tools/relief', [ToolsController::class, 'relief'])->name('tools.relief');
    Route::get('/tools/spare-part', [ToolsController::class, 'spare'])->middleware('feature:marketplace')->name('tools.spare');
    Route::get('/tools/check', [ToolsController::class, 'check'])->name('tools.check');
    Route::get('/tools/mold', [ToolsController::class, 'mold'])->name('tools.mold');
    Route::get('/tools/repair', [ToolsController::class, 'repair'])->name('tools.repair');
    Route::get('/tools/organizer', [ToolsController::class, 'param'])->defaults('kind', 'organizer')->name('tools.organizer');
    Route::get('/tools/modular-organizer', [ToolsController::class, 'param'])->defaults('kind', 'modular')->name('tools.modular');
    Route::get('/tools/box', [ToolsController::class, 'param'])->defaults('kind', 'box')->defaults('preset', 'lidded')->name('tools.box');
    Route::get('/tools/phone-stand', [ToolsController::class, 'param'])->defaults('kind', 'phone_stand')->name('tools.phone_stand');
    Route::get('/tools/vase', [ToolsController::class, 'param'])->defaults('kind', 'vase')->defaults('preset', 'pot')->name('tools.vase');
    Route::get('/tools/compose', [ToolsController::class, 'param'])->defaults('kind', 'compose')->defaults('preset', 'cloud')->name('tools.compose');
    // the nameplate and the key ring open the composer with their product; `form` is the quick form the address used to be
    // (kind, or kind:preset): it stays there under ?form=1 and for a design that was made with it
    Route::get('/tools/nameplate', [ToolsController::class, 'param'])->defaults('kind', 'compose')->defaults('as', 'nameplate')->defaults('preset', 'plate')->defaults('form', 'sign:shaped')->name('tools.nameplate');
    Route::get('/tools/text', [ToolsController::class, 'param'])->defaults('kind', 'sign')->defaults('as', 'text')->defaults('preset', 'stand')->name('tools.text');
    Route::get('/tools/logo', [ToolsController::class, 'param'])->defaults('kind', 'logo')->name('tools.logo');
    Route::get('/tools/svg-to-stl', [ToolsController::class, 'param'])->defaults('kind', 'logo')->defaults('as', 'svg_to_stl')->defaults('preset', 'extrude')->name('tools.svg_to_stl');
    Route::get('/tools/stamp', [ToolsController::class, 'param'])->defaults('kind', 'stamp')->name('tools.stamp');
    Route::get('/tools/stencil', [ToolsController::class, 'param'])->defaults('kind', 'stencil')->name('tools.stencil');
    Route::get('/tools/sticky-notes', [ToolsController::class, 'param'])->defaults('kind', 'notes')->name('tools.notes');
    Route::get('/tools/hair-tie-holder', [ToolsController::class, 'param'])->defaults('kind', 'hair_tie')->name('tools.hair_tie');
    Route::get('/tools/candle-stand', [ToolsController::class, 'param'])->defaults('kind', 'candle_stand')->name('tools.candle_stand');
    Route::get('/tools/headband', [ToolsController::class, 'param'])->defaults('kind', 'headband')->defaults('preset', 'hb_horns')->name('tools.headband');
    Route::get('/tools/papel-picado', [ToolsController::class, 'param'])->defaults('kind', 'papel')->name('tools.papel');
    Route::get('/tools/illuminated-sign', [ToolsController::class, 'param'])->defaults('kind', 'lightbox')->name('tools.lightbox');
    Route::get('/tools/qr', [ToolsController::class, 'param'])->defaults('kind', 'qr')->name('tools.qr');
    Route::get('/tools/cable-holder', [ToolsController::class, 'param'])->defaults('kind', 'cable_holder')->name('tools.cable_holder');
    Route::get('/tools/holder', [ToolsController::class, 'param'])->defaults('kind', 'holder')->defaults('preset', 'bottle')->name('tools.holder');
    Route::get('/tools/cap', [ToolsController::class, 'param'])->defaults('kind', 'cap')->name('tools.cap');
    Route::get('/tools/cookie-cutter', [ToolsController::class, 'param'])->defaults('kind', 'cutter')->name('tools.cutter');
    // a picture or a name in the colours of filaments: one builder, every product its own page
    Route::get('/tools/charm', [ToolsController::class, 'param'])->defaults('kind', 'charm')->defaults('preset', 'matplace')->name('tools.charm');
    // the key ring is the charm tool since 1 Dec 2026 (301 to it); a design made with it opens in its old editor (ToolsController::keychain)
    Route::get('/tools/keychain', [ToolsController::class, 'keychain'])->defaults('kind', 'compose')->defaults('as', 'keychain')->defaults('preset', 'keyring')->defaults('form', 'keychain')->name('tools.keychain');
    Route::get('/tools/earrings', [ToolsController::class, 'param'])->defaults('kind', 'earrings')->name('tools.earrings');
    Route::get('/tools/ornament', [ToolsController::class, 'param'])->defaults('kind', 'ornament')->name('tools.ornament');
    Route::get('/tools/magnet', [ToolsController::class, 'param'])->defaults('kind', 'magnet')->name('tools.magnet');
    Route::get('/tools/qr-keychain', [ToolsController::class, 'param'])->defaults('kind', 'qr_keychain')->defaults('preset', 'matplace')->name('tools.qr_keychain');
    Route::get('/tools/badge-reel', [ToolsController::class, 'param'])->defaults('kind', 'badge')->name('tools.badge');
    Route::get('/tools/medallion', [ToolsController::class, 'param'])->defaults('kind', 'medallion')->defaults('preset', 'place1')->name('tools.medallion');
    Route::get('/tools/bag-charm', [ToolsController::class, 'param'])->defaults('kind', 'bag_charm')->defaults('preset', 'matplace')->name('tools.bag_charm');
    Route::get('/tools/straw-topper', [ToolsController::class, 'param'])->defaults('kind', 'straw')->defaults('preset', 'ela')->name('tools.straw');
    Route::get('/tools/can-opener', [ToolsController::class, 'param'])->defaults('kind', 'opener')->name('tools.opener');
    Route::get('/tools/photo-organizer', [ToolsController::class, 'param'])->defaults('kind', 'photo_organizer')->name('tools.photo_organizer');
    Route::get('/tools/drawer-insert', [ToolsController::class, 'param'])->defaults('kind', 'insert')->name('tools.insert');
    Route::get('/tools/coaster', [ToolsController::class, 'param'])->defaults('kind', 'coaster')->defaults('preset', 'matplace')->name('tools.coaster');
    Route::get('/tools/gingerbread', [ToolsController::class, 'param'])->defaults('kind', 'gingerbread')->name('tools.gingerbread');
    Route::get('/tools/name-letter', [ToolsController::class, 'param'])->defaults('kind', 'name_letter')->name('tools.name_letter');
    Route::get('/tools/cookie', [ToolsController::class, 'param'])->defaults('kind', 'cookie')->name('tools.cookie');
    Route::get('/tools/cake-topper', [ToolsController::class, 'param'])->defaults('kind', 'topper')->name('tools.topper');
    Route::get('/tools/name-organizer', [ToolsController::class, 'param'])->defaults('kind', 'name_cup')->name('tools.name_cup');
    Route::get('/tools/shape-tray', [ToolsController::class, 'param'])->defaults('kind', 'tray')->name('tools.tray');
    Route::get('/tools/letter-beads', [ToolsController::class, 'param'])->defaults('kind', 'beads')->name('tools.beads');
    // session 3: a picture as plates for the wall, and the editing of a model file (engines/python/art_tool.py, edit_tool.py)
    Route::get('/tools/filament-art', [EditToolsController::class, 'filamentArt'])->name('tools.filament_art');
    Route::get('/tools/split', [EditToolsController::class, 'edit'])->defaults('op', 'split')->name('tools.split');
    Route::get('/tools/hollow', [EditToolsController::class, 'edit'])->defaults('op', 'hollow')->name('tools.hollow');
    Route::get('/tools/life-size', [EditToolsController::class, 'edit'])->defaults('op', 'life_size')->name('tools.life_size');
    Route::get('/tools/puzzle', [EditToolsController::class, 'edit'])->defaults('op', 'puzzle')->name('tools.puzzle');
    Route::get('/tools/holder-from-model', [EditToolsController::class, 'edit'])->defaults('op', 'holder')->name('tools.holder_model');
    Route::get('/tools/potion', [EditToolsController::class, 'edit'])->defaults('op', 'potion')->name('tools.potion');
    Route::get('/tools/flexi-cut', [EditToolsController::class, 'edit'])->defaults('op', 'flexi_cut')->name('tools.flexi_cut');
    Route::get('/tools/colors', [EditToolsController::class, 'edit'])->defaults('op', 'colors')->name('tools.colors');
    Route::get('/tools/soap-from-model', [EditToolsController::class, 'edit'])->defaults('op', 'soap')->name('tools.soap_model');
    Route::get('/tools/wearable', [EditToolsController::class, 'edit'])->defaults('op', 'wearable')->name('tools.wearable');
    Route::get('/tools/slider', [EditToolsController::class, 'edit'])->defaults('op', 'slider')->name('tools.slider');
    // a model out of a G-code file (session 2, docs/AL.md): the same page, the upload itself is the operation
    Route::get('/tools/gcode-model', [EditToolsController::class, 'edit'])->defaults('op', 'gcode')->name('tools.gcode');
    // session B (docs/W.md): a 3D map of a city or a landscape from OpenStreetMap and the height tiles
    Route::get('/tools/map', [MapToolController::class, 'show'])->name('tools.map');
    // colouring a model: a fill, colours by height, a brush (docs/AS.md)
    Route::get('/tools/paint', [PaintToolController::class, 'show'])->name('tools.paint');

    // ── Partner programme: the page with the true numbers, the terms and the registration (404 while the programme is off, docs/AT.md) ──
    Route::get('/partner', [AffiliateController::class, 'program'])->name('affiliate.program');
    Route::post('/partner', [AffiliateController::class, 'register'])->middleware(['auth', 'verified.email', 'throttle:5,60,partner-register'])->name('affiliate.register');

    // ── Auth ─────────────────────────────────────────────────────────────────────
    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1')->name('login.attempt');
        Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [AuthController::class, 'register'])->middleware(['throttle:6,1', 'throttle:register'])->name('register.store');
        Route::get('/forgot-password', [AuthController::class, 'showForgot'])->name('password.request');
        Route::post('/forgot-password', [AuthController::class, 'sendReset'])->middleware('throttle:6,1')->name('password.email');
        Route::get('/reset-password/{token}', [AuthController::class, 'showReset'])->name('password.reset');
        Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:6,1')->name('password.update');
    });
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

    // E-mail verification: the link is the proof, so it works in any browser; "send again" three times an hour
    Route::get('/email/verify/{id}/{hash}', [VerificationController::class, 'verify'])->whereNumber('id')->middleware('throttle:12,1,verify')->name('verification.verify');
    Route::post('/email/verification-notification', [VerificationController::class, 'send'])->middleware(['auth', 'throttle:3,60,verify-send'])->name('verification.send');
    // links from e-mails about the account (new address, deletion without a password)
    Route::get('/account/email/confirm/{token}', [AccountSecurityController::class, 'confirmEmail'])->middleware('throttle:12,1,email-confirm')->name('account.email.confirm');
    Route::get('/account/delete/confirm/{user}', [AccountSecurityController::class, 'confirmDelete'])->whereNumber('user')->name('account.delete.confirm');
    Route::post('/account/delete/confirm/{user}', [AccountSecurityController::class, 'confirmedDelete'])->whereNumber('user')->name('account.delete.confirmed');

    // ── Account (any role) ───────────────────────────────────────────────────────
    Route::middleware('auth')->prefix('account')->name('account')->group(function () {
        Route::get('/', [AccountController::class, 'index']);
        Route::get('/profile', [AccountController::class, 'profile'])->name('.profile');
        Route::post('/profile', [AccountController::class, 'updateProfile'])->name('.profile.update');
        Route::get('/orders', [OrderController::class, 'index'])->name('.orders');
        // the partner's own page (App\Http\Controllers\AffiliateController; 404 while the programme is off)
        Route::get('/partner', [AffiliateController::class, 'account'])->name('.partner');
        Route::get('/models', [AccountController::class, 'models'])->name('.models');
        Route::post('/models/{modelFile}/delete', [AccountController::class, 'deleteModel'])->name('.models.delete');
        Route::get('/calculations', [AccountController::class, 'calculations'])->name('.calculations');
        Route::post('/email', [AccountSecurityController::class, 'changeEmail'])->middleware('throttle:5,60,email-change')->name('.email.change');
        Route::post('/email/cancel', [AccountSecurityController::class, 'cancelEmail'])->name('.email.cancel');
        Route::post('/password', [AccountSecurityController::class, 'password'])->middleware('throttle:10,60,password-change')->name('.password');
        Route::post('/logins/{identity}/disconnect', [AccountSecurityController::class, 'disconnect'])->whereNumber('identity')->name('.logins.disconnect');
        Route::post('/delete', [AccountSecurityController::class, 'delete'])->middleware('throttle:5,60,account-delete')->name('.delete');
    });

    // ── Designer profile: portfolio, import from Printables / MakerWorld, files for the farm ──
    Route::post('/account/designer/enable', [DesignerProfileController::class, 'enable'])->middleware(['auth', 'verified.email'])->name('designer.enable');
    Route::middleware(['auth', 'role:designer'])->prefix('account/designer')->name('designer.')->group(function () {
        Route::get('/', [DesignerProfileController::class, 'dashboard'])->name('dashboard');
        Route::get('/profile', [DesignerProfileController::class, 'edit'])->name('profile');
        Route::post('/profile', [DesignerProfileController::class, 'update'])->name('profile.update');

        Route::get('/verify/{source}', [DesignerVerificationController::class, 'show'])->name('verify');
        Route::post('/verify/{source}', [DesignerVerificationController::class, 'check'])->middleware('throttle:12,10,designer-verify')->name('verify.check');
        Route::get('/import/{source}', [DesignerImportController::class, 'form'])->name('import');
        Route::post('/import/{source}', [DesignerImportController::class, 'start'])->middleware('throttle:10,10,designer-import')->name('import.start');
        Route::get('/imports/{import}', [DesignerImportController::class, 'show'])->whereNumber('import')->name('imports.show');
        Route::get('/imports/{import}/status', [DesignerImportController::class, 'status'])->whereNumber('import')->name('imports.status');

        Route::get('/models/new', [DesignerCardController::class, 'create'])->name('models.create');
        Route::post('/models', [DesignerCardController::class, 'store'])->name('models.store');
        Route::get('/models/{card}', [DesignerCardController::class, 'edit'])->whereNumber('card')->name('models.edit');
        Route::post('/models/{card}', [DesignerCardController::class, 'update'])->whereNumber('card')->name('models.update');
        Route::post('/models/{card}/delete', [DesignerCardController::class, 'destroy'])->whereNumber('card')->name('models.delete');
        Route::post('/models/{card}/file', [DesignerCardController::class, 'file'])->whereNumber('card')->middleware('throttle:30,10,designer-file')->name('models.file');
        Route::post('/models/{card}/file/remove', [DesignerCardController::class, 'removeFile'])->whereNumber('card')->name('models.file.remove');
        Route::post('/models/{card}/images', [DesignerCardController::class, 'addImages'])->whereNumber('card')->name('models.images.add');
        Route::post('/models/{card}/images/{image}/delete', [DesignerCardController::class, 'removeImage'])->whereNumber(['card', 'image'])->name('models.images.delete');
        Route::post('/models/{card}/images/{image}/cover', [DesignerCardController::class, 'coverImage'])->whereNumber(['card', 'image'])->name('models.images.cover');

        Route::get('/upload', [DesignerBulkController::class, 'form'])->name('bulk');
        Route::post('/upload', [DesignerBulkController::class, 'store'])->middleware('throttle:10,10,designer-zip')->name('bulk.store');
        Route::get('/upload/{token}', [DesignerBulkController::class, 'match'])->name('bulk.match');
        Route::post('/upload/{token}', [DesignerBulkController::class, 'confirm'])->name('bulk.confirm');
    });

    // ── Print farm: "Rent a printer" (an account, or a guest whose card payment makes one: docs/AO.md) ──
    Route::get('/farm/terms', [OrderController::class, 'terms'])->name('farm.terms');
    Route::view('/privacy', 'pages.privacy')->name('privacy');
    // a guest's order belongs to the anonymous session; OrderController::authorizeOrder lets in its owner, that
    // session, the signed link of the confirmation mail, and admins
    Route::get('/farm', [OrderController::class, 'start'])->name('farm.start');
    Route::post('/farm/orders', [OrderController::class, 'store'])->middleware('throttle:20,1,farm_order')->name('farm.orders.store');
    Route::get('/farm/orders/{order}', [OrderController::class, 'show'])->name('farm.orders.show');
    Route::get('/farm/orders/{order}/repeat', [OrderController::class, 'repeat'])->name('farm.orders.repeat');
    // "print again": a new order of the same file and settings (docs/AL.md §15)
    Route::post('/farm/orders/{order}/repeat', [OrderController::class, 'again'])->middleware('throttle:10,1,farm_repeat')->name('farm.orders.again');
    Route::get('/farm/orders/{order}/status', [OrderController::class, 'status'])->name('farm.orders.status');
    Route::post('/farm/orders/{order}/reslice', [OrderController::class, 'reslice'])->middleware('throttle:20,1,farm_reslice')->name('farm.orders.reslice');
    Route::post('/farm/orders/{order}/quote', [OrderController::class, 'quote'])->middleware('throttle:120,1,farm_quote')->name('farm.orders.quote');
    // a discount code on the order (App\Domain\Affiliate\Coupons; 404 while the codes are switched off); a guess at codes is slowed down
    Route::post('/farm/orders/{order}/promo', [OrderController::class, 'promo'])->middleware('throttle:20,1,farm_promo')->name('farm.orders.promo');
    // by card: a guest too (the e-mail goes with the payment); from credit: a signed-in account with a confirmed e-mail
    Route::post('/farm/orders/{order}/checkout', [OrderController::class, 'checkout'])->middleware('throttle:10,1,farm_checkout')->name('farm.orders.checkout');
    // the rest of a giant statue after its deposit (docs/AW.md): from credit, or by card with `card=1`
    Route::post('/farm/orders/{order}/rest', [OrderController::class, 'rest'])->middleware('throttle:10,1,farm_rest')->name('farm.orders.rest');
    Route::post('/farm/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('farm.orders.cancel');
    // "set a password" from the mail of a guest's order: signed, it makes a fresh reset token
    Route::get('/farm/password/{user}', [GuestController::class, 'password'])->whereNumber('user')->middleware(['signed', 'throttle:10,1,farm_password'])->name('farm.guest.password');
    Route::middleware('auth')->group(function () {
        Route::get('/farm/orders', fn () => redirect()->route('account.orders', [], 301))->name('farm.orders');
        Route::post('/farm/orders/{order}/pay', [OrderController::class, 'pay'])->middleware(['verified.email', 'throttle:10,1,farm_pay'])->name('farm.orders.pay');
        Route::post('/farm/orders/{order}/video-consent', [OrderController::class, 'videoConsent'])->middleware('throttle:10,1,video-consent')->name('farm.orders.video_consent');

        Route::get('/account/credit', [CreditController::class, 'index'])->name('account.credit');
        Route::post('/account/credit', [CreditController::class, 'topUp'])->middleware(['verified.email', 'throttle:10,1,topup'])->name('account.credit.topup');
    });

    // ── Printer tools (role switch "I own a printer") ────────────────────────────
    Route::middleware(['feature:marketplace', 'auth', 'role:printer'])->prefix('printer')->name('printer.')->group(function () {
        Route::get('/', [PrinterController::class, 'dashboard'])->name('dashboard');
        Route::get('/profile', [PrinterController::class, 'profile'])->name('profile');
        Route::post('/profile', [PrinterController::class, 'updateProfile'])->name('profile.update');
        Route::get('/calculator', [PrinterController::class, 'calculator'])->name('calculator');
        Route::get('/calculator/{calculation}', [PrinterController::class, 'calculator'])->name('calculator.open');

        Route::get('/quotes', [QuoteController::class, 'index'])->name('quotes');
        Route::post('/quotes', [QuoteController::class, 'store'])->name('quotes.store');
        Route::get('/quotes/{quote}', [QuoteController::class, 'edit'])->name('quotes.edit');
        Route::post('/quotes/{quote}', [QuoteController::class, 'update'])->name('quotes.update');
        Route::post('/quotes/{quote}/send', [QuoteController::class, 'send'])->name('quotes.send');
        Route::post('/quotes/{quote}/duplicate', [QuoteController::class, 'duplicate'])->name('quotes.duplicate');
        Route::post('/quotes/{quote}/revoke', [QuoteController::class, 'revoke'])->name('quotes.revoke');
        Route::post('/quotes/{quote}/relink', [QuoteController::class, 'relink'])->name('quotes.relink');
        Route::get('/quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->name('quotes.pdf');

        Route::get('/inquiries', [PrinterInquiryController::class, 'index'])->name('inquiries');
        Route::get('/inquiries/{inquiry}', [PrinterInquiryController::class, 'show'])->name('inquiries.show');
        Route::post('/inquiries/{inquiry}/offer', [PrinterInquiryController::class, 'offer'])->name('inquiries.offer');
        Route::post('/inquiries/{inquiry}/decline', [PrinterInquiryController::class, 'decline'])->name('inquiries.decline');
    });
};

Route::group([], $pages);
Route::prefix('{locale}')->where(['locale' => Locales::pattern()])->name(Locales::NAME_PREFIX)->group($pages);
// Czech has no prefix: /cs/tools is the same page as /tools
Route::get('/cs/{path?}', LocaleRedirectController::class)->where('path', '.*')->name('locale.cs');

// ── Sign-in through Google and Facebook (the callback address is registered there, keep it) ──
// Open to logged-in people too: "link Google" in the profile goes the same way with ?link=1.
Route::get('/auth/{provider}/redirect', [OAuthController::class, 'redirect'])->name('oauth.redirect');
Route::get('/auth/{provider}/callback', [OAuthController::class, 'callback'])->name('oauth.callback');

// the old site's list of models lived at /katalog
Route::permanentRedirect('/katalog', '/model');

// ── The Kč / € switch in the header (not a page: one address for every language) ──
Route::post('/currency', CurrencyController::class)->middleware('throttle:30,1,currency')->name('currency');

// ── Pictures for link previews (drawn on demand, one address for every language unless the text differs) ──
Route::get('/og/{type}/{id}.png', [OgController::class, 'show'])->where(['type' => implode('|', OgController::TYPES), 'id' => '[a-z0-9_-]+'])->name('og');
Route::get('/og/{locale}/{type}/{id}.png', [OgController::class, 'showIn'])->where(['locale' => 'en|es', 'type' => implode('|', OgController::TYPES), 'id' => '[a-z0-9_-]+'])->name('og.localized');

// ── For search engines: sitemaps written by `matplace:sitemap`, robots.txt that points to them ──
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/sitemap-{name}.xml', [SitemapController::class, 'show'])->where('name', '[a-z0-9-]+')->name('sitemap.file');
Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('robots');

// ── A partner's link: counts the click, remembers the partner, goes on (one address for every language) ──
Route::get('/r/{code}', [AffiliateController::class, 'go'])->middleware('throttle:120,1,partner-link')->where('code', '[A-Za-z0-9_-]{1,20}')->name('affiliate.go');

// ── Files of a farm order (not pages: one address for every language; a guest's order too, OrderController::authorizeOrder) ──
Route::get('/farm/orders/{order}/model.stl', [OrderController::class, 'model'])->name('farm.orders.model');
Route::get('/farm/orders/{order}/parts/{part}.stl', [OrderController::class, 'partModel'])->where('part', '[A-Za-z0-9_-]+')->name('farm.orders.part_model');
Route::get('/farm/orders/{order}/supports.bin', [OrderController::class, 'supports'])->name('farm.orders.supports');
Route::get('/farm/orders/{order}/snapshot', [OrderController::class, 'snapshot'])->name('farm.orders.snapshot');
Route::get('/farm/orders/{order}/assembly.pdf', [OrderController::class, 'assembly'])->middleware('throttle:20,1,farm_assembly')->name('farm.orders.assembly');
Route::get('/farm/orders/{order}/timelapse.mp4', [OrderController::class, 'timelapse'])->name('farm.orders.timelapse');
Route::get('/farm/orders/{order}/short.mp4', [OrderController::class, 'short'])->name('farm.orders.short');
// a print video for Instagram to fetch (signed address that expires; App\Domain\Social\VideoSharer)
Route::get('/social/videos/{video}.mp4', [SocialVideoController::class, 'show'])->whereNumber('video')->middleware('signed')->name('social.video');

// ── Field salespeople's offers of municipality models (docs/W.md section 17): Czech, one address for every language ──
Route::middleware(['auth', 'sales'])->prefix('nabidky')->name('sales.offers.')->group(function () {
    Route::get('/', [SalesOfferController::class, 'index'])->name('index');
    Route::get('/nova', [SalesOfferController::class, 'create'])->name('create');
    Route::post('/', [SalesOfferController::class, 'store'])->middleware('throttle:60,1,sales-store')->name('store');
    Route::get('/{offer}', [SalesOfferController::class, 'show'])->whereNumber('offer')->name('show');
    Route::post('/{offer}', [SalesOfferController::class, 'update'])->whereNumber('offer')->middleware('throttle:60,1,sales-store')->name('update');
    Route::post('/{offer}/stav', [SalesOfferController::class, 'state'])->whereNumber('offer')->name('state');
    Route::post('/{offer}/odeslat', [SalesOfferController::class, 'resend'])->whereNumber('offer')->middleware('throttle:20,1,sales-resend')->name('resend');
});
Route::post('/api/sales/price', [SalesOfferController::class, 'price'])->middleware(['auth', 'sales', 'throttle:120,1,sales-price'])->name('api.sales.price');
// the recipient's page behind its token: the 3D model, the price, "Máme zájem" / "Zatím ne" (never indexed)
Route::prefix('nabidka/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', [SalesOfferPageController::class, 'show'])->name('sales.public');
    Route::get('/obrazek', [SalesOfferPageController::class, 'picture'])->name('sales.public.picture');
    Route::get('/model.stl', [SalesOfferPageController::class, 'model'])->name('sales.public.model');
    Route::post('/zajem', [SalesOfferPageController::class, 'interested'])->middleware('throttle:10,1,sales-answer')->name('sales.public.interested');
    Route::post('/zatim-ne', [SalesOfferPageController::class, 'declined'])->middleware('throttle:10,1,sales-answer')->name('sales.public.declined');
});

// ── JSON API used by the calculator ──────────────────────────────────────────
// Every "throttle:N,1" below carries its own prefix: without one Laravel counts all of them on ONE key per visitor,
// so a minute of live previews (90/min) would lock the create button (20/min) with "Too Many Attempts".
Route::prefix('api')->name('api.')->group(function () {
    Route::get('config', [ConfigController::class, 'show'])->name('config');
    // the calculator's constants and texts for one language and next step, cached for a day by the version in the address (docs/AN.md §12.4)
    Route::get('calc-config', [ConfigController::class, 'calc'])->name('calc_config');
    Route::post('uploads', [UploadController::class, 'store'])->middleware('throttle:uploads')->name('uploads.store');
    Route::get('files/{modelFile}', [UploadController::class, 'show'])->name('files.show');
    Route::get('files/{modelFile}/model.stl', [ModelFileController::class, 'stl'])->middleware('file:stl')->name('files.stl');
    // what the viewer shows: the model, or a light copy of a big one
    Route::get('files/{modelFile}/view.stl', [ModelFileController::class, 'view'])->middleware('file')->name('files.view');
    // a painted file's model by its colours, for the order's preview before its parts are made
    Route::get('files/{modelFile}/pieces.stl', [ModelFileController::class, 'pieces'])->middleware('file:stl')->name('files.pieces');
    // the coloured preview of a generated model (Tripo's raw.glb); 404 when there is none
    Route::get('files/{modelFile}/model.glb', [ModelFileController::class, 'glb'])->middleware('file')->name('files.glb');
    Route::get('files/{modelFile}/preview.webp', [ModelPreviewController::class, 'show'])->name('files.preview');
    Route::post('files/{modelFile}/preview', [ModelPreviewController::class, 'store'])->middleware('throttle:60,1,preview-store')->name('files.preview.store');
    Route::post('files/{modelFile}/shot', [ModelPreviewController::class, 'shot'])->middleware('throttle:20,1,colour-shot')->name('files.shot');
    Route::get('files/{modelFile}/project.3mf', [ModelFileController::class, 'project'])->middleware(['file:project', 'throttle:20,1,project'])->name('files.project');
    // "send me my bust": the link by e-mail, the address kept, one reminder only when ticked (App\Models\ModelLead)
    Route::post('files/{modelFile}/keep', [ModelLeadController::class, 'store'])->middleware('throttle:10,1,keep')->name('files.keep');
    Route::post('files/{modelFile}/pedestal', [ModelFileController::class, 'pedestal'])->middleware(['file', 'throttle:20,1,pedestal'])->name('files.pedestal');
    Route::post('files/{modelFile}/print-colour', [ModelFileController::class, 'printColour'])->middleware(['file', 'throttle:30,1,print-colour'])->name('files.print_colour');
    Route::post('files/{modelFile}/mold', [ModelFileController::class, 'mold'])->middleware(['file', 'throttle:20,1,mold'])->name('files.mold');
    Route::post('files/{modelFile}/mold/analysis', [ModelFileController::class, 'moldAnalysis'])->middleware(['file', 'throttle:30,1,moldanalysis'])->name('files.mold.analysis');
    Route::get('files/{modelFile}/mold/{name}', [ModelFileController::class, 'moldCast'])->middleware('file')->where('name', 'cast\\.(stl|bin)')->name('files.mold.cast');
    Route::post('files/{modelFile}/repair', [ModelFileController::class, 'repair'])->middleware(['file', 'throttle:12,1,repair'])->name('files.repair');
    Route::post('files/{modelFile}/advice', [AdviceController::class, 'store'])->middleware(['file', 'throttle:20,1,advice'])->name('files.advice');
    Route::get('advice/{token}', [AdviceController::class, 'show'])->name('advice.show');
    Route::get('printers', [ModelFileController::class, 'printers'])->name('printers');
    Route::get('models/{designerModel}/quote', [ModelCatalogController::class, 'quote'])->middleware('throttle:120,1,model-quote')->name('models.quote');
    Route::post('calculations', [CalculationController::class, 'store'])->middleware('throttle:calculations')->name('calculations.store');
    Route::get('calculations/{calculation}', [CalculationController::class, 'show'])->name('calculations.show');
    // how many pieces fit one plate by the model's shadow (the same PlateLayout as the farm's plate)
    Route::post('calc/plate', [PlateController::class, 'show'])->middleware('throttle:60,1,plate')->name('calc.plate');
    // the page's script confirms that a browser really showed the page (our own statistics: people, not robots)
    Route::post('seen', SeenController::class)->middleware('throttle:120,1,seen')->name('seen');
    // the page's script says a file was refused before any upload (the format, the size): the funnel's "upload began" step (docs/AN.md §9)
    Route::post('refused', RefusedController::class)->middleware('throttle:30,1,refused')->name('refused');
    // the page's script says how far a visitor got on a tool's page before the server hears of them (the photo picked, the consent missing, left while waiting)
    Route::post('step', StepController::class)->middleware('throttle:60,1,step')->name('step');
    // the answer of a visitor asked why they leave (resources/js/calc/exit_survey.ts)
    Route::post('exit', ExitController::class)->middleware('throttle:12,1,exit')->name('exit');
    // Maty, the guide of the pet figurine and of its order (docs/AN.md §30): a message with the state of the page → her sentence and
    // buttons; what was shown and pressed; a question left for a person. 404 while the switch is off (MatyController)
    Route::post('maty/message', [MatyController::class, 'message'])->middleware('throttle:maty')->name('maty.message');
    Route::post('maty/event', [MatyController::class, 'event'])->middleware('throttle:90,1,maty-event')->name('maty.event');
    Route::post('maty/question', [MatyController::class, 'question'])->middleware('throttle:10,60,maty-question')->name('maty.question');
    // the page's script says a result was shared (the share sheet or a copied link): a visit that costs nothing (docs/AN.md §12)
    Route::post('shared', ShareController::class)->middleware('throttle:30,1,shared')->name('shared');
    Route::post('search', [SearchController::class, 'text'])->middleware('throttle:60,1,search')->name('search');
    Route::post('describe', [SearchController::class, 'describe'])->middleware('throttle:10,1,describe')->name('describe');
    Route::post('generate', [GenerationController::class, 'store'])->middleware('throttle:10,1,generate')->name('generate.store');
    Route::get('generate/{generation}', [GenerationController::class, 'show'])->name('generate.show');
    Route::post('photo-consent/withdraw', [GenerationController::class, 'withdrawConsent'])->middleware('auth')->name('photo_consent.withdraw');
    // the coloured model of a generation whose printable file is still being made
    Route::get('generate/{generation}/preview.glb', [GenerationController::class, 'preview'])->name('generate.preview');
    // the sliders of a technical part: the same script with other values, no model asked (docs/AV.md); its script as a download
    Route::post('generate/{generation}/params', [GenerationController::class, 'params'])->middleware('throttle:60,1,gen-params')->name('generate.params');
    Route::get('generate/{generation}/source.scad', [GenerationController::class, 'source'])->name('generate.source');
    // the tool page of a technical part (docs/AV.md, round 2): the question about its dimensions, the design, "write to me when it can be done", its colour
    // the question is asked again with every photo or sentence the visitor changes, so it has a limit of its own (the home page's 5 an hour
    // would allow two parts an hour); the designs are capped by the free counts of IntakeDesign on top of this
    Route::post('part/ask', [PartController::class, 'ask'])->middleware('throttle:20,60,part-ask')->name('part.ask');
    Route::post('part/design', [PartController::class, 'design'])->middleware('throttle:10,60,part-design')->name('part.design');
    Route::post('part/later', [PartController::class, 'later'])->middleware('throttle:10,60,part-later')->name('part.later');
    Route::post('part/{generation}/color', [PartController::class, 'color'])->middleware('throttle:60,1,part-color')->name('part.color');
    // the binding price of the part's waiting order before it is made (docs/AN.md §27): "Objednat za X Kč" on the page
    Route::get('part/{generation}/quote', [PartController::class, 'quote'])->middleware('throttle:60,1,part-quote')->name('part.quote');
    // the giant statue page (docs/AW.md): the planes and the price range, the cut, the fixed price, the earlier designs, "write to me"
    Route::get('giant/plan', [GiantController::class, 'plan'])->middleware('throttle:120,1,giant-plan')->name('giant.plan');
    Route::get('giant/mine', [GiantController::class, 'mine'])->middleware('throttle:30,1,giant-mine')->name('giant.mine');
    Route::post('giant/cut', [GiantController::class, 'cut'])->middleware('throttle:12,60,giant-cut')->name('giant.cut');
    Route::post('giant/later', [GiantController::class, 'later'])->middleware('throttle:10,60,giant-later')->name('giant.later');
    Route::post('giant/{modelFile}/color', [GiantController::class, 'color'])->middleware('throttle:60,1,giant-color')->name('giant.color');
    Route::get('giant/{modelFile}/quote', [GiantController::class, 'quote'])->middleware('throttle:60,1,giant-quote')->name('giant.quote');
    Route::post('giant/{modelFile}/inquiry', [GiantController::class, 'inquiry'])->middleware('throttle:6,60,giant-inquiry')->name('giant.inquiry');
    // the trophy page (docs/AX.md): a ready-made figure or the customer's model with a base, another base/name/height, the price of a piece or a series, the series
    Route::get('trophy/fit', [TrophyController::class, 'fit'])->middleware('throttle:120,1,trophy-fit')->name('trophy.fit');
    Route::post('trophy/make', [TrophyController::class, 'make'])->middleware('throttle:20,60,trophy-make')->name('trophy.make');
    Route::post('trophy/series/piece', [TrophyController::class, 'piece'])->middleware('throttle:120,60,trophy-piece')->name('trophy.piece');
    Route::post('trophy/series/order', [TrophyController::class, 'order'])->middleware('throttle:10,60,trophy-order')->name('trophy.order');
    Route::post('trophy/series/inquiry', [TrophyController::class, 'inquiry'])->middleware('throttle:10,60,trophy-inquiry')->name('trophy.inquiry');
    // one trophy straight to its order in gold, silver or bronze (docs/AX.md §19.3)
    Route::post('trophy/order', [TrophyController::class, 'single'])->middleware('throttle:20,60,trophy-single')->name('trophy.single');
    Route::post('trophy/{modelFile}/base', [TrophyController::class, 'base'])->middleware('throttle:40,60,trophy-base')->name('trophy.base');
    Route::get('trophy/{modelFile}/quote', [TrophyController::class, 'quote'])->middleware('throttle:60,1,trophy-quote')->name('trophy.quote');
    Route::post('generate/{generation}/refine', [GenerationController::class, 'refine'])->middleware('throttle:10,1,refine')->name('generate.refine');
    // "send me the result": one e-mail with the link once the model is done (docs/AN.md §12.5)
    Route::post('generate/{generation}/notify', [GenerationController::class, 'notify'])->middleware('throttle:10,1,notify')->name('generate.notify');
    Route::post('tools/sign', [ToolsApiController::class, 'sign'])->middleware('throttle:20,1,sign')->name('tools.sign');
    Route::post('tools/artwork', [ToolsApiController::class, 'artwork'])->middleware('throttle:30,1,artwork')->name('tools.artwork');
    // the picture-upload window: the optional redrawing of a photographed logo (AI_CLEAN_ARTWORK, off by default)
    Route::post('tools/artwork/clean', [ToolsApiController::class, 'artworkClean'])->middleware('throttle:20,1,artclean')->name('tools.artwork.clean');
    Route::get('tools/artwork/clean/{task}', [ToolsApiController::class, 'artworkCleaned'])->where('task', '[0-9a-f-]{36}')->middleware('throttle:90,1,artcleandone')->name('tools.artwork.cleaned');
    Route::post('tools/param/preview', [ToolsApiController::class, 'paramPreview'])->middleware('throttle:90,1,preview')->name('tools.param.preview');
    Route::post('tools/param', [ToolsApiController::class, 'paramCreate'])->middleware('throttle:20,1,create')->name('tools.param');
    Route::post('tools/param/zip', [ToolsApiController::class, 'paramZip'])->middleware('throttle:12,1,zip')->name('tools.param.zip');
    // a wish in the customer's words → the values of a tool's form (the phone stand)
    Route::post('tools/design', [DesignController::class, 'store'])->middleware('throttle:20,1,design')->name('tools.design');
    // the picture window of the tools: our library of silhouettes (CC0) and the visitor's own uploads
    Route::get('artwork/library', [ArtworkController::class, 'library'])->middleware('throttle:120,1,artlib')->name('artwork.library');
    Route::get('artwork/library/{category}/{slug}.svg', [ArtworkController::class, 'item'])->where(['category' => '[a-z-]+', 'slug' => '[a-z0-9-]+'])->name('artwork.item');
    Route::get('artwork/mine', [ArtworkController::class, 'mine'])->name('artwork.mine');
    Route::get('artwork/file/{id}', [ArtworkController::class, 'file'])->where('id', '[0-9a-f-]{36}')->name('artwork.file');
    // a design in several colours whose parts lie in one body (a medal, a coaster): its pieces for the calculation's preview
    Route::get('tools/param/{modelFile}/pieces', [ToolsApiController::class, 'paramPieces'])->middleware(['file', 'throttle:30,1,pieces'])->name('tools.param.pieces');
    Route::get('tools/param/{modelFile}/{part}.stl', [ToolsApiController::class, 'paramPart'])->middleware(['file', 'throttle:30,1,part'])->name('tools.param.part');
    Route::post('tools/relief', [ToolsApiController::class, 'relief'])->middleware('throttle:12,1,relief')->name('tools.relief');
    // filament art and the editing of a model file (session 3)
    Route::get('tools/preview/{key}/meta', [ToolsApiController::class, 'previewMeta'])->where('key', '[A-Za-z0-9]{32}')->middleware('throttle:180,1,preview_meta')->name('tools.preview.meta');
    Route::post('tools/art/preview', [EditApiController::class, 'artPreview'])->middleware('throttle:90,1,art_preview')->name('tools.art.preview');
    Route::post('tools/art/poster', [EditApiController::class, 'artPoster'])->middleware('throttle:120,1,art_poster')->name('tools.art.poster');
    Route::post('tools/art', [EditApiController::class, 'artCreate'])->middleware('throttle:20,1,art_create')->name('tools.art');
    Route::post('tools/art/zip', [EditApiController::class, 'artZip'])->middleware('throttle:12,1,art_zip')->name('tools.art.zip');
    Route::get('tools/edit/{modelFile}/guide', [EditApiController::class, 'guide'])->middleware('file')->name('tools.edit.guide');
    Route::post('tools/gcode', [EditApiController::class, 'gcode'])->middleware('throttle:10,1,gcode')->name('tools.gcode.store');
    Route::get('tools/edit/{modelFile}/colors.3mf', [EditApiController::class, 'colors3mf'])->middleware(['file:project', 'throttle:20,1,colors3mf'])->name('tools.edit.colors3mf');
    Route::get('tools/edit/{modelFile}/{part}.stl', [EditApiController::class, 'part'])->middleware(['file:part', 'throttle:60,1,edit_part'])->name('tools.edit.part');
    Route::post('tools/map/places', [MapApiController::class, 'places'])->middleware('throttle:30,1,map_places')->name('tools.map.places');
    // the place of a map from measurements: the survey's own search of the register (RÚIAN), a pasted link or coordinates
    Route::post('tools/map/suggest', [MapApiController::class, 'suggest'])->middleware('throttle:90,1,map_suggest')->name('tools.map.suggest');
    Route::post('tools/map/pick', [MapApiController::class, 'pick'])->middleware('throttle:30,1,map_pick')->name('tools.map.pick');
    Route::post('tools/map/locate', [MapApiController::class, 'locate'])->middleware('throttle:30,1,map_locate')->name('tools.map.locate');
    Route::post('tools/map/move', [MapApiController::class, 'move'])->middleware('throttle:60,1,map_move')->name('tools.map.move');
    Route::post('tools/map/preview', [MapApiController::class, 'preview'])->middleware('throttle:20,1,map_preview')->name('tools.map.preview');
    Route::post('tools/map', [MapApiController::class, 'create'])->middleware('throttle:10,1,map_create')->name('tools.map');
    Route::get('tools/map/{modelFile}/design.stl', [MapApiController::class, 'design'])->middleware('file')->name('tools.map.design');
    Route::get('tools/map/{modelFile}/design.3mf', [MapApiController::class, 'project'])->middleware(['file:project', 'throttle:20,1,map_project'])->name('tools.map.project');
    Route::post('tools/map/{modelFile}/colours', [MapApiController::class, 'colours'])->middleware(['file', 'throttle:10,1,map_colours'])->name('tools.map.colours');
    Route::post('tools/map/{modelFile}/tiles/colours', [MapApiController::class, 'tilesColours'])->middleware(['file', 'throttle:40,1,map_tiles_colours'])->name('tools.map.tiles.colours');
    Route::post('tools/map/{modelFile}/tiles/quote', [MapApiController::class, 'tilesQuote'])->middleware(['file', 'throttle:30,1,map_tiles_quote'])->name('tools.map.tiles.quote');
    Route::post('tools/map/{modelFile}/tiles/order', [MapApiController::class, 'tilesOrder'])->middleware(['file', 'throttle:10,60,map_tiles_order'])->name('tools.map.tiles.order');
    Route::post('files/{modelFile}/edit/analysis', [EditApiController::class, 'analysis'])->middleware(['file', 'throttle:30,1,editanalysis'])->name('files.edit.analysis');
    Route::post('files/{modelFile}/edit', [EditApiController::class, 'edit'])->middleware(['file', 'throttle:12,1,edit'])->name('files.edit');
    // a model coloured in the browser → a painted 3MF made in the queue (App\Domain\Tools\ModelPainter, docs/AS.md)
    Route::post('files/{modelFile}/paint', [PaintApiController::class, 'store'])->middleware(['file', 'throttle:12,1,paint'])->name('files.paint');
    Route::get('tools/paint/{modelFile}/colors.3mf', [PaintApiController::class, 'download'])->middleware(['file:project', 'throttle:20,1,paint3mf'])->name('tools.paint.download');
    Route::post('inquiries', [ApiInquiryController::class, 'store'])->middleware(['feature:marketplace', 'throttle:10,1,inquiry'])->name('inquiries.store');
    Route::post('spare-parts', [ApiInquiryController::class, 'spare'])->middleware(['feature:marketplace', 'throttle:6,1,spare'])->name('spare');
    Route::get('threads/{thread}/messages', [ThreadController::class, 'messages'])->name('threads.messages');
    Route::post('threads/{thread}/messages', [ThreadController::class, 'post'])->middleware('throttle:30,1,thread')->name('threads.post');
    Route::get('threads/{thread}/attachments/{message}', [ThreadController::class, 'attachment'])->name('threads.attachment');
});

// ── Admin: the salespeople's offers, their totals and the price list (docs/W.md section 17) ──
Route::middleware(['auth', 'role:admin'])->prefix('admin/sales')->name('admin.sales.')->group(function () {
    Route::get('/', [SalesAdminController::class, 'index'])->name('index');
    Route::get('/export.csv', [SalesAdminController::class, 'export'])->name('export');
    Route::get('/prices', [SalesAdminController::class, 'prices'])->name('prices');
    Route::post('/prices', [SalesAdminController::class, 'savePrices'])->name('prices.save');
    Route::post('/{offer}/handled', [SalesAdminController::class, 'handled'])->whereNumber('offer')->name('handled');
});

// ── Admin: partners and discount codes (docs/AT.md) ──
Route::middleware(['auth', 'role:admin'])->group(function () {
    $a = AffiliateAdminController::class;
    Route::get('/admin/affiliates', [$a, 'partners'])->name('admin.affiliates');
    Route::post('/admin/affiliates', [$a, 'savePartner'])->name('admin.affiliates.create');
    Route::post('/admin/affiliates/{partner}', [$a, 'savePartner'])->whereNumber('partner')->name('admin.affiliates.update');
    Route::post('/admin/affiliates/{partner}/paid', [$a, 'markPaid'])->whereNumber('partner')->name('admin.affiliates.paid');
    Route::get('/admin/promo-codes', [$a, 'codes'])->name('admin.promo-codes');
    Route::post('/admin/promo-codes', [$a, 'saveCode'])->name('admin.promo-codes.create');
    Route::post('/admin/promo-codes/{code}', [$a, 'saveCode'])->whereNumber('code')->name('admin.promo-codes.update');
});

// ── Admin: farm operation and data ───────────────────────────────────────────
Route::middleware(['auth', 'role:admin'])->prefix('admin/farm')->name('admin.farm.')->group(function () {
    $orders = FarmOrderController::class;
    $catalog = FarmCatalogController::class;

    Route::get('/', [$orders, 'dashboard'])->name('dashboard');
    // what happened on the web, newest first (Roman 28 Nov 2026, App\Domain\Stats\ActivityStream)
    Route::get('/activity', ActivityController::class)->name('activity');
    Route::get('/exits', ExitAnswersController::class)->name('exits');
    // Maty, the guide of the pet figurine: her numbers, talks, digests and the day's limit (docs/AN.md §30.5)
    Route::get('/maty', [MatyAdminController::class, 'index'])->name('maty');
    Route::post('/maty/budget', [MatyAdminController::class, 'budget'])->name('maty.budget');
    Route::get('/maty/{talk}', [MatyAdminController::class, 'show'])->name('maty.talk');
    // the texts of every pass through the model tools (App\Domain\Generation\PassLog, docs/X.md §11)
    Route::get('/passes', GenerationPassesController::class)->name('passes');
    // the customer's own front photo of a pass, kept a short time (App\Domain\Generation\KeptPhotos)
    // the one offer to the contact a visitor left while the model was made, or the contact thrown away (App\Mail\GenerationReady::offer)
    Route::post('/passes/offer/{generation}', [GenerationPassesController::class, 'offer'])->name('passes.offer');
    Route::post('/passes/offer/{generation}/drop', [GenerationPassesController::class, 'drop'])->name('passes.offer.drop');
    Route::get('/passes/photo/{name}', [GenerationPassesController::class, 'photo'])->where('name', '[0-9]{8}-[a-z0-9]{20}\.[a-z]{3,4}')->name('passes.photo');
    // inquiries for a giant statue above the inquiry line and the offer sent by one button (App\Domain\Tools\GiantInquiries)
    Route::get('/giant-inquiries', [GiantInquiryController::class, 'index'])->name('giant.inquiries');
    Route::post('/giant-inquiries/{inquiry}/offer', [GiantInquiryController::class, 'offer'])->name('giant.inquiries.offer');
    Route::post('/giant-inquiries/{inquiry}/close', [GiantInquiryController::class, 'close'])->name('giant.inquiries.close');
    // the monuments of the maps' library: approved as they are made, rejected or let back here (docs/W.md section 23)
    Route::get('/monuments', [MonumentsController::class, 'index'])->name('monuments');
    Route::post('/monuments/{qid}/reject', [MonumentsController::class, 'reject'])->where('qid', 'Q\d+')->name('monuments.reject');
    Route::post('/monuments/{qid}/restore', [MonumentsController::class, 'restore'])->where('qid', 'Q\d+')->name('monuments.restore');
    Route::get('/monuments/{qid}/{name}', [MonumentsController::class, 'file'])->where(['qid' => 'Q\d+', 'name' => 'photo\.jpg|concept\.png'])->name('monuments.file');
    Route::post('/attention/clear', [$orders, 'clearAttention'])->name('attention.clear');
    Route::post('/orders/{order}/attention/clear', [$orders, 'clearAttention'])->name('attention.clear.one');
    Route::get('/orders', [$orders, 'index'])->name('orders');
    Route::get('/orders/{order}', [$orders, 'show'])->name('orders.show');
    Route::get('/orders/{order}/print.gcode', [$orders, 'gcode'])->name('orders.gcode');
    Route::get('/orders/{order}/snapshot', [$orders, 'snapshot'])->name('orders.snapshot');
    Route::get('/orders/{order}/timelapse.mp4', [$orders, 'timelapse'])->name('orders.timelapse');
    Route::post('/orders/{order}/approve', [$orders, 'approve'])->name('orders.approve');
    Route::post('/orders/{order}/status', [$orders, 'status'])->name('orders.status');
    Route::post('/orders/{order}/reprint', [$orders, 'reprint'])->name('orders.reprint');
    Route::post('/orders/{order}/piece-again', [$orders, 'pieceAgain'])->name('orders.piece_again');
    // a trophy series whose pieces wait for a spool: "Filament doplněn" looks at the spools again (docs/AX.md §21)
    Route::post('/orders/{order}/filament', [$orders, 'filamentRefilled'])->name('orders.filament');
    Route::post('/orders/{order}/replan', [$orders, 'replan'])->name('orders.replan');
    Route::post('/colors/{color}/stock', [$orders, 'stock'])->name('colors.stock');
    Route::post('/orders/{order}/overrides', [$orders, 'overrides'])->name('orders.overrides');
    Route::post('/orders/{order}/print-photo', [$orders, 'printPhoto'])->name('orders.print_photo');
    Route::post('/orders/{order}/print-photo/again', [$orders, 'printPhotoAgain'])->name('orders.print_photo.again');
    Route::post('/orders/{order}/print-photo/delete', [$orders, 'printPhotoDelete'])->name('orders.print_photo.delete');
    Route::post('/orders/{order}/actuals', [$orders, 'actuals'])->name('orders.actuals');
    Route::post('/orders/{order}/refund', [$orders, 'refund'])->name('orders.refund');
    Route::post('/orders/{order}/card-refund', [$orders, 'cardRefund'])->name('orders.card_refund');
    Route::post('/orders/{order}/ship', [$orders, 'ship'])->name('orders.ship');
    Route::post('/orders/{order}/reship', [$orders, 'reship'])->name('orders.reship');
    Route::get('/orders/{order}/label.pdf', [$orders, 'label'])->name('orders.label');
    Route::post('/orders/{order}/ship-letter', [$orders, 'shipLetter'])->name('orders.ship_letter');
    Route::post('/orders/{order}/letter-parcel', [$orders, 'letterToParcel'])->name('orders.letter_parcel');
    Route::get('/orders/{order}/letter.pdf', [$orders, 'letterLabel'])->name('orders.letter_label');
    Route::post('/printers/{printer}/bed', [$orders, 'bed'])->name('printers.bed');
    Route::post('/printers/{printer}/command', [$orders, 'command'])->name('printers.command');
    Route::get('/printers/{printer}/snapshot', [$orders, 'printerSnapshot'])->name('printers.snapshot');
    // one printer: everything the overview used to show for all of them at once, its filaments, its files (docs/AQ.md)
    Route::get('/printers/{printer}/detail', [$orders, 'printer'])->name('printers.show');

    // the files on a printer's disk: list, one up to the server, delete, tidy (docs/AM.md §10)
    $files = FarmFileController::class;
    Route::post('/printers/{printer}/files/list', [$files, 'list'])->name('printers.files.list');
    Route::post('/printers/{printer}/files/fetch', [$files, 'fetch'])->name('printers.files.fetch');
    Route::post('/printers/{printer}/files/delete', [$files, 'delete'])->name('printers.files.delete');
    Route::post('/printers/{printer}/files/cleanup', [$files, 'cleanup'])->name('printers.files.cleanup');
    Route::post('/printers/{printer}/files/forget', [$files, 'forget'])->name('printers.files.forget');
    Route::get('/printers/{printer}/files/{name}', [$files, 'download'])->where('name', '[^/]+')->name('printers.files.download');

    Route::get('/printers', [$catalog, 'printers'])->name('printers');
    Route::get('/printers/new', [$catalog, 'editPrinter'])->name('printers.new');
    Route::post('/printers/new', [$catalog, 'savePrinter'])->name('printers.create');
    Route::get('/printers/load', [$catalog, 'loadSlots'])->name('printers.load');
    // the changer (ACE) is on the machine / taken off it: one click on the printer's detail (docs/AL.md §24)
    Route::post('/printers/{printer}/changer', [$catalog, 'setChanger'])->name('printers.changer');
    Route::post('/printers/load', [$catalog, 'saveSlots'])->name('printers.load.save');
    Route::get('/printers/{printer}', [$catalog, 'editPrinter'])->name('printers.edit');
    Route::post('/printers/{printer}', [$catalog, 'savePrinter'])->name('printers.update');
    Route::get('/materials', [$catalog, 'materials'])->name('materials');
    Route::post('/materials/new', [$catalog, 'saveMaterial'])->name('materials.create');
    Route::post('/materials/{material}', [$catalog, 'saveMaterial'])->name('materials.update');
    Route::post('/materials/{material}/delete', [$catalog, 'deleteMaterial'])->name('materials.delete');
    Route::post('/colors/fill', [$catalog, 'fillColors'])->name('colors.fill');
    Route::post('/colors/import', [$catalog, 'importColors'])->name('colors.import');
    // a spool read from an e-shop link: the job, its state, the pictures it looked at, the admin's yes (TODO #71, docs/AL.md §21)
    $shop = FilamentShopController::class;
    Route::post('/colors/from-url', [$shop, 'start'])->name('colors.from_url');
    Route::get('/colors/from-url/{id}', [$shop, 'status'])->where('id', '[0-9a-f-]{36}')->name('colors.from_url.status');
    Route::get('/colors/from-url/{id}/image/{n}', [$shop, 'image'])->where(['id' => '[0-9a-f-]{36}', 'n' => '[0-9]{1,2}'])->name('colors.from_url.image');
    Route::post('/colors/from-url/{id}/save', [$shop, 'save'])->where('id', '[0-9a-f-]{36}')->name('colors.from_url.save');
    Route::post('/colors/from-url/{id}/cancel', [$shop, 'cancel'])->where('id', '[0-9a-f-]{36}')->name('colors.from_url.cancel');
    // photos of our prints offered as the pictures of their colours: the admin's yes or no (docs/AL.md §21.7)
    Route::post('/colors/proposals/{proposal}/approve', [$catalog, 'approveProposal'])->name('colors.proposals.approve');
    Route::post('/colors/proposals/{proposal}/reject', [$catalog, 'rejectProposal'])->name('colors.proposals.reject');
    Route::post('/colors/new', [$catalog, 'saveColor'])->name('colors.create');
    // one filament (a colour = the spool in a printer): its own values, its kind's, its tuning rows (docs/AQ.md)
    Route::get('/colors/{color}', [$catalog, 'filament'])->whereNumber('color')->name('colors.show');
    Route::post('/colors/{color}', [$catalog, 'saveColor'])->name('colors.update');
    Route::post('/colors/{color}/delete', [$catalog, 'deleteColor'])->name('colors.delete');
    // farms: the places the printers stand at (docs/AQ.md)
    Route::get('/farms', [$catalog, 'farms'])->name('farms');
    Route::post('/farms/new', [$catalog, 'saveFarm'])->name('farms.create');
    Route::post('/farms/{farm}', [$catalog, 'saveFarm'])->whereNumber('farm')->name('farms.update');
    Route::get('/settings', [$catalog, 'settings'])->name('settings');
    Route::post('/settings', [$catalog, 'saveSettings'])->name('settings.save');
    Route::get('/agents', [$catalog, 'agents'])->name('agents');
    Route::post('/agents', [$catalog, 'createAgent'])->name('agents.create');
    Route::post('/agents/{agent}/rotate', [$catalog, 'rotateAgent'])->name('agents.rotate');
    Route::post('/agents/{agent}/revoke', [$catalog, 'revokeAgent'])->name('agents.revoke');
    Route::get('/credit', [$catalog, 'credit'])->name('credit');
    Route::post('/credit', [$catalog, 'adjustCredit'])->name('credit.adjust');
    Route::post('/credit/currency', [$catalog, 'accountCurrency'])->name('credit.currency');

    $tuning = FarmTuningController::class;
    Route::get('/tuning', [$tuning, 'index'])->name('tuning');
    Route::post('/tuning/spool', [$tuning, 'spoolRow'])->name('tuning.spool');
    Route::get('/tuning/{row}', [$tuning, 'edit'])->name('tuning.edit');
    Route::post('/tuning/{row}', [$tuning, 'save'])->name('tuning.save');
    Route::post('/tuning/{row}/test', [$tuning, 'test'])->name('tuning.test');
    Route::post('/tuning/{row}/spread', [$tuning, 'spread'])->name('tuning.spread');
    Route::post('/tuning/{row}/adopt/{order}', [$tuning, 'adopt'])->name('tuning.adopt');
    Route::post('/tuning/{row}/evaluate/{order}', [$tuning, 'evaluate'])->name('tuning.evaluate');
    Route::post('/tuning/{row}/apply/{order}', [$tuning, 'apply'])->name('tuning.apply');
    Route::post('/tuning/{row}/hide/{order}', [$tuning, 'hide'])->name('tuning.hide');

    $photos = FarmTestPhotoController::class;
    Route::get('/photobox', [$photos, 'box'])->name('photobox');
    Route::post('/orders/{order}/photos', [$photos, 'store'])->name('photos.store');
    Route::get('/orders/{order}/photos/{index}', [$photos, 'show'])->whereNumber('index')->name('photos.show');
    Route::post('/orders/{order}/photos/{index}/delete', [$photos, 'destroy'])->whereNumber('index')->name('photos.destroy');
    Route::post('/orders/{order}/judge', [$photos, 'judge'])->name('photos.judge');
});

// ── Admin: catalogues, collections, content, Meta, statistics, AI, e-mails (step F) ──
Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', fn () => redirect()->route('admin.stats.funnel'))->name('home');

    // the home page's router: what came in, the requests a person answers (TODO #78, docs/AN.md §22)
    Route::get('/intake', [AdminIntakeController::class, 'index'])->name('intake.index');
    // the examples under the first screen's field: events on and off, their dates and texts (docs/AN.md §23.3)
    Route::get('/intake/hints', [AdminIntakeController::class, 'hints'])->name('intake.hints');
    Route::post('/intake/hints', [AdminIntakeController::class, 'saveHints'])->name('intake.hints.save');
    // the free design of the home page: the switch, the counts per visitor and per day, the confidence a tool opens from (docs/AN.md §24.4)
    Route::get('/intake/design', [AdminIntakeController::class, 'design'])->name('intake.design');
    Route::post('/intake/design', [AdminIntakeController::class, 'saveDesign'])->name('intake.design.save');
    Route::get('/intake/{intake}', [AdminIntakeController::class, 'show'])->name('intake.show');
    Route::get('/intake/{intake}/photo', [AdminIntakeController::class, 'photo'])->name('intake.photo');
    Route::post('/intake/{intake}/reply', [AdminIntakeController::class, 'reply'])->name('intake.reply');
    Route::post('/intake/{intake}/status', [AdminIntakeController::class, 'status'])->name('intake.status');
    // held as advertising by hand, or given back and decided after all (§23.2)
    Route::post('/intake/{intake}/spam', [AdminIntakeController::class, 'spam'])->name('intake.spam');

    // demands seen in groups and the offers made of them, a dry run: read and rated here, nothing is sent out (docs/AY.md)
    Route::get('/demands', [AdminDemandController::class, 'index'])->name('demands.index');
    Route::post('/demands', [AdminDemandController::class, 'store'])->middleware('throttle:30,1,admin-ai')->name('demands.store');
    Route::get('/demands/{demand}', [AdminDemandController::class, 'show'])->whereNumber('demand')->name('demands.show');
    Route::get('/demands/{demand}/photo', [AdminDemandController::class, 'photo'])->whereNumber('demand')->name('demands.photo');
    Route::post('/demands/{demand}/rate', [AdminDemandController::class, 'rate'])->whereNumber('demand')->name('demands.rate');
    Route::post('/demands/{demand}/again', [AdminDemandController::class, 'again'])->whereNumber('demand')->middleware('throttle:30,1,admin-ai')->name('demands.again');

    $catalog = AdminCatalogController::class;
    Route::get('/catalog', [$catalog, 'index'])->name('catalog.index');
    Route::get('/catalog/search', [$catalog, 'search'])->name('catalog.search');
    Route::post('/catalog/import', [$catalog, 'import'])->name('catalog.import');
    Route::get('/catalog/imports/{import}', [$catalog, 'showImport'])->whereNumber('import')->name('catalog.imports.show');
    Route::get('/catalog/review', [$catalog, 'review'])->name('catalog.review');
    Route::post('/catalog/review', [$catalog, 'resolve'])->name('catalog.resolve');
    Route::post('/catalog/classify', [$catalog, 'classifyBatch'])->name('catalog.classify');
    Route::post('/catalog/enrich', [$catalog, 'enrich'])->name('catalog.enrich');
    Route::get('/catalog/cards', [$catalog, 'cards'])->name('catalog.cards');
    Route::post('/catalog/cards/{card:id}', [$catalog, 'updateCard'])->whereNumber('card')->name('catalog.cards.update');
    Route::post('/catalog/cards/{card:id}/reslice', [$catalog, 'reslice'])->whereNumber('card')->name('catalog.cards.reslice');
    Route::get('/catalog/files', [$catalog, 'files'])->name('catalog.files');   // the models worth a file, each with an upload (docs/AN.md §15)
    Route::post('/catalog/models/{model:id}/file', [$catalog, 'file'])->whereNumber('model')->name('catalog.file');
    Route::post('/catalog/models/{model:id}/slice', [$catalog, 'slice'])->whereNumber('model')->name('catalog.slice');
    Route::get('/catalog/models/{model:id}', [$catalog, 'edit'])->whereNumber('model')->name('catalog.edit');
    Route::post('/catalog/models/{model:id}', [$catalog, 'update'])->whereNumber('model')->name('catalog.update');
    Route::post('/catalog/models/{model:id}/toggle', [$catalog, 'toggle'])->whereNumber('model')->name('catalog.toggle');
    Route::post('/catalog/models/{model:id}/text', [$catalog, 'text'])->whereNumber('model')->middleware('throttle:30,1,admin-ai')->name('catalog.text');
    Route::post('/catalog/models/{model:id}/classify', [$catalog, 'classify'])->whereNumber('model')->middleware('throttle:60,1,admin-ai')->name('catalog.classify.one');

    $collections = AdminCollectionController::class;
    Route::get('/collections', [$collections, 'index'])->name('collections.index');
    Route::post('/collections', [$collections, 'store'])->name('collections.store');
    Route::get('/collections/suggestions', [$collections, 'suggestions'])->name('collections.suggestions');
    Route::post('/collections/suggestions', [$collections, 'suggest'])->middleware('throttle:10,1,admin-ai')->name('collections.suggest');
    Route::post('/collections/from-suggestion', [$collections, 'fromSuggestion'])->name('collections.from_suggestion');
    Route::get('/collections/{collection}', [$collections, 'edit'])->whereNumber('collection')->name('collections.edit');
    Route::post('/collections/{collection}', [$collections, 'update'])->whereNumber('collection')->name('collections.update');
    Route::post('/collections/{collection}/delete', [$collections, 'destroy'])->whereNumber('collection')->name('collections.delete');

    $content = AdminContentController::class;
    Route::get('/content', fn () => redirect()->route('admin.content.posts'))->name('content');
    Route::get('/content/posts', [$content, 'posts'])->name('content.posts');
    Route::get('/content/posts/new', [$content, 'editPost'])->name('content.posts.new');
    Route::post('/content/posts/new', [$content, 'savePost'])->name('content.posts.create');
    Route::post('/content/posts/image', [$content, 'uploadImage'])->name('content.posts.image');
    Route::get('/content/posts/{post}', [$content, 'editPost'])->whereNumber('post')->name('content.posts.edit');
    Route::post('/content/posts/{post}', [$content, 'savePost'])->whereNumber('post')->name('content.posts.update');
    Route::post('/content/posts/{post}/delete', [$content, 'deletePost'])->whereNumber('post')->name('content.posts.delete');
    Route::get('/content/banners', [$content, 'banners'])->name('content.banners');
    Route::post('/content/banners/new', [$content, 'saveBanner'])->name('content.banners.create');
    Route::post('/content/banners/{banner}', [$content, 'saveBanner'])->whereNumber('banner')->name('content.banners.update');
    Route::post('/content/banners/{banner}/delete', [$content, 'deleteBanner'])->whereNumber('banner')->name('content.banners.delete');

    Route::get('/content/meta', [AdminMetaController::class, 'index'])->name('meta.index');
    Route::get('/content/meta/compose', [AdminMetaController::class, 'compose'])->middleware('throttle:30,1,admin-ai')->name('meta.compose');
    Route::post('/content/meta/publish', [AdminMetaController::class, 'publish'])->name('meta.publish');

    Route::get('/stats', [AdminStatsController::class, 'funnel'])->name('stats.funnel');
    Route::get('/stats/search', [AdminStatsController::class, 'search'])->name('stats.search');
    Route::get('/stats/speed', [AdminStatsController::class, 'speed'])->name('stats.speed');
    Route::get('/stats/campaigns', [AdminStatsController::class, 'campaigns'])->name('stats.campaigns');   // a paid campaign's visitors step by step, per channel and ad (docs/AJ.md §7)
    Route::get('/stats/tools', [AdminStatsController::class, 'tools'])->name('stats.tools');   // unique visitors with a tool per week, Search Console (docs/AN.md §12.3)
    Route::get('/ai', [AdminStatsController::class, 'ai'])->name('ai.index');
    Route::post('/ai/limits', [AdminStatsController::class, 'aiLimits'])->name('ai.limits');
    Route::post('/ai/bust-styles', [AdminStatsController::class, 'bustStyles'])->name('ai.bust-styles');   // which bust styles the bust page offers, and its default

    // which tools of config/tools.php the public sees (an admin opens the hidden ones to try them)
    Route::get('/tools', [AdminToolController::class, 'index'])->name('tools.index');
    Route::post('/tools/{tool}', [AdminToolController::class, 'update'])->where('tool', '[a-z0-9_]+')->name('tools.update');

    Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
    // accounts robots left behind: unconfirmed, older than 7 days, nothing of their own (docs/AH.md §10)
    Route::post('/users/prune-unverified', [AdminUserController::class, 'pruneUnverified'])->name('users.prune');
    Route::get('/users/{user}', [AdminUserController::class, 'show'])->whereNumber('user')->name('users.show');
    Route::post('/users/{user}/role', [AdminUserController::class, 'role'])->whereNumber('user')->name('users.role');
    Route::post('/users/{user}/reset-link', [AdminUserController::class, 'resetLink'])->whereNumber('user')->middleware('throttle:10,1,admin-reset')->name('users.reset');
    Route::post('/users/{user}/erase', [AdminUserController::class, 'erase'])->whereNumber('user')->name('users.erase');

    Route::get('/emails', [AdminEmailController::class, 'index'])->name('emails.index');
    Route::post('/emails/write', [AdminEmailController::class, 'write'])->middleware('throttle:30,1,admin-ai')->name('emails.write');
    Route::get('/emails/inbox', [AdminEmailController::class, 'inbox'])->name('emails.inbox');
    Route::get('/emails/inbox/{id}', [AdminEmailController::class, 'inboxShow'])->where('id', '[A-Za-z0-9_-]+')->name('emails.inbox.show');
    Route::post('/emails/inbox/{id}/reply', [AdminEmailController::class, 'reply'])->where('id', '[A-Za-z0-9_-]+')->middleware('throttle:30,1,admin-ai')->name('emails.inbox.reply');
    Route::post('/emails/inbox/{id}/read', [AdminEmailController::class, 'markRead'])->where('id', '[A-Za-z0-9_-]+')->name('emails.inbox.read');
    Route::get('/emails/inbox/{id}/file/{file}', [AdminEmailController::class, 'attachment'])->where(['id' => '[A-Za-z0-9_-]+', 'file' => '[A-Za-z0-9_-]+'])->name('emails.inbox.file');
    // the watch (docs/AU.md): the state of every server check and the people's mails the owner was told about
    Route::get('/health', [AdminHealthController::class, 'index'])->name('health');
    Route::post('/health/run', [AdminHealthController::class, 'run'])->middleware('throttle:10,1,admin-health')->name('health.run');
    Route::get('/emails/{email}', [AdminEmailController::class, 'show'])->whereNumber('email')->name('emails.show');
    Route::get('/emails/{email}/file/{name}', [AdminEmailController::class, 'file'])->whereNumber('email')->where('name', '[A-Za-z0-9._-]+')->name('emails.file');
    Route::get('/emails/order/{order}/picture/{kind}', [AdminEmailController::class, 'orderPicture'])->where('kind', '[a-z]+')->name('emails.order_picture');
    Route::post('/emails/{email}', [AdminEmailController::class, 'update'])->whereNumber('email')->name('emails.update');
});

// ── Admin: print videos on the YouTube channel (the callback URI is registered in Google Cloud, keep it) ──
Route::middleware(['auth', 'role:admin'])->prefix('admin/youtube')->name('admin.youtube.')->group(function () {
    $yt = YouTubeController::class;
    $studio = VideoStudioController::class;
    // the videos filmed from prints and the video studio of one print (docs/AL.md §13.10)
    Route::get('/', [$studio, 'index'])->name('index');
    Route::get('/orders/{order}', [$studio, 'show'])->name('studio');
    Route::get('/orders/{order}/state', [$studio, 'state'])->name('studio.state');
    Route::post('/orders/{order}/rebuild', [$studio, 'rebuild'])->name('studio.rebuild');
    Route::post('/orders/{order}/media', [$studio, 'store'])->name('media.store');
    Route::post('/orders/{order}/media/order', [$studio, 'reorder'])->name('media.order');
    Route::post('/media/{media}', [$studio, 'update'])->whereNumber('media')->name('media.update');
    Route::post('/media/{media}/delete', [$studio, 'destroy'])->whereNumber('media')->name('media.delete');
    Route::get('/media/{media}/file', [$studio, 'file'])->whereNumber('media')->name('media.file');
    Route::post('/videos/{video}/texts', [$studio, 'texts'])->name('texts');
    // the channel, its numbers, the showcase print and the cuts of many prints
    Route::get('/channel', [$yt, 'index'])->name('channel');
    Route::post('/connect', [$yt, 'connect'])->name('connect');
    Route::get('/callback', [$yt, 'callback'])->name('callback');
    Route::post('/disconnect', [$yt, 'disconnect'])->name('disconnect');
    Route::post('/orders/{order}/queue', [$yt, 'queue'])->name('queue');
    Route::get('/videos/{video}/video.mp4', [$yt, 'file'])->name('file');
    Route::get('/videos/{video}/clips/{kind}', [$yt, 'fileClip'])->name('clips.file');
    Route::post('/videos/{video}/clips/{kind}', [$yt, 'storeClip'])->name('clips.store');
    Route::post('/videos/{video}/publish', [$yt, 'publish'])->name('publish');
    Route::post('/videos/{video}/reject', [$yt, 'reject'])->name('reject');
    Route::post('/videos/{video}/retry', [$yt, 'retry'])->name('retry');
    Route::post('/videos/{video}/replace', [$yt, 'replace'])->name('replace');
    Route::post('/videos/{video}/share/{platform}/retry', [$yt, 'shareRetry'])->name('share_retry');
    Route::post('/stats', [$yt, 'stats'])->name('stats');
    Route::post('/showcase', [$yt, 'showcase'])->name('showcase');
});

// ── Admin: Search Console through the API (the callback URI is registered in Google Cloud, keep it; docs/AN.md §14) ──
Route::middleware(['auth', 'role:admin'])->prefix('admin/search-console')->name('admin.search_console.')->group(function () {
    $sc = SearchConsoleController::class;
    Route::get('/', [$sc, 'index'])->name('index');
    Route::post('/connect', [$sc, 'connect'])->name('connect');
    Route::get('/callback', [$sc, 'callback'])->name('callback');
    Route::post('/disconnect', [$sc, 'disconnect'])->name('disconnect');
    Route::post('/site', [$sc, 'site'])->name('site');
    Route::post('/pull', [$sc, 'pull'])->name('pull');
});
