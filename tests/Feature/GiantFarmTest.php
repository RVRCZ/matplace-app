<?php

namespace Tests\Feature;

use App\Domain\Farm\Dispatcher;
use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GiantMap;
use App\Domain\Farm\GiantPlan;
use App\Domain\Farm\GiantPrints;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\Shipping;
use App\Domain\Farm\Wallet;
use App\Jobs\PrepareFarmOrder;
use App\Mail\FarmAdminAlert;
use App\Mail\FarmOrderStatus;
use App\Models\CreditTransaction;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmCommand;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterMaterial;
use App\Models\FarmPrintJob;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * A giant statue on the farm (docs/prompts/velka-socha.md §2): every part a small order of its own, taken by any machine
 * of its class that has the colour; the customer sees one order.
 */
class GiantFarmTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private FarmColor $white;

    /** @var array<string, array<string, string>> printer key → the headers of its agent */
    private array $auth = [];

    private int $minutesAhead = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['farm.settings.admin_email' => 'farm@example.com', 'farm.settings.giant_inquiry_from' => 0]);   // ordered straight, not by an inquiry (GiantInquiryTest)
        app()->setLocale('cs');
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->admin = User::factory()->create();
        $this->admin->setRole(User::ROLE_ADMIN, true);
        $this->white = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail()->slots()->where('slot', 2)->firstOrFail()->color;
        // two Kobras S1 and a Max, all with white on an agent, tuned alike
        FarmPrinterMaterial::query()->delete();
        foreach (['kobra-s1-01', 'kobra-s1-02', 'kobra-3-max-01'] as $key) {
            [$agent, $token] = FarmAgent::issue('agent '.$key);
            $printer = FarmPrinter::where('key', $key)->firstOrFail();
            $printer->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id, 'state' => 'idle', 'last_seen_at' => now(), 'bed_clear' => false]);
            $printer->slots()->where('slot', 2)->update(['farm_color_id' => $this->white->id, 'remaining_g' => 900, 'enabled' => true]);
            $this->auth[$key] = ['Authorization' => 'Bearer '.$token];
        }
    }

    /** A cut statue: four parts, two layers of two; with $big one part that fits the Max alone. */
    private function statue(bool $big = false, float $gramsEach = 8): FarmOrder
    {
        $disk = Storage::disk(ModelFile::DISK);
        $file = ModelFile::factory()->create(['origin' => 'tool', 'origin_ref' => 'life_size', 'status' => ModelFile::STATUS_READY]);
        $dir = dirname($file->storage_path);
        $map = $plates = $pieces = [];
        for ($n = 1; $n <= 4; $n++) {
            $size = $big && $n === 1 ? 300.0 : 20.0;
            $abs = $disk->path($dir.'/parts/piece_'.$n.'.stl');
            @mkdir(dirname($abs), 0777, true);
            MeshFixtures::cubeStl($abs, $size);
            $i = ($n - 1) % 2;
            $k = intdiv($n - 1, 2);
            $map[] = ['n' => $n, 'part' => 'piece_'.$n, 'cell' => [$i, 0, $k], 'lo' => [$i * 100, 0, $k * 100], 'hi' => [($i + 1) * 100, 100, ($k + 1) * 100], 'volume_mm3' => 8000];
            $plates[] = ['part' => 'piece_'.$n, 'slot_id' => 0, 'color_id' => $this->white->id, 'copies' => 1, 'n' => $n, 'layer' => $k, 'minutes' => 100 + $n, 'grams' => $gramsEach, 'dims' => ['x' => $size, 'y' => $size, 'z' => $size]];
            $pieces[] = ['name' => 'piece_'.$n, 'bbox' => [0, 0, 0, $size, $size, $size]];
        }
        $file->forceFill(['stl_path' => $dir.'/parts/piece_1.stl', 'bbox' => ['x' => 20, 'y' => 20, 'z' => 20], 'tool_params' => ['parts' => array_column($pieces, 'name'), 'pieces' => $pieces, 'report' => [
            'map' => $map, 'joint' => 'pins', 'pins' => 3, 'keys' => 0, 'hollow' => ['wall' => 3],
            'joints' => [['axis' => 'x', 'at' => 100, 'a' => 1, 'b' => 2, 'pins' => [[50, 50]], 'key' => null], ['axis' => 'z', 'at' => 100, 'a' => 1, 'b' => 3, 'pins' => [[50, 50], [60, 50]], 'key' => null]],
        ]]])->save();
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();

        return FarmOrder::factory()->create(['user_id' => $this->user->id, 'model_file_id' => $file->id, 'giant' => true, 'by_parts' => true, 'part_plates' => $plates, 'plates' => 4,
            'status' => FarmOrder::STATUS_PAID, 'paid_at' => now(), 'number' => 'F26-000900', 'farm_color_id' => $this->white->id, 'farm_material_id' => $this->white->farm_material_id,
            'farm_printer_id' => $s1->id, 'farm_printer_slot_id' => $s1->slots()->where('slot', 2)->value('id'), 'est_minutes' => 410, 'est_grams' => 4 * $gramsEach, 'delivery' => 'pickup',
            'price_total' => 1000, 'price' => ['total' => 1000, 'print_total' => 1000, 'net' => 826.4, 'fixed' => 100, 'time' => 426.4, 'material' => 300, 'inputs' => ['vat_percent' => 21]]]);
    }

    /** The money of the statue as the payment holds it. */
    private function hold(FarmOrder $order): void
    {
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 1000, 'currency' => 'CZK']);
        app(Wallet::class)->hold($order);
    }

    private function started(bool $big = false): FarmOrder
    {
        $order = $this->statue($big);
        app(GiantPrints::class)->start($order);

        return $order->refresh();
    }

    private function sync(string $key, string $state = 'idle', ?array $job = null)
    {
        return $this->postJson('/api/agent/sync', ['version' => '0.2.15', 'printers' => [['key' => $key, 'state' => $state, 'telemetry' => ['extruder' => 25], 'job' => $job]]], $this->auth[$key]);
    }

    private function clear(string $key): void
    {
        FarmPrinter::where('key', $key)->update(['bed_clear' => true, 'state' => 'idle']);
    }

    /** The machine's plate is clear: it takes what there is and prints it. */
    private function takes(string $key): ?FarmPrintJob
    {
        $this->clear($key);
        $cmd = $this->sync($key)->json('commands.0');
        if (! $cmd) {
            return null;
        }
        $this->postJson("/api/agent/commands/{$cmd['id']}/result", ['ok' => true], $this->auth[$key])->assertOk();
        $this->sync($key, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 5]);

        return FarmPrintJob::findOrFail($cmd['job_id']);
    }

    private function finishes(string $key, FarmPrintJob $job): void
    {
        $this->sync($key, 'idle', ['id' => $job->id, 'status' => 'done', 'progress' => 100, 'print_duration' => 3600, 'filament_used' => 2000]);
    }

    /** @return list<FarmAdminAlert> */
    private function alerts(string $needle = ''): array
    {
        return Mail::queued(FarmAdminAlert::class)->filter(fn (FarmAdminAlert $m) => $needle === '' || str_contains($m->subjectLine, $needle))->values()->all();
    }

    public function test_every_part_becomes_an_order_of_its_own_sliced_at_once_and_waits_for_the_approval(): void
    {
        $order = $this->started();

        $pieces = $order->pieces()->get();
        $this->assertCount(4, $pieces);
        $this->assertSame(['F26-000900-01', 'F26-000900-02', 'F26-000900-03', 'F26-000900-04'], $pieces->pluck('number')->all());
        foreach ($pieces as $p) {
            $this->assertSame(FarmOrder::STATUS_QUEUED, $p->status, (string) $p->error.' '.$p->error_detail);
            $this->assertTrue($p->isPiece());
            $this->assertNull($p->user_id);
            $this->assertNotNull($p->absoluteGcodePath());
            $this->assertEqualsWithDelta(20.0, (float) $p->check['piece_dims']['x'], 0.1);   // its own STL, not the file of all the parts
        }
        $this->assertSame(FarmOrder::STATUS_PAID, $order->status);
        $this->assertSame((int) $pieces->sum('est_minutes'), $order->est_minutes);   // the real numbers once all are sliced
        $this->assertArrayHasKey('pieces_sliced_at', $order->slice_params);
        // nothing prints before the operator approves it, however free the machines are
        $this->assertNull($this->takes('kobra-s1-01'));
        $this->assertSame('approval', app(Dispatcher::class)->estimate($order, app(FarmSettings::class))['blocked']);
        // asked twice, nothing happens twice
        app(GiantPrints::class)->start($order);
        $this->assertSame(4, $order->pieces()->count());
    }

    /** The whole way: the cut file is ordered and paid on the site, the parts print, the statue is done. */
    public function test_from_the_payment_to_the_last_part(): void
    {
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true]);
        $this->withoutMiddleware(ThrottleRequests::class);
        $path = sys_get_temp_dir().'/mp_giantfarm_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $parts = $map = [];
        foreach (['piece_1' => 60.0, 'piece_2' => 50.0, 'pins' => 20.0] as $name => $size) {
            $abs = Storage::disk(ModelFile::DISK)->path(dirname($file->storage_path).'/parts/'.$name.'.stl');
            @mkdir(dirname($abs), 0777, true);
            MeshFixtures::cubeStl($abs, $size);
            $parts[] = ['name' => $name, 'tris' => [0, 12], 'bbox' => [0, 0, 0, $size, $size, $size], 'volume_mm3' => $size ** 3, 'area_mm2' => 6 * $size ** 2];
        }
        foreach ([1, 2] as $n) {
            $map[] = ['n' => $n, 'part' => 'piece_'.$n, 'cell' => [0, 0, $n - 1], 'lo' => [0, 0, ($n - 1) * 60], 'hi' => [60, 60, $n * 60], 'layer' => $n - 1, 'volume_mm3' => 1];
        }
        $file->forceFill(['origin' => 'tool', 'origin_ref' => 'life_size', 'tool_params' => ['giant' => true, 'height_cm' => 100, 'parts' => array_column($parts, 'name'),
            'parts_bbox' => ['piece_1' => [60, 60, 60], 'piece_2' => [50, 50, 50], 'pins' => [20, 20, 20]], 'pieces' => $parts, 'report' => ['map' => $map, 'joints' => [], 'pins' => 2]]])->save();
        app(FarmSettings::class)->set('giant_deposit_from', 10);   // every statue pays a deposit

        $url = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'from' => 'tool'])->assertCreated()->json('url');
        $order = FarmOrder::where('token', basename($url))->firstOrFail();
        $this->assertTrue($order->isGiant());
        app(Wallet::class)->adjust($this->user, 5000, 'test', $this->user->id);
        $state = $this->getJson("/farm/orders/{$order->token}/status")->json();
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];
        $this->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total']])->assertOk();

        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_PAID, $order->status, (string) $order->error);
        $pieces = $order->pieces()->get();
        $this->assertSame(['piece_1', 'piece_2', 'pins'], $pieces->map(fn ($p) => $p->piecePart())->all());
        $this->assertSame([FarmOrder::STATUS_QUEUED], $pieces->pluck('status')->unique()->values()->all(), (string) $pieces->pluck('error_detail')->implode('|'));
        $this->assertEqualsWithDelta(60.0, (float) $pieces[0]->check['piece_dims']['x'], 0.1);
        $this->assertArrayHasKey('sliced_total', (array) $order->price);          // judged against the real slice
        $this->assertArrayHasKey('giant', (array) $order->price);
        $paidMail = $this->alerts($order->number);
        $this->assertCount(isset($order->price['hold']) ? 2 : 1, $paidMail);
        $this->assertNull($this->takes('kobra-s1-01'));

        $this->actingAs($this->admin)->post("/admin/farm/orders/{$order->token}/approve")->assertRedirect();
        for ($i = 0; $i < 6 && $order->refresh()->status !== FarmOrder::STATUS_DONE; $i++) {
            foreach (array_keys($this->auth) as $key) {
                if ($job = $this->takes($key)) {
                    $this->finishes($key, $job);
                }
            }
        }
        $this->assertSame(FarmOrder::STATUS_DONE, $order->status);
        $this->assertSame(3, $order->plates_done);
        // the deposit is paid, the rest is not: it does not leave yet (the rest before shipping or at pickup, Roman 5 Dec 2026)
        $this->assertGreaterThan(0, $order->restDue());
        $this->assertFalse($order->canMoveTo(FarmOrder::STATUS_HANDED_OVER));
        app(OrderFlow::class)->payRest($order);
        $this->assertSame(0.0, $order->refresh()->restDue());
        $this->assertTrue($order->canMoveTo(FarmOrder::STATUS_HANDED_OVER));
    }

    public function test_the_settings_of_the_giant_statues_are_saved(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/farm/settings')->assertOk()->assertSee('id="farm-giant-settings"', false);
        $this->assertStringContainsString('kobra-3-max-01', $page->getContent());
        $form = ['giant_bed' => 'kobra-3-max-01', 'giant_deposit_from' => 20000, 'topup_amounts' => '200, 500', 'qualities' => json_encode(config('farm.settings.qualities')), 'strengths' => json_encode(config('farm.settings.strengths')), 'shorts_publish_hour' => '18:00', 'terms_version' => '2026-10'];
        foreach (['max_upload_mb', 'daily_slices_per_user', 'min_model_mm', 'bed_margin_mm', 'hourly_rate', 'fixed_fee', 'min_price', 'vat_percent', 'rounding', 'topup_min', 'topup_max', 'generation_price', 'changeover_minutes', 'offline_after_seconds'] as $k) {
            $form[$k] = config('farm.settings.'.$k);
        }
        $this->actingAs($this->admin)->post(route('admin.farm.settings.save'), $form)->assertSessionHasNoErrors();
        $this->assertSame('kobra-3-max-01', app(FarmSettings::class)->get('giant_bed'));
        $this->assertEquals(20000, app(FarmSettings::class)->get('giant_deposit_from'));
    }

    public function test_the_slices_go_one_after_another_on_the_slow_queue(): void
    {
        Queue::fake();
        $order = $this->started();
        Queue::assertPushedOn('default', PrepareFarmOrder::class);
        Queue::assertPushed(PrepareFarmOrder::class, 1);
        app(GiantPrints::class)->watch();
        Queue::assertPushed(PrepareFarmOrder::class, 1);          // one is being sliced
        FarmOrder::where('parent_id', $order->id)->whereNotNull('stage')->toBase()->update(['updated_at' => now()->subHour()]);
        app(GiantPrints::class)->watch();
        Queue::assertPushed(PrepareFarmOrder::class, 2);          // lost with its worker: started again, the same part
        $this->assertSame([2, 0, 0, 0], $order->pieces()->pluck('slice_run')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_big_part_goes_to_the_max_and_the_parts_are_shared_by_the_classes(): void
    {
        Queue::fake();
        $order = $this->started(big: true);
        $keys = $order->pieces()->with('printer')->get()->map(fn ($p) => $p->printer->key)->all();
        $this->assertSame('kobra-3-max-01', $keys[0]);
        $this->assertContains('kobra-s1-01', $keys);
        // a colour only the Max holds: everything goes there
        FarmPrinter::where('key', '!=', 'kobra-3-max-01')->get()->each(fn ($p) => $p->slots()->update(['farm_color_id' => null]));
        $rows = app(GiantPrints::class)->plan($order, (array) $order->part_plates);
        $this->assertSame([FarmPrinter::where('key', 'kobra-3-max-01')->value('id')], array_values(array_unique(array_column($rows, 'printer_id'))));
    }

    public function test_many_machines_print_one_statue_and_it_is_done_with_the_last_part(): void
    {
        $order = $this->statue();
        $this->hold($order);
        app(GiantPrints::class)->start($order);
        $this->actingAs($this->admin)->post("/admin/farm/orders/{$order->token}/approve")->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);

        $a = $this->takes('kobra-s1-01');
        $b = $this->takes('kobra-s1-02');
        $c = $this->takes('kobra-3-max-01');
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertNotNull($c);
        $this->assertCount(3, array_unique([$a->farm_order_id, $b->farm_order_id, $c->farm_order_id]));
        // the part is the machine's now: its printer, its spool, its file
        $this->assertSame($b->farm_printer_id, $b->order->farm_printer_id);
        $this->assertSame($b->farm_printer_id, $b->order->slot->farm_printer_id);
        $this->get("/api/agent/jobs/{$b->id}/gcode", $this->auth['kobra-s1-02'])->assertOk();
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status);
        $this->assertSame(0, $order->plates_done);

        $this->finishes('kobra-s1-01', $a);
        $this->finishes('kobra-s1-02', $b);
        $this->assertSame(2, $order->refresh()->plates_done);
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->status);
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->assertOk()->json('giant');
        $this->assertSame([2, 4], [$state['done'], $state['total']]);
        $this->assertStringContainsString('Vytištěno 2 z 4 dílů', $state['text']);
        $this->assertNotNull($state['finish']);

        $this->finishes('kobra-3-max-01', $c);
        // the last one goes to the class it was sliced for
        $last = null;
        foreach (['kobra-s1-01', 'kobra-s1-02', 'kobra-3-max-01'] as $key) {
            if ($last = $this->takes($key)) {
                $this->finishes($key, $last);
                break;
            }
        }
        $this->assertNotNull($last);
        $order->refresh();
        $this->assertSame(4, $order->plates_done);
        $this->assertSame(FarmOrder::STATUS_DONE, $order->status);
        $this->assertSame(240, $order->actual_minutes);
        $this->assertSame(1, CreditTransaction::where('farm_order_id', $order->id)->where('type', CreditTransaction::TYPE_CAPTURE)->count());
        // the customer heard about one order, the operator one start and one end, not four
        $this->assertSame(1, Mail::queued(FarmOrderStatus::class)->filter(fn ($m) => $m->status === FarmOrder::STATUS_DONE)->count());
        $this->assertSame([], array_filter($this->alerts(), fn ($m) => str_contains($m->subjectLine, 'F26-000900-')));
        // handed over, the parts go with it
        app(OrderFlow::class)->move($order, FarmOrder::STATUS_HANDED_OVER, 'admin', $this->admin->id);
        $this->assertSame([FarmOrder::STATUS_HANDED_OVER], $order->pieces()->pluck('status')->unique()->values()->all());
    }

    public function test_a_part_goes_to_any_machine_of_its_class_and_never_to_another_class_or_two_machines(): void
    {
        $order = $this->started();
        app(OrderFlow::class)->approve($order, $this->admin->id);
        // every part sliced for the first S1
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $order->pieces()->update(['farm_printer_id' => $s1->id, 'farm_printer_slot_id' => $s1->slots()->where('slot', 2)->value('id')]);
        $this->assertNull($this->takes('kobra-3-max-01'));
        $job = $this->takes('kobra-s1-02');
        $this->assertNotNull($job);
        $next = $this->takes('kobra-s1-01');
        $this->assertNotSame($job->farm_order_id, $next->farm_order_id);
        // tuned differently: not the same class any more
        FarmPrinter::where('key', 'kobra-s1-02')->firstOrFail()->update(['process_overrides' => ['enable_support' => '0']]);
        $job->update(['status' => FarmPrintJob::STATUS_DONE]);
        $this->assertNull($this->takes('kobra-s1-02'));
    }

    public function test_customers_orders_go_first_and_a_paused_farm_holds_the_parts(): void
    {
        $order = $this->started();
        app(OrderFlow::class)->approve($order, $this->admin->id);
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $piece = $order->pieces()->first();
        Storage::disk('farm')->put('orders/x/print.gcode', 'G28');
        $other = FarmOrder::factory()->paid()->create(['farm_printer_id' => $s1->id, 'farm_printer_slot_id' => $piece->farm_printer_slot_id, 'farm_color_id' => $this->white->id, 'queued_at' => now(), 'gcode_path' => 'orders/x/print.gcode']);
        $this->assertSame($other->id, $this->takes('kobra-s1-01')->farm_order_id);

        config(['farm.state' => 'paused']);
        $this->assertNull($this->takes('kobra-s1-02'));
    }

    public function test_a_spool_without_enough_filament_starts_nothing_and_the_statue_reserves_no_spool(): void
    {
        $order = $this->statue(gramsEach: 5000);
        $slot = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail()->slots()->where('slot', 2)->firstOrFail();
        $this->assertSame(900.0, $slot->availableGrams());   // 20 kg of a statue do not sell the spool out
        app(GiantPrints::class)->start($order);
        app(OrderFlow::class)->approve($order->refresh(), $this->admin->id);
        FarmPrinter::all()->each(fn ($p) => $p->slots()->update(['remaining_g' => 1]));
        $this->assertNull($this->takes('kobra-s1-01'));
        $this->assertSame(1.0, $slot->refresh()->availableGrams());
    }

    public function test_a_stopped_part_waits_for_the_operator_and_the_rest_prints_on(): void
    {
        $order = $this->started();
        app(OrderFlow::class)->approve($order, $this->admin->id);
        $job = $this->takes('kobra-s1-01');
        $this->sync('kobra-s1-01', 'idle', ['id' => $job->id, 'status' => 'cancelled', 'progress' => 40, 'message' => 'stopped']);
        $piece = $job->order->refresh();
        $this->assertSame(FarmOrder::STATUS_STOPPED, $piece->status);
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status);
        $mail = $this->alerts('tisk zastaven, čeká na váš pokyn');
        $this->assertCount(1, $mail);
        $this->assertStringContainsString('Díl velké sochy F26-000900', implode("\n", $mail[0]->lines));
        $this->assertStringContainsString('customer@example.com', implode("\n", $mail[0]->lines));
        $this->assertNotNull($this->takes('kobra-s1-02'));
        // printed again on the operator's word
        $this->actingAs($this->admin)->post("/admin/farm/orders/{$piece->token}/reprint")->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $piece->refresh()->status);
        // … or sliced again for another machine
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/farm/orders/{$piece->token}/piece-again", ['printer' => $max->id])->assertRedirect()->assertSessionHas('status');
        $this->assertSame([$max->id, FarmOrder::STATUS_QUEUED], [$piece->refresh()->farm_printer_id, $piece->status]);
        $this->assertSame($max->id, $piece->slice_params['printer']['id']);
    }

    public function test_a_part_whose_slice_fails_tells_the_operator_and_the_others_are_sliced(): void
    {
        $order = $this->statue();
        Storage::disk(ModelFile::DISK)->delete(dirname($order->modelFile->storage_path).'/parts/piece_2.stl');
        app(GiantPrints::class)->start($order);
        $statuses = $order->pieces()->pluck('status')->all();
        $this->assertSame([FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_FAILED, FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_QUEUED], $statuses);
        $this->assertSame(FarmOrder::STATUS_PAID, $order->refresh()->status);
        $this->assertStringContainsString('ostatní díly sochy tisknou dál', implode("\n", $this->alerts('F26-000900-02')[0]->lines));
    }

    public function test_a_statue_cancelled_while_it_prints_keeps_the_printed_share_and_stops_its_parts(): void
    {
        $order = $this->statue();
        $this->hold($order);
        app(GiantPrints::class)->start($order);
        app(OrderFlow::class)->approve($order->refresh(), $this->admin->id);
        $a = $this->takes('kobra-s1-01');
        $this->finishes('kobra-s1-01', $a);
        $b = $this->takes('kobra-s1-02');
        app(OrderFlow::class)->move($order->refresh(), FarmOrder::STATUS_CANCELLED, 'user', $this->user->id);

        $statuses = $order->pieces()->pluck('status')->countBy()->all();
        $this->assertSame([FarmOrder::STATUS_CANCELLED => 3, FarmOrder::STATUS_DONE => 1], collect($statuses)->sortKeys()->all());
        $this->assertTrue(FarmCommand::where('farm_print_job_id', $b->id)->where('type', FarmCommand::TYPE_CANCEL)->exists());
        $price = $order->refresh()->price;
        $this->assertGreaterThan(25, $price['printed_percent']);
        $this->assertLessThan(30, $price['printed_percent']);
        $this->assertGreaterThan(121, $price['charged_on_cancel']);   // the fee and a quarter of the rest
        $this->assertNull($this->takes('kobra-3-max-01'));
    }

    public function test_a_stopped_statue_stops_its_parts_and_goes_on_with_them(): void
    {
        $order = $this->started();
        app(OrderFlow::class)->approve($order, $this->admin->id);
        $job = $this->takes('kobra-s1-01');
        app(OrderFlow::class)->stop($order->refresh(), 'operator', 'admin', $this->admin->id);
        $this->assertSame(FarmOrder::STATUS_STOPPED, $job->order->refresh()->status);
        $this->assertNull($this->takes('kobra-s1-02'));
        app(OrderFlow::class)->reprint($order->refresh(), $this->admin->id);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $job->order->refresh()->status);
        $this->assertNotNull($this->takes('kobra-s1-02'));
    }

    public function test_the_estimate_lays_the_parts_on_all_machines_of_their_class(): void
    {
        $order = $this->started();
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $order->pieces()->update(['farm_printer_id' => $s1->id, 'est_minutes' => 100, 'status' => FarmOrder::STATUS_QUEUED]);
        app(OrderFlow::class)->approve($order, $this->admin->id);
        $two = app(Dispatcher::class)->estimate($order->refresh(), app(FarmSettings::class));
        $this->assertNull($two['blocked']);
        $this->assertSame((int) ceil(2 * 107 + 10), $two['finish_in']);   // four parts on two machines: two each with one plate change
        FarmPrinter::where('key', 'kobra-s1-02')->update(['enabled' => false]);
        $this->assertSame(4 * 107 + 3 * 10, app(Dispatcher::class)->estimate($order, app(FarmSettings::class))['finish_in']);
    }

    public function test_the_parts_are_shared_out_anew_when_the_colour_is_loaded_into_more_machines(): void
    {
        FarmPrinter::where('key', '!=', 'kobra-3-max-01')->get()->each(fn ($p) => $p->slots()->update(['enabled' => false]));
        $order = $this->started();
        $max = FarmPrinter::where('key', 'kobra-3-max-01')->value('id');
        $this->assertSame([$max], $order->pieces()->pluck('farm_printer_id')->unique()->values()->all());
        $this->actingAs($this->admin)->post("/admin/farm/orders/{$order->token}/replan")->assertSessionHas('status', 'Rozdělení se nemění, žádný díl se neřeže znovu.');
        FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail()->slots()->where('slot', 2)->update(['enabled' => true]);
        $this->actingAs($this->admin)->post("/admin/farm/orders/{$order->token}/replan")->assertSessionHas('status', 'Rozděleno znovu, dílů k novému řezu: 2.');
        $pieces = $order->pieces()->get();
        $this->assertSame([FarmOrder::STATUS_QUEUED], $pieces->pluck('status')->unique()->values()->all());
        $this->assertSame(2, $pieces->where('farm_printer_id', $max)->count());
    }

    public function test_a_heavy_statue_is_not_sent_as_a_parcel(): void
    {
        $order = $this->statue(gramsEach: 5000);
        $shipping = app(Shipping::class);
        $this->assertNotContains(Shipping::POINT, $shipping->modes($order));
        $this->assertTrue($shipping->offer($order, 'CZK')['too_big']);
        $this->expectException(FarmRefusal::class);
        $shipping->destination(Shipping::POINT, ['name' => 'A', 'country' => 'CZ'], $order, 'CZK');
    }

    public function test_a_light_statue_may_go_as_a_parcel_and_may_always_be_agreed_on(): void
    {
        $order = $this->statue();
        $this->assertContains(Shipping::POINT, app(Shipping::class)->modes($order));
        $this->assertContains(Shipping::INDIVIDUAL, app(Shipping::class)->modes($order));
        $this->assertNotContains(Shipping::INDIVIDUAL, app(Shipping::class)->modes());
    }

    public function test_a_statue_never_goes_as_a_letter(): void
    {
        app(FarmSettings::class)->set('delivery_modes', [Shipping::POINT, Shipping::LETTER]);
        $order = $this->statue(gramsEach: 1);                  // light and small enough for an envelope
        $shipping = app(Shipping::class);
        $this->assertContains(Shipping::LETTER, $shipping->modes());
        $this->assertNotContains(Shipping::LETTER, $shipping->modes($order));
        $this->assertFalse($shipping->letterFits($order));
    }

    public function test_the_boxes_keep_the_weight(): void
    {
        config(['farm.giant.box_kg' => 10]);
        $boxes = GiantPlan::boxes([['name' => '#1', 'grams' => 6000], ['name' => '#2', 'grams' => 5000], ['name' => '#3', 'grams' => 3500], ['name' => '#4', 'grams' => 12000]]);
        $this->assertSame([['#1', '#3'], ['#2'], ['#4']], array_column($boxes, 'parts'));
    }

    public function test_the_assembly_plan_is_a_pdf_in_every_language(): void
    {
        $order = $this->started();
        foreach (['cs', 'en', 'es'] as $locale) {
            app()->setLocale($locale);
            $this->assertStringStartsWith('%PDF', app(GiantPlan::class)->pdf($order));
            $html = view('farm.giant_plan', ['order' => $order, 'front' => GiantMap::front($order->modelFile), 'layers' => GiantMap::layers($order->modelFile),
                'report' => [], 'joint' => 'pins', 'pins' => 3, 'keys' => 0, 'drains' => true, 'boxes' => GiantPlan::boxesOf($order)])->render();
            $this->assertStringNotContainsString('giant_farm.', $html);
            $this->assertStringContainsString('#1 + #3', $html);
        }
        app()->setLocale('cs');
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}/assembly.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(User::factory()->create())->get("/farm/orders/{$order->token}/assembly.pdf")->assertNotFound();
    }

    public function test_the_pages_show_the_statue_and_the_admin_sees_what_filament_is_missing(): void
    {
        $order = $this->statue(gramsEach: 1000);
        $this->actingAs($this->user)->get("/farm/orders/{$order->token}")->assertOk()->assertSee('id="farm-giant"', false);
        // 4.2 kg needed, 2.7 kg in the machines: 1.5 kg is missing
        $row = app(GiantPrints::class)->filament($order)[0];
        $this->assertEqualsWithDelta(1500, $row['missing_g'], 1);
        $this->actingAs($this->admin)->post("/admin/farm/colors/{$this->white->id}/stock", ['stock_spools' => 2])->assertRedirect();
        $this->assertSame(0.0, app(GiantPrints::class)->filament($order)[0]['missing_g']);

        app(GiantPrints::class)->start($order);
        $page = $this->actingAs($this->admin)->get("/admin/farm/orders/{$order->token}")->assertOk();
        $page->assertSee('data-giant-admin', false)->assertSee('F26-000900-04')->assertSee('montážní plán');
        $piece = $order->pieces()->first();
        $this->actingAs($this->admin)->get("/admin/farm/orders/{$piece->token}")->assertOk()->assertSee('data-piece-of', false);
        $this->actingAs($this->admin)->get('/admin/farm/orders')->assertOk()->assertSee('F26-000900')->assertDontSee('F26-000900-04');
        $this->actingAs($this->admin)->get('/admin/farm')->assertOk();
        // a guest's unpaid orders are swept after a week, the parts are not
        $order->pieces()->update(['status' => FarmOrder::STATUS_UPLOADED, 'created_at' => now()->subDays(30)]);
        $this->artisan('matplace:prune')->assertSuccessful();
        $this->assertSame(4, $order->pieces()->where('status', FarmOrder::STATUS_UPLOADED)->count());
    }
}
