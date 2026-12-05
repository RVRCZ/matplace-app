<?php

namespace Tests\Feature;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GiantPacking;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\PreSliceQuote;
use App\Domain\Farm\Wallet;
use App\Domain\Intake\IntakeRouter;
use App\Domain\Tools\CutPlanner;
use App\Domain\Tools\GiantStatue;
use App\Domain\Tools\ModelEditor;
use App\Jobs\PrepareFarmOrder;
use App\Models\AnonymousSession;
use App\Models\CreditTransaction;
use App\Models\FarmColor;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\IntakeRequest;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\ToolSeo;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * The giant statue (docs/AW.md, round 1): the page, the planes and the range of the preview, the fixed price of the pieces, the order with its
 * parts, the deposit and the rest, the approval, "write to me", the cut planner against the tool. The cut itself is the real Python tool (as in
 * ModelEditTest, skipped without it); the prices and the order do not depend on it: the file of a cut is made here by hand (a cube in storage, the
 * numbers of a cut in tool_params).
 */
final class GiantStatueTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        // these tests order a statue straight; above the inquiry line it is an inquiry instead (GiantInquiryTest)
        config(['farm.settings.giant_inquiry_from' => 0]);
    }

    private function upload(float $size = 20.0): ModelFile
    {
        $path = sys_get_temp_dir().'/mp_giant_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, $size);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');

        return ModelFile::where('uuid', $uuid)->firstOrFail();
    }

    /** The file of a cut of three pieces (two bodies and the pins), as the tool leaves it, with volumes that weigh over 15 kg. */
    private function giantFile(float $volume = 7_000_000.0, bool $giant = true): ModelFile
    {
        $f = $this->upload();
        $piece = fn (string $n, float $v, array $box) => ['name' => $n, 'tris' => [0, 12], 'bbox' => [0, 0, 0, ...$box], 'volume_mm3' => $v, 'area_mm2' => $v / 8];
        $f->forceFill(['origin' => 'tool', 'origin_ref' => 'life_size', 'tool_params' => ($giant ? ['giant' => true] : []) + [
            'height_cm' => 180, 'parts' => ['piece_1', 'piece_2', 'pins'],
            'parts_bbox' => ['piece_1' => [230.0, 220.0, 120.0], 'piece_2' => [200.0, 200.0, 100.0], 'pins' => [40.0, 40.0, 25.0]],
            'pieces' => [$piece('piece_1', $volume, [230, 220, 120]), $piece('piece_2', $volume, [200, 200, 100]), $piece('pins', 90_000.0, [40, 40, 25])],
            'report' => ['warnings' => ['thin_parts'], 'map' => [['n' => 1, 'part' => 'piece_1', 'cell' => [0, 0, 0], 'layer' => 0], ['n' => 2, 'part' => 'piece_2', 'cell' => [0, 0, 1], 'layer' => 1]]],
        ]])->save();

        return $f->refresh();
    }

    private function quote(ModelFile $f): array
    {
        return $this->actingAs($this->user)->getJson('/api/giant/'.$f->uuid.'/quote')->assertOk()->json('quote');
    }

    private function order(ModelFile $f, array $more = []): FarmOrder
    {
        $this->assertTrue($f->refresh()->isReady(), $f->status.' '.$f->error);
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $f->uuid, 'from' => 'tool'] + $more);
        $this->assertSame(201, $r->status(), $r->getContent());

        return FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
    }

    private function pay(FarmOrder $order): TestResponse
    {
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];

        return $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total']]);
    }

    private function credit(float $amount): void
    {
        app(Wallet::class)->adjust($this->user, $amount, 'test', $this->user->id);
    }

    private function balance(): float
    {
        return app(Wallet::class)->balance($this->user->refresh())->amount;
    }

    private function depositFrom(float $czk): void
    {
        app(FarmSettings::class)->set('giant_deposit_from', $czk);
    }

    // ── 1: the page ────────────────────────────────────────────────────────────────────────────────

    public function test_the_page_renders_in_three_languages_and_is_in_the_catalogue(): void
    {
        foreach (['cs' => '/tools/giant', 'en' => '/en/tools/giant', 'es' => '/es/tools/giant'] as $lang => $path) {
            app()->setLocale($lang);
            $page = $this->get($path)->assertOk()->assertSee(__('tools.giant.title'))->assertSee(__('giant.lead'))->assertSee('data-module="giant"', false)->assertSee('window.MP_GIANT', false)
                // the shared upload helper needs its routes on this page too (a file could not be uploaded without them, 1 Dec 2026)
                ->assertSee('window.MP_ROUTES', false)->assertSee('uploads: '.json_encode(route('api.uploads.store')), false)
                ->assertSee('giant-drop', false)->assertSee(__('giant.way.photo'))->assertSee(__('giant.way.file'))->assertSee(__('giant.way.mine'))->assertSee('giant-price-amount', false)
                ->assertSee('data-bar-price', false);
            $this->assertDoesNotMatchRegularExpression('/>\s*(giant|tools|toolpage|param)\.[a-z_.]+\s*</', $page->getContent(), $lang);
            $this->assertNotSame('giant.lead', __('giant.lead'));
        }
        app()->setLocale('cs');
        $this->get('/tools')->assertOk()->assertSee(route('tools.giant'));
        $this->assertArrayHasKey('giant', config('tools'));
        $this->assertSame(['figure', 'life_size', 'split'], config('landing.next.giant.related'));
        $this->assertContains('giant', ToolSeo::tools());
        $this->assertSame(300, (int) config('farm.giant.max_height_cm'));
        // not in the home page's router (the owner decides that in the next round)
        $this->assertArrayNotHasKey('giant', IntakeRouter::TOOLS);
    }

    // ── 2: the planes and the range ────────────────────────────────────────────────────────────────

    public function test_the_plan_gives_the_planes_of_the_cut_from_the_bed_of_the_setting_then_of_the_largest_machine(): void
    {
        $src = $this->upload(100.0);
        $printer = FarmPrinter::where('enabled', true)->orderBy('id')->firstOrFail();
        $printer->forceFill(['bed_x' => 150, 'bed_y' => 150, 'bed_z' => 150])->save();
        app(FarmSettings::class)->set('giant_bed', $printer->key);
        $margin = 2 * (float) app(FarmSettings::class)->get('bed_margin_mm');

        $r = $this->actingAs($this->user)->getJson('/api/giant/plan?source='.$src->uuid.'&height_cm=50')->assertOk();
        $this->assertEqualsWithDelta(150 - $margin, $r->json('bed.x'), 0.01);
        $this->assertSame(150, (int) $r->json('bed.z'));
        $planes = $r->json('planes');
        $this->assertNotNull($planes, $r->getContent());
        $this->assertSame((count($planes['x']) + 1) * (count($planes['y']) + 1) * (count($planes['z']) + 1), $r->json('parts_max'));
        $this->assertEquals($planes, CutPlanner::planes([500, 500, 500], [150 - $margin, 150 - $margin, 150]));
        $this->assertFalse($r->json('too_many'));
        $this->assertSame(3.0, (float) $r->json('wall'));                                        // 50 cm: 3 mm; the wall follows the height

        // a bed nothing fits in many cuts: more than 99 pieces
        $printer->forceFill(['bed_x' => 60, 'bed_y' => 60, 'bed_z' => 60])->save();
        $this->actingAs($this->user)->getJson('/api/giant/plan?source='.$src->uuid.'&height_cm=300')->assertOk()->assertJsonPath('too_many', true)->assertJsonPath('range', null);

        // no setting: the farm's largest bed, never 420 or 250 written in the code
        app(FarmSettings::class)->set('giant_bed', '');
        $printer->forceFill(['bed_x' => 333, 'bed_y' => 333, 'bed_z' => 333])->save();
        FarmPrinter::where('id', '!=', $printer->id)->update(['bed_x' => 200, 'bed_y' => 200, 'bed_z' => 200]);
        $bed = $this->actingAs($this->user)->getJson('/api/giant/plan?source='.$src->uuid.'&height_cm=100')->assertOk()->json('bed');
        $this->assertEqualsWithDelta(333 - $margin, $bed['x'], 0.01);
        // the price range from the surface: a range, above zero, and the same function as the order's
        $plan = $this->actingAs($this->user)->getJson('/api/giant/plan?source='.$src->uuid.'&height_cm=100')->assertOk();
        $range = $plan->json('range');
        $this->assertNotNull($range, json_encode([$plan->json('too_many'), $plan->json('planes'), $src->refresh()->volume_mm3, $src->area_mm2, FarmPrinter::where('enabled', true)->count(), $plan->json('bed')]));
        $this->assertGreaterThan(0, $range['total'][0]);
        $this->assertGreaterThan($range['total'][0], $range['total'][1]);
        $this->assertGreaterThan(0, $range['parts']);
        // the page's heights are the config's: a height beyond the maximum is brought back to it
        $this->assertEquals(300, $this->actingAs($this->user)->getJson('/api/giant/plan?source='.$src->uuid.'&height_cm=999')->json('height_cm'));
    }

    // ── 3: the fixed price after the cut ───────────────────────────────────────────────────────────

    public function test_the_quote_is_the_sum_of_the_pieces_with_days_boxes_parcel_and_the_deposit(): void
    {
        $f = $this->giantFile();
        $q = $this->quote($f);
        $material = FarmMaterial::where('code', $q['material'])->firstOrFail();
        $density = (float) $material->density > 0 ? (float) $material->density : 1.24;
        $grams = round(7_000_000 / 1000 * $density, 1) * 2 + round(90_000 / 1000 * $density, 1);
        $this->assertSame(3, $q['parts']);
        $this->assertEqualsWithDelta($grams, $q['grams'], 0.5);
        $this->assertGreaterThan(15000, $q['grams']);
        $this->assertFalse($q['parcel']);                                                    // over 15 kg: a pallet or pick-up
        $this->assertSame((int) ceil($q['grams'] / 10000), $q['boxes']);
        $this->assertSame(GiantPacking::boxes($q['grams']), $q['boxes']);
        $swap = (int) app(FarmSettings::class)->get('changeover_minutes');
        $this->assertSame(GiantStatue::days($q['minutes'], $q['parts'], $q['machines']), $q['days']);
        $this->assertSame((int) max(1, ceil(($q['minutes'] + $q['parts'] * $swap) / ($q['machines'] * 1440))), $q['days']);
        $this->assertSame(['thin_parts'], $q['warnings']);
        // the sum of the pieces by hand: the same numbers as PreSliceQuote's
        $printer = FarmPrinter::where('key', 'like', '%')->get()->first(fn ($p) => PreSliceQuote::family($p) !== null) ?? FarmPrinter::first();
        $rows = app(PreSliceQuote::class)->partRows($f, $printer, $material);
        $this->assertCount(3, $rows);
        $this->assertSame(['piece_1', 'piece_2', 'pins'], array_column($rows, 'part'));

        // the deposit: above the line 60 %, in whole crowns up; below the line, and with the setting at 0, none
        $this->depositFrom(1);
        $d = $this->quote($f)['deposit'];
        $this->assertSame(0.6, (float) $d['share']);
        $this->assertSame((float) ceil($q['total'] * 0.6), (float) $d['amount']);
        $this->assertEqualsWithDelta($q['total'] - $d['amount'], $d['rest'], 0.01);
        $this->depositFrom(10_000_000);
        $this->assertNull($this->quote($f)['deposit']);
        $this->depositFrom(0);
        $this->assertNull($this->quote($f)['deposit']);
        // a light statue goes as a parcel
        $light = $this->giantFile(300_000.0);
        $this->assertTrue($this->quote($light)['parcel']);
        // the price of a statue is never the statue's tier of a photo's figure
        $this->assertArrayNotHasKey('statue', (array) FarmOrder::first()?->price);
    }

    public function test_the_machines_are_counted_from_the_farm_and_a_heavy_part_is_floored_by_the_throughput(): void
    {
        $f = $this->giantFile();
        $q = $this->quote($f);
        $this->assertGreaterThanOrEqual(1, $q['machines']);
        $this->assertLessThanOrEqual((int) config('farm.giant.days_machines'), $q['machines']);
        $enabled = FarmPrinter::where('enabled', true)->count();
        $this->assertLessThanOrEqual($enabled, $q['machines']);
        // fewer machines, more days: the same pieces on a farm of one machine
        if ($q['machines'] > 1) {
            FarmPrinter::where('enabled', true)->where('id', '!=', FarmPrinter::where('enabled', true)->orderBy('id')->value('id'))->update(['enabled' => false]);
            $one = $this->quote($f);
            $this->assertSame(1, $one['machines']);
            $this->assertGreaterThanOrEqual($q['days'], $one['days']);
            $this->assertSame(GiantStatue::days($one['minutes'], $one['parts'], 1), $one['days']);
        }
        // the cap of the farm side: max_printers
        config(['farm.giant.max_printers' => 1]);
        $this->assertSame(1, app(OrderService::class)->giantMachines(null, null, null));
        config(['farm.giant.max_printers' => 0]);
        // the minutes of a heavy part: never under grams / g_per_hour
        $printer = FarmPrinter::first();
        $material = FarmMaterial::where('code', $q['material'])->firstOrFail();
        $rows = app(PreSliceQuote::class)->partRows($f, $printer, $material);
        foreach ($rows as $row) {
            $this->assertGreaterThanOrEqual(floor($row['grams'] / (float) config('farm.giant.g_per_hour') * 60), $row['minutes'], $row['part']);
        }
        $this->assertGreaterThanOrEqual(13000, $rows[0]['minutes']);                       // ~8.7 kg at 40 g/h
        // 38 kg on ten machines: about four days; on two, about twenty
        $this->assertSame(4, GiantStatue::days(38000 / 40 * 60, 0, 10));
        $this->assertSame(20, GiantStatue::days(38000 / 40 * 60, 0, 2));
    }

    // ── 4: the order ───────────────────────────────────────────────────────────────────────────────

    public function test_the_order_of_a_cut_is_a_giant_by_parts_with_a_plate_for_every_piece_and_the_price_of_the_page(): void
    {
        $f = $this->giantFile();
        $plain = $this->giantFile(7_000_000.0, false);
        $q = $this->quote($f);
        Queue::fake();
        $order = $this->order($f)->refresh();
        $this->assertTrue($order->isGiant());
        $this->assertTrue($order->isByParts());
        $this->assertSame(FarmOrder::KIND_PRINT, $order->kind);
        $this->assertSame(3, $order->plates);
        $plates = $order->partPlates();
        $this->assertSame(['piece_1', 'piece_2', 'pins'], array_column($plates, 'part'));
        $this->assertSame([1, 2, null], array_column($plates, 'n'));
        $this->assertSame([0, 1, null], array_column($plates, 'layer'));
        $this->assertSame([230.0, 220.0, 120.0], array_values(array_map('floatval', $plates[0]['dims'])));
        $this->assertEqualsWithDelta(array_sum(array_column($plates, 'minutes')), $order->est_minutes, 0.5);
        $this->assertEqualsWithDelta(array_sum(array_column($plates, 'grams')), $order->est_grams, 0.5);
        $this->assertEqualsWithDelta($q['total'], (float) $order->price_total, 0.001);                   // the price of the page to the haler
        $this->assertSame(1, $order->copies);
        $this->assertSame(3, $order->price['giant']['parts']);
        // a machine takes the largest piece, not the whole file: the order can be paid whatever the spool
        $this->assertNotEmpty($this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json('colors'));
        // the page says the deposit and the approval, under their own keys (the round 2's `giant` is the pieces' progress)
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $this->assertArrayHasKey('giant_quote', $state);
        $this->assertTrue($state['giant_quote']['approval']);
        $this->assertSame(3, $state['giant_quote']['parts']);
        // one statue only: two copies, a changed size are refused
        $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $f->uuid, 'from' => 'tool', 'copies' => 2])->assertStatus(422)->assertJsonPath('error', 'giant_one');
        // nor can the order page undo the cut: "parts off" is ignored, two copies or another size are refused (OrderService::reslice)
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'by_parts' => false])->assertOk();
        $this->assertTrue($order->refresh()->isByParts());
        $this->assertCount(3, $order->partPlates());
        $this->assertEqualsWithDelta($q['total'], (float) $order->price_total, 0.001);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'copies' => 2])->assertStatus(422)->assertJsonPath('error', 'giant_one');
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/reslice", ['quality' => 'standard', 'strength' => 'standard', 'scale' => 2])->assertStatus(422)->assertJsonPath('error', 'giant_one');
        // the cut of /tools/edit is no giant: its order is an ordinary one
        $this->assertFalse(GiantStatue::isGiantFile($plain));
        $this->assertFalse($this->order($plain)->isGiant());
        // and the admin's page of a giant order does not fall over
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get(route('admin.farm.orders.show', $order))->assertOk();
    }

    // ── 5: the money ───────────────────────────────────────────────────────────────────────────────

    public function test_the_deposit_is_held_the_rest_is_paid_later_one_capture_covers_both_and_a_cancel_gives_both_back(): void
    {
        $f = $this->giantFile();
        $this->depositFrom((float) ($this->quote($f)['total'] - 1));
        Queue::fake();
        $order = $this->order($f)->refresh();
        $total = (float) $order->price_total;
        $deposit = $order->price['giant']['deposit'];
        $this->assertNotNull($deposit);
        $this->credit(3 * $total + 100);
        $start = $this->balance();

        $this->pay($order)->assertOk();
        $order->refresh();
        $this->assertNotNull($order->paid_at);
        $this->assertEqualsWithDelta($start - $deposit['amount'], $this->balance(), 0.001);               // only the deposit is held
        $this->assertEqualsWithDelta($deposit['rest'], $order->restDue(), 0.001);
        $this->assertEqualsWithDelta($deposit['amount'], $order->dueNow(), 0.001);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $this->assertEqualsWithDelta($deposit['rest'], $state['deposit']['rest'], 0.001);

        // the rest: refused when the page showed another amount, then paid
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/rest", ['expected' => $deposit['rest'] + 5])->assertStatus(422)->assertJsonPath('error', 'price_changed');
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/rest", ['expected' => $deposit['rest']])->assertOk();
        $order->refresh();
        $this->assertEqualsWithDelta($start - $total, $this->balance(), 0.001);
        $this->assertSame(0.0, $order->restDue());
        $this->assertEqualsWithDelta($total, $order->dueNow(), 0.001);
        $this->assertNotNull($order->price['giant']['deposit']['rest_paid_at']);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/rest", [])->assertStatus(422);        // once

        // the print is done: one capture covers deposit and rest
        app(Wallet::class)->capture($order);
        $this->assertEqualsWithDelta($start - $total, $this->balance(), 0.001);
        $this->assertSame(1, CreditTransaction::where('farm_order_id', $order->id)->where('type', 'capture')->count());

        // another order cancelled after its deposit: the deposit goes back
        $second = $this->order($f)->refresh();
        $before = $this->balance();
        $this->pay($second)->assertOk();
        $this->assertLessThan($before, $this->balance());
        $this->actingAs($this->user)->postJson("/farm/orders/{$second->token}/cancel")->assertOk();
        $this->assertEqualsWithDelta($before, $this->balance(), 0.001);
    }

    public function test_below_the_line_or_with_the_setting_at_zero_the_whole_price_is_held_as_ever(): void
    {
        $f = $this->giantFile(300_000.0);
        $plainFile = $this->giantFile(300_000.0, false);                  // made before the queue is faked: its processing is a job
        $this->depositFrom(10_000_000);
        Queue::fake();
        $order = $this->order($f)->refresh();
        $this->assertNull($order->price['giant']['deposit']);
        $this->assertSame((float) $order->price_total, $order->dueNow());
        $this->assertSame(0.0, $order->restDue());
        $this->credit((float) $order->price_total + 10);
        $before = $this->balance();
        $this->pay($order)->assertOk();
        $this->assertEqualsWithDelta($before - (float) $order->price_total, $this->balance(), 0.001);
        // an ordinary order never has a rest
        $plain = $this->order($plainFile)->refresh();
        $this->assertSame(0.0, $plain->restDue());
        $this->assertSame((float) $plain->price_total, $plain->dueNow());
    }

    // ── 6: the approval ────────────────────────────────────────────────────────────────────────────

    public function test_a_paid_giant_order_waits_for_the_operator_and_the_approval_queues_it(): void
    {
        $f = $this->giantFile(300_000.0);
        Queue::fake();
        $order = $this->order($f)->refresh();
        $this->credit((float) $order->price_total + 10);
        $this->pay($order)->assertOk();
        $order->refresh();
        $this->assertTrue($order->waitsForOperator(false));
        $this->assertNull($order->approved_at);
        // the safety net of round 1: the paid order is prepared the way an order by parts is, and stays paid until approved
        Queue::assertPushed(PrepareFarmOrder::class);
        $admin = User::factory()->create(['email' => 'admin2@example.com']);
        $admin->setRole(User::ROLE_ADMIN, true);
        $order->forceFill(['status' => FarmOrder::STATUS_PAID])->save();
        app(OrderFlow::class)->approve($order->refresh(), $admin->id);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);
    }

    // ── 7: "write to me" and the cut over the limit ────────────────────────────────────────────────

    public function test_write_to_me_is_kept_without_a_mail_and_a_cut_over_the_limit_is_refused(): void
    {
        $this->post('/api/giant/later', ['email' => 'visitor@example.com', 'consent' => 1, 'text' => '180 cm'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(1, IntakeRequest::where('status', IntakeRequest::STATUS_LATER)->where('email', 'visitor@example.com')->count());
        Mail::assertNothingSent();
        $this->postJson('/api/giant/later', ['email' => 'visitor@example.com'])->assertStatus(422);

        $src = $this->upload(100.0);
        FarmPrinter::query()->update(['bed_x' => 60, 'bed_y' => 60, 'bed_z' => 60]);
        app(FarmSettings::class)->set('giant_bed', '');
        $this->actingAs($this->user)->postJson('/api/giant/cut', ['source' => $src->uuid, 'height_cm' => 300])->assertStatus(422)->assertJsonPath('error', 'too_many_pieces');
        // the visitor's own earlier designs: the cube is listed, a giant cut is not
        $this->giantFile();
        $mine = $this->actingAs($this->user)->getJson('/api/giant/mine')->assertOk()->json('files');
        $this->assertCount(1, $mine);
        $this->assertSame($src->uuid, $mine[0]['uuid']);
    }

    public function test_a_guest_has_a_few_cuts_a_day_an_account_more(): void
    {
        config(['farm.giant.cuts_guest' => 3, 'farm.giant.cuts_user' => 10]);
        $giant = app(GiantStatue::class);
        $session = AnonymousSession::create(['token' => 'giant-test-'.uniqid()]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($giant->allowCut($session, null));
        }
        $this->assertFalse($giant->allowCut($session, null));
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($giant->allowCut(null, $this->user));
        }
        $this->assertFalse($giant->allowCut(null, $this->user));
    }

    // ── 8: the planner against the tool ────────────────────────────────────────────────────────────

    public function test_the_cut_planner_gives_the_planes_python_gives_on_three_boxes(): void
    {
        if (! app(ModelEditor::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
        foreach ([[50.0, 50.0, 100.0, 100], [80.0, 40.0, 60.0, 150], [60.0, 60.0, 60.0, 200]] as [$w, $d, $h, $cm]) {
            $path = sys_get_temp_dir().'/mp_plan_'.uniqid().'.stl';
            $v = [[0, 0, 0], [$w, 0, 0], [$w, $d, 0], [0, $d, 0], [0, 0, $h], [$w, 0, $h], [$w, $d, $h], [0, $d, $h]];
            $faces = [[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [2, 3, 7], [2, 7, 6], [0, 4, 7], [0, 7, 3], [1, 2, 6], [1, 6, 5]];
            $fh = fopen($path, 'wb');
            fwrite($fh, str_pad('box', 80, "\0").pack('V', count($faces)));
            foreach ($faces as [$a, $b, $c]) {
                fwrite($fh, pack('f3', 0, 0, 0).pack('f3', ...$v[$a]).pack('f3', ...$v[$b]).pack('f3', ...$v[$c]).pack('v', 0));
            }
            fclose($fh);
            $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'box.stl', null, null, true)])->assertCreated()->json('file.uuid');
            $a = $this->actingAs($this->user)->postJson('/api/files/'.$uuid.'/edit/analysis', ['op' => 'life_size', 'height_cm' => $cm, 'bed' => 'custom', 'bed_x' => 410, 'bed_y' => 400, 'bed_z' => 420])->assertOk()->json('analysis');
            $f = $cm * 10 / $h;
            $mine = CutPlanner::planes([$w * $f, $d * $f, $h * $f], $a['bed']);
            $this->assertNotNull($a['planes']);
            foreach (['x', 'y', 'z'] as $axis) {
                $this->assertCount(count($a['planes'][$axis]), $mine[$axis], "$axis of {$w}x{$d}x{$h}");
                foreach ($mine[$axis] as $i => $at) {
                    $this->assertEqualsWithDelta($a['planes'][$axis][$i], $at, 0.02);
                }
            }
        }
    }

    /**
     * The file of a cut is every piece laid out in a row: metres long, a volume of nonsense. The order is still priced before the
     * slice, piece by piece (prod order 613, 1 Dec 2026: the page fell back to the rough range, 44 million crowns and 437 894 hours).
     */
    public function test_a_giant_order_is_quoted_although_its_file_is_metres_long(): void
    {
        $f = $this->giantFile();
        $f->forceFill(['bbox' => ['x' => 8466.84, 'y' => 70739.29, 'z' => 5860.8], 'volume_mm3' => 92573903801.591])->save();
        $order = $this->order($f);

        $this->assertTrue($order->isGiant());
        $this->assertTrue($order->quotable());
        $this->assertTrue(OrderService::quoting($order));
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertTrue($state['quote']);
        $this->assertNotNull($order->fresh()->price['giant'] ?? null, 'the price of the statue is on the order');
        $this->assertLessThan(1_000_000, (float) $state['total'], 'a price of a statue, not of the row of pieces');
    }

    /**
     * A statue is printed in one colour: the page offers no colour per piece, and spools a page names per part anyway are not
     * taken at the payment – every piece prints in the chosen colour (Roman, 2 Dec 2026: order 613 offered copper and red).
     */
    public function test_a_giant_statue_is_one_colour_whatever_a_page_names_per_part(): void
    {
        $f = $this->giantFile(300_000.0);
        $this->depositFrom(10_000_000);
        Queue::fake();
        $order = $this->order($f)->refresh();
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertFalse($state['by_parts']);
        $this->assertSame([], $state['parts']);

        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];
        $main = FarmPrinterSlot::findOrFail($color['slot']);
        // a second spool of another colour in the same machine, the kind of choice the page offered per part
        $other = $main->replicate();
        $other->forceFill(['slot' => (int) FarmPrinterSlot::where('farm_printer_id', $main->farm_printer_id)->max('slot') + 1,
            'farm_color_id' => FarmColor::where('id', '!=', $main->farm_color_id)->where('farm_material_id', $main->color->farm_material_id)->value('id')])->save();
        $this->assertNotNull($other->farm_color_id);
        $parts = collect($order->partPlates())->mapWithKeys(fn ($p, $i) => [$p['part'] => $i === 1 ? $other->id : $main->id])->all();

        $this->credit((float) $order->price_total + 10);
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $main->id, 'delivery' => 'pickup', 'terms' => true,
            'expected_total' => $color['total'], 'part_slots' => $parts])->assertOk();
        $colors = array_unique(array_map('intval', array_column($order->refresh()->partPlates(), 'color_id')));
        $this->assertSame([(int) $main->farm_color_id], array_values($colors), 'every piece in the chosen colour');
    }
}
