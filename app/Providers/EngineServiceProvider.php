<?php

namespace App\Providers;

use App\Domain\Calculation\RoughEstimator;
use App\Domain\Farm\PrintPhotos;
use App\Domain\Farm\TestPhotoJudge;
use App\Domain\Farm\TestPhotos;
use App\Domain\Tools\PrintAdvisor;
use App\Engines\Ai\Assistant;
use App\Engines\Ai\ClaudeAssistant;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Contracts\ModelGenerator;
use App\Engines\Contracts\PaymentGateway;
use App\Engines\Contracts\PrintPreparer;
use App\Engines\Contracts\ProjectExporter;
use App\Engines\Contracts\Slicer;
use App\Engines\Converter\ConverterChain;
use App\Engines\Converter\FreeCadConverter;
use App\Engines\Converter\OcpCadConverter;
use App\Engines\Converter\PythonMeshConverter;
use App\Engines\Converter\ThreeMfConverter;
use App\Engines\Farm\CachedPrintPreparer;
use App\Engines\Farm\PhpPrintPreparer;
use App\Engines\Farm\PythonPrintPreparer;
use App\Engines\Generator\FakeGenerator;
use App\Engines\Generator\MeshyGenerator;
use App\Engines\Generator\NullGenerator;
use App\Engines\Generator\TripoGenerator;
use App\Engines\Import\FakeSource;
use App\Engines\Import\MakerWorldSource;
use App\Engines\Import\ModelSource;
use App\Engines\Import\PrintablesSource;
use App\Engines\Import\Sources;
use App\Engines\Mail\FakeMailbox;
use App\Engines\Mail\GmailMailbox;
use App\Engines\Mail\Mailbox;
use App\Engines\Mesh\MeshDecimator;
use App\Engines\Mesh\PreviewMesh;
use App\Engines\Mesh\SupportsCheck;
use App\Engines\Payment\FakeGateway;
use App\Engines\Payment\StripeGateway;
use App\Engines\Photo\BackgroundRemover;
use App\Engines\Photo\FakeBackgroundRemover;
use App\Engines\Photo\NoBackgroundRemover;
use App\Engines\Photo\RembgBackgroundRemover;
use App\Engines\Project\CompositeProjectExporter;
use App\Engines\Project\FakeProjectExporter;
use App\Engines\Project\OrcaProjectExporter;
use App\Engines\Project\PrusaProjectExporter;
use App\Engines\Repair\PhpStlRepair;
use App\Engines\Repair\PythonTool;
use App\Engines\Repair\ScriptRunner;
use App\Engines\Repair\TrimeshRepair;
use App\Engines\Scad\FakeScadRenderer;
use App\Engines\Scad\OpenScadRenderer;
use App\Engines\Scad\ScadRenderer;
use App\Engines\Search\CompositeSearch;
use App\Engines\Search\LocalCatalogSearch;
use App\Engines\Search\MakerWorldSearch;
use App\Engines\Search\PrintablesSearch;
use App\Engines\Shipping\FakeCarrier;
use App\Engines\Shipping\PacketaClient;
use App\Engines\Shipping\ShippingCarrier;
use App\Engines\Slicer\CachedSlicer;
use App\Engines\Slicer\FakeSlicer;
use App\Engines\Slicer\OrcaSlicer;
use App\Engines\Social\FakeMetaClient;
use App\Engines\Social\GraphMetaClient;
use App\Engines\Social\MetaClient;
use App\Engines\Translate\ClaudeTranslator;
use App\Engines\Translate\FakeTranslator;
use App\Engines\Translate\Translator;
use App\Engines\Vision\VisionDescriber;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

