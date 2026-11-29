<?php

namespace Tests\Feature;

use App\Domain\YouTube\FarmVideos;
use App\Domain\YouTube\ModelPicture;
use App\Domain\YouTube\StudioMedia;
use App\Engines\Repair\ScriptRunner;
use App\Jobs\DrawStudioPictures;
use App\Models\FarmOrder;
use App\Models\FarmVideoMedia;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The pictures of a print's video made when they happen (Roman, 28 Nov 2026): the customer's browser sends a still of the
 * generated model in its colours (ModelFile::colourShot, the studio's design picture), and the sliced plate is drawn
 * once the paid order has the consent to the video (DrawStudioPictures). docs/AL.md §13.10.
 */
class StudioColourShotTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->owner = User::factory()->create();
    }

    private function generated(bool $glb = true): ModelFile
    {
        $f = ModelFile::factory()->create(['origin' => 'generated', 'owner_user_id' => $this->owner->id]);
        $f->forceFill(['stl_path' => $f->dir().'/model.stl'])->save();
        Storage::disk('models')->put($f->stl_path, 'solid x');
        if ($glb) {
            Storage::disk('models')->put($f->dir().'/raw.glb', 'glTF');
        }

        return $f->refresh();
    }

    private function shots(int $w = 1080, int $h = 1920): array
    {
        return ['portrait' => UploadedFile::fake()->image('portrait.jpg', $w, $h), 'landscape' => UploadedFile::fake()->image('landscape.jpg', 1920, 1080)];
    }

    public function test_the_owners_browser_sends_the_coloured_still_once_and_the_painted_copy_for_print_finds_it(): void
    {
        $f = $this->generated();
        $this->actingAs($this->owner)->getJson(route('api.files.show', $f->uuid))->assertOk()->assertJsonPath('file.shot_url', route('api.files.shot', $f->uuid));
        $this->actingAs($this->owner)->post(route('api.files.shot', $f->uuid), $this->shots(), ['Accept' => 'application/json'])->assertCreated();

        $portrait = $f->colourShot(1080, 1920);
        $this->assertNotNull($portrait);
        $this->assertSame([1080, 1920], array_slice(getimagesize($portrait), 0, 2));
        $this->assertSame([1920, 1080], array_slice(getimagesize((string) $f->colourShot(1920, 1080)), 0, 2));
        $this->actingAs($this->owner)->getJson(route('api.files.show', $f->uuid))->assertJsonPath('file.shot_url', null);

        // the bust goes to print painted in its filaments: that copy points at the generated file
        $painted = ModelFile::factory()->create(['origin' => 'paint', 'origin_ref' => $f->uuid, 'owner_user_id' => $this->owner->id]);
        $this->assertSame($portrait, $painted->colourShot(1080, 1920));
        // and the still stays when raw.glb is pruned after a few days
        Storage::disk('models')->delete($f->dir().'/raw.glb');
        $this->assertSame($portrait, $painted->colourShot(1080, 1920));
    }

    public function test_only_the_owner_sends_it_in_the_exact_sizes_and_only_for_a_model_with_colours(): void
    {
        $f = $this->generated();
        $this->actingAs(User::factory()->create())->post(route('api.files.shot', $f->uuid), $this->shots(), ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($this->owner)->post(route('api.files.shot', $f->uuid), $this->shots(1000, 1920), ['Accept' => 'application/json'])->assertStatus(422);
        $plain = $this->generated(glb: false);
        $this->actingAs($this->owner)->post(route('api.files.shot', $plain->uuid), $this->shots(), ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($this->owner)->getJson(route('api.files.show', $plain->uuid))->assertJsonPath('file.shot_url', null);
        $this->assertNull($f->colourShot(1080, 1920));
    }

    public function test_the_studio_opens_with_the_coloured_still_in_the_size_of_each_video(): void
    {
        Queue::fake();
        $this->seed(FarmSeeder::class);
        $f = $this->generated();
        $this->actingAs($this->owner)->post(route('api.files.shot', $f->uuid), $this->shots(), ['Accept' => 'application/json'])->assertCreated();
        $painted = ModelFile::factory()->create(['origin' => 'paint', 'origin_ref' => $f->uuid, 'owner_user_id' => $this->owner->id]);
        $order = FarmOrder::factory()->paid()->done()->create(['model_file_id' => $painted->id, 'video_consent' => true]);

        $media = app(StudioMedia::class);
        $design = $media->items($order)->firstWhere('kind', FarmVideoMedia::KIND_DESIGN);
        $this->assertSame($f->colourShot(1080, 1920), $media->file($order, $design, 'short', false));
        $this->assertSame($f->colourShot(1920, 1080), $media->file($order, $design, 'wide', false));
    }

    public function test_the_sliced_plate_is_drawn_in_both_sizes_once_the_paid_order_has_the_consent(): void
    {
        $this->seed(FarmSeeder::class);
        $calls = new \ArrayObject;
        $this->app->instance(ScriptRunner::class, new class($calls) implements ScriptRunner
        {
            public function __construct(private \ArrayObject $calls) {}

            public function runScript(string $script, array $args, int $timeout = 90): array
            {
                $this->calls[] = $args[0].' '.($args[0] === 'plate' ? $args[2].'x'.$args[3] : $args[4].'x'.$args[5]);

                return ['ok' => false, 'error' => 'no python here'];
            }
        });
        $order = FarmOrder::factory()->paid()->create();
        Storage::disk('farm')->put($order->dir().'/print.stl', 'solid x');
        $order->forceFill(['print_stl_path' => $order->dir().'/print.stl'])->save();
        Queue::fake();
        app(FarmVideos::class)->setConsent($order, true);
        Queue::assertPushed(DrawStudioPictures::class, fn ($job) => $job->orderId === $order->id);

        app(DrawStudioPictures::class, ['orderId' => $order->id])->handle(app(ModelPicture::class));
        $this->assertContains('plate 1080x1920', $calls->getArrayCopy());
        $this->assertContains('plate 1920x1080', $calls->getArrayCopy());

        $unpaid = FarmOrder::factory()->create();
        Queue::fake();
        app(FarmVideos::class)->setConsent($unpaid, true);
        Queue::assertNotPushed(DrawStudioPictures::class);
    }
}
