<?php

namespace Tests\Feature;

use App\Domain\Farm\AgentService;
use App\Domain\Farm\Dispatcher;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\Wallet;
use App\Domain\Stats\Funnel;
use App\Domain\Tools\ModelCheck;
use App\Domain\Tools\ParametricGenerator;
use App\Engines\Mesh\StlFile;
use App\Engines\Repair\PythonTool;
use App\Jobs\MeasureCarry;
use App\Mail\FarmAdminAlert;
use App\Mail\FarmOrderStatus;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmCommand;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterMaterial;
use App\Models\FarmPrinterSlot;
use App\Models\FarmPrintJob;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\Support\StartsOrders;
use Tests\TestCase;

/** Rent a printer, end to end: upload → slice → credit → pay → queue → agent prints → done. Fake slicer, fake gateway, sync queue. */
class FarmOrderFlowTest extends TestCase
{
    use RefreshDatabase;
    use StartsOrders;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
    }

    private function upload(float $size = 20.0, ?callable $writer = null): string
    {
        $path = sys_get_temp_dir().'/mp_farm_'.uniqid().'.stl';
        $writer ? $writer($path) : MeshFixtures::cubeStl($path, $size);

        return $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'part.stl', null, null, true)])->assertCreated()->json('file.uuid');
    }

    private function order(float $size = 20.0, array $extra = []): FarmOrder
    {
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $this->upload($size)] + $extra)->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    private function credit(int $amount): void
    {
        $this->actingAs($this->user)->post('/account/credit', ['amount' => $amount])->assertRedirect();
        $payment = Payment::latest('id')->firstOrFail();
        $this->postJson('/webhooks/payments/fake', ['ref' => $payment->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        // the payment fixed the currency of the account; the test keeps signing in with this very object
        $this->user->refresh();
    }

    private function pay(FarmOrder $order, array $over = [])
    {
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        // the colour the page ticks first: the one the order was computed for (the list itself runs by hue)
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? collect($state['colors'])->firstWhere('sliced', true) ?? $state['colors'][0];

        return $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", $over + [
            'slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total'],
        ]);
    }

    /** "Print again" (docs/AL.md §15): the new order the button makes. */
    private function again(FarmOrder $order, ?User $who = null): FarmOrder
    {
        $r = $this->actingAs($who ?? $this->user)->postJson("/farm/orders/{$order->token}/repeat")->assertCreated();

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    private function agentPrinter(): array
    {
        [$agent, $token] = FarmAgent::issue('test agent');
        $printer = FarmPrinter::firstOrFail();
        $printer->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id]);

        return [$printer, ['Authorization' => 'Bearer '.$token]];
    }

    private function sync(array $headers, string $state = 'idle', ?array $job = null)
    {
        return $this->postJson('/api/agent/sync', ['version' => 'test', 'printers' => [['key' => 'kobra-s1-01', 'state' => $state, 'telemetry' => ['extruder' => 215.2, 'bed' => 55], 'job' => $job]]], $headers);
    }

    public function test_every_loaded_colour_of_every_kind_is_offered_and_the_chosen_kind_sets_the_price(): void
    {
        // the seeded printer: white PLA+ in slot 3; load a PETG colour into slot 1 too
        $printer = FarmPrinter::firstOrFail();
        $petg = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'PETG'))->firstOrFail();
        $printer->slots()->where('slot', 0)->update(['farm_color_id' => $petg->id, 'remaining_g' => 700, 'enabled' => true]);

        $order = $this->order();
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $kinds = array_column($state['colors'], 'kind');
        $this->assertCount(2, $state['colors']);
        $this->assertContains('PLA+', $kinds);
        $this->assertContains('PETG', $kinds);
        $petgOffer = collect($state['colors'])->firstWhere('kind', 'PETG');
        $plaOffer = collect($state['colors'])->firstWhere('kind', 'PLA+');
        $this->assertGreaterThanOrEqual($plaOffer['total'], $petgOffer['total'], 'PETG costs more per gram');

        $this->credit(1000);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $petgOffer['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $petgOffer['total']])->assertOk();
        $order->refresh();
        $this->assertSame('PETG', $order->material->code, 'the order now belongs to the chosen kind');
        $this->assertEqualsWithDelta($petgOffer['total'], $order->price_total, 0.001);
    }

    public function test_a_spool_with_its_own_slicer_settings_is_resliced_after_payment_at_the_paid_price(): void
    {
        $spool = FarmPrinter::firstOrFail()->slots()->where('slot', 2)->firstOrFail();
        $white = $spool->color;
        $white->update(['print_overrides' => ['nozzle_temp' => 222, 'process' => ['sparse_infill_density' => '25%']]]);

        $order = $this->order();
        $this->credit(1000);
        $offer = collect($this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json('colors'))->firstWhere('slot', $spool->id);
        $paid = $this->pay($order, ['slot' => $spool->id, 'expected_total' => $offer['total']])->assertOk()->json();
        $order->refresh();
        // sync queue: the re-slice already ran; the order went uploaded → sliced → paid → queued again
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status);
        $this->assertSame('25%', $order->slice_params['overrides']['process']['sparse_infill_density']);
        $this->assertEqualsWithDelta($paid['total'], $order->price_total, 0.001, 'the customer pays what was shown');
        $this->assertSame(['nozzle' => 222, 'nozzle_first' => 225, 'bed' => 60], $white->fresh()->temps(), 'own nozzle, first layer and bed inherited from PLA+');
        $this->assertEqualsWithDelta(1000 - $paid['total'], app(Wallet::class)->balance($this->user)->amount, 0.001);
        $this->assertStringContainsString('reslice', $order->events->pluck('note')->implode(' '));
    }

    public function test_a_bigger_machine_takes_what_the_small_one_cannot_and_a_colour_there_means_slicing_again(): void
    {
        // the seeder's Kobra 3 Max (420 x 420 x 500) with light blue PLA+ in slot 1; both machines manual = online
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->firstOrFail();
        $blue = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'PLA+'))->where('name', 'světle modrá')->firstOrFail();
        $max->slots()->where('slot', 0)->update(['farm_color_id' => $blue->id, 'remaining_g' => 1000, 'enabled' => true]);
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();

        // a 300 mm cube fits only the Max: sliced for it from the start, the S1's white is not offered
        $big = $this->order(300.0);
        $this->assertSame($max->id, $big->farm_printer_id);
        $state = $this->actingAs($this->user)->getJson("/en/farm/orders/{$big->token}/status")->json();
        $this->assertSame(['light blue'], array_column($state['colors'], 'name'));   // the English address gives the English colour name

        // a small part goes to the cheapest kind's machine (the S1) but both machines' colours are on offer
        $small = $this->order();
        $this->assertSame($s1->id, $small->farm_printer_id);
        // the account is kept in crowns from here on (without money on it, an English page would quote euros)
        $this->credit(1000);
        $state = $this->actingAs($this->user)->getJson("/en/farm/orders/{$small->token}/status")->json();
        $this->assertEqualsCanonicalizing(['white', 'light blue'], array_column($state['colors'], 'name'));
        $offer = collect($state['colors'])->firstWhere('name', 'light blue');

        // choosing the Max's blue: paid at the shown price, sliced again for the Max, queued there
        $this->actingAs($this->user)->postJson("/farm/orders/{$small->token}/pay", ['slot' => $offer['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $offer['total']])->assertOk();
        $small->refresh();
        $this->assertSame($max->id, $small->farm_printer_id);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $small->status);
        $this->assertSame('kobra-3-max-01', $small->slice_params['printer']['key']);
        $this->assertEqualsWithDelta($offer['total'], $small->price_total, 0.001);
        $this->assertStringContainsString('reslice for kobra-3-max-01', $small->events->pluck('note')->implode(' '));
    }

    public function test_guests_cannot_rent_a_printer_while_the_farm_is_not_public(): void
    {
        // a public farm takes a guest's order (FarmGuestCheckoutTest); until then the guest signs in first
        config(['farm.public' => false]);
        $this->get('/farm')->assertRedirect('/login');
        $this->postJson('/farm/orders', ['file' => '00000000-0000-0000-0000-000000000000'])->assertForbidden();
    }

    public function test_order_is_sliced_priced_and_reproducible(): void
    {
        $order = $this->order();

        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertGreaterThan(0, $order->est_minutes);
        $this->assertGreaterThan(0, $order->est_grams);
        $this->assertGreaterThan(0, $order->est_meters);
        $this->assertGreaterThanOrEqual(99 * 1.21, $order->price_total, 'minimum price with VAT');
        Storage::disk('farm')->assertExists($order->gcode_path);
        Storage::disk('farm')->assertExists($order->print_stl_path);
        $this->assertSame(hash_file('sha256', $order->absoluteGcodePath()), $order->gcode_sha256);
        // everything needed to slice the same thing again
        $this->assertSame(0.2, $order->slice_params['layer_mm']);
        $this->assertSame(15, $order->slice_params['infill_percent']);
        $this->assertSame(['0x0', '250x0', '250x250', '0x250'], $order->slice_params['overrides']['machine']['printable_area']);
        $this->assertSame('0', $order->slice_params['overrides']['process']['enable_prime_tower']);
        $this->assertArrayHasKey('machine', $order->slice_params['profile_hashes']);
    }

    public function test_presets_map_to_layer_and_infill_and_a_reslice_changes_the_price_inputs(): void
    {
        $order = $this->order(20, ['quality' => 'fine', 'strength' => 'high']);
        $this->assertSame(0.12, $order->slice_params['layer_mm']);
        $this->assertSame(30, $order->slice_params['infill_percent']);

        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'draft', 'strength' => 'low'])->assertOk();
        $order->refresh();
        $this->assertSame(0.28, $order->slice_params['layer_mm']);
        $this->assertSame(10, $order->slice_params['infill_percent']);
    }

    /** Louskacek, 28 Sep 2026: the job sent to the machine was counted as somebody else's print ahead of its own order. */
    public function test_an_order_whose_job_is_on_the_printer_has_nobody_ahead(): void
    {
        $order = $this->order(20);
        $order->forceFill(['status' => FarmOrder::STATUS_QUEUED, 'est_minutes' => 370])->save();
        FarmPrintJob::create(['farm_order_id' => $order->id, 'farm_printer_id' => $order->farm_printer_id, 'status' => 'sent', 'plate' => 1, 'progress' => 0]);
        $order->printer->forceFill(['last_seen_at' => now()])->save();

        $q = app(Dispatcher::class)->estimate($order->refresh(), app(FarmSettings::class));
        $this->assertSame(0, $q['ahead']);
        $this->assertSame(0, $q['start_in']);
        $this->assertGreaterThanOrEqual(370, $q['finish_in']);
    }

    /** top-single.stl, 28 Sep 2026: a colour changed on the order page was paid for without computing the order again. */
    public function test_another_colour_on_the_order_page_asks_for_a_recalculation(): void
    {
        // the seeder's Kobra 3 Max gets light blue PLA+; the order starts in white on the S1
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->firstOrFail();
        $blue = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'PLA+'))->where('name', 'světle modrá')->firstOrFail();
        $max->slots()->where('slot', 0)->update(['farm_color_id' => $blue->id, 'remaining_g' => 1000, 'enabled' => true]);
        $order = $this->order(20);
        $this->assertNotSame($max->id, $order->farm_printer_id);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $other = collect($state['colors'])->first(fn ($c) => ! $c['sliced'] && $c['enough']);
        $this->assertNotNull($other, 'the farm of the test offers more than one colour');

        $after = $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'slot' => $other['slot']])->assertOk()->json();
        $this->assertSame($other['slot'], $after['slot']);
        $order->refresh();
        $this->assertSame($other['slot'], $order->farm_printer_slot_id);
        $this->assertSame($max->id, $order->farm_printer_id, 'the order moved to the machine that holds the colour');
        $this->assertSame('PLA+', $order->material->code);
        $this->assertSame('kobra-3-max-01', $order->slice_params['printer']['key']);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $this->assertSame([$other['slot']], collect($state['colors'])->where('sliced', true)->pluck('slot')->all());
    }

    /** A sign with a raised name: the customer picks a second colour for the text, from the same machine. */
    public function test_a_raised_text_can_be_ordered_in_a_second_colour(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // the machine of the order holds a second spool of the same family and one of another family
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $used = $s1->slots()->whereNotNull('farm_color_id')->pluck('farm_color_id');
        $same = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->whereNotIn('id', $used)->firstOrFail();
        $free = $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->get();
        $this->assertGreaterThanOrEqual(1, $free->count(), 'the seeded S1 has an empty position');
        $free[0]->update(['farm_color_id' => $same->id, 'remaining_g' => 800, 'enabled' => true]);

        $created = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'sign', 'params' => ['style' => 'emboss', 'thickness' => 3, 'relief' => 1.2, 'line1' => 'Emma']])->assertCreated();
        $uuid = $created->json('file.uuid');
        $this->assertEqualsWithDelta(3.0, ModelFile::where('uuid', $uuid)->firstOrFail()->tool_params['color_change_mm'], 0.001);

        // the start page offers no colours any more: they are chosen once, on the order page (below)
        $start = $this->actingAs($this->user)->get('/farm?file='.$uuid)->assertOk();
        $start->assertDontSee('farm-second-start', false)->assertDontSee('name="color"', false)->assertSee('id="farm-file" value="'.$uuid.'"', false);
        // asked for when the order is made ("print again"), the second spool is on the order from the start and the order page shows it preselected
        $firstColor = $s1->slots()->whereNotNull('farm_color_id')->where('id', '!=', $free[0]->id)->whereHas('color.material', fn ($q) => $q->where('code', 'like', 'PLA%'))->firstOrFail()->farm_color_id;
        $early = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $firstColor, 'second_color' => $same->id])->assertCreated();
        $earlyOrder = FarmOrder::where('token', basename($early->json('url')))->firstOrFail();
        $this->assertSame($free[0]->id, $earlyOrder->second_slot_id);
        $this->assertSame($same->id, $earlyOrder->second_color_id);
        $this->assertSame($free[0]->id, $this->actingAs($this->user)->getJson("/farm/orders/{$earlyOrder->token}/status")->json('second_slot'));
        $this->assertNull(FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $firstColor, 'second_color' => $firstColor])->json('url')))->firstOrFail()->second_slot_id, 'the same colour twice is no second colour');
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'scale' => 2])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertEqualsWithDelta(6.0, $order->colorChangeMm(), 0.001, 'twice the size, twice the plate');

        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertEqualsWithDelta(6.0, $state['color_change_mm'], 0.001);
        $main = collect($state['colors'])->first(fn ($c) => $c['sliced'] && $c['enough'] && $c['second'] && $c['slot'] !== $free[0]->id);
        $this->assertNotNull($main);
        $this->assertContains($free[0]->id, array_column($main['second'], 'slot'));
        $this->assertNotContains($main['slot'], array_column($main['second'], 'slot'));

        $this->credit(20000);
        $this->pay($order, ['slot' => $main['slot'], 'second_slot' => $free[0]->id])->assertOk();
        $order->refresh();
        $this->assertSame($free[0]->id, $order->second_slot_id);
        $this->assertSame($same->id, $order->second_color_id);
        $this->assertSame(['slot' => (int) $free[0]->slot, 'z' => 6.0], $order->colorChange());

        // an uploaded model has no plate and no text: no second colour on offer, and a foreign slot is refused
        $plain = $this->order(20);
        $this->assertNull($plain->colorChangeMm());
        $this->pay($plain, ['second_slot' => $free[0]->id])->assertStatus(422);
    }

    /** A picture in three filament colours one on another: two changes, each with its own spool of the first colour's machine. */
    public function test_a_first_colour_held_by_two_machines_offers_the_second_colours_of_both_and_the_order_goes_where_both_spools_are(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // S1 #1 holds white (seeded) and a second PLA colour; the Max holds the very same white and a third PLA colour
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->firstOrFail();
        $whiteSlot = $s1->slots()->whereNotNull('farm_color_id')->whereHas('color.material', fn ($q) => $q->where('code', 'PLA+'))->firstOrFail();
        $white = $whiteSlot->farm_color_id;
        $pla = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $white)->orderBy('id')->take(2)->get();
        [$onS1, $onMax] = [$pla[0], $pla[1]];
        $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->firstOrFail()->update(['farm_color_id' => $onS1->id, 'remaining_g' => 800, 'enabled' => true]);
        $maxSlots = $max->slots()->orderBy('slot')->get();
        $maxSlots[0]->update(['farm_color_id' => $white, 'remaining_g' => 900, 'enabled' => true]);
        $maxSlots[1]->update(['farm_color_id' => $onMax->id, 'remaining_g' => 900, 'enabled' => true]);

        $uuid = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'sign', 'params' => ['style' => 'emboss', 'thickness' => 3, 'relief' => 1.2, 'line1' => 'Emma']])->assertCreated()->json('file.uuid');
        $order = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $entry = collect($state['colors'])->first(fn ($c) => in_array($c['slot'], [$whiteSlot->id, $maxSlots[0]->id], true));
        $this->assertNotNull($entry, 'the white is on offer once');
        $this->assertSame(1, collect($state['colors'])->where('name', $entry['name'])->where('kind', $entry['kind'])->count(), 'one card for a colour in two machines');
        // the customer gets no spool codes; the admin reads where both spools sit (docs/AL.md §20)
        $this->assertArrayNotHasKey('codes', $entry);
        $this->assertArrayNotHasKey('code', $entry);
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $his = collect($this->actingAs($admin)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json('colors'))->firstWhere('slot', $entry['slot']);
        $this->assertEqualsCanonicalizing([$whiteSlot->fresh()->placeLabel(), $maxSlots[0]->fresh()->placeLabel()], $his['codes'], 'with the places of both spools');
        $this->assertContains('Kobra 3 Max #1 · ACE 1', $his['codes']);
        $this->assertSame($his['codes'][0], $his['code']);
        // the changes choose by machine too: a card per machine holding the white, each with its own other spools, no code for the customer
        $machines = collect($entry['machines'])->keyBy('key');
        $this->assertEqualsCanonicalizing(['kobra-s1-01', 'kobra-3-max-01'], $machines->keys()->all());
        $this->assertSame([$onS1->id], array_column($machines['kobra-s1-01']['colors'], 'color_id'));
        $this->assertSame([$onMax->id], array_column($machines['kobra-3-max-01']['colors'], 'color_id'));
        $this->assertSame($maxSlots[0]->id, $machines['kobra-3-max-01']['main']);
        $this->assertArrayNotHasKey('code', $machines['kobra-3-max-01']);
        $this->assertArrayNotHasKey('code', $machines['kobra-3-max-01']['colors'][0]);
        $this->assertArrayNotHasKey('code', $machines['kobra-3-max-01']['positions'][0]);
        $this->assertSame('Kobra 3 Max #1 · ACE 1', collect($his['machines'])->firstWhere('key', 'kobra-3-max-01')['code']);
        $seconds = collect($entry['second']);
        $this->assertEqualsCanonicalizing([$onS1->id, $onMax->id], FarmPrinterSlot::whereIn('id', $seconds->pluck('slot'))->pluck('farm_color_id')->all(), 'the second colours of both machines');
        $maxRed = $seconds->first(fn ($s) => FarmPrinterSlot::find($s['slot'])->farm_printer_id === $max->id);
        $this->assertSame($maxSlots[0]->id, $maxRed['main'], 'a spool of the Max knows the white of the Max');

        // the quote and the payment follow the machine of the chosen second spool
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/quote", ['slot' => $entry['slot'], 'delivery' => 'pickup', 'change_slots' => [$maxRed['slot']]])->assertOk();
        $this->credit(20000);
        $quoted = $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/quote", ['slot' => $entry['slot'], 'delivery' => 'pickup', 'change_slots' => [$maxRed['slot']]])->json('total');
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $entry['slot'], 'change_slots' => [$maxRed['slot']], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $quoted])->assertOk();
        $order->refresh();
        $this->assertSame($max->id, $order->farm_printer_id, 'the order went to the machine that holds both spools');
        $this->assertSame($maxSlots[0]->id, $order->farm_printer_slot_id);
        $this->assertSame($white, $order->farm_color_id);
        $this->assertSame($maxRed['slot'], $order->second_slot_id);

        // spools of two different machines cannot print one plate
        $other = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
        $s1Second = $s1->slots()->where('farm_color_id', $onS1->id)->firstOrFail();
        $this->actingAs($this->user)->postJson("/farm/orders/{$other->token}/quote", ['slot' => $entry['slot'], 'delivery' => 'pickup', 'change_slots' => [$maxRed['slot'], $s1Second->id]])->assertStatus(422);
    }

    public function test_a_picture_in_three_colours_is_ordered_with_two_changes(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // the S1 holds a white spool; a red and a black one of the same family join it
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $mainSlot = $s1->slots()->whereNotNull('farm_color_id')->firstOrFail();
        $white = $mainSlot->color;
        $white->update(['hex' => '#F4F4F0']);
        [$red, $black] = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $white->id)->take(2)->get()->all();
        $red->update(['hex' => '#C01818', 'enabled' => true]);
        $black->update(['hex' => '#101012', 'enabled' => true]);
        $free = $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->get();
        $this->assertGreaterThanOrEqual(2, $free->count(), 'the seeded S1 has two empty positions');
        $free[0]->update(['farm_color_id' => $red->id, 'remaining_g' => 800, 'enabled' => true]);
        $free[1]->update(['farm_color_id' => $black->id, 'remaining_g' => 800, 'enabled' => true]);

        // a design that changes colour twice: red from 3 mm up, black from 3.4 mm up (what the picture tools store)
        $uuid = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'sign', 'params' => ['style' => 'emboss', 'thickness' => 3, 'relief' => 1.2, 'line1' => 'Emma']])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        // the picture tools store the list only; the one-change field of a plate with a text is not there (that is what hid
        // the spools of the order page on 8 Oct 2026, order F26-000052 printed in one colour)
        $file->forceFill(['tool_params' => ['color_changes' => [['z' => 3, 'hex' => '#c81c1c', 'code' => null], ['z' => 3.4, 'hex' => '#141418', 'code' => null]], 'part_colors' => ['body' => ['code' => 'white', 'hex' => '#f2f2ee']]] + array_diff_key($file->tool_params, ['color_change_mm' => 1])])->save();
        $this->assertNull($file->fresh()->colorChangeMm());
        $this->assertCount(2, $file->fresh()->colorChanges());

        // made from the start page (no colours there): the order starts with the nearest spools, red then black, the plate white
        $auto = $this->startOrder($this->user, 'file='.$uuid);
        $this->assertSame($white->id, self::picked($auto, 'color'));
        $this->assertSame($red->id, self::picked($auto, 'change_color[0]'));
        $this->assertSame($black->id, self::picked($auto, 'change_color[1]'));
        $this->assertEquals([3.0, 3.4], array_column($this->actingAs($this->user)->getJson("/farm/orders/{$auto->token}/status")->json('changes'), 'z'));

        // created with both colours: every change knows its spool, the first one doubles as the second colour of older code
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $white->id, 'change_color' => [$red->id, $black->id]])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertEquals([['z' => 3, 'slot_id' => $free[0]->id, 'color_id' => $red->id], ['z' => 3.4, 'slot_id' => $free[1]->id, 'color_id' => $black->id]], $order->color_changes);
        $this->assertSame($free[0]->id, $order->second_slot_id);
        $this->assertSame([['slot' => (int) $free[0]->slot, 'z' => 3.0], ['slot' => (int) $free[1]->slot, 'z' => 3.4]], $order->colorChanges());
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame([$free[0]->id, $free[1]->id], array_column($state['changes'], 'slot_id'));
        // the page paints the queued model in the spools' colours, the design's stay for the nearest-spool pick (F26-000145, 8 Nov 2026)
        $this->assertSame([$red->hex, $black->hex], array_column($state['changes'], 'spool_hex'));
        $this->assertSame(['#c81c1c', '#141418'], array_column($state['changes'], 'hex'));
        $this->assertSame(4, $state['max_colors']);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);

        // paid with the spools of the order page: the printer's copy switches twice; a spool of another machine is refused
        $this->credit(20000);
        $main = collect($state['colors'])->first(fn ($c) => $c['slot'] === $mainSlot->id);
        $this->assertNotNull($main);
        $this->assertGreaterThanOrEqual(2, count($main['second']), 'the order page offers the spools of the machine for the changes');
        $this->assertSame([$free[0]->id, $free[1]->id], array_column($state['changes'], 'slot_id'), 'the choice from the start page survives to the order page');
        $this->pay($order, ['slot' => $main['slot'], 'change_slots' => [$free[0]->id, $free[1]->id]])->assertOk();
        $order->refresh();
        $this->assertSame([['slot' => (int) $free[0]->slot, 'z' => 3.0], ['slot' => (int) $free[1]->slot, 'z' => 3.4]], $order->colorChanges());
        $this->assertSame($free[0]->id, $order->second_slot_id);
        $foreign = FarmPrinterSlot::where('farm_printer_id', '!=', $s1->id)->whereNotNull('farm_color_id')->first();
        if ($foreign) {
            $again = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $white->id])->json('url')))->firstOrFail();
            $this->pay($again, ['slot' => $main['slot'], 'change_slots' => [$foreign->id, $free[1]->id]])->assertStatus(422);
        }

        // "print again" carries the colours over: the old address opens the order, the button makes the new one
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}/repeat")->assertRedirect(route('farm.orders.show', $order));
        $copy = $this->again($order->refresh());
        $this->assertSame(FarmOrder::STATUS_SLICED, $copy->status);
        $this->assertSame($order->farm_color_id, $copy->farm_color_id);
        $this->assertSame(array_column($order->colorSlots(), 'color_id'), array_column($copy->colorSlots(), 'color_id'));
        // a change left "the same" is no change, the colour before goes on
        $back = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $white->id, 'change_color' => [$red->id, 0]])->assertCreated();
        $one = FarmOrder::where('token', basename($back->json('url')))->firstOrFail();
        $this->assertSame([['slot' => (int) $free[0]->slot, 'z' => 3.0]], $one->colorChanges());
        // back to the first colour on top is a change too (A, B, A)
        $aba = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $white->id, 'change_color' => [$red->id, $white->id]])->json('url')))->firstOrFail();
        $this->assertSame([['slot' => (int) $free[0]->slot, 'z' => 3.0], ['slot' => (int) $mainSlot->slot, 'z' => 3.4]], $aba->colorChanges());
    }

    /** A QR code in one colour cannot be read: the start page ticks the two spools of one machine nearest to the design. */
    public function test_a_qr_sign_starts_with_the_pair_of_spools_nearest_to_its_colours(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // the S1 holds a white spool; a black and a red one of the same family join it
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $white = $s1->slots()->whereNotNull('farm_color_id')->firstOrFail()->color;
        $white->update(['hex' => '#F4F4F0']);
        [$black, $red] = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $white->id)->take(2)->get()->all();
        $black->update(['hex' => '#101012', 'enabled' => true]);
        $red->update(['hex' => '#C01818', 'enabled' => true]);
        $free = $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->get();
        $free[0]->update(['farm_color_id' => $red->id, 'remaining_g' => 800, 'enabled' => true]);
        $free[1]->update(['farm_color_id' => $black->id, 'remaining_g' => 800, 'enabled' => true]);

        $design = fn (array $colors) => $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'qr', 'params' => ['url' => 'https://matplace.com'] + $colors])->assertCreated()->json('file.uuid');
        $ticked = fn (string $query, string $name): ?int => self::picked($this->startOrder($this->user, $query), $name);

        $plain = $design([]);
        $this->assertSame($white->id, $ticked('file='.$plain, 'color'), 'the plate in the lightest spool');
        $this->assertSame($black->id, $ticked('file='.$plain, 'change_color[0]'), 'the code in the darkest spool of that machine');

        $redCode = $design(['code_color' => 'red']);
        $this->assertSame($red->id, $ticked('file='.$redCode, 'change_color[0]'), 'the design asked for a red code');

        $darkPlate = $design(['plate_color' => 'black', 'code_color' => 'white']);
        $this->assertSame([$black->id, $white->id], [$ticked('file='.$darkPlate, 'color'), $ticked('file='.$darkPlate, 'change_color[0]')]);

        // colours named in the address (a repeated print) are left as they are
        $this->assertSame(0, $ticked('file='.$plain.'&color='.$red->id, 'change_color[0]'));
        $this->assertSame($red->id, $ticked('file='.$plain.'&color='.$red->id, 'color'));
        // a raised name reads in one colour too: nothing is ticked for it
        $sign = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'sign', 'params' => ['line1' => 'Emma']])->assertCreated()->json('file.uuid');
        $this->assertSame(0, $ticked('file='.$sign, 'change_color[0]'));
    }

    /** A turtle with joints prints in place: the customer switches the supports off and the slicer is told so. */
    public function test_the_customer_can_switch_supports_off_and_back(): void
    {
        $order = $this->order(20, ['supports' => 'off']);
        $this->assertSame('off', $order->supports);
        $this->assertSame('0', $order->slice_params['overrides']['process']['enable_support']);

        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard'])->assertOk()->assertJsonPath('supports_mode', 'off');
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'supports' => 'auto'])->assertOk()->assertJsonPath('supports_mode', 'auto');
        $this->assertNotSame('0', $order->refresh()->slice_params['overrides']['process']['enable_support'] ?? null);
        // the old address of "print again" opens the order; the start page still takes "no supports" from an address
        $this->actingAs($this->user)->get('/farm/orders/'.$order->token.'/repeat')->assertRedirect(route('farm.orders.show', $order));
        $this->actingAs($this->user)->get('/farm?supports=off')->assertOk()->assertSee('name="supports" value="off"', false);
    }

    /** The farm's support threshold (docs/AL.md §17): over the slicer profile, under the printer's overrides. */
    public function test_the_support_threshold_of_the_farm_is_above_the_profile_and_below_the_printer(): void
    {
        $threshold = fn () => $this->order()->slice_params['overrides']['process']['support_threshold_angle'];
        $this->assertSame('25', $threshold(), 'the seeded printers say 25');

        foreach (FarmPrinter::all() as $p) {
            $p->update(['process_overrides' => array_diff_key((array) $p->process_overrides, ['support_threshold_angle' => 1])]);
        }
        config(['farm.support_threshold_angle' => 33]);
        $this->assertSame('33', $threshold(), 'a printer without its own value slices with the farm one');

        foreach (FarmPrinter::all() as $p) {
            $p->update(['process_overrides' => ['support_threshold_angle' => '28'] + (array) $p->process_overrides]);
        }
        $this->assertSame('28', $threshold(), 'the printer wins');
    }

    public function test_the_migration_sets_the_threshold_only_on_printers_that_carry_one(): void
    {
        $with = FarmPrinter::firstOrFail();
        $with->update(['process_overrides' => ['support_threshold_angle' => '45', 'enable_prime_tower' => '0']]);
        $without = FarmPrinter::whereKeyNot($with->id)->firstOrFail();
        $without->update(['process_overrides' => ['enable_prime_tower' => '1']]);

        (require database_path('migrations/2026_11_01_210000_farm_support_threshold_25.php'))->up();

        $this->assertSame(['support_threshold_angle' => '25', 'enable_prime_tower' => '0'], $with->fresh()->process_overrides);
        $this->assertSame(['enable_prime_tower' => '1'], $without->fresh()->process_overrides);
    }

    /** A tuned row wins over the printer: above the threshold it comes down, a lower one and a spool's own row stay. */
    public function test_the_migration_lowers_tuned_rows_above_the_threshold_and_leaves_the_rest(): void
    {
        [$one, $two] = FarmPrinter::orderBy('id')->take(2)->get()->all();
        $color = FarmColor::firstOrFail();
        $row = fn (FarmPrinter $p, array $process, ?int $spool = null) => FarmPrinterMaterial::updateOrCreate(
            ['farm_printer_id' => $p->id, 'farm_material_id' => $color->farm_material_id, 'farm_color_id' => $spool],
            ['overrides' => ['bed_temp' => 60, 'process' => $process], 'status' => FarmPrinterMaterial::STATUS_TUNED, 'source' => 'test', 'version' => 3, 'history' => null],
        );
        $high = $row($one, ['support_threshold_angle' => '45', 'max_bridge_length' => '20']);
        $low = $row($two, ['support_threshold_angle' => '20']);
        $spool = $row($one, ['support_threshold_angle' => '45'], $color->id);

        (require database_path('migrations/2026_11_01_210000_farm_support_threshold_25.php'))->up();

        $high->refresh();
        $this->assertSame(['bed_temp' => 60, 'process' => ['support_threshold_angle' => '25', 'max_bridge_length' => '20']], $high->overrides);
        $this->assertSame(FarmPrinterMaterial::STATUS_TUNED, $high->status);
        $this->assertSame(4, $high->version);
        $this->assertSame('45', $high->history[0]['overrides']['process']['support_threshold_angle'], 'the old value stays in the history');
        $this->assertSame('20', $low->fresh()->overrides['process']['support_threshold_angle']);
        $this->assertSame(3, $low->fresh()->version);
        $this->assertSame('45', $spool->fresh()->overrides['process']['support_threshold_angle']);
    }

    /** A model from one of our tools built to print without supports (a cap) is sliced without them unless the customer asks. */
    public function test_a_tool_model_built_without_supports_is_sliced_without_them(): void
    {
        $uuid = $this->upload(20);
        ModelFile::where('uuid', $uuid)->update(['origin' => 'tool', 'origin_ref' => 'cap', 'tool_params' => json_encode(['style' => 'push'])]);
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertSame('auto', $order->supports);
        $this->assertSame('0', $order->slice_params['overrides']['process']['enable_support']);
        $this->assertFalse($order->supports_used);
    }

    public function test_several_copies_print_on_one_plate_and_more_than_a_plate_takes_prints_plate_after_plate(): void
    {
        // 4 cubes of 20 mm: a 2 × 2 grid 5 mm apart, one print, one price for all four
        $order = $this->order(20.0, ['copies' => 4]);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertSame(4, $order->copies);
        $this->assertSame(48, iterator_count(StlFile::triangles($order->absolutePrintStlPath())));
        $this->assertEqualsWithDelta(45.0, $order->check['dims']['x'], 0.01);
        $this->assertEqualsWithDelta(45.0, $order->check['dims']['y'], 0.01);
        $this->assertEqualsWithDelta(20.0, $order->check['piece_dims']['x'], 0.01);
        $this->assertSame(4, $order->slice_params['copies']);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame(4, $state['copies']);
        $this->assertGreaterThanOrEqual(4, $state['max_copies']);
        $this->assertNotEmpty($state['colors']);

        // the customer changes the number of pieces like any other preset: sliced again
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'copies' => 2])->assertOk()->assertJsonPath('copies', 2);
        $this->assertSame(24, iterator_count(StlFile::triangles($order->refresh()->absolutePrintStlPath())));

        // more than the plate takes: full plates one after another, the last one with what is left (4 + 4 + 1)
        $one = $this->order(100.0);
        $many = $this->order(100.0, ['copies' => 9]);
        $this->assertSame(FarmOrder::STATUS_SLICED, $many->status);
        $this->assertSame([3, 4, 1], [$many->plates, $many->plate_copies, $many->rest_copies]);
        $this->assertNotNull($many->rest_gcode_path);
        $this->assertFileExists($many->absoluteGcodePath(3));
        $this->assertNotSame($many->absoluteGcodePath(1), $many->absoluteGcodePath(3));
        $this->assertSame(48, iterator_count(StlFile::triangles($many->absolutePrintStlPath())));                 // the full plate: 4 cubes
        $this->assertGreaterThan($one->est_minutes * 8, $many->est_minutes, 'two full plates and a single cube');
        $this->assertLessThan($one->est_minutes * 9.5, $many->est_minutes);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$many->token}/status")->assertOk()->json();
        $this->assertSame(4, $state['max_copies']);                                     // 250 mm plate minus margins: 2 × 2 cubes of 100 mm
        $this->assertSame([4, 4, 1], $state['plate_layout']);

        // the operator finishes plate after plate on the manual printer: the order returns to the queue twice, then it is done
        FarmPrinter::firstOrFail()->slots()->where('slot', 2)->update(['remaining_g' => 50000]);   // nine big cubes need more than one spool
        foreach ([20000, 20000, 20000] as $amount) {
            $this->credit($amount);
        }
        $this->pay($many)->assertOk();
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $many->refresh();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $many->status);
        foreach ([1, 2, 3] as $plate) {
            $this->actingAs($admin)->post("/admin/farm/orders/{$many->token}/status", ['to' => FarmOrder::STATUS_PRINTING])->assertRedirect();
            $this->assertSame($plate, $many->refresh()->latestJob()->plate);                 // the job of this plate, not the first one
            $this->actingAs($admin)->post("/admin/farm/orders/{$many->token}/status", ['to' => FarmOrder::STATUS_DONE])->assertRedirect();
            $many->refresh();
            $this->assertSame($plate, $many->plates_done);
            $this->assertSame($plate < 3 ? FarmOrder::STATUS_QUEUED : FarmOrder::STATUS_DONE, $many->status, "after plate {$plate}");
        }
        $this->assertStringContainsString('plate 2/3', $many->events->pluck('note')->implode(' '));

        // the calculator hands its quantity over to the order, made straight from it or through the start page
        $file = $this->upload(20.0);
        $calc = $this->actingAs($this->user)->postJson('/api/calculations', ['file' => $file, 'material' => 'PLA', 'quantity' => 6])->assertCreated()->json('calculation.token');
        $this->actingAs($this->user)->get('/farm?calc='.$calc)->assertOk()->assertSee('name="calc" value="'.$calc.'"', false);
        $this->assertSame(6, $this->startOrder($this->user, 'calc='.$calc)->copies);
        $this->assertSame(6, FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['calc' => $calc])->assertCreated()->json('url')))->firstOrFail()->copies);
    }

    public function test_the_size_and_the_colour_chosen_before_the_order_decide_the_piece_and_the_machine(): void
    {
        // the seeder's Kobra 3 Max with light blue PLA+ in slot 1; the S1 holds white
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->firstOrFail();
        $blue = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'PLA+'))->where('name', 'světle modrá')->firstOrFail();
        $max->slots()->where('slot', 0)->update(['farm_color_id' => $blue->id, 'remaining_g' => 1000, 'enabled' => true]);

        // half size: a 20 mm cube prints as 10 mm, and the factor travels with the order
        $half = $this->order(20.0, ['scale' => 0.5]);
        $this->assertSame(FarmOrder::STATUS_SLICED, $half->status);
        $this->assertEqualsWithDelta(0.5, $half->scale, 0.001);
        $this->assertEqualsWithDelta(10.0, $half->check['dims']['x'], 0.01);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$half->token}/status")->assertOk()->json();
        $this->assertEqualsWithDelta(0.5, $state['scale'], 0.001);
        $this->assertEqualsWithDelta(20.0, $state['raw_bbox']['x'], 0.01);
        $this->assertSame('Kobra S1 #1', $state['printer']['name']);

        // a colour chosen up front sends the order to the machine that holds it: blue lives only in the Max
        $chosen = $this->order(20.0, ['color' => $blue->id]);
        $this->assertSame($max->id, $chosen->farm_printer_id);
        $this->assertSame($blue->id, $chosen->farm_color_id);
        $this->assertNotNull($chosen->farm_printer_slot_id);
        $this->assertSame('PLA+', $chosen->material->code);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$chosen->token}/status")->assertOk()->json();
        $this->assertSame($chosen->farm_printer_slot_id, $state['slot']);

        // the start page offers no colours; the order it makes carries size and copies over from the calculation
        $file = $this->upload(20.0);
        $calc = $this->actingAs($this->user)->postJson('/api/calculations', ['file' => $file, 'material' => 'PLA', 'quantity' => 3, 'scale' => 1.5])->assertCreated()->json('calculation.token');
        $this->actingAs($this->user)->get('/en/farm?calc='.$calc)->assertOk()->assertDontSee('name="color"', false)->assertSee('name="calc" value="'.$calc.'"', false);
        $fromCalc = $this->startOrder($this->user, 'calc='.$calc);
        $this->assertSame([3, 1.5], [$fromCalc->copies, (float) $fromCalc->scale]);

        // "print again" of a printed order: a new order at once, in the colour when it is still loaded, at the same size
        $chosen->forceFill(['status' => FarmOrder::STATUS_DONE, 'paid_at' => now()])->save();
        $copy = $this->again($chosen);
        $this->assertSame([$blue->id, $max->id], [$copy->farm_color_id, $copy->farm_printer_id]);
        $this->assertSame($chosen->model_file_id, $copy->model_file_id);
        $max->slots()->where('slot', 0)->update(['enabled' => false]);                     // the spool is gone: the order starts without it, nothing breaks
        $this->travel(2)->minutes();                                                       // past the minute that holds a double click
        $this->actingAs($this->user)->post("/farm/orders/{$chosen->token}/repeat")->assertRedirect();
        $gone = FarmOrder::latest('id')->firstOrFail();
        $this->assertNotSame($copy->id, $gone->id);
        $this->assertNotSame($blue->id, $gone->farm_color_id);
        $this->actingAs($this->user)->get("/farm/orders/{$gone->token}")->assertOk()->assertSee(__('farm.order.repeat_missing'));

        // resizing on the order page is a preset like the others: sliced again at the new size
        $this->actingAs($this->user)->postJson("/farm/orders/{$half->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'scale' => 2])->assertOk()->assertJsonPath('scale', 2);
        $this->assertEqualsWithDelta(40.0, $half->refresh()->check['dims']['x'], 0.01);
    }

    public function test_model_bigger_than_the_plate_is_refused_with_a_reason(): void
    {
        $order = $this->order(300);
        $this->assertSame(FarmOrder::STATUS_FAILED, $order->status);
        $this->assertSame('exceeds_bed', $order->error);
        $this->assertNull($order->gcode_path);
    }

    public function test_model_with_a_hole_is_refused_when_it_cannot_be_repaired(): void
    {
        $uuid = $this->upload(writer: function (string $path) {
            MeshFixtures::cubeStl($path.'.full', 20);
            $fh = StlFile::beginBinary($path);
            $n = 0;
            foreach (StlFile::triangles($path.'.full') as $i => [$a, $b, $c]) {
                if ($i >= 2) {   // drop the two bottom triangles
                    StlFile::writeTriangle($fh, $a, $b, $c);
                    $n++;
                }
            }
            StlFile::endBinary($fh, $n);
        });
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();

        $this->assertSame('not_watertight', $order->error);   // the PHP fallback checks but cannot repair
        $this->assertSame(4, $order->check['errors'][0]['data']['open_edges']);
    }

    public function test_paying_needs_credit_and_the_webhook_is_the_only_way_to_get_it(): void
    {
        $order = $this->order();

        $this->pay($order)->assertStatus(402)->assertJsonPath('error', 'credit');
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->refresh()->status);

        // a forged webhook credits nothing
        $this->actingAs($this->user)->post('/account/credit', ['amount' => 500]);
        $ref = Payment::latest('id')->value('gateway_ref');
        $this->postJson('/webhooks/payments/fake', ['ref' => $ref, 'paid' => true], ['X-Fake-Signature' => 'nope'])->assertStatus(400);
        $this->assertSame(0.0, app(Wallet::class)->balance($this->user)->amount);

        $this->postJson('/webhooks/payments/fake', ['ref' => $ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $this->postJson('/webhooks/payments/fake', ['ref' => $ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $this->assertSame(500.0, app(Wallet::class)->balance($this->user)->amount);
    }

    public function test_terms_must_be_accepted_and_a_changed_price_is_never_charged_silently(): void
    {
        $order = $this->order();
        $this->credit(1000);

        $this->pay($order, ['terms' => false])->assertStatus(422);
        $this->pay($order, ['expected_total' => 1])->assertStatus(422)->assertJsonPath('error', 'price_changed');
        $this->assertSame(1000.0, app(Wallet::class)->balance($this->user)->amount);
    }

    public function test_manual_printer_order_is_paid_queued_and_the_operator_is_told(): void
    {
        $order = $this->order();
        $this->credit(1000);

        $this->pay($order)->assertOk()->assertJsonPath('status', 'queued');
        $order->refresh();
        $this->assertMatchesRegularExpression('/^F\d{2}-000001$/', $order->number);
        $this->assertNotNull($order->terms_accepted_at);
        $this->assertSame(round(1000 - $order->price_total, 2), app(Wallet::class)->balance($this->user)->amount);
        Mail::assertQueued(FarmAdminAlert::class);
        Mail::assertQueued(FarmOrderStatus::class, fn ($m) => $m->status === 'queued');

        // the customer changes their mind before the print: everything comes back
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(1000.0, app(Wallet::class)->balance($this->user)->amount);
    }

    public function test_approval_mode_holds_the_order_until_an_admin_lets_it_through(): void
    {
        app(FarmSettings::class)->set('require_approval', true);
        $order = $this->order();
        $this->credit(1000);
        $this->pay($order)->assertOk()->assertJsonPath('status', 'paid');

        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->post("/admin/farm/orders/{$order->token}/approve")->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);
    }

    public function test_agent_prints_only_after_the_plate_was_declared_clear_and_reports_back(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        $this->sync($auth)->assertOk();                         // printer online before the customer comes
        $order = $this->order();
        $this->credit(1000);
        $this->pay($order)->assertOk()->assertJsonPath('status', 'queued');

        // plate not confirmed: nothing starts, however idle the printer is
        $this->sync($auth)->assertOk()->assertJsonCount(0, 'commands');
        $this->assertSame(0, FarmPrintJob::count());

        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->post("/admin/farm/printers/{$printer->id}/bed", ['clear' => 1])->assertRedirect();
        $this->assertFalse($printer->refresh()->bed_clear, 'starting consumes the confirmation');

        $cmd = $this->sync($auth)->assertOk()->assertJsonCount(1, 'commands')->json('commands.0');
        $this->assertSame('start', $cmd['type']);
        $job = FarmPrintJob::findOrFail($cmd['job_id']);
        $this->assertSame('sent', $job->status);

        $gcode = $this->get($cmd['payload']['gcode_url'], $auth)->assertOk();
        // the customer's colour sits in slot 3: the agent gets the copy that selects it, with its own checksum
        $this->assertSame(2, $cmd['payload']['slot']);
        $this->assertSame(hash('sha256', $gcode->streamedContent()), $gcode->headers->get('X-Content-Sha256'));
        $this->assertStringContainsString('
T2 ; slot chosen by matplace farm
', $gcode->streamedContent());
        $this->postJson("/api/agent/commands/{$cmd['id']}/result", ['ok' => true], $auth)->assertOk();

        $this->sync($auth, 'printing', ['id' => $job->id, 'status' => 'printing', 'progress' => 42.5, 'print_duration' => 600, 'filament_used' => 1200])->assertOk();
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status);
        $this->assertSame(42.5, $job->refresh()->progress);

        $this->sync($auth, 'idle', ['id' => $job->id, 'status' => 'done', 'progress' => 100, 'print_duration' => 2400, 'filament_used' => 3600])->assertOk();
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_DONE, $order->status);
        $this->assertSame(40, $order->actual_minutes);
        $this->assertEqualsWithDelta(10.7, $order->actual_grams, 0.1);   // 3.6 m of 1.75 mm PLA
        $this->assertSame('agent', $order->actual_source);
        $this->assertDatabaseHas('credit_transactions', ['farm_order_id' => $order->id, 'type' => 'capture']);
        $this->assertEqualsWithDelta(900 - $order->actual_grams, $order->slot->refresh()->remaining_g, 0.01);   // the seeded spool holds 900 g

        // the plate is full now: the next order waits for a person
        $this->sync($auth)->assertJsonCount(0, 'commands');
    }

    public function test_a_print_cancelled_part_way_is_paid_for_as_far_as_it_got(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        $this->sync($auth)->assertOk();
        $order = $this->order();
        $this->credit(1000);
        $paid = $this->pay($order)->assertOk()->json();
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->post("/admin/farm/printers/{$printer->id}/bed", ['clear' => 1])->assertRedirect();
        $cmd = $this->sync($auth)->json('commands.0');
        $this->postJson("/api/agent/commands/{$cmd['id']}/result", ['ok' => true], $auth)->assertOk();
        $this->sync($auth, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 40, 'print_duration' => 600, 'filament_used' => 1200])->assertOk();

        // the customer stops it at 40 %: the page told them the price of the printed part first
        $p = $order->refresh()->price;
        $expected = min($p['print_total'], ceil(($p['fixed'] + 0.4 * ($p['time'] + $p['material'])) * (1 + $p['inputs']['vat_percent'] / 100)));
        $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertJsonPath('cancel_keep', (int) $expected);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $order->refresh();
        $p = $order->price;
        $this->assertGreaterThan(0, $expected);
        $this->assertLessThan($paid['total'], $expected);
        $this->assertEqualsWithDelta($expected, $p['charged_on_cancel'], 0.001);
        $this->assertEqualsWithDelta(1000 - $expected, app(Wallet::class)->balance($this->user)->amount, 0.001);
        $this->assertDatabaseHas('credit_transactions', ['farm_order_id' => $order->id, 'type' => 'capture', 'note' => (string) $expected]);
        $this->assertSame('cancel', FarmCommand::latest('id')->first()->type, 'the printer is told to stop');
        // the admin's refund button can still hand the kept part back, on purpose
        $this->assertEqualsWithDelta($expected, app(Wallet::class)->giveBack($order), 0.001);
        $this->assertEqualsWithDelta(1000, app(Wallet::class)->balance($this->user)->amount, 0.001);
        $this->assertSame(0.0, app(Wallet::class)->giveBack($order), 'and only once');

        // an order cancelled before anything printed costs nothing
        $other = $this->order();
        $this->pay($other)->assertOk();
        $this->actingAs($this->user)->postJson("/farm/orders/{$other->token}/cancel")->assertOk();
        $this->assertEqualsWithDelta(1000, app(Wallet::class)->balance($this->user)->amount, 0.001);
    }

    public function test_failed_print_waits_for_the_operator_alerts_the_admin_and_a_cancel_returns_the_credit(): void
    {
        // a print the printer failed stops and waits for the operator's word, the credit stays held (docs/AL.md §25)
        [$printer, $auth] = $this->agentPrinter();
        $this->sync($auth);
        $order = $this->order();
        $this->credit(1000);
        $this->pay($order);
        $printer->update(['bed_clear' => true]);
        $cmd = $this->sync($auth)->json('commands.0');

        $this->sync($auth, 'error', ['id' => $cmd['job_id'], 'status' => 'failed', 'message' => 'Heater extruder not heating']);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_STOPPED, $order->status);
        $this->assertSame('print_failed', $order->error);
        $this->assertEqualsWithDelta(1000.0 - (float) $order->price_total, app(Wallet::class)->balance($this->user)->amount, 0.001, 'the credit stays held');
        Mail::assertQueued(FarmAdminAlert::class, fn (FarmAdminAlert $m) => str_contains($m->subjectLine, 'tisk zastaven'));
        Mail::assertNotQueued(FarmOrderStatus::class, fn (FarmOrderStatus $m) => $m->status === FarmOrder::STATUS_FAILED);

        // the operator gives the order up: everything comes back
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->post(route('admin.farm.orders.status', $order), ['to' => 'cancelled'])->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_CANCELLED, $order->refresh()->status);
        $this->assertSame(1000.0, app(Wallet::class)->balance($this->user)->amount);
    }

    public function test_an_error_reported_for_a_moment_at_the_start_does_not_close_the_order(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        $this->sync($auth);
        $order = $this->order();
        $this->credit(1000);
        $this->pay($order);
        $printer->update(['bed_clear' => true]);
        $cmd = $this->sync($auth)->json('commands.0');
        $this->sync($auth, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 0]);

        // a Kobra S1 says "error" for a poll while it heats and levels: no reason, nothing printed yet, seconds after the start
        $this->sync($auth, 'error', ['id' => $cmd['job_id'], 'status' => 'failed', 'progress' => 0]);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->status, 'the order stays open');
        $this->assertEqualsWithDelta(1000.0 - (float) $order->price_total, app(Wallet::class)->balance($this->user)->amount, 0.001, 'the credit stays held');
        $job = FarmPrintJob::findOrFail($cmd['job_id']);
        $this->assertSame([FarmPrintJob::STATUS_UNKNOWN, AgentService::ERROR_PENDING], [$job->status, $job->message]);
        Mail::assertQueued(FarmAdminAlert::class);

        // said again right away: still the same moment; the printer prints on and the job is printing again
        $this->sync($auth, 'error', ['id' => $cmd['job_id'], 'status' => 'failed', 'progress' => 0]);
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->fresh()->status);
        $this->sync($auth, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 3, 'message' => '']);
        $this->assertSame(FarmPrintJob::STATUS_PRINTING, $job->fresh()->status);

        // an error that stays (reported again a minute later) ends the print: the order stops and waits for the operator
        $this->sync($auth, 'error', ['id' => $cmd['job_id'], 'status' => 'failed', 'progress' => 3, 'message' => '']);
        $this->assertSame(FarmOrder::STATUS_STOPPED, $order->fresh()->status, 'past the first per cent the printer is believed at once');
        $this->assertSame(FarmPrintJob::STATUS_FAILED, $job->fresh()->status);
        $this->assertEqualsWithDelta(1000.0 - (float) $order->price_total, app(Wallet::class)->balance($this->user)->amount, 0.001, 'the credit stays held until the operator decides');

        // an error with a reason is believed at once even at the start: test_failed_print_waits_for_the_operator_alerts_the_admin_and_a_cancel_returns_the_credit
    }

    public function test_agent_api_needs_a_valid_token_and_sees_only_its_own_printers(): void
    {
        $this->postJson('/api/agent/sync', ['printers' => []])->assertUnauthorized();
        $this->postJson('/api/agent/sync', ['printers' => []], ['Authorization' => 'Bearer mpa_wrong'])->assertUnauthorized();

        [, $token] = FarmAgent::issue('stranger');   // a valid agent that owns no printer
        $this->sync(['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonCount(0, 'printers');
        $this->assertNull(FarmPrinter::firstOrFail()->last_seen_at);
    }

    public function test_silent_agent_turns_the_printer_offline_and_the_job_unknown(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        $this->sync($auth);
        $order = $this->order();
        $this->credit(1000);
        $this->pay($order);
        $printer->update(['bed_clear' => true]);
        $cmd = $this->sync($auth)->json('commands.0');
        $this->sync($auth, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 10]);

        $this->travel(5)->minutes();
        $this->artisan('farm:watch')->assertSuccessful();

        $this->assertFalse($printer->refresh()->isOnline());
        $this->assertSame('unknown', FarmPrintJob::findOrFail($cmd['job_id'])->status);
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status, 'nobody knows yet: the order is not failed by a lost connection alone');
        Mail::assertQueued(FarmAdminAlert::class, fn ($m) => str_contains($m->subjectLine, 'farm.admin.mail.offline') || str_contains($m->subjectLine, $printer->name));
    }

    public function test_print_again_of_a_running_order_makes_a_new_order_with_the_same_settings_at_once(): void
    {
        $order = $this->order(20.0, ['copies' => 3, 'scale' => 1.5, 'quality' => 'fine', 'strength' => 'high', 'supports' => 'off']);
        $order->forceFill(['print_settings' => ['infill' => 40, 'walls' => 4]])->save();
        // before the payment there is nothing to repeat: the order is still being chosen
        $this->assertFalse($this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json('repeatable'));
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/repeat")->assertNotFound();
        $this->credit(2000);
        $this->pay($order)->assertOk();
        // the note comes with the payment
        $order->refresh()->forceFill(['status' => FarmOrder::STATUS_PRINTING, 'delivery' => 'packeta_home', 'shipping_address' => ['name' => 'Jana', 'street' => 'Dlouhá 1', 'city' => 'Praha', 'zip' => '11000', 'country' => 'CZ'], 'note' => 'Prosím bez okraje.'])->save();
        $this->assertTrue($this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json('repeatable'));
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()->assertSee(route('farm.orders.again', $order), false);

        $r = $this->actingAs($this->user)->post("/farm/orders/{$order->token}/repeat");
        $copy = FarmOrder::latest('id')->firstOrFail();
        $r->assertRedirect(route('farm.orders.show', $copy));
        $this->assertNotSame($order->id, $copy->id);
        $this->assertSame(FarmOrder::STATUS_SLICED, $copy->status, (string) $copy->error);
        $this->assertSame([3, 'fine', 'high', 'off', $order->farm_color_id], [$copy->copies, $copy->quality, $copy->strength, $copy->supports, $copy->farm_color_id]);
        $this->assertEqualsWithDelta(1.5, (float) $copy->scale, 0.001);
        $this->assertSame(['infill' => 40, 'walls' => 4], $copy->print_settings);
        $this->assertSame('Prosím bez okraje.', $copy->note);
        $this->assertSame(['pickup', null], [$copy->delivery, $copy->shipping_address], 'the delivery is chosen again');
        $this->assertNull($copy->paid_at);
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status, 'the running order goes on');
        $this->actingAs($this->user)->get("/farm/orders/{$copy->token}")->assertOk()->assertSee(__('farm.order.repeat_made'));

        // a double click, a second tab: the order the first press made, not another one
        $twice = $this->again($order);
        $this->assertSame($copy->id, $twice->id);
        $this->assertSame(2, FarmOrder::count());
        // "My prints": the same button at the running order, none at the new one still being chosen
        $this->actingAs($this->user)->get('/account/orders')->assertOk()
            ->assertSee(route('farm.orders.again', $order), false)->assertDontSee(route('farm.orders.again', $copy), false);
        // the statistics count it
        $this->assertSame(['made' => 1, 'paid' => 0], app(Funnel::class)->repeats(30));
    }

    public function test_print_again_counts_towards_the_daily_limit_and_is_mine_alone(): void
    {
        $order = $this->order();
        $order->forceFill(['status' => FarmOrder::STATUS_DONE, 'paid_at' => now()])->save();
        $this->actingAs(User::factory()->create())->postJson("/farm/orders/{$order->token}/repeat")->assertNotFound();
        app(FarmSettings::class)->set('daily_slices_per_user', 1);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/repeat")->assertStatus(422)->assertJsonPath('error', 'daily_limit');
        $this->actingAs($this->user)->post("/farm/orders/{$order->token}/repeat")->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, FarmOrder::count());
        // an admin repeats any order as a customer would: the new order is the admin's
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $copy = $this->again($order, $admin);
        $this->assertSame($admin->id, $copy->user_id);
    }

    public function test_daily_limit_stops_further_slicing(): void
    {
        app(FarmSettings::class)->set('daily_slices_per_user', 1);
        $this->order();
        $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $this->upload()])->assertStatus(422)->assertJsonPath('error', 'daily_limit');
    }

    public function test_a_shared_calculation_link_lets_a_stranger_order_the_print_but_the_bare_file_does_not(): void
    {
        config(['farm.public' => true]);
        $file = $this->upload(20.0);
        $calc = $this->actingAs($this->user)->postJson('/api/calculations', ['file' => $file, 'material' => 'PLA'])->assertCreated()->json('calculation.token');

        // a guest who got the /c/ link: the token authorizes the order, the file keeps its owner
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $r = $this->postJson('/farm/orders', ['calc' => $calc])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertNull($order->user_id);
        $this->assertSame($this->user->id, $order->modelFile->owner_user_id);

        // the bare file uuid without the shared token stays somebody else's
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/farm/orders', ['file' => $file])->assertForbidden();
    }

    public function test_a_shared_statue_from_a_photo_can_be_ordered_by_whoever_has_its_link(): void
    {
        config(['farm.public' => true]);
        $uuid = $this->upload(20.0);
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $token = 'shr'.uniqid();
        GenerationRequest::create(['token' => $token, 'type' => 'image', 'status' => 'done', 'description' => ['kind' => 'bust'], 'result_model_file_id' => $file->id]);
        $file->forceFill(['origin' => 'generated', 'origin_ref' => $token])->save();

        // a guest who got the ?generation= link orders the print; the bust stays its maker's
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $r = $this->postJson('/farm/orders', ['file' => $uuid, 'from' => 'tool'])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertNull($order->user_id);
        $this->assertSame($this->user->id, $order->modelFile->fresh()->owner_user_id);
    }

    public function test_somebody_elses_order_does_not_exist_for_me(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->create())->getJson("/farm/orders/{$order->token}/status")->assertNotFound();
    }

    public function test_a_box_with_a_lid_is_printed_by_parts_each_part_from_its_own_spool(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // the S1 holds a white spool; a red one of the same family joins it
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $mainSlot = $s1->slots()->whereNotNull('farm_color_id')->firstOrFail();
        $white = $mainSlot->color;
        $red = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $white->id)->firstOrFail();
        $red->update(['hex' => '#C01818', 'enabled' => true]);
        $redSlot = $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->firstOrFail();
        $redSlot->update(['farm_color_id' => $red->id, 'remaining_g' => 800, 'enabled' => true]);

        // a small box with a lid: two parts that are objects of their own
        $uuid = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'box', 'params' => ['lid' => 1, 'inner_w' => 30, 'inner_d' => 20, 'inner_h' => 12]])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $this->assertSame(['body', 'lid'], OrderService::designParts($file));

        // made from the start page, the box is not printed by parts (the design names no colours for them)
        $this->assertFalse($this->startOrder($this->user, 'file='.$uuid)->isByParts());

        // without the tick the box prints as it always did: one plate, both parts in one colour
        $plain = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $white->id])->assertCreated()->json('url')))->firstOrFail();
        $this->assertFalse($plain->isByParts());
        $this->assertSame(1, $plain->plates);

        // by parts, the lid red: a plate per part, each sliced on its own, the lid's plate from the red spool
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $white->id, 'by_parts' => 1, 'part_color' => ['lid' => $red->id]])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status);
        $this->assertSame(2, $order->plates);
        $this->assertSame([1, 1], $order->plateLayout());
        $this->assertSame(['body', 'lid'], array_column($order->partPlates(), 'part'));
        $this->assertSame([$mainSlot->id, $redSlot->id], array_column($order->partPlates(), 'slot_id'));
        $this->assertSame([$white->id, $red->id], array_column($order->partPlates(), 'color_id'));
        $this->assertNull($order->color_changes);
        $this->assertTrue($order->slice_params['by_parts']);
        $this->assertFileExists($order->absoluteGcodePath(1));
        $this->assertFileExists($order->absoluteGcodePath(2));
        $this->assertNotSame($order->absoluteGcodePath(1), $order->absoluteGcodePath(2));
        $this->assertStringEndsWith('part-1.stl', $order->print_stl_path);
        $this->assertSame($mainSlot->id, $order->plateSpool(1)->id);
        $this->assertSame($redSlot->id, $order->plateSpool(2)->id);
        $this->assertSame($order->partPlates()[0]['minutes'] + $order->partPlates()[1]['minutes'], $order->est_minutes, 'the order takes as long as its plates together');
        $this->assertGreaterThan($plain->est_minutes * 0.8, $order->est_minutes);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertTrue($state['by_parts']);
        $this->assertSame([], $state['changes']);
        $this->assertSame(['body', 'lid'], array_column($state['parts'], 'part'));
        $this->assertSame([1, 2], array_column($state['parts'], 'plate'));
        $this->assertSame(__('param.part.lid'), $state['parts'][1]['label']);
        $this->assertSame($redSlot->id, $state['parts'][1]['slot_id']);
        $this->assertSame($red->displayName(), $state['parts'][1]['name']);

        // the order page shows every part as its own plate in the colour of its spool: each part has its STL
        $this->assertSame(strtolower('#C01818'), strtolower((string) $state['parts'][1]['spool_hex']));
        foreach ($order->partPlates() as $i => $plate) {
            $url = $state['parts'][$i]['model_url'];
            $this->assertStringContainsString("/farm/orders/{$order->token}/parts/{$plate['part']}.stl", $url);
            $file = $this->actingAs($this->user)->get($url)->assertOk()->assertHeader('Content-Type', 'model/stl');
            $this->assertSame(file_get_contents(Storage::disk(config('farm.disk'))->path($plate['stl_path'])), $file->streamedContent() ?: $file->getContent());
        }
        $this->assertNotSame($state['parts'][0]['model_url'], $state['parts'][1]['model_url']);
        $this->actingAs(User::factory()->create())->get("/farm/orders/{$order->token}/parts/lid.stl")->assertNotFound();
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}/parts/rim.stl")->assertNotFound();
        $this->actingAs($this->user)->get("/farm/orders/{$plain->token}/parts/lid.stl")->assertNotFound();
        // the admin's look at the order: both plates, the lid red
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $html = $this->actingAs($admin)->get(route('admin.farm.orders.show', $order))->assertOk()->getContent();
        preg_match('/data-parts="([^"]+)"/', (string) $html, $m);
        $views = json_decode(html_entity_decode($m[1] ?? '[]'), true);
        $this->assertCount(2, $views);
        $this->assertSame('#c01818', strtolower((string) $views[1]['hex']));
        $this->actingAs($admin)->get($views[1]['url'])->assertOk();

        // paid with the spools of the order page; a spool of another machine is refused
        $this->credit(20000);
        $main = collect($state['colors'])->first(fn ($c) => $c['slot'] === $mainSlot->id);
        $this->assertNotNull($main);
        $this->assertNotEmpty($main['second'], 'the order page offers the other spools of the machine for the parts');
        $foreign = FarmPrinterSlot::where('farm_printer_id', '!=', $s1->id)->whereNotNull('farm_color_id')->first();
        if ($foreign) {
            $this->pay($order, ['slot' => $main['slot'], 'part_slots' => ['lid' => $foreign->id]])->assertStatus(422);
        }
        [$printer, $auth] = $this->agentPrinter();
        $this->assertSame($s1->id, $printer->id);
        $this->sync($auth)->assertOk();
        $this->pay($order, ['slot' => $main['slot'], 'part_slots' => ['lid' => $redSlot->id]])->assertOk()->assertJsonPath('status', 'queued');
        $order->refresh();
        $this->assertSame([$mainSlot->id, $redSlot->id], array_column($order->partPlates(), 'slot_id'));

        // the operator's copy of every plate already selects that plate's slot
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->assertStringContainsString("\nT{$mainSlot->slot} ; slot chosen by matplace farm\n", file_get_contents($this->actingAs($admin)->get("/admin/farm/orders/{$order->token}/print.gcode?plate=1")->assertOk()->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString("\nT{$redSlot->slot} ; slot chosen by matplace farm\n", file_get_contents($this->actingAs($admin)->get("/admin/farm/orders/{$order->token}/print.gcode?plate=2")->assertOk()->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString(e(__('param.part.lid')), $this->actingAs($admin)->get("/admin/farm/orders/{$order->token}")->assertOk()->getContent());

        // the machine prints the body from the white spool, then the lid from the red one
        foreach ([1 => $mainSlot, 2 => $redSlot] as $plate => $spool) {
            $this->actingAs($admin)->post("/admin/farm/printers/{$printer->id}/bed", ['clear' => 1])->assertRedirect();
            $cmd = $this->sync($auth)->assertOk()->assertJsonCount(1, 'commands')->json('commands.0');
            $this->assertSame('start', $cmd['type']);
            $this->assertSame($plate, $cmd['payload']['plate']);
            $this->assertSame((int) $spool->slot, $cmd['payload']['slot'], "plate {$plate} prints from the spool chosen for its part");
            $gcode = $this->get($cmd['payload']['gcode_url'], $auth)->assertOk()->streamedContent();
            $this->assertStringContainsString("\nT{$spool->slot} ; slot chosen by matplace farm\n", $gcode);
            $this->assertStringNotContainsString('colour change by matplace farm', $gcode);
            $this->postJson("/api/agent/commands/{$cmd['id']}/result", ['ok' => true], $auth)->assertOk();
            $this->sync($auth, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 50, 'print_duration' => 600, 'filament_used' => 1000])->assertOk();
            $this->sync($auth, 'idle', ['id' => $cmd['job_id'], 'status' => 'done', 'progress' => 100, 'print_duration' => 1200, 'filament_used' => 2000])->assertOk();
            $order->refresh();
            $this->assertSame($plate, $order->plates_done);
            $this->assertSame($plate < 2 ? FarmOrder::STATUS_QUEUED : FarmOrder::STATUS_DONE, $order->status, "after plate {$plate}");
        }

        // "print again" keeps the parts and their colours
        $again = $this->again($order->refresh());
        $this->assertTrue($again->isByParts());
        $this->assertSame(FarmOrder::STATUS_SLICED, $again->status);
        $this->assertSame(array_column($order->partPlates(), 'color_id', 'part'), array_column($again->partPlates(), 'color_id', 'part'));
        $this->assertSame($red->id, (int) array_column($again->partPlates(), 'color_id', 'part')['lid']);

        // on the order page the customer prints the parts together again, and apart once more: sliced again each time
        $this->actingAs($this->user)->postJson("/farm/orders/{$again->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'by_parts' => false])->assertOk()->assertJsonPath('by_parts', false)->assertJsonPath('part_count', 2);
        $this->assertSame(1, $again->refresh()->plates);
        $this->actingAs($this->user)->postJson("/farm/orders/{$again->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'by_parts' => true])->assertOk()->assertJsonPath('by_parts', true);
        $this->assertSame(['body', 'lid'], array_column($again->refresh()->partPlates(), 'part'));
        $this->assertSame(2, $again->plates);
    }

    public function test_a_box_whose_parts_have_colours_starts_by_parts_with_the_nearest_spools(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // the S1 holds white; green and blue spools of the same family join it
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $white = $s1->slots()->whereNotNull('farm_color_id')->firstOrFail()->color;
        $white->update(['hex' => '#F4F4F0']);
        [$green, $blue] = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $white->id)->take(2)->get()->all();
        $green->update(['hex' => '#2E8B3A', 'enabled' => true]);
        $blue->update(['hex' => '#1E4FA0', 'enabled' => true]);
        $free = $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->get();
        $free[0]->update(['farm_color_id' => $green->id, 'remaining_g' => 800, 'enabled' => true]);
        $free[1]->update(['farm_color_id' => $blue->id, 'remaining_g' => 800, 'enabled' => true]);

        // the tool's page gave the box a green body and a blue lid
        $uuid = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'box', 'params' => ['lid' => 1, 'inner_w' => 30, 'inner_d' => 20, 'inner_h' => 12]])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $file->forceFill(['tool_params' => ['part_colors' => ['body' => ['code' => 'green', 'hex' => '#30a040'], 'lid' => ['code' => 'blue', 'hex' => '#2050b0']]] + $file->tool_params])->save();

        // the order starts by parts: the first colour follows the body, the lid takes the blue spool of that machine
        $order = $this->startOrder($this->user, 'file='.$uuid);
        $this->assertTrue($order->isByParts());
        $this->assertSame($green->id, self::picked($order, 'color'));
        $this->assertSame($blue->id, self::picked($order, 'part_color[lid]'));
        $this->assertSame(0, self::picked($order, 'part_color[body]'), 'the body is the main colour itself');

        // the colour asked for in the address ("print again") wins over the design; still by parts
        $order = $this->startOrder($this->user, 'file='.$uuid.'&color='.$white->id);
        $this->assertSame($white->id, self::picked($order, 'color'));
        $this->assertTrue($order->isByParts());
    }

    public function test_a_design_in_one_free_colour_starts_on_the_nearest_spool(): void
    {
        if (! app(ParametricGenerator::class)->available()) {
            $this->markTestSkipped('Python with manifold3d is not installed.');
        }
        // the S1 holds white; a blue spool joins it on another position
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $white = $s1->slots()->whereNotNull('farm_color_id')->firstOrFail()->color;
        $white->update(['hex' => '#F4F4F0']);
        $blue = FarmColor::whereHas('material', fn ($q) => $q->where('code', 'like', 'PLA%'))->where('id', '!=', $white->id)->firstOrFail();
        $blue->update(['hex' => '#1E4FA0', 'enabled' => true]);
        $s1->slots()->whereNull('farm_color_id')->orderBy('slot')->firstOrFail()->update(['farm_color_id' => $blue->id, 'remaining_g' => 800, 'enabled' => true]);

        // a plain box whose page gave it a free blue (the colour window of the tools returns hexes)
        $uuid = $this->actingAs($this->user)->postJson('/api/tools/param', ['kind' => 'box', 'params' => ['inner_w' => 30, 'inner_d' => 20, 'inner_h' => 12]])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $file->forceFill(['tool_params' => ['part_colors' => ['body' => ['code' => '#2050b0', 'hex' => '#2050b0']]] + $file->tool_params])->save();

        $this->assertSame($blue->id, self::picked($this->startOrder($this->user, 'file='.$uuid), 'color'), 'the order starts on the spool nearest to the design\'s colour');
        // the colour named in the address wins
        $this->assertSame($white->id, self::picked($this->startOrder($this->user, 'file='.$uuid.'&color='.$white->id), 'color'));
    }

    public function test_the_order_of_an_uploaded_file_says_what_the_check_found_and_a_design_of_ours_does_not(): void
    {
        $order = $this->order();
        // a closed cube that fits: one line, closed, with the facts under it
        $page = $this->actingAs($this->user)->get(route('farm.orders.show', $order))->assertOk();
        $page->assertSee('id="farm-model-check" data-status="ok"', false)->assertSee(__('check.head.ok'))->assertSee(__('check.watertight_ok'))->assertSee(__('check.disclaimer'));
        $this->assertStringNotContainsString('data-status="ok" class="border-t border-slate-100 px-4 py-3 text-sm" open', $page->getContent());

        // a model saved in metres (0.5 "mm"): an error, said open
        $tiny = $this->order(0.5);
        $this->actingAs($this->user)->get(route('farm.orders.show', $tiny))->assertOk()
            ->assertSee('data-status="error"', false)->assertSee(__('check.head.error'))->assertSee(__('check.units_tiny', ['size' => '0.5 × 0.5 × 0.5 mm']));

        // the thinnest carrying place, measured after the file is ready: under the advised thickness it is said, open, as advice
        config()->set('farm.upload_carry_advice_mm', 2.5);
        $file = $order->modelFile;
        $this->assertTrue(MeasureCarry::wanted($file), 'an upload nobody measured yet is waited for');
        $this->actingAs($this->user)->get(route('farm.orders.show', $order))->assertOk()->assertSee('data-pending', false);
        $file->forceFill(['mesh_report' => (array) $file->mesh_report + ['carry' => ['mm' => 1.37, 'z' => 25.3, 'longest' => 110]]])->save();
        $this->assertFalse(MeasureCarry::wanted($file->fresh()));
        $this->actingAs($this->user)->get(route('farm.orders.show', $order))->assertOk()->assertDontSee('data-pending', false)
            ->assertSee('data-status="advice"', false)->assertSee(__('check.thin_carry', ['t' => '1.4', 'z' => '25']))->assertSee(__('check.thin_carry.impact', ['min' => '2.5']));
        // thick enough, or not known: nothing is said
        $file->forceFill(['mesh_report' => ['carry' => ['mm' => null]] + (array) $file->mesh_report])->save();
        $this->actingAs($this->user)->get(route('farm.orders.show', $order))->assertOk()->assertSee('data-status="ok"', false)->assertDontSee('data-pending', false);

        // a design made by one of our tools is checked where it is made, not here
        $order->modelFile->forceFill(['origin' => 'tool', 'origin_ref' => 'cap'])->save();
        $this->actingAs($this->user)->get(route('farm.orders.show', $order))->assertOk()->assertDontSee('farm-model-check', false);
    }

    public function test_an_uploaded_file_is_measured_for_its_thinnest_carrying_place_once_it_is_ready(): void
    {
        config()->set('farm.upload_carry_advice_mm', 2.5);
        $file = ModelFile::where('uuid', $this->upload(20.0))->firstOrFail();
        // the job ran after the file was ready (the queue is sync here): the report has the place, or "not known" where python is missing
        $this->assertTrue($file->isReady());
        $this->assertArrayHasKey('carry', (array) $file->mesh_report);
        if (app(PythonTool::class)->available()) {
            $this->assertEqualsWithDelta(20.0, (float) $file->mesh_report['carry']['mm'], 1.0, 'a 20 mm cube carries itself by its whole section');
        }
        $this->assertFalse(MeasureCarry::wanted($file));
        // the cube is thick: the check says nothing of it
        $this->assertNotContains('thin_carry', array_column(ModelCheck::report($file)['items'], 'code'));
    }
}
