<?php

namespace App\Http\Controllers;

use App\Domain\Calculation\MaterialCatalog;
use App\Domain\Farm\FarmGate;
use App\Domain\Farm\OrderService;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapData;
use App\Domain\Tools\MapVillage;
use App\Engines\Converter\ConverterChain;
use App\Http\Controllers\Api\ConfigController;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The 3D map of a city or a landscape: a place, its area from above, the settings, the colours, the model made in the queue. */
class MapToolController extends Controller
{
    public function show(Request $request, MapBuilder $maps, MaterialCatalog $materials, ConverterChain $converters): View
    {
        $from = $request->query('from');

        return view('tools.map', [
            'available' => $maps->available(),
            'fields' => MapBuilder::FIELDS,
            // maps of tiles switched off (config maps.compositions): the extent is the one window, nothing to choose; the admins
            // and the salespeople keep the choice (the owner, 11 Dec 2026: "pro admina zapneme dlaždice"), as the API lets them build
            'choices' => MapVillage::offeredTo($request->user()) ? MapBuilder::CHOICES : ['area' => ['window']] + MapBuilder::CHOICES, 'compositions' => MapVillage::offeredTo($request->user()), 'sides' => MapBuilder::SIDES, 'flags' => MapBuilder::FLAGS, 'flagsOn' => MapBuilder::FLAGS_ON,
            // the admin's own ways of cutting a village: a scale, every house, the tiles picked by a click (Roman, 26 Dec 2026)
            'tileAdmin' => (bool) $request->user()?->isAdmin(),
            'parts' => MapBuilder::PARTS, 'colors' => MapBuilder::COLORS, 'design' => MapBuilder::DESIGN, 'daily' => MapBuilder::DAILY,
            'attribution' => MapData::ATTRIBUTION,
            'from' => is_string($from) && preg_match('/^[0-9a-f-]{36}$/', $from) ? $from : null,
            'config' => ConfigController::payload($materials, $converters, true),
            // the farm's largest plate: a map of 250 or 350 mm (and a tile of that size) is printed there, so the page must not
            // say "does not fit" by the small machine's plate alone
            'bigBed' => FarmGate::offered($request->user()) ? app(OrderService::class)->largestBed()?->toArray() : null,
        ]);
    }
}
