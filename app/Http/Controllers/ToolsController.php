<?php

namespace App\Http\Controllers;

use App\Domain\Calculation\MaterialCatalog;
use App\Domain\Generation\GenerationService;
use App\Domain\Intake\IntakeDesign;
use App\Domain\Tools\ModelRepair;
use App\Domain\Tools\MoldGenerator;
use App\Domain\Tools\ParametricGenerator;
use App\Domain\Tools\ReliefGenerator;
use App\Engines\Contracts\ImageRestyler;
use App\Engines\Contracts\ModelGenerator;
use App\Engines\Converter\ConverterChain;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Controllers\Api\GenerationController;
use App\Models\ModelFile;
use App\Support\ToolSeo;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Tools" menu: everything that does not belong on the one main screen. */
class ToolsController extends Controller
{
    public function index(GenerationService $generation): View
    {
        return view('tools.index', ['generator' => $generation->enabled()]);
    }

    public function relief(ReliefGenerator $reliefs, MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.relief', ['available' => $reliefs->available(), 'config' => ConfigController::payload($materials, $converters)]);
    }

    /** Organizer, box, phone stand, cable holder: one page, the fields come from the generator's own limits. */
    public function param(Request $request, string $kind, ParametricGenerator $tools, MaterialCatalog $materials, ConverterChain $converters): View
    {
        // a tool of the catalogue that is another tool opened with a preset (SVG to STL = the logo tool's plain extrusion):
        // the route names the tool whose title, texts and card the page shows, and the preset it starts with
        $tool = (string) ($request->route('as') ?? $kind);
        $preset = $request->route('preset');
        // an address that became the composer keeps the quick form it used to be: for who asks for it, and for a design made with it
        [$form, $formPreset] = explode(':', (string) $request->route('form')) + [1 => null];
        $from = $request->query('from');
        $quick = $form !== '' && ($request->boolean('form')
            || (is_string($from) && preg_match('/^[0-9a-f-]{36}$/', $from) && ModelFile::where('uuid', $from)->value('origin_ref') === $form));
        if ($quick) {
            [$kind, $preset] = [$form, $formPreset];
        }
        abort_unless(isset(ParametricGenerator::FIELDS[$kind]), 404);

        return view('tools.param', [
            'kind' => $kind,
            'tool' => $tool,
            'preset' => is_string($preset) && isset(ParametricGenerator::PRESETS[$kind][$preset]) ? $preset : null,
            'available' => $tools->available(),
            'fields' => ParametricGenerator::FIELDS[$kind],
            'flags' => ParametricGenerator::FLAGS[$kind] ?? [],
            'when' => ParametricGenerator::WHEN[$kind] ?? [], 'flagsOn' => ParametricGenerator::FLAGS_ON,
            'choices' => ParametricGenerator::choicesOf($kind),
            'texts' => ParametricGenerator::TEXTS[$kind] ?? [],
            'artwork' => in_array($kind, ParametricGenerator::ARTWORK, true),
            'main' => ParametricGenerator::MAIN[$kind],
            'presets' => ParametricGenerator::presets($kind),
            'fills' => ParametricGenerator::FILLS[$kind] ?? [],
            'family' => ParametricGenerator::FAMILY[$kind] ?? null,
            'place' => $kind === 'charm' ? ParametricGenerator::CHARM_PLACE : (ParametricGenerator::PLACE[ParametricGenerator::FAMILY[$kind] ?? $kind] ?? []),
            'sample' => $kind === 'compose' ? null : (ParametricGenerator::SAMPLE[$tool] ?? ParametricGenerator::SAMPLE[$kind] ?? null),
            'captioned' => in_array($kind, ParametricGenerator::CAPTIONED, true),
            'fonts' => ParametricGenerator::FONTS,
            'layerShapes' => ParametricGenerator::LAYER_SHAPES,
            'composeAs' => ParametricGenerator::COMPOSED[$tool] ?? null,
            'quickForm' => $form === '' ? null : $quick,       // null: the address has no quick form; true: this is it; false: this is the composer
            'config' => ConfigController::payload($materials, $converters, true),
        ]);
    }

    /**
     * The key ring page became the charm tool (1 Dec 2026, "Klíčenka nebo přívěsek z obrázku"): a visit goes there with the
     * name start. A design made with the old page (`?from=` names one whose origin is `keychain` or `compose`) still opens in
     * the editor it was made in, unchanged: the quick form for a `keychain` design, the composer for a `compose` one.
     */
    public function keychain(Request $request, ParametricGenerator $tools, MaterialCatalog $materials, ConverterChain $converters): View|RedirectResponse
    {
        $from = $request->query('from');
        if (is_string($from) && preg_match('/^[0-9a-f-]{36}$/', $from) && in_array(ModelFile::where('uuid', $from)->value('origin_ref'), ['keychain', 'compose'], true)) {
            return $this->param($request, (string) $request->route('kind'), $tools, $materials, $converters);
        }

        // what was typed into the address (a name, an intake) goes along; the old page's own switches do not
        return redirect()->route('tools.charm', ['preset' => 'name'] + $request->except(['form', 'from', 'preset']), 301);
    }

