<?php

namespace Tests\Feature;

use App\Engines\Ai\FakeAssistant;
use App\Models\Event;
use App\Models\FarmOrder;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * A 3D file dropped on the home page's router goes straight to its order (docs/AN.md §27, Roman 1 Dec 2026: "Proč
 * nepřejdeme rovnou do výběru barev?"): the router sends to the calculator with `go=1`, the calculator's script waits for
 * the file and posts the order itself (`from=home`, calculator.ts orderNow), the order page opens with its price. Where
 * orders do not wait for the customer's word, or the farm is not offered, the calculator stays as it was.
 */
final class HomeFileToOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        FakeAssistant::reset();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create();
        config(['home.intake.spam.require_stamp' => false, 'farm.settings.admin_email' => 'farm@example.com',
            'farm.public' => true, 'features.marketplace' => false, 'farm.slice_on_demand' => true, 'farm.quote_before_slice' => true]);
    }

    /** The router with a file: where its card leads (the calculator with the file). */
    private function routerCalc(): array
    {
        $path = sys_get_temp_dir().'/mp_home_file_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20);
        $r = $this->actingAs($this->user)->post('/intake', ['started' => \App\Domain\Intake\IntakeSpam::stamp(), 'model' => new UploadedFile($path, 'part.stl', null, null, true), 'text' => 'Dvě barvy.'], ['Accept' => 'application/json'])->assertCreated();
        $r->assertJsonPath('route', 'file');
        parse_str((string) parse_url((string) $r->json('actions.calc'), PHP_URL_QUERY), $query);

        return ['uuid' => $r->json('file.uuid'), 'query' => $query, 'go' => $r->json('go')];
    }

    public function test_the_router_sends_a_file_to_the_calculator_with_go(): void
    {
        $r = $this->routerCalc();
        $this->assertSame($r['uuid'], $r['query']['open']);
        $this->assertSame('1', $r['query']['go'] ?? null, 'the calculator orders it itself');
        $this->assertSame('Dvě barvy.', $r['query']['note']);
        $this->assertSame(1, preg_match('/[?&]go=1(&|$)/', (string) $r['go']), 'the page opens it at once');

        // the calculator's page that opens it carries the farm's button with the order's address (the script posts there)
        $this->actingAs($this->user)->get('/?'.http_build_query($r['query']))->assertOk()->assertSee('id="cta-farm"', false)->assertSee('data-store="'.route('farm.orders.store').'"', false)
            // meanwhile the page says what is being done (docs/AN.md §27.3)
            ->assertSee('id="go-panel"', false)->assertSee('data-go-step="analyse"', false)->assertSee(__('go.title'))->assertSee(__('go.stay'));
    }

    public function test_the_calculator_order_from_home_waits_with_its_price_and_is_counted_as_home(): void
    {
        $r = $this->routerCalc();
        $url = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $r['uuid'], 'from' => 'home'])->assertCreated()->json('url');
        $order = FarmOrder::where('token', basename($url))->firstOrFail();

        $this->assertSame(FarmOrder::STATUS_AWAITING_CHOICES, $order->status);
        $this->assertNotNull($order->price_total, 'the price is on the order page at once');
        $this->assertSame('home', Event::where('type', 'order_created')->latest('id')->firstOrFail()->meta['kind'] ?? null);
        // the words of the router reach the order's note
        $this->actingAs($this->user)->get($url)->assertOk()->assertSee('>Dvě barvy.</textarea>', false);
        // another `from` is not taken
        $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $r['uuid'], 'from' => 'elsewhere'])->assertStatus(422);
    }

    public function test_without_the_slice_on_the_customers_word_or_the_farm_the_calculator_stays(): void
    {
        config(['farm.slice_on_demand' => false]);
        $this->assertArrayNotHasKey('go', $this->routerCalc()['query']);

        config(['farm.slice_on_demand' => true, 'farm.public' => false]);
        $this->assertArrayNotHasKey('go', $this->routerCalc()['query'], 'the farm is not offered to this visitor');
    }
}
