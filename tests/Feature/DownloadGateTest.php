<?php

namespace Tests\Feature;

use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A generated model is downloaded only by a signed-in visitor (App\Domain\Files\DownloadGate, plan of 23 Dec 2026,
 * stage 3). The preview, uploads and the tools' own models stay open.
 */
class DownloadGateTest extends TestCase
{
    use RefreshDatabase;

    private function file(array $attributes): ModelFile
    {
        $f = ModelFile::factory()->create($attributes);
        $f->forceFill(['stl_path' => $f->dir().'/model.stl'])->save();
        Storage::disk('models')->put($f->stl_path, 'solid x');

        return $f;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
    }

    public function test_a_guest_is_sent_to_the_registration_and_comes_back_to_the_model(): void
    {
        $f = $this->file(['origin' => 'generated']);
        $from = url('/tools/pet-figurine?design=abc');

        $this->get(route('api.files.stl', $f->uuid).'?download=1', ['referer' => $from])
            ->assertRedirect(route('register'))
            ->assertSessionHas('url.intended', $from)
            ->assertSessionHas('status', __('download.account.note'));
        $this->assertDatabaseMissing('events', ['type' => 'download']);

        // a link from elsewhere brings them home, never to a foreign page
        $this->get(route('api.files.stl', $f->uuid).'?download=1', ['referer' => 'https://example.org/x'])
            ->assertRedirect(route('register'))->assertSessionHas('url.intended', url('/'));

        // the slicer project is a download always
        $this->get(route('api.files.project', $f->uuid))->assertRedirect(route('register'));
        // a script is told so in words
        $this->getJson(route('api.files.stl', $f->uuid).'?download=1')->assertStatus(401);
    }

    public function test_the_preview_of_a_generated_model_stays_open_and_the_page_knows_about_the_gate(): void
    {
        $f = $this->file(['origin' => 'generated']);

        $this->get(route('api.files.stl', $f->uuid))->assertOk();
        $this->getJson(route('api.files.show', $f->uuid))->assertOk()->assertJsonPath('file.download_needs_account', true);

        $this->actingAs(User::factory()->create());
        $this->getJson(route('api.files.show', $f->uuid))->assertOk()->assertJsonPath('file.download_needs_account', false);
        $this->get(route('api.files.stl', $f->uuid).'?download=1')->assertOk();
    }

    public function test_a_model_edited_or_painted_from_a_generated_one_is_gated_too(): void
    {
        $src = $this->file(['origin' => 'generated']);
        $edited = $this->file(['origin' => 'tool', 'origin_ref' => 'scale', 'tool_params' => ['source' => $src->uuid]]);
        $painted = $this->file(['origin' => 'paint', 'tool_params' => ['paint' => ['source' => $edited->uuid]]]);

        $this->get(route('api.files.stl', $edited->uuid).'?download=1')->assertRedirect(route('register'));
        $this->get(route('api.files.stl', $painted->uuid).'?download=1')->assertRedirect(route('register'));
    }

    public function test_uploads_and_tool_models_are_downloaded_without_an_account_and_the_switch_opens_everything(): void
    {
        $upload = $this->file(['origin' => 'upload']);
        $tool = $this->file(['origin' => 'tool', 'origin_ref' => 'charm', 'tool_params' => ['text' => 'A']]);
        $this->get(route('api.files.stl', $upload->uuid).'?download=1')->assertOk();
        $this->get(route('api.files.stl', $tool->uuid).'?download=1')->assertOk();
        $this->getJson(route('api.files.show', $upload->uuid))->assertJsonPath('file.download_needs_account', false);

        config()->set('features.download_needs_account', false);
        $generated = $this->file(['origin' => 'generated']);
        $this->get(route('api.files.stl', $generated->uuid).'?download=1')->assertOk();
    }

    public function test_a_statue_page_of_a_closed_farm_promises_the_download_after_signing_up(): void
    {
        config(['features.marketplace' => false, 'farm.enabled' => true, 'farm.public' => true, 'farm.open' => false, 'farm.state' => 'closed']);
        $html = $this->get(route('tools.pet'))->assertOk()->getContent();
        $this->assertStringContainsString(e(__('param.go.hint.closed.account')), $html);
        $this->assertStringNotContainsString(e(__('param.go.hint.closed')), $html);
    }
}