/** Binds engine contracts to implementations chosen in config/engines.php. */
class EngineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PythonTool::class, fn () => new PythonTool(config('engines.python')));
        $this->app->bind(ScriptRunner::class, PythonTool::class);
        $this->app->singleton(PreviewMesh::class, fn ($app) => new PreviewMesh($app->make(PythonTool::class), (array) config('engines.mesh')));
        $this->app->singleton(MeshDecimator::class, fn ($app) => new MeshDecimator($app->make(PythonTool::class), (array) config('engines.mesh')));
        // asked only where the Python engines run at all (the tests and a machine without them slice as before)
        $this->app->singleton(SupportsCheck::class, fn ($app) => new SupportsCheck($app->make(PythonTool::class),
            (bool) config('engines.mesh.supports_check', true) && config('engines.repair') === 'trimesh', (int) config('engines.mesh.supports_check_timeout', 20)));
        // the background off a photo of a finished print (PrintPhotos, docs/AL.md §13): rembg asks the interpreter whether it is installed
        $this->app->singleton(BackgroundRemover::class, fn ($app) => match (config('engines.photo')) {
            'rembg' => new RembgBackgroundRemover((array) config('engines.python') + ['photo_home' => (string) config('engines.photo_home'), 'photo_numba_cache' => (string) config('engines.photo_numba_cache')]),
            'fake' => new FakeBackgroundRemover,
            default => new NoBackgroundRemover,
        });
        $this->app->singleton(PrintPhotos::class, fn ($app) => new PrintPhotos($app->make(BackgroundRemover::class), (array) config('engines.python')));

        $this->app->singleton(Slicer::class, function ($app) {
            return match (config('engines.slicer')) {
                'fake' => new FakeSlicer($app->make(RoughEstimator::class)),
                default => config('engines.orca.cache') ? new CachedSlicer(
                    new OrcaSlicer(config('engines.orca')),
                    rtrim(config('engines.orca.work_dir'), '/').'/cache',
                    rtrim(config('engines.orca.work_dir'), '/').'/gcode',
                    array_values(array_filter([config('engines.orca.profiles'), config('farm.profiles_dir')])),
                    config('engines.orca.bin'),
                    maxMb: (int) config('engines.orca.cache_mb'),
                ) : new OrcaSlicer(config('engines.orca')),
            };
        });

        $this->app->singleton(ProjectExporter::class, fn ($app) => match (config('engines.project_exporter')) {
            'fake' => new FakeProjectExporter,
            default => new CompositeProjectExporter([
                new PrusaProjectExporter(config('engines.prusa'), $app->make(PythonTool::class)),
                new OrcaProjectExporter(config('engines.orca'), $app->make(PythonTool::class)),
            ]),
        });

        $this->app->singleton(MeshRepair::class, function ($app) {
            $python = $app->make(PythonTool::class);
            if (config('engines.repair') === 'trimesh' && $python->available()) {
                return new TrimeshRepair($python);
            }

            return new PhpStlRepair;
        });

        // print farm: repair + automatic orientation need Python; without it the model is printed as uploaded
        $this->app->singleton(PrintPreparer::class, function ($app) {
            $python = $app->make(PythonTool::class);
            if (config('engines.repair') === 'trimesh' && $python->available()) {
                return new CachedPrintPreparer(new PythonPrintPreparer($python), Storage::disk(config('farm.disk'))->path('prepared'));
            }

            return new PhpPrintPreparer;
        });

        // the fake gateway credits whoever posts to its webhook: it must never answer in production
        $this->app->singleton(PaymentGateway::class, fn ($app) => config('farm.payments.gateway') === 'fake' && ! $app->environment('production')
            ? new FakeGateway
            : new StripeGateway((array) config('farm.payments.stripe')));

        $this->app->singleton(ModelGenerator::class, fn () => match (config('engines.generator')) {
            'tripo' => new TripoGenerator(config('ai.tripo')),
            'meshy' => new MeshyGenerator((array) config('ai.meshy')),
            'fake' => new FakeGenerator,
            default => new NullGenerator,
        });

        // sites a designer's portfolio is imported from; "fake" keeps everything in memory (tests, local work)
        $this->app->singleton(Sources::class, function () {
            $config = (array) config('engines.import');
            $real = ['printables' => new PrintablesSource($config), 'makerworld' => new MakerWorldSource($config)];

            return new Sources(($config['driver'] ?? 'live') === 'fake'
                ? array_map(fn (ModelSource $s) => new FakeSource($s->key(), $s), $real)
                : $real);
        });
        $this->app->singleton(Translator::class, fn () => config('engines.translator') === 'fake'
            ? new FakeTranslator
            : new ClaudeTranslator((array) config('ai.anthropic')));

        $this->app->singleton(Assistant::class, fn () => config('engines.assistant') === 'fake'
            ? new FakeAssistant
            : new ClaudeAssistant((array) config('ai.anthropic')));
        $this->app->singleton(ScadRenderer::class, fn () => config('engines.scad.driver') === 'fake' ? new FakeScadRenderer : new OpenScadRenderer((array) config('engines.scad')));
        // posts on Facebook and Instagram; the fake "publishes" nothing, so it must never answer in production
        $this->app->singleton(MetaClient::class, fn ($app) => config('engines.social') === 'fake' && ! $app->environment('production')
            ? new FakeMetaClient
            : new GraphMetaClient((array) config('services.meta')));

        // the shared mailbox; the fake answers nobody, so it must never answer in production
        $this->app->singleton(Mailbox::class, fn ($app) => config('engines.mailbox') === 'fake' && ! $app->environment('production')
            ? new FakeMailbox
            : new GmailMailbox((array) config('services.gmail')));

        // parcels; the fake hands every order over without a parcel existing, so it must never answer in production
        $this->app->singleton(ShippingCarrier::class, fn ($app) => config('engines.shipping') === 'fake' && ! $app->environment('production')
            ? new FakeCarrier
            : new PacketaClient((array) config('services.packeta')));

        $this->app->singleton(VisionDescriber::class, fn () => new VisionDescriber([
            'api_key' => config('ai.anthropic.api_key'), 'model' => config('ai.anthropic.vision_model'), 'moderate_model' => config('ai.anthropic.moderate_model'), 'timeout' => config('ai.anthropic.timeout'),
        ]));
        $this->app->singleton(TestPhotoJudge::class, fn ($app) => new TestPhotoJudge(
            (array) config('ai.anthropic'), $app->make(TestPhotos::class), $app->make(PythonTool::class),
        ));
        $this->app->singleton(PrintAdvisor::class, fn ($app) => new PrintAdvisor((array) config('ai.anthropic'), $app->make(PythonTool::class)));

        $this->app->singleton(CompositeSearch::class, function ($app) {
            $map = ['local' => fn () => new LocalCatalogSearch, 'printables' => fn () => new PrintablesSearch, 'makerworld' => fn () => new MakerWorldSearch];
            $list = [];
            foreach (config('engines.search', ['local', 'printables', 'makerworld']) as $key) {
                if (isset($map[$key])) {
                    $list[] = $map[$key]();
                }
            }

            return new CompositeSearch($list, $app->make(VisionDescriber::class));
        });

        $this->app->singleton(ConverterChain::class, function ($app) {
            $map = [
                'threemf' => fn () => new ThreeMfConverter,
                'ocp' => fn () => new OcpCadConverter($app->make(PythonTool::class)),
                'freecad' => fn () => new FreeCadConverter(config('engines.freecad')),
                'trimesh' => fn () => new PythonMeshConverter($app->make(PythonTool::class)),
            ];
            $list = [];
            foreach (config('engines.converters', []) as $key) {
                if (isset($map[$key])) {
                    $list[] = $map[$key]();
                }
            }

            return new ConverterChain($list);
        });
    }
}
