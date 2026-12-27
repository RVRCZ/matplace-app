<?php

namespace Tests\Feature;

use App\Engines\Vision\VisionDescriber;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmallPhotoCheckTest extends TestCase
{
    /** A whole boy of 300 × 400 px was refused as "cropped"; three times larger he passed (5 Dec 2026): small photos go to the check enlarged. */
    public function test_a_small_photo_goes_to_the_check_enlarged_and_a_large_one_as_it_is(): void
    {
        config(['ai.anthropic.api_key' => 'test-key']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['text' => '{"ok": true, "subject": "person", "reason": ""}']], 'usage' => []])]);
        $dir = sys_get_temp_dir();
        $make = function (int $w, int $h) use ($dir): string {
            $im = imagecreatetruecolor($w, $h);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, (int) imagecolorallocatealpha($im, 0, 0, 0, 127));
            imagefilledrectangle($im, (int) ($w * 0.4), (int) ($h * 0.1), (int) ($w * 0.6), (int) ($h * 0.9), (int) imagecolorallocate($im, 200, 30, 30));
            $path = $dir.'/check-'.$w.'x'.$h.'.png';
            imagepng($im, $path);

            return $path;
        };
        $sent = [];
        $check = app(VisionDescriber::class);
        foreach ([[300, 400], [1000, 1400]] as [$w, $h]) {
            $this->assertTrue($check->moderate($make($w, $h), 'front', 'figure')['ok']);
        }
        Http::assertSent(function (Request $r) use (&$sent) {
            $source = $r->data()['messages'][0]['content'][0]['source'];
            $sent[] = [$source['media_type'], getimagesizefromstring((string) base64_decode($source['data']))];

            return true;
        });
        $this->assertCount(2, $sent);
        $this->assertSame('image/jpeg', $sent[0][0]);
        $this->assertSame([900, 1200], [$sent[0][1][0], $sent[0][1][1]]);
        $this->assertSame('image/png', $sent[1][0]);
        $this->assertSame([1000, 1400], [$sent[1][1][0], $sent[1][1][1]]);
    }

    /**
     * Roman, 12 Dec 2026: a bear standing on its hind legs was refused as "lying on its back", and the same photo was judged
     * differently from one try to the next. The check asks a model of its own, with room for its thinking, and the rules say
     * that an animal upright on its hind legs stands.
     */
    public function test_the_check_asks_its_own_model_and_reads_the_answer_behind_the_thinking(): void
    {
        config(['ai.anthropic.api_key' => 'test-key', 'ai.anthropic.vision_model' => 'claude-haiku-4-5-20251001', 'ai.anthropic.moderate_model' => 'claude-haiku-5-5']);
        Http::fake(['api.anthropic.com/*' => Http::response(['model' => 'claude-haiku-5-5', 'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'x'],
            ['type' => 'text', 'text' => '{"ok": false, "subject": "pet", "reason": "pose"}'],
        ], 'usage' => []])]);
        $got = app(VisionDescriber::class)->moderate($this->photo(), 'front', 'pet');
        $this->assertSame(['ok' => false, 'subject' => 'pet', 'reason' => 'pose'], $got);
        Http::assertSent(function (Request $r) {
            $d = $r->data();

            return $d['model'] === 'claude-haiku-5-5' && $d['max_tokens'] >= 1024 && ($d['output_config']['effort'] ?? null) === 'low'
                && ! isset($d['temperature']) && ! isset($d['thinking'])
                && str_contains($d['system'], 'UPRIGHT on its hind legs') && str_contains($d['system'], 'is NOT "pose"')
                && str_contains($d['system'], 'A hand that rubs the belly');
        });
    }

    /** A guest, 26 Dec 2026: a puppy photographed from the front with its paws cut off was refused as "cropped" and the guest left. */
    public function test_a_pet_with_its_paws_cut_off_by_the_photo_is_not_cropped(): void
    {
        $rules = VisionDescriber::rules('front', 'pet_any');
        $this->assertStringContainsString('"cropped" when only the head of the animal is shown, or the head and the chest without any leg', $rules);
        $this->assertStringContainsString('It is NOT "cropped" when the head, the chest and at least one front leg are seen', $rules);
        $this->assertStringNotContainsString('It is NOT "cropped"', VisionDescriber::rules('front', 'pet_owner'), 'the pet with its owner keeps its own rule');
    }

    public function test_the_older_model_answers_when_the_checks_own_model_does_not(): void
    {
        config(['ai.anthropic.api_key' => 'test-key', 'ai.anthropic.vision_model' => 'claude-haiku-4-5-20251001', 'ai.anthropic.moderate_model' => 'claude-haiku-5-5']);
        $asked = [];
        Http::fake(['api.anthropic.com/*' => function (Request $r) use (&$asked) {
            $asked[] = [$r->data()['model'], $r->data()['max_tokens'], isset($r->data()['output_config'])];

            return $r->data()['model'] === 'claude-haiku-5-5'
                ? Http::response(['type' => 'error', 'error' => ['type' => 'not_found_error']], 404)
                : Http::response(['content' => [['type' => 'text', 'text' => '{"ok": false, "subject": "pet", "reason": "cropped"}']], 'usage' => []]);
        }]);
        $got = app(VisionDescriber::class)->moderate($this->photo(), 'front', 'pet');
        $this->assertSame('cropped', $got['reason']);
        $this->assertSame([['claude-haiku-5-5', 1024, true], ['claude-haiku-4-5-20251001', 120, false]], $asked);

        // no model of its own in the settings: the older one alone, as before
        config(['ai.anthropic.moderate_model' => '']);
        app()->forgetInstance(VisionDescriber::class);
        $asked = [];
        app(VisionDescriber::class)->moderate($this->photo(), 'front', 'pet');
        $this->assertSame([['claude-haiku-4-5-20251001', 120, false]], $asked);
    }

    private function photo(): string
    {
        $im = imagecreatetruecolor(1000, 1000);
        imagefilledrectangle($im, 300, 100, 700, 900, (int) imagecolorallocate($im, 120, 80, 40));
        $path = sys_get_temp_dir().'/check-own-model.png';
        imagepng($im, $path);

        return $path;
    }
}
