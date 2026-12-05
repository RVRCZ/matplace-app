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
}
