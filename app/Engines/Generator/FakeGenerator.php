<?php

namespace App\Engines\Generator;

use App\Engines\Contracts\ImageRestyler;
use App\Engines\Contracts\ModelGenerator;
use App\Engines\DTO\GenerationHandle;
use App\Engines\DTO\GenerationOptions;
use App\Engines\DTO\GenerationStatus;
use App\Engines\Exceptions\GenerationException;
use App\Engines\Mesh\StlFile;
use Illuminate\Support\Str;

/** Deterministic generator for tests and offline development: always "generates" a unit cube STL. */
final class FakeGenerator implements ImageRestyler, ModelGenerator
{
    /** The prompts the photos were redrawn with, in order: a test can tell which wording a request was cleaned by. */
    public static array $restyled = [];

    /** A test of the coloured result: a GLB file the generator hands over instead of the cube (copied to a temp file, the job moves it). */
    public static ?string $glb = null;

    /** A test of the model's shape (the turn to the front, docs/X.md §10): an STL handed over instead of the cube, copied like `$glb`. */
    public static ?string $stl = null;

    /** How many models were asked for of one picture: a test of the one retry after a model that did not match its photo. */
    public static int $models = 0;

    /** A test of a cleaning that fails: the picture task then ends as the real one does when the image model refuses. */
    public static bool $imageFails = false;

    /** A test of a cleaning refused at once, when it is sent (Tripo "violation of content policy", 27 Nov 2026). */
    public static bool $imageRefused = false;

    /** A test of one side that cannot be cleaned: the pictures asked for in these places (0 = the first restyle) end failed. */
    public static array $imageFailsAt = [];

    /** How many next pictures fail after they were taken, Tripo being busy (28 Nov 2026: a female dog's wish was lost so). */
    public static int $imageBusy = 0;

    /** How many next tasks are refused as "too many at once" (Tripo's limit of tasks running together). */
    public static int $busy = 0;

    /** Tripo's own rule (11 Dec 2026): one picture is drawn at a time, a second one asked meanwhile is refused as busy. */
    public static bool $imageOneAtOnce = false;

    /** @var array<string, true> picture tasks asked for and not looked at yet */
    public static array $imageOpen = [];

    public function name(): string
    {
        return 'fake';
    }

    public function estimatedCostCents(): int
    {
        return 0;
    }

    public function fromText(string $prompt, GenerationOptions $options): GenerationHandle
    {
        return new GenerationHandle('fake', 'fake-'.Str::random(8));
    }

    public function fromImage(string $imagePath, ?string $hint, GenerationOptions $options): GenerationHandle
    {
        if (self::$busy > 0) {
            self::$busy--;
            throw new GenerationException('Tripo task failed: You have exceeded the limit of generation');
        }
        self::$models++;

        // "credits" as the real engine counts them, so a test can tell which quality was asked for
        return new GenerationHandle('fake', 'fake-'.Str::random(8), $options->geometryQuality ? ['credits' => $options->geometryQuality === 'detailed' ? 40 : 20] : []);
    }

    /** The photo "redrawn": a new little picture, so a test can tell the model was made of it and not of the photo. */
    public function restyle(string $imagePath, string $prompt): GenerationHandle
    {
        if (self::$imageOneAtOnce && self::$imageOpen !== []) {
            throw new GenerationException('Tripo task failed: You have exceeded the limit of generation');
        }
        self::$restyled[] = $prompt;
        if (self::$imageRefused) {
            throw new GenerationException('Tripo task failed: The input is rejected due to violation of content policy');
        }

        $id = (in_array(count(self::$restyled) - 1, self::$imageFailsAt, true) ? 'fake-image-fail-' : 'fake-image-').Str::random(8);
        self::$imageOpen[$id] = true;

        return new GenerationHandle('fake', $id, ['credits' => 5]);
    }

    public function pollImage(GenerationHandle $handle): GenerationStatus
    {
        unset(self::$imageOpen[$handle->externalId]);
        if (self::$imageFails || str_starts_with($handle->externalId, 'fake-image-fail-')) {
            return new GenerationStatus(GenerationStatus::FAILED, error: 'fake_image_failed');
        }
        if (self::$imageBusy > 0) {
            self::$imageBusy--;

            return new GenerationStatus(GenerationStatus::FAILED, error: 'Tripo task failed: You have exceeded the limit of generation');
        }
        $path = sys_get_temp_dir().'/mp_fakeimg_'.Str::random(8).'.png';
        $img = imagecreatetruecolor(8, 8);
        imagefill($img, 0, 0, imagecolorallocate($img, 240, 200, 120));
        imagepng($img, $path);
        imagedestroy($img);

        return new GenerationStatus(GenerationStatus::DONE, previewPath: $path, progress: 100);
    }

    public function fromImages(array $views, ?string $hint, GenerationOptions $options): GenerationHandle
    {
        // "credits" = 10 per view, so a test can tell how many sides reached the engine
        return new GenerationHandle('fake', 'fake-'.Str::random(8), ['views' => array_keys($views), 'credits' => 10 * count($views)]);
    }

    public function poll(GenerationHandle $handle): GenerationStatus
    {
        if (self::$glb !== null && is_file(self::$glb)) {
            $glb = sys_get_temp_dir().'/mp_fakegen_'.Str::random(8).'.glb';
            copy(self::$glb, $glb);

            return new GenerationStatus(GenerationStatus::DONE, meshPath: $glb, progress: 100);
        }
        $path = sys_get_temp_dir().'/mp_fakegen_'.Str::random(8).'.stl';
        if (self::$stl !== null && is_file(self::$stl)) {
            copy(self::$stl, $path);

            return new GenerationStatus(GenerationStatus::DONE, meshPath: $path, progress: 100);
        }
        $fh = StlFile::beginBinary($path);
        $v = [[0, 0, 0], [1, 0, 0], [1, 1, 0], [0, 1, 0], [0, 0, 1], [1, 0, 1], [1, 1, 1], [0, 1, 1]];
        $faces = [[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [2, 3, 7], [2, 7, 6], [0, 4, 7], [0, 7, 3], [1, 2, 6], [1, 6, 5]];
        foreach ($faces as [$a, $b, $c]) {
            StlFile::writeTriangle($fh, $v[$a], $v[$b], $v[$c]);
        }
        StlFile::endBinary($fh, count($faces));

        return new GenerationStatus(GenerationStatus::DONE, meshPath: $path, progress: 100);
    }
}
