<?php

namespace Tests\Feature;

use App\Domain\Farm\GcodeSlot;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\Wallet;
use App\Domain\Tools\ParametricGenerator;
use App\Engines\Mesh\StlFile;
use App\Engines\Mesh\StlTopology;
use App\Mail\FarmAdminAlert;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * Two to four filaments in one plate (docs/AL.md §10): an order by parts whose parts print together, a filament per
 * spool, the machine changing spools as it goes. One 3MF with an object per part, one G-code with T0…T<n-1>, the copy
 * for the printer mapping every T<n> to its slot and naming them in the header; by parts on separate plates when the
 * machine is run by hand, has fewer slots, or the parts do not fit together.
 */
class FarmOnePlateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private FarmPrinter $s1;

    private FarmPrinterSlot $white;

    private FarmPrinterSlot $red;

    private array $auth;

    private FarmAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['farm.settings.admin_email' => 'farm@example.com']);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        // the S1 run by an agent (a changer): white in slot 3, red in slot 1
        [$this->agent, $token] = FarmAgent::issue('test agent');
        $this->auth = ['Authorization' => 'Bearer '.$token];
        $this->s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $this->s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $this->agent->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $this->white = $this->s1->slots()->whereNotNull('farm_color_id')->firstOrFail();
        $redColor = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $this->white->farm_color_id)->firstOrFail();
        $redColor->update(['hex' => '#C01818', 'enabled' => true]);
        $this->red = $this->s1->slots()->whereNull('farm_color_id')->orderBy('slot')->firstOrFail();
        $this->red->update(['farm_color_id' => $redColor->id, 'remaining_g' => 800, 'enabled' => true]);
    }

    /**
     * A design of two parts in the same layers, as a tool that keeps part files makes it (a model out of G-code): a
     * 20 mm plate with a 6 mm bar set into it, the bar in another colour.
     */
    private function design(float $size = 20.0): ModelFile
    {
        $path = sys_get_temp_dir().'/mp_plate_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, $size);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'inlay.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $dir = dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path)).'/parts';
        mkdir($dir, 0777, true);
        MeshFixtures::cubeStl($dir.'/color_1.stl', $size);
        MeshFixtures::cubeStl($dir.'/color_2.stl', $size * 0.3);
        $file->forceFill(['origin' => 'tool', 'origin_ref' => 'gcode', 'tool_params' => [
            'parts' => ['color_1', 'color_2'], 'multi_material' => true,
            'part_colors' => ['color_1' => ['hex' => '#f4f4f0'], 'color_2' => ['hex' => '#c01818']],
            // the design asks for an ironed top (a medal's plaque); a key no design may set is dropped
            'process' => ['ironing_type' => 'topmost', 'wall_loops' => '9'],
        ]])->save();

        return $file;
    }

    private function order(ModelFile $file, array $extra = []): FarmOrder
    {
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid, 'color' => $this->white->farm_color_id, 'by_parts' => 1] + $extra)->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    private function credit(int $amount): void
    {
        $this->actingAs($this->user)->post('/account/credit', ['amount' => $amount])->assertRedirect();
        $payment = Payment::latest('id')->firstOrFail();
        $this->postJson('/webhooks/payments/fake', ['ref' => $payment->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $this->user->refresh();
    }

    private function sync(string $state = 'idle', ?array $job = null)
    {
        return $this->postJson('/api/agent/sync', ['version' => 'test', 'printers' => [['key' => 'kobra-s1-01', 'state' => $state, 'telemetry' => ['extruder' => 215.2], 'job' => $job]]], $this->auth);
    }

    public function test_two_parts_from_two_spools_of_an_agents_machine_print_on_one_plate(): void
    {
        $file = $this->design();
        $order = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id]]);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertTrue($order->isByParts());
        $this->assertTrue($order->onePlate(), 'the parts fit, the machine changes spools: one plate');
        $this->assertSame(1, $order->plates);
        $this->assertSame(['color_1', 'color_2'], array_column($order->partPlates(), 'part'));
        $this->assertSame([1, 2], array_column($order->partPlates(), 'extruder'));
        $this->assertSame([$this->white->id, $this->red->id], array_column($order->partPlates(), 'slot_id'));
        $this->assertSame([0 => $this->white->slot, 1 => $this->red->slot], $order->filamentSlots());
        $this->assertTrue($order->slice_params['one_plate']);
        $this->assertCount(2, $order->slice_params['filaments']);
        $this->assertCount(2, $order->slice_result['filament_grams']);
        $this->assertGreaterThan(0, $order->slice_result['changes']);
        $this->assertSame('1', $order->slice_params['overrides']['process']['enable_prime_tower'], 'the prime tower is on for this plate');
        // the design's own process hint reached the slice (and so the minutes and the price), the foreign key did not
        $this->assertSame('topmost', $order->slice_params['overrides']['process']['ironing_type']);
        $this->assertArrayNotHasKey('wall_loops', $order->slice_params['overrides']['process']);
        // … and the 3MF tells the slicer to iron the first part alone: the inlay's own object switches ironing off
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('farm')->path($order->dir().'/plate.3mf'));
        $config = (string) $zip->getFromName('Metadata/model_settings.config');
        $zip->close();
        $this->assertStringContainsString('<object id="1"><metadata key="name" value="color_1"/><metadata key="extruder" value="1"/></object>', $config);
        $this->assertStringContainsString('<object id="2"><metadata key="name" value="color_2"/><metadata key="extruder" value="2"/><metadata key="ironing_type" value="no ironing"/></object>', $config);
        // the tower has a band of its own behind the parts and every filament its spool's colour (Orca 2.4 falls over without)
        $tower = $order->slice_params['tower'];
        $this->assertEquals([0, 0], $tower['shift'], 'small parts stay centred');
        $this->assertSame(215.0, (float) $tower['y'], 'behind the parts, at the far edge (the cameras look from the front): the bed less the margin, the depth (20 mm at least), the brim twice and the reserve (Orca 2.5)');
        $this->assertSame([(string) $tower['x']], $order->slice_params['overrides']['process']['wipe_tower_x']);
        $this->assertSame([(string) $tower['y']], $order->slice_params['overrides']['process']['wipe_tower_y']);
        $this->assertSame([$this->white->color->hex, '#C01818'], array_column($order->slice_params['filaments'], 'colour'));
        $this->assertEqualsWithDelta(array_sum($order->slice_result['filament_grams']), $order->est_grams, 0.2, 'the grams of the plate are those of its filaments, purge included');
        $this->assertGreaterThan(0, $order->price['changes']);
        $disk = Storage::disk('farm');
        $this->assertTrue($disk->exists($order->dir().'/plate.3mf'));
        $this->assertTrue($disk->exists($order->dir().'/plate-part-1.stl'));
        $this->assertTrue($disk->exists($order->dir().'/plate-part-2.stl'));
        $this->assertSame($order->dir().'/print.gcode', $order->gcode_path);
        $this->assertSame($order->absoluteGcodePath(1), $order->absoluteGcodePath(2), 'one file for every part');
        // the project: an object per part, the second on the second filament
        $zip = new \ZipArchive;
        $zip->open($disk->path($order->dir().'/plate.3mf'));
        $config = (string) $zip->getFromName('Metadata/model_settings.config');
        $this->assertSame(2, substr_count((string) $zip->getFromName('3D/3dmodel.model'), '<object id='));
        $zip->close();
        $this->assertStringContainsString('value="color_1"/><metadata key="extruder" value="1"/>', $config);
        $this->assertStringContainsString('value="color_2"/><metadata key="extruder" value="2"/>', $config);
        // the parts kept their places against each other: the small bar inside the plate's footprint, both standing on the plate
        [$lo1, $hi1] = StlFile::bounds($disk->path($order->dir().'/plate-part-1.stl'));
        [$lo2, $hi2] = StlFile::bounds($disk->path($order->dir().'/plate-part-2.stl'));
        $this->assertEqualsWithDelta(0.0, $lo1[2], 0.001);
        $this->assertEqualsWithDelta(0.0, $lo2[2], 0.001);
        $this->assertEqualsWithDelta([125.0, 125.0], [($lo1[0] + $hi1[0]) / 2, ($lo1[1] + $hi1[1]) / 2], 0.01, 'the plate in the middle of the bed');
        $this->assertSame([$lo1[0], $lo1[1]], [$lo2[0], $lo2[1]], 'the bar where the design put it (both from the origin)');

        // the order page: one plate, the number of changes, every part on plate 1
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertTrue($state['one_plate']);
        $this->assertSame($order->slice_result['changes'], $state['filament_changes']);
        $this->assertSame([1, 1], array_column($state['parts'], 'plate'));
        $this->assertSame([$this->white->id, $this->red->id], array_column($state['parts'], 'slot_id'));
        // the preview: every part from its own STL, in the plate's coordinates (the page keeps them where they are)
        foreach ($order->partPlates() as $i => $plate) {
            $file = $this->actingAs($this->user)->get($state['parts'][$i]['model_url'])->assertOk();
            $this->assertSame(file_get_contents($disk->path($plate['stl_path'])), $file->streamedContent() ?: $file->getContent());
        }

        // the operator's copy maps the filaments to the slots and names them up front
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get(route('admin.farm.orders.show', $order))->assertOk()->assertSee('data-together="1"', false)->assertSee('data-parts=', false);
        $copy = (string) file_get_contents($this->actingAs($admin)->get("/admin/farm/orders/{$order->token}/print.gcode")->assertOk()->baseResponse->getFile()->getPathname());
        // the map is the first line, before the slicer's header block (the S1 firmware refused it inside: 10116, F26-000144, 8 Nov 2026)
        $this->assertStringStartsWith(GcodeSlot::FILAMENTS_LINE." T0={$this->white->slot} T1={$this->red->slot}\n; HEADER_BLOCK_START\n", $copy);
        $this->assertStringContainsString("\nT{$this->white->slot} ; matplace slot for filament 0\n", $copy);
        $this->assertStringContainsString("\nT{$this->red->slot} ; matplace slot for filament 1\n", $copy);
        $this->assertStringContainsString('; filament used [g] = ', $copy);
        $this->assertStringContainsString('; filament_type = PLA;PLA', $copy);
        $page = $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}")->assertOk();
        $page->assertSee('data-one-plate', false)->assertSee('T0')->assertSee('T1');

        // paid: the machine gets one job whose start names the slot of every filament, and the file it downloads says the same
        $this->credit(5000);
        $main = collect($state['colors'])->first(fn ($c) => $c['slot'] === $this->white->id);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $main['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $main['total'], 'part_slots' => ['color_2' => $this->red->id]])
            ->assertOk()->assertJsonPath('status', 'queued');
        $order->refresh();
        $this->assertTrue($order->onePlate(), 'the same spools: no new slice');
        $this->s1->refresh()->update(['bed_clear' => true]);
        $cmd = $this->sync()->assertOk()->json('commands.0');
        $this->assertSame('start', $cmd['type']);
        $this->assertSame($this->white->slot, $cmd['payload']['slot']);
        $this->assertSame([0 => $this->white->slot, 1 => $this->red->slot], $cmd['payload']['filaments']);
        $agentCopy = (string) file_get_contents($this->getJson($cmd['payload']['gcode_url'], $this->auth)->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString(GcodeSlot::FILAMENTS_LINE." T0={$this->white->slot} T1={$this->red->slot}", $agentCopy);
        // the operator hears which spools the print takes
        $this->sync('printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 2]);
        Mail::assertQueued(FarmAdminAlert::class, fn (FarmAdminAlert $m) => $m->kind === 'printing' && str_contains(implode(' ', $m->lines), $order->spoolText()) && str_contains($order->spoolText(), $this->red->code()));
        // done: one plate, the order is finished at once
        $this->sync('idle', ['id' => $cmd['job_id'], 'status' => 'done', 'progress' => 100, 'print_duration' => 3300, 'filament_used' => 4000]);
        $this->assertSame(FarmOrder::STATUS_DONE, $order->refresh()->status);
    }

    public function test_the_parts_print_one_plate_each_when_the_machine_cannot_change_spools_and_several_copies_share_the_plate(): void
    {
        $file = $this->design();
        // several copies share the plate: every part an object placed twice in the project, the pieces side by side (docs/AL.md §10.13)
        $copies = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id], 'copies' => 2]);
        $this->assertTrue($copies->onePlate(), json_encode($copies->timings));
        $this->assertSame([1, 2, null], [$copies->plates, $copies->plate_copies, $copies->rest_copies]);
        $this->assertSame([2, 2], array_column($copies->partPlates(), 'copies'));
        $this->assertSame([2, 1], $copies->slice_params['copies_grid']['grid']);
        $this->assertSame(2, $copies->timings['one_plate_instances']);
        $this->assertFileExists($copies->absoluteGcodePath(1));
        $this->assertSame($copies->absoluteGcodePath(1), $copies->absoluteGcodePath(2), 'one file for the plate');
        // a machine run by hand: the operator feeds one spool at a time
        $this->s1->update(['mode' => FarmPrinter::MODE_MANUAL]);
        $manual = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id]]);
        $this->assertFalse($manual->onePlate());
        $this->assertSame(2, $manual->plates);
        $this->assertSame([$this->white->id, $this->red->id], array_column($manual->partPlates(), 'slot_id'));
        $this->assertArrayNotHasKey('one_plate', (array) $manual->slice_params);
        $this->s1->update(['mode' => FarmPrinter::MODE_AGENT]);
        // both parts from the main spool: nothing to change – one plate each, as a by-parts order always was
        $same = $this->order($file, ['part_color' => []]);
        $this->assertFalse($same->onePlate());
        $this->assertSame(2, $same->plates);
    }

    public function test_choosing_other_spools_for_the_parts_at_payment_slices_the_plate_again(): void
    {
        $file = $this->design();
        $order = $this->order($file, ['part_color' => []]);   // both parts on the white spool: two plates
        $this->assertSame(2, $order->plates);
        $this->credit(5000);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $main = collect($state['colors'])->first(fn ($c) => $c['slot'] === $this->white->id);
        $this->assertContains($this->red->id, array_column($main['second'], 'slot'), 'the red spool of the same machine is offered for the parts');
        // the red spool for the bar at payment: sliced again as one plate of two filaments (the price stays as quoted)
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $main['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $main['total'], 'part_slots' => ['color_2' => $this->red->id]])
            ->assertOk();
        $order->refresh();
        $this->assertTrue($order->onePlate());
        $this->assertSame(1, $order->plates);
        $this->assertSame([$this->white->id, $this->red->id], array_column($order->partPlates(), 'slot_id'));
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status);
        $this->assertSame((float) $main['total'], (float) $order->price_total, 'the customer pays what the page said');
    }

    /**
     * A design that says `one_plate_required` (a medal with its motif flush in the first layers) never falls back to
     * parts on separate plates: by parts from the start, only the spools of machines with a changer, one piece, and
     * when that cannot be, the order stops with a reason instead of printing a loose motif (docs/AL.md §10.8).
     */
    /** A design of as many colours as asked for, from spools of the machine. */
    private function designOf(int $colours, bool $onePlate = true): ModelFile
    {
        $file = $this->design();
        $dir = dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path)).'/parts';
        $hexes = ['#f4f4f0', '#c01818', '#1830c0', '#18a018', '#e0d000', '#101010'];
        $parts = [];
        foreach (range(1, $colours) as $i) {
            MeshFixtures::cubeStl($dir.'/color_'.$i.'.stl', 20.0 - $i);
            $parts['color_'.$i] = ['hex' => $hexes[$i - 1]];
        }
        $file->forceFill(['tool_params' => ['parts' => array_keys($parts), 'part_colors' => $parts, 'one_plate_required' => $onePlate] + $file->tool_params])->save();

        return $file;
    }

    /**
     * The spools of the machine in the design's colours, the design's first colour first: the S1's four positions take
     * the first four colours (white among them); a fifth colour goes to the second S1 next to a white of its own, run by
     * hand, so the first S1 stays the machine that prints (a print takes as many colours as the machine has positions,
     * docs/AL.md §19). Returns the colours in the design's order.
     *
     * @return list<FarmColor>
     */
    private function loadColours(ModelFile $file): array
    {
        $this->s1->slots()->where('id', '!=', $this->white->id)->update(['farm_color_id' => null, 'remaining_g' => 0, 'enabled' => false]);
        $free = $this->s1->slots()->where('id', '!=', $this->white->id)->orderBy('slot')->get()->all();
        $other = null;
        $colours = [];
        foreach (array_values($file->tool_params['part_colors']) as $i => $part) {
            $color = $i === 0 ? FarmColor::find($this->white->farm_color_id) : FarmColor::where('id', '!=', $this->white->farm_color_id)->whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->orderBy('id')->skip($i)->firstOrFail();
            $color->update(['hex' => $part['hex'], 'enabled' => true]);
            $colours[] = $color;
            if ($i === 0) {
                continue;
            }
            if (isset($free[$i - 1])) {
                $free[$i - 1]->update(['farm_color_id' => $color->id, 'remaining_g' => 800, 'enabled' => true]);

                continue;
            }
            if (! $other) {
                $other = FarmPrinter::where('key', 'kobra-s1-02')->firstOrFail();
                $other->update(['mode' => FarmPrinter::MODE_MANUAL, 'farm_agent_id' => null, 'enabled' => true]);
                $other->slots()->orderBy('slot')->firstOrFail()->update(['farm_color_id' => $this->white->farm_color_id, 'remaining_g' => 800, 'enabled' => true]);
            }
            $other->slots()->orderBy('slot')->skip($i - count($free))->firstOrFail()->update(['farm_color_id' => $color->id, 'remaining_g' => 800, 'enabled' => true]);
        }

        return $colours;
    }

    public function test_the_calculator_leaves_the_parts_of_a_tools_design_to_the_servers_rule(): void
    {
        $file = $this->designOf(3);
        $this->loadColours($file);
        $start = fn (array $with) => FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid] + $with)->assertCreated()->json('url')))->firstOrFail();
        $picked = fn (FarmOrder $o) => array_map(fn ($p) => strtolower((string) FarmColor::find($p['color_id'])?->hex), $o->partPlates());

        // what the calculator sends now: nothing. By parts, a spool of the machine per colour of the design
        $order = $start([]);
        $this->assertTrue($order->isByParts(), 'the wish of a painted file is not sent for a design');
        $this->assertSame(['#f4f4f0', '#c01818', '#1830c0'], $picked($order));

        // an old link or a tab open since before the fix says colors=one: it does not switch the parts off
        $old = $start(['colors' => 'one']);
        $this->assertTrue($old->isByParts());
        $this->assertSame(['#f4f4f0', '#c01818', '#1830c0'], $picked($old));
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$old->token}/status")->assertOk()->json();
        $this->assertTrue($state['one_plate_required']);
        $this->assertNull($state['colors_over']);
        $this->assertCount(3, $state['parts']);

        // the customer's own word still counts
        $this->assertFalse($start(['by_parts' => 0])->isByParts());
        $this->assertFalse($start(['by_parts' => 0, 'colors' => 'painted'])->isByParts());
    }

    public function test_a_design_of_more_colours_than_a_print_takes_opens_and_says_so_with_the_way_back(): void
    {
        $file = $this->designOf(5);
        $colours = $this->loadColours($file);
        $this->assertCount(4, $this->s1->slots()->whereNotNull('farm_color_id')->get(), 'the S1 has four positions; the fifth colour sits in the second S1 next to white');
        $this->assertSame(4, $this->s1->colorLimit());

        // the order opens (the refusal would leave the customer on the calculation without a way to one colour)
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $this->assertSame($this->s1->id, $order->farm_printer_id, 'the machine holding most of the colours');
        $this->assertLessThanOrEqual($this->s1->colorLimit(), count(array_unique(array_column($order->partPlates(), 'color_id'))));

        // the page says why at once, with the machine's number and the link to the design
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame(__('farm.refuse.too_many_colors', ['n' => $this->s1->colorLimit()]), $state['colors_over']['text']);
        $this->assertSame(__('farm.order.colors_fix'), $state['colors_over']['link']);
        $this->assertSame(route('tools.'.$file->origin_ref, ['from' => $file->uuid]), $state['colors_over']['url']);
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()->assertSee('id="farm-colors-over"', false);

        // one piece in one colour is one tick away, and then there is nothing to say
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => $order->quality, 'strength' => $order->strength, 'by_parts' => false])->assertOk();
        $one = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertFalse($one['by_parts']);
        $this->assertNull($one['colors_over']);
        $this->assertSame(5, $one['part_count'], 'the box to tick it back stays');

        // five colours the customer names himself (all loaded, the fifth in the other S1) are still refused with the same sentence
        $ids = array_map(fn (FarmColor $c) => $c->id, $colours);
        $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid, 'color' => $ids[0], 'by_parts' => 1, 'part_color' => array_combine(['color_1', 'color_2', 'color_3', 'color_4', 'color_5'], $ids)])
            ->assertStatus(422)->assertJsonPath('error', 'too_many_colors')->assertJsonPath('message', __('farm.refuse.too_many_colors', ['n' => 4]));
    }

    public function test_a_design_of_four_colours_says_nothing(): void
    {
        $file = $this->designOf(4);
        $this->loadColours($file);
        $order = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid])->assertCreated()->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $this->assertCount(4, array_unique(array_column($order->partPlates(), 'color_id')));
        $this->assertNull($this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json('colors_over'));
    }

    public function test_a_design_that_must_print_on_one_plate_stops_with_a_reason_instead_of_falling_back(): void
    {
        $file = $this->design();
        $file->forceFill(['tool_params' => ['one_plate_required' => true] + $file->tool_params])->save();
        $this->assertTrue($file->onePlateRequired());
        // the parts of a generator's design are listed by the flag alone (the raised medal is no assembled design)
        $medal = new ModelFile(['origin' => 'tool', 'origin_ref' => 'medallion', 'tool_params' => ['parts' => ['body', 'color_1', 'color_2'], 'one_plate_required' => true]]);
        $this->assertSame(['body', 'color_1', 'color_2'], OrderService::designParts($medal));
        $medal->tool_params = ['parts' => ['body', 'color_1']];
        $this->assertSame([], OrderService::designParts($medal), 'without the flag a medal prints as one piece (its raised motif by height)');

        // by parts from the start, without any colour named: the order reaches the one-plate slice
        $plain = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid, 'color' => $this->white->farm_color_id])->assertCreated()->json('url')))->firstOrFail();
        $this->assertTrue($plain->isByParts());

        // a second machine run by hand holds the same white: not offered for this design, offered for any other
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->firstOrFail();
        $max->slots()->where('slot', 0)->firstOrFail()->update(['farm_color_id' => $this->white->farm_color_id, 'remaining_g' => 900, 'enabled' => true]);
        $order = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id]]);
        $this->assertTrue($order->onePlate(), 'two spools of the agent\'s machine: one plate');
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertTrue($state['one_plate_required']);
        $white = collect($state['colors'])->first(fn ($c) => $c['slot'] === $this->white->id);
        $this->assertArrayNotHasKey('codes', $white, 'the customer gets no spool codes (docs/AL.md §20)');
        // the admin reads where the spools of a colour sit
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $places = fn (FarmOrder $o) => collect($this->actingAs($admin)->getJson("/farm/orders/{$o->token}/status")->assertOk()->json('colors'))->first(fn ($c) => $c['slot'] === $this->white->id)['codes'];
        $this->assertSame([$this->white->placeLabel()], $places($order), 'the Max (manual) is not among the spools of this colour');
        $this->assertNotContains($max->slots()->where('slot', 0)->value('id'), array_column($white['second'], 'slot'));
        $other = $this->order($this->design(), ['part_color' => ['color_2' => $this->red->farm_color_id]]);
        $this->assertContains($max->slots()->where('slot', 0)->firstOrFail()->placeLabel(), $places($other), 'an ordinary design may go to the Max');
        $this->assertContains('Kobra 3 Max #1 · ACE 1', $places($other));

        // two copies: side by side on the same plate (docs/AL.md §10.13), no longer a reason to stop
        $two = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id], 'copies' => 2]);
        $this->assertSame(FarmOrder::STATUS_SLICED, $two->status, (string) $two->error.' '.json_encode($two->timings));
        $this->assertTrue($two->onePlate());
        $this->assertSame([1, 2], [$two->plates, $two->plate_copies]);
        $this->assertNotNull($two->gcode_path);
        $this->assertStringContainsString('jedné vrstvě', __('farm.error.one_plate_needed'));
        foreach (['farm.error.one_plate_needed', 'farm.refuse.one_plate_needed', 'farm.order.one_plate_required', 'farm.admin.mail.reason.one_plate_needed'] as $key) {
            $this->assertStringNotContainsString('jeden kus', __($key), $key);
            $this->assertStringNotContainsString('jednom kuse', __($key), $key);
            $this->assertStringNotContainsString('víc kusů', __($key), $key);
        }

        // a machine run by hand: stopped as well, with the reason for the operator
        $this->s1->update(['mode' => FarmPrinter::MODE_MANUAL]);
        $manual = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id]]);
        $this->assertSame([FarmOrder::STATUS_FAILED, 'one_plate_needed', 'manual'], [$manual->status, $manual->error, $manual->error_detail]);
        $this->s1->update(['mode' => FarmPrinter::MODE_AGENT]);

        // paid after the machine went to manual operation: refused before any money moves, with the same reason
        $this->credit(5000);
        $main = collect($state['colors'])->first(fn ($c) => $c['slot'] === $this->white->id);
        $this->s1->update(['mode' => FarmPrinter::MODE_MANUAL]);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $main['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $main['total'], 'part_slots' => ['color_2' => $this->red->id]])
            ->assertStatus(422)->assertJsonPath('error', 'one_plate_needed');
        $this->assertSame(5000.0, app(Wallet::class)->balance($this->user)->amount);
        $this->s1->update(['mode' => FarmPrinter::MODE_AGENT, 'last_seen_at' => now()]);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $main['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $main['total'], 'part_slots' => ['color_2' => $this->red->id]])
            ->assertOk()->assertJsonPath('status', 'queued');
    }

    /**
     * A flat plate with flush colours prints face down, one plate on a machine with a changer (docs/P.md §11). A design saved
     * before that has no `one_plate_required`, but its parts are built anew from its parameters and by parts its colours
     * would come out loose: the same rule holds, read from its kind and `flush`.
     */
    public function test_a_flush_plate_saved_before_it_printed_face_down_goes_on_one_plate_or_not_at_all(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('The model generator needs Python with manifold3d.');
        }
        $saved = fn (array $more, string $kind = 'charm') => new ModelFile(['origin' => 'tool', 'origin_ref' => $kind, 'tool_params' => $more]);
        $this->assertTrue($saved(['flush' => true, 'multi_material' => true])->onePlateRequired());
        $this->assertTrue($saved(['flush' => true, 'multi_material' => true], 'coaster')->onePlateRequired());
        $this->assertFalse($saved(['flush' => true, 'multi_material' => false])->onePlateRequired(), 'all in one filament: nothing to change');
        $this->assertFalse($saved(['flush' => false, 'multi_material' => true])->onePlateRequired(), 'raised colours and a rim: as before');
        $this->assertFalse($saved(['flush' => true, 'multi_material' => true], 'straw')->onePlateRequired(), 'a straw topper stays face up');
        $this->assertFalse((new ModelFile(['origin' => 'upload', 'origin_ref' => 'charm', 'tool_params' => ['flush' => true]]))->onePlateRequired());

        $file = $this->design();
        $file->forceFill(['origin_ref' => 'charm', 'tool_params' => [
            'line1' => 'Ela', 'lines' => ['Ela'], 'body' => 'rect', 'width' => 50, 'thickness' => 3, 'frame' => 1.5, 'flush' => true, 'multi_material' => true, 'parts' => ['body', 'color_1'],
            'part_colors' => ['body' => ['hex' => '#f4f4f0'], 'color_1' => ['hex' => '#c01818']],
        ]])->save();
        $this->assertTrue($file->onePlateRequired());
        $this->assertSame(['body', 'color_1'], OrderService::designParts($file));

        // two copies go on one plate together (docs/AL.md §10.13); a machine run by hand is refused with the reason
        $two = $this->order($file, ['part_color' => ['color_1' => $this->red->farm_color_id], 'copies' => 2]);
        $this->assertSame([FarmOrder::STATUS_SLICED, true, 2], [$two->status, $two->onePlate(), $two->plate_copies], (string) $two->error.' '.json_encode($two->timings));
        $this->s1->update(['mode' => FarmPrinter::MODE_MANUAL]);
        $manual = $this->order($file, ['part_color' => ['color_1' => $this->red->farm_color_id]]);
        $this->assertSame([FarmOrder::STATUS_FAILED, 'one_plate_needed', 'manual'], [$manual->status, $manual->error, $manual->error_detail]);
        $this->s1->update(['mode' => FarmPrinter::MODE_AGENT]);

        // on the machine with a changer it goes on one plate, its parts where the plate has them: the colour on the bed
        $order = $this->order($file, ['part_color' => ['color_1' => $this->red->farm_color_id]]);
        $this->assertTrue($order->onePlate());
        $disk = Storage::disk('farm');
        [$bodyLo, $bodyHi] = StlFile::bounds($disk->path($order->dir().'/plate-part-1.stl'));
        [$colorLo, $colorHi] = StlFile::bounds($disk->path($order->dir().'/plate-part-2.stl'));
        $this->assertEqualsWithDelta(0.0, $colorLo[2], 0.001);
        $this->assertEqualsWithDelta(0.6, $colorHi[2], 0.001);
        $this->assertEqualsWithDelta(3.0, $bodyHi[2] - $bodyLo[2], 0.001);
        $this->assertGreaterThan($bodyLo[0], $colorLo[0], 'the letters inside the plate, not each in its corner');
    }

    /**
     * A motif sitting in a pocket of the body shares its walls with it: glued into one mesh the two look non-manifold
     * (the medal of 19 Oct 2026 on production: 1 371 bad edges, "3 862 bodies", the order failed as not watertight),
     * although each part is closed. Every part is checked on its own; the plate as a whole is only measured.
     */
    public function test_parts_that_share_walls_are_checked_one_by_one_and_keep_their_places(): void
    {
        $path = sys_get_temp_dir().'/mp_pocket_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'medal.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $dir = dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path)).'/parts';
        mkdir($dir, 0777, true);
        // the body: two blocks with a 6 mm gap between them; the motif: the block that fills the gap, its walls on theirs
        StlFile::writeBox($dir.'/left.stl', 7, 20, 3);
        StlFile::writeBox($dir.'/right-at-origin.stl', 7, 20, 3);
        StlFile::translate($dir.'/right-at-origin.stl', $dir.'/right.stl', [13.0, 0.0, 0.0]);
        StlFile::concat([$dir.'/left.stl', $dir.'/right.stl'], $dir.'/body.stl');
        StlFile::writeBox($dir.'/motif-at-origin.stl', 6, 20, 3);
        StlFile::translate($dir.'/motif-at-origin.stl', $dir.'/color_1.stl', [7.0, 0.0, 0.0]);
        StlFile::concat([$dir.'/body.stl', $dir.'/color_1.stl'], $dir.'/glued.stl');
        $this->assertTrue(StlTopology::check($dir.'/body.stl')['watertight']);
        $this->assertTrue(StlTopology::check($dir.'/color_1.stl')['watertight']);
        $this->assertFalse(StlTopology::check($dir.'/glued.stl')['watertight'], 'glued together the shared walls are non-manifold');
        $file->forceFill(['origin' => 'tool', 'origin_ref' => 'gcode', 'tool_params' => [
            'parts' => ['body', 'color_1'], 'multi_material' => true, 'one_plate_required' => true,
            'part_colors' => ['body' => ['hex' => '#f4f4f0'], 'color_1' => ['hex' => '#c01818']],
        ]])->save();

        $order = $this->order($file, ['part_color' => ['color_1' => $this->red->farm_color_id]]);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, 'checked part by part, the plate is sliced');
        $this->assertTrue($order->onePlate());
        $this->assertTrue($order->check['ok']);
        $this->assertTrue($order->check['mesh']['watertight']);
        $this->assertSame(2, $order->check['mesh']['shells'], 'one shell counted per part');
        $this->assertSame(['x' => 20.0, 'y' => 20.0, 'z' => 3.0], array_map(fn ($v) => round((float) $v, 2), $order->check['mesh']['bbox']));
        $this->assertSame(2, $order->orientation['parts']);
        // the parts kept their places against each other after each was checked alone: the motif's left wall 7 mm in from the body's
        $disk = Storage::disk('farm');
        [$bodyLo] = StlFile::bounds($disk->path($order->dir().'/plate-part-1.stl'));
        [$motifLo, $motifHi] = StlFile::bounds($disk->path($order->dir().'/plate-part-2.stl'));
        $this->assertEqualsWithDelta(7.0, $motifLo[0] - $bodyLo[0], 0.001);
        $this->assertEqualsWithDelta(6.0, $motifHi[0] - $motifLo[0], 0.001);
        $this->assertEqualsWithDelta(0.0, $motifLo[2], 0.001);
        $this->assertFileExists($disk->path($order->dir().'/print.stl'));
        $this->assertTrue($disk->exists($order->dir().'/plate.3mf'));
    }

    public function test_the_parts_follow_the_first_colour_to_another_machine_and_a_foreign_spool_is_refused(): void
    {
        // a second machine run by an agent: blue in slot 0, the same red as the S1's in slot 1
        $other = FarmPrinter::where('key', 'kobra-s1-02')->firstOrFail();
        $other->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $this->agent->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'enabled' => true]);
        $blueColor = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->whereNotIn('id', [$this->white->farm_color_id, $this->red->farm_color_id])->firstOrFail();
        $blueColor->update(['hex' => '#2050B0', 'enabled' => true]);
        [$blue, $otherRed] = $other->slots()->orderBy('slot')->take(2)->get()->all();
        $blue->update(['farm_color_id' => $blueColor->id, 'remaining_g' => 800, 'enabled' => true]);
        $otherRed->update(['farm_color_id' => $this->red->farm_color_id, 'remaining_g' => 800, 'enabled' => true]);

        // ordered on the S1: the plate white, the bar red – one plate there
        $file = $this->design();
        $order = $this->order($file, ['part_color' => ['color_2' => $this->red->farm_color_id]]);
        $this->assertSame($this->s1->id, $order->farm_printer_id);
        $this->assertSame([$this->white->id, $this->red->id], array_column($order->partPlates(), 'slot_id'));

        // the customer moves the first colour to the other machine's blue and recalculates, the page naming no part spools
        // (the order page before 20 Oct 2026, order 198): the parts follow – the bar from that machine's red
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $entry = collect($state['colors'])->firstWhere('hex', '#2050B0');
        $this->assertSame($blue->id, $entry['slot']);
        // the page works by colours: every first colour lists the machines holding it with their other spools, so a part is
        // offered only what one machine holds together with the first colour and the other parts' colours
        $this->assertSame($blueColor->id, $entry['color_id']);
        $this->assertSame([$blue->id], array_column($entry['machines'], 'main'), 'blue sits in the second machine alone');
        $this->assertSame([[$otherRed->id, $this->red->farm_color_id]], array_map(fn ($m) => [$m['colors'][0]['slot'], $m['colors'][0]['color_id']], $entry['machines']));
        $white = collect($state['colors'])->firstWhere('slot', $this->white->id);
        $this->assertSame([$this->white->id], array_column($white['machines'], 'main'), 'white sits in the S1 alone');
        $this->assertSame([$this->red->farm_color_id], array_column($white['machines'][0]['colors'], 'color_id'));
        $this->assertSame([$this->white->farm_color_id, $this->red->farm_color_id], array_column($state['parts'], 'color_id'));
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'slot' => $blue->id])->assertOk();
        $order->refresh();
        $this->assertSame($other->id, $order->farm_printer_id);
        $this->assertSame([$blue->id, $otherRed->id], array_column($order->partPlates(), 'slot_id'), 'the same colour on the new machine, the first part on the first colour');
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertTrue($order->onePlate(), 'one plate on the new machine, not failed for spools of two machines');

        // the S1's red named for the bar while the first colour is the other machine's: refused up front, with its reason
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'slot' => $blue->id, 'part_slots' => ['color_2' => $this->red->id]])
            ->assertStatus(422)->assertJsonPath('error', 'one_machine');
        $this->credit(20000);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $main = collect($state['colors'])->firstWhere('slot', $blue->id);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/quote", ['slot' => $blue->id, 'delivery' => 'pickup', 'part_slots' => ['color_2' => $this->red->id]])
            ->assertStatus(422)->assertJsonPath('error', 'one_machine');
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $blue->id, 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $main['total'], 'part_slots' => ['color_2' => $this->red->id]])
            ->assertStatus(422)->assertJsonPath('error', 'one_machine');
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->refresh()->status);
        $this->assertSame([$blue->id, $otherRed->id], array_column($order->partPlates(), 'slot_id'), 'nothing of the refused payment stuck');

        // an order that already holds spools of two machines (order 198 as it stood): the job moves them to the first
        // colour's machine when it has their colours – and stops with a reason when it does not
        $foreign = array_map(fn ($p) => $p['part'] === 'color_2' ? ['slot_id' => $this->red->id, 'color_id' => $this->red->farm_color_id] + $p : $p, $order->partPlates());
        $order->forceFill(['part_plates' => $foreign])->save();
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard'])->assertOk();
        $order->refresh();
        $this->assertSame([$blue->id, $otherRed->id], array_column($order->partPlates(), 'slot_id'));
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertTrue($order->onePlate());
        $otherRed->update(['enabled' => false]);
        $order->forceFill(['part_plates' => $foreign])->save();
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard'])->assertOk();
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_FAILED, $order->status);
        $this->assertSame('parts_machine', $order->error);
        $this->assertStringContainsString(__('farm.error.parts_machine'), $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json('error_text'));
    }

    public function test_the_order_starts_on_the_machine_that_holds_every_colour_chosen(): void
    {
        // white in both machines, blue in the second alone, green nowhere
        $other = FarmPrinter::where('key', 'kobra-s1-02')->firstOrFail();
        $other->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $this->agent->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'enabled' => true]);
        [$blueColor, $greenColor] = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->whereNotIn('id', [$this->white->farm_color_id, $this->red->farm_color_id])->orderBy('id')->take(2)->get()->all();
        $blueColor->update(['hex' => '#2050B0', 'enabled' => true]);
        $greenColor->update(['hex' => '#30A040', 'enabled' => true]);
        [$otherWhite, $blue] = $other->slots()->orderBy('slot')->take(2)->get()->all();
        $otherWhite->update(['farm_color_id' => $this->white->farm_color_id, 'remaining_g' => 800, 'enabled' => true]);
        $blue->update(['farm_color_id' => $blueColor->id, 'remaining_g' => 800, 'enabled' => true]);

        // the customer picks white and blue; the farm picks the machine that has both
        $order = $this->order($this->design(), ['part_color' => ['color_2' => $blueColor->id]]);
        $this->assertSame($other->id, $order->farm_printer_id);
        $this->assertSame([$otherWhite->id, $blue->id], array_column($order->partPlates(), 'slot_id'));
        $this->assertTrue($order->onePlate());
        // a colour no machine holds together with white: that part prints in white, as it always did
        $same = $this->order($this->design(), ['part_color' => ['color_2' => $greenColor->id]]);
        $this->assertSame([$this->white->farm_color_id, $this->white->farm_color_id], array_column($same->partPlates(), 'color_id'));
    }
}