    public function spare(MaterialCatalog $materials): View
    {
        return view('tools.spare', ['materials' => $materials->all()]);
    }

    /** "Casting mold": upload a model (or come from the calculator with ?from=uuid), pick the wall and the split, get both halves. */
    public function mold(Request $request, MoldGenerator $molds, MaterialCatalog $materials, ConverterChain $converters): View
    {
        $from = $request->query('from');

        return view('tools.mold', [
            'available' => $molds->available(),
            'config' => ConfigController::payload($materials, $converters),
            'from' => is_string($from) && preg_match('/^[0-9a-f-]{36}$/', $from) ? $from : null,
            'types' => MoldGenerator::TYPES, 'parts' => MoldGenerator::PARTS, 'walls' => MoldGenerator::WALLS, 'axes' => MoldGenerator::AXES, 'splits' => MoldGenerator::SPLITS,
            'variants' => MoldGenerator::VARIANTS, 'vents' => MoldGenerator::VENTS, 'keyTypes' => MoldGenerator::KEY_TYPES, 'funnels' => MoldGenerator::FUNNELS,
            'coreWalls' => MoldGenerator::CORE_WALLS, 'clearances' => MoldGenerator::CLEARANCES,
            // the gallery of the kinds of mold at the top of the page: the examples of the catalogue, one per kind
            'gallery' => ToolSeo::examples('mold'),
        ]);
    }

    /** Gifts with a name: occasions and products, every one a link into the sign tool with a preset and a sample text. */
    public function gifts(): View
    {
        return view('tools.gifts');
    }

    /** "Repair my model": upload, automatic repair, what was wrong and what was done, download and price. */
    public function repair(ModelRepair $repairs, MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.repair', ['available' => $repairs->available(), 'config' => ConfigController::payload($materials, $converters)]);
    }

    /** "Check my model": the upload, the viewer and a plain-language report; the price is one click further. */
    public function check(MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.check', ['config' => ConfigController::payload($materials, $converters)]);
    }

    public function figure(GenerationService $generation, MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.figure', [
            'config' => ConfigController::payload($materials, $converters),
            'generator' => $generation->enabled(),
            'guestLimit' => (int) config('ai.daily_limits.generate_guest'),
            // the page explains the limits of accounts; the admin's own (none) is not what it is about
            'userLimit' => max((int) config('ai.daily_limits.generate_user'), auth()->user()?->isAdmin() ? 0 : $generation->limitFor(auth()->user())),
        ]);
    }

    /**
     * A technical part from up to three photos and a sentence (docs/AV.md, round 2): the page of the bust in the shape of the AI designer.
     * It says it is unavailable while the designer is off (the owner's switch, OpenSCAD, the model).
     */
    public function part(MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.part', [
            'config' => ConfigController::payload($materials, $converters),
            'available' => IntakeDesign::paramEnabled(),
            'freeGuest' => IntakeDesign::settings()['free_guest'],
        ]);
    }

    /**
     * The giant statue (docs/AW.md): a figure from a photo, a model file or an earlier design, up to three metres, cut into numbered pieces.
     * The photo way needs the generator; the file and the earlier designs do not.
     */
    public function giant(GenerationService $generation, MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.giant', [
            'config' => ConfigController::payload($materials, $converters),
            'generator' => $generation->enabled(),
        ]);
    }

    /** The trophy (docs/AX.md): a figure on a base with a name, alone or as a series with names; the photo way needs the generator, the ready-made figures and the model file do not. */
    public function trophy(GenerationService $generation, MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.trophy', [
            'config' => ConfigController::payload($materials, $converters),
            'generator' => $generation->enabled(),
            'tiles' => \App\Domain\Tools\TrophyGallery::tiles(),
        ]);
    }

    /** A pet figurine from a photo: the figure tool again, with the looks and the bases of an animal. */
    public function pet(GenerationService $generation, MaterialCatalog $materials, ConverterChain $converters): View
    {
        return view('tools.pet', [
            'config' => ConfigController::payload($materials, $converters),
            'generator' => $generation->enabled(),
            // the cartoon figurine needs a generator that can redraw the photo first
            'styles' => array_values(array_filter(GenerationController::PET_STYLES, fn ($style) => $style !== 'cartoon' || app(ModelGenerator::class) instanceof ImageRestyler)),
            // the plinth with the name is the base the page opens with, so it is the first one shown (15 Nov 2026)
            'bases' => ['plaque', 'oval', 'round', 'none'],
            'guestLimit' => (int) config('ai.daily_limits.generate_guest'),
            'userLimit' => max((int) config('ai.daily_limits.generate_user'), auth()->user()?->isAdmin() ? 0 : $generation->limitFor(auth()->user())),
        ]);
    }
}
