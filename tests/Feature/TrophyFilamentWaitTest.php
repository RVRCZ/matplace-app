<?php

namespace Tests\Feature;

use App\Domain\Farm\Dispatcher;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\TrophyFilament;
use App\Domain\Tools\TrophyColors;
use App\Engines\Repair\PythonTool;
use App\Jobs\PrepareFarmOrder;
use App\Mail\FarmAdminAlert;
use App\Models\CreditTransaction;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A trophy set waits for the operator when the farm lacks the filament of one of its colours, never prints in another colour
 * (docs/AX.md §21; Roman, 7 Dec 2026: "Upozornit, obsluha musí doplnit filament"). The customer pays as before; the pieces that lack a
 * spool wait with "Doplňte filament: …" on the admin's pages and go on once the spool is refilled. Real Python on a figure of 80 mm.
 */
final class TrophyFilamentWaitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        Storage::fake('models');
        Storage::fake('farm');
        Storage::fake('local');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->admin = User::factory()->create();
        $this->admin->setRole(User::ROLE_ADMIN, true);
        $this->withoutMiddleware(ThrottleRequests::class);
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    private function act(): static
    {
        return $this->actingAs($this->user);
    }

    /** The S1 changes spools by itself and holds the farm's silk black, gold, silver and copper, 800 g each. @return array<string, int> name → slot id */
    private function spools(): array
    {
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $silk = fn (string $name) => FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned()) ?? $this->fail($name);
        $out = [];
        $slots = $s1->slots()->orderBy('slot')->get();
        foreach (['černá', 'zlatá', 'stříbrná', 'měděná'] as $i => $name) {
            $slots[$i]->update(['farm_color_id' => $silk($name)->id, 'remaining_g' => 800, 'enabled' => true]);
            $out[$name] = $slots[$i]->id;
        }
        foreach ($slots->slice(4) as $rest) {
            $rest->update(['farm_color_id' => null, 'enabled' => false, 'remaining_g' => 0]);
        }

        return $out;
    }

    private function piece(ModelFile $base, string $token, array $body): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token] + $body);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    public function test_a_short_spool_makes_the_piece_wait_with_the_message_never_another_colour_and_a_refill_lets_it_go_on(): void
    {
        $slots = $this->spools();
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $r = $this->act()->postJson('/api/trophy/make', ['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 80]);
        $base = ModelFile::where('uuid', $r->assertCreated()->json('file.uuid'))->firstOrFail();
        $token = 'series-token-'.uniqid();
        $gold = $this->piece($base, $token, ['name' => 'Jan', 'place' => '1. místo', 'color' => 'gold']);
        $silver = $this->piece($base, $token, ['name' => 'Petr', 'place' => '2. místo', 'color' => 'silver']);
        $bronze = $this->piece($base, $token, ['name' => 'Ivo', 'place' => '3. místo', 'color' => 'bronze']);
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => [['file' => $gold->uuid, 'copies' => 1], ['file' => $silver->uuid, 'copies' => 2], ['file' => $bronze->uuid, 'copies' => 1]]])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();

        // after the order the farm runs short: the copper is taken off the machine, the silver is nearly used up
        FarmPrinterSlot::whereKey($slots['měděná'])->update(['farm_color_id' => null, 'enabled' => false, 'remaining_g' => 0]);
        FarmPrinterSlot::whereKey($slots['stříbrná'])->update(['remaining_g' => 3]);

        // the customer is not blocked: the series is paid as ever
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 5000, 'currency' => 'CZK']);
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$order->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();
        [$pGold, $pSilver, $pBronze] = $order->refresh()->pieces()->get()->all();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status);

        // the bronze piece: no copper on any machine with a changer. It waits before its slice and no part of it took another colour
        $this->assertNotEmpty($pBronze->series['wait'] ?? null);
        $this->assertSame([['color' => 'bronzová PLA', 'loaded' => false]], array_map(fn ($m) => ['color' => $m['color'], 'loaded' => $m['loaded']], $pBronze->series['wait']['missing']));
        $byHex = collect($pBronze->partPlates())->mapWithKeys(fn ($p) => [$p['hex'] => $p['slot_id']]);
        $this->assertNull($byHex[TrophyColors::HEX['bronze']], 'the figure is not given the gold or the silver instead of the copper');
        $this->assertSame($slots['černá'], $byHex['#1b1b1d'], 'the base stays black');
        $this->assertSame(FarmOrder::STATUS_UPLOADED, $pBronze->status);
        $this->assertNull($pBronze->stage, 'not being sliced');
        // the silver piece has its colour (a spool of it is there): its grams are checked once sliced
        $this->assertSame($slots['stříbrná'], collect($pSilver->partPlates())->firstWhere('hex', TrophyColors::HEX['silver'])['slot_id']);
        Mail::assertQueued(FarmAdminAlert::class);

        // the gold and the silver piece are sliced (the bronze one is skipped by the chain); the silver one needs more than the 3 g left
        app()->call([new PrepareFarmOrder($pGold->id), 'handle']);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $pGold->refresh()->status, (string) $pGold->error);
        $this->assertSame('checking', $pSilver->refresh()->stage);
        $this->assertNull($pBronze->refresh()->stage, 'the chain of slices passes the waiting piece');
        app()->call([new PrepareFarmOrder($pSilver->id), 'handle']);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $pSilver->refresh()->status, (string) $pSilver->error);
        $this->assertTrue(app(TrophyFilament::class)->waits($pSilver));
        $wait = $pSilver->refresh()->series['wait']['missing'];
        $this->assertCount(1, $wait);
        $this->assertSame('stříbrná PLA', $wait[0]['color']);
        $this->assertTrue($wait[0]['loaded']);
        $this->assertGreaterThan(0, $wait[0]['missing_g']);
        // its parts still print from the silver and the black, nothing was switched to another spool
        $this->assertContains($slots['stříbrná'], array_column($pSilver->partPlates(), 'slot_id'));
        $this->assertNotContains($slots['zlatá'], array_column($pSilver->partPlates(), 'slot_id'));
        $this->assertFalse(app(TrophyFilament::class)->waits($pGold->refresh()), 'the gold piece has all it needs');

        // the machine takes the gold piece; the silver one is not started
        $s1->update(['bed_clear' => true, 'state' => FarmPrinter::STATE_IDLE, 'last_seen_at' => now()]);
        $job = app(Dispatcher::class)->kick($s1->refresh());
        $this->assertNotNull($job);
        $this->assertSame($pGold->id, $job->farm_order_id);
        $job->update(['status' => 'done', 'finished_at' => now()]);
        $flow = app(OrderFlow::class);
        $flow->move($pGold->refresh(), FarmOrder::STATUS_PRINTING, 'agent');
        $flow->plateFinished($pGold->refresh(), 'agent');
        $this->assertSame(FarmOrder::STATUS_DONE, $pGold->refresh()->status);
        $s1->update(['bed_clear' => true, 'state' => FarmPrinter::STATE_IDLE, 'last_seen_at' => now()]);
        $this->assertNull(app(Dispatcher::class)->kick($s1->refresh()), 'the silver piece waits for its spool');
        $this->assertSame(FarmOrder::STATUS_QUEUED, $pSilver->refresh()->status);

        // the operator reads it in Czech on the series, on the piece and on the overview
        $this->actingAs($this->admin)->get('/admin/farm/orders/'.$order->token)->assertOk()->assertSee('data-filament-wait', false)
            ->assertSee('Doplňte filament: ')->assertSee('stříbrná PLA')->assertSee('chybí ~'.$wait[0]['missing_g'].' g')->assertSee('bronzová PLA, není nabitá v žádné tiskárně s měničem')->assertSee('Filament doplněn');
        $this->actingAs($this->admin)->get('/admin/farm/orders/'.$pSilver->token)->assertOk()->assertSee('data-filament-wait', false)->assertSee('stříbrná PLA');
        $this->actingAs($this->admin)->get('/admin/farm')->assertOk()->assertSee('Série trofejí čekají na filament')->assertSee((string) $order->number);
        // "Filament doplněn" with nothing refilled: it says what still lacks
        $this->actingAs($this->admin)->post('/admin/farm/orders/'.$order->token.'/filament')->assertRedirect()->assertSessionHas('error', fn ($e) => str_contains($e, 'Stále chybí'));
        $this->assertNotEmpty($pSilver->refresh()->series['wait'] ?? null);

        // refilled in the admin's spools page: a new silver spool and the copper back
        $form = [];
        foreach ($s1->slots()->orderBy('slot')->get() as $slot) {
            $color = match ($slot->id) {
                $slots['stříbrná'] => $slot->farm_color_id,
                $slots['měděná'] => FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', 'měděná')->orderBy('id')->get()->first(fn ($c) => ! $c->isPatterned())->id,
                default => $slot->farm_color_id,
            };
            $form[$slot->slot] = ['color' => $color, 'remaining_g' => in_array($slot->id, [$slots['stříbrná'], $slots['měděná']], true) ? 1000 : $slot->remaining_g, 'enabled' => $color ? 1 : 0];
        }
        $this->actingAs($this->admin)->post('/admin/farm/printers/load', ['slots' => [$s1->id => $form]])->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, 'pokračují: 2'));
        $this->assertArrayNotHasKey('wait', (array) $pSilver->refresh()->series);
        $this->assertArrayNotHasKey('wait', (array) $pBronze->refresh()->series);
        // the bronze piece now has its copper and goes to its slice
        $this->assertSame($slots['měděná'], collect($pBronze->partPlates())->firstWhere('hex', TrophyColors::HEX['bronze'])['slot_id']);
        $this->assertSame('checking', $pBronze->stage);
        Queue::assertPushed(PrepareFarmOrder::class, fn (PrepareFarmOrder $j) => $j->orderId === $pBronze->id);
        // and the silver one is started by its machine like any order
        $s1->update(['bed_clear' => true, 'state' => FarmPrinter::STATE_IDLE, 'last_seen_at' => now()]);
        $this->assertSame($pSilver->id, app(Dispatcher::class)->kick($s1->refresh())?->farm_order_id);
        $this->actingAs($this->admin)->get('/admin/farm')->assertOk()->assertDontSee('Série trofejí čekají na filament');

        // farm:watch looks every minute as well (nothing waits now)
        Artisan::call('farm:watch');
        $this->assertSame(0, app(TrophyFilament::class)->waiting()->count());
    }
}
