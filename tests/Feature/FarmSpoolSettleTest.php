<?php

namespace Tests\Feature;

use App\Models\FarmAgent;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\FarmPrintJob;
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
 * The spools get lighter by what really left them, job by job (Roman, 12 Dec 2026: "potřebujeme, aby se odečítalo podle
 * reálné spotřeby, i když se tisk nepovede, ale něco se vytiskne"). Until then only a finished order took anything: a
 * print that failed at 80 % left the spool as full in the books as before it.
 */
class FarmSpoolSettleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['farm.settings.admin_email' => 'farm@example.com']);
        app()->setLocale('cs');
        $this->user = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->setRole(User::ROLE_ADMIN, true);
    }

    /** @return array{0: FarmPrinter, 1: array<string,string>} */
    private function agentPrinter(): array
    {
        [$agent, $token] = FarmAgent::issue('test agent');
        $printer = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $printer->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id]);

        return [$printer, ['Authorization' => 'Bearer '.$token]];
    }

    private function sync(array $headers, string $state = 'idle', ?array $job = null)
    {
        return $this->postJson('/api/agent/sync', ['version' => '0.2.16', 'printers' => [['key' => 'kobra-s1-01', 'state' => $state, 'telemetry' => ['extruder' => 215.2], 'job' => $job]]], $headers);
    }

    /** A paid order in one colour, its spool at 800 g. @return array{0: FarmOrder, 1: FarmPrinterSlot} */
    private function paid(array $auth): array
    {
        $this->sync($auth);
        $path = sys_get_temp_dir().'/mp_spool_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'part.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $order = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
        $this->actingAs($this->user)->post('/account/credit', ['amount' => 1000])->assertRedirect();
        $this->postJson('/webhooks/payments/fake', ['ref' => Payment::latest('id')->firstOrFail()->gateway_ref, 'paid' => true], ['X-Fake-Signature' => 'fake'])->assertOk();
        $state = $this->actingAs($this->user)->getJson("/farm/orders/{$order->token}/status")->json();
        $color = collect($state['colors'])->firstWhere('slot', $state['slot']) ?? $state['colors'][0];
        $this->actingAs($this->user)->postJson("/farm/orders/{$order->token}/pay", ['slot' => $color['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $color['total']])->assertOk();
        $order->refresh();
        $this->assertGreaterThan(1.0, (float) $order->est_grams);
        $slot = FarmPrinterSlot::findOrFail($order->farm_printer_slot_id);
        $slot->update(['remaining_g' => 800]);

        return [$order, $slot];
    }

    /** The order's next start, taken by the agent and printing. */
    private function start(FarmPrinter $printer, array $auth): FarmPrintJob
    {
        $printer->refresh()->update(['bed_clear' => true]);
        $cmd = $this->sync($auth)->json('commands.0');
        $this->assertSame('start', $cmd['type']);
        $this->postJson("/api/agent/commands/{$cmd['id']}/result", ['ok' => true], $auth)->assertOk();
        $this->sync($auth, 'printing', ['id' => $cmd['job_id'], 'status' => 'printing', 'progress' => 0]);

        return FarmPrintJob::findOrFail($cmd['job_id']);
    }

    private function left(FarmPrinterSlot $slot): float
    {
        return round(800 - (float) $slot->refresh()->remaining_g, 1);
    }

    public function test_a_print_stopped_on_the_way_takes_what_it_printed_and_the_reprint_takes_the_whole_print(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        [$order, $slot] = $this->paid($auth);
        $est = (float) $order->est_grams;
        $job = $this->start($printer, $auth);

        // stopped on the printer's screen at 40 %: the printer says nothing of filament, so the printed share of the slice
        $this->sync($auth, 'printing', ['id' => $job->id, 'status' => 'printing', 'progress' => 40]);
        $this->sync($auth, 'idle', ['id' => $job->id, 'status' => 'cancelled', 'progress' => 40, 'message' => '']);
        $this->assertSame(FarmOrder::STATUS_STOPPED, $order->refresh()->status);
        $part = round($est * 0.4, 1);
        $this->assertSame($part, $job->refresh()->spool_grams);
        $this->assertSame($part, $this->left($slot));

        // said again, and the order cancelled and printed again: the stopped job is not taken twice
        $this->sync($auth, 'idle', ['id' => $job->id, 'status' => 'cancelled', 'progress' => 40, 'message' => '']);
        $this->assertSame($part, $this->left($slot));

        $this->actingAs($this->admin)->post(route('admin.farm.orders.reprint', $order))->assertRedirect();
        $again = $this->start($printer, $auth);
        $this->assertNotSame($job->id, $again->id);
        $this->sync($auth, 'idle', ['id' => $again->id, 'status' => 'done', 'progress' => 100]);
        $this->assertSame(FarmOrder::STATUS_DONE, $order->refresh()->status);
        // the finished print took the slice's grams once: with its job, and nothing more with the order
        $this->assertSame($est, $again->refresh()->spool_grams);
        $this->assertSame(round($part + $est, 1), $this->left($slot));
    }

    public function test_a_failed_print_believes_the_printer_only_when_its_number_can_be_true(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        [$order, $slot] = $this->paid($auth);
        $est = (float) $order->est_grams;
        $perGram = 1000 / (M_PI * 0.875 ** 2 * (float) ($order->material?->density ?? 1.24));   // mm of filament in a gram

        // the Kobra X's running total (1 535 g on a print of a few grams) is not believed: half of the slice left the spool
        $job = $this->start($printer, $auth);
        $this->sync($auth, 'printing', ['id' => $job->id, 'status' => 'printing', 'progress' => 50]);
        $this->sync($auth, 'idle', ['id' => $job->id, 'status' => 'cancelled', 'progress' => 50, 'filament_used' => 1535.5 * $perGram, 'message' => '']);
        $half = round($est * 0.5, 1);
        $this->assertSame($half, $job->refresh()->spool_grams);
        $this->assertSame($half, $this->left($slot));

        // a number that fits how far the print got is the real consumption (the purge of the start and all)
        $this->actingAs($this->admin)->post(route('admin.farm.orders.reprint', $order))->assertRedirect();
        $again = $this->start($printer, $auth);
        $said = round($est * 0.5 + 6.0, 1);
        $this->sync($auth, 'printing', ['id' => $again->id, 'status' => 'printing', 'progress' => 50]);
        $this->sync($auth, 'idle', ['id' => $again->id, 'status' => 'cancelled', 'progress' => 50, 'filament_used' => $said * $perGram, 'message' => '']);
        $this->assertEqualsWithDelta($said, $again->refresh()->spool_grams, 0.11);
        $this->assertEqualsWithDelta($half + $said, $this->left($slot), 0.21);
    }

    public function test_an_order_stopped_by_the_operator_takes_the_printed_share_and_a_start_that_never_ran_takes_nothing(): void
    {
        [$printer, $auth] = $this->agentPrinter();
        [$order, $slot] = $this->paid($auth);

        // waiting for the printer, never started: nothing left the spool
        $this->actingAs($this->admin)->post(route('admin.farm.orders.status', $order), ['to' => 'cancelled'])->assertRedirect();
        $this->assertSame(0.0, $this->left($slot));

        [$order, $slot] = $this->paid($auth);
        $est = (float) $order->est_grams;
        $job = $this->start($printer, $auth);
        $this->sync($auth, 'printing', ['id' => $job->id, 'status' => 'printing', 'progress' => 30]);
        $this->actingAs($this->admin)->post(route('admin.farm.orders.status', $order), ['to' => 'cancelled'])->assertRedirect();
        $this->assertSame(FarmPrintJob::STATUS_CANCELLED, $job->refresh()->status);
        $this->assertSame(round($est * 0.3, 1), $job->spool_grams);
        $this->assertSame(round($est * 0.3, 1), $this->left($slot));
    }
}
