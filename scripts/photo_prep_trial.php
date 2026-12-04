<?php

/*
 * A real trial of the photo preparation (docs/X.md §10): one photo through the app's own generation job, with the real
 * generator and the real picture and vision calls. Spends credits: a model is 40 (50 with the texture), a Tripo picture 5.
 *
 *   php scripts/photo_prep_trial.php <photo> <out dir> [kind=pet|figure] [subjects=all] [raw=1] [texture=1] [cleaner=tripo]
 *                                    [count=1] [clean_only=1] [size=120]
 *
 *   raw=1         the old route as it ended for order 643: no clean picture, no turn, no comparison (the photo as it is)
 *   count=1       only counts the subjects of the photo and says what the page would ask
 *   clean_only=1  only draws the clean picture (no model, no Tripo credits unless cleaner=tripo)
 *
 * Works on a database in memory (built like the tests' one, gone when the script ends) and never touches a real one;
 * the jobs the app would queue are dropped. Keys come from .env and are never printed. Results are copied to <out dir>:
 * photo.jpg, clean.png, model.stl, raw.glb, report.json.
 */

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PhotoPrep;
use App\Engines\Ai\GeminiImage;
use App\Engines\Contracts\ModelGenerator;
use App\Jobs\GenerateModel;
use App\Models\AiCall;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$args = array_slice($argv, 1);
$photo = $args[0] ?? null;
$out = $args[1] ?? null;
$opt = [];
foreach (array_slice($args, 2) as $a) {
    [$k, $v] = array_pad(explode('=', $a, 2), 2, '1');
    $opt[$k] = $v;
}
if (! $photo || ! is_file($photo) || ! $out) {
    fwrite(STDERR, "usage: php scripts/photo_prep_trial.php <photo> <out dir> [kind=pet] [subjects=all] [raw=1] [texture=1] [cleaner=tripo] [count=1] [clean_only=1]\n");
    exit(2);
}
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'QUEUE_CONNECTION' => 'null', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'ENGINE_GENERATOR' => 'tripo'] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Artisan::call('migrate', ['--force' => true]);   // the database in memory only

$kind = ($opt['kind'] ?? 'pet') === 'figure' ? 'figure' : 'pet';
$raw = ! empty($opt['raw']);
config(['ai.photo_prep.enabled' => ! $raw, 'ai.clean_photo' => $raw ? 'never' : 'always', 'ai.tripo.texture' => ! empty($opt['texture']),
    'ai.photo_prep.cleaner' => ($opt['cleaner'] ?? 'gemini') === 'tripo' ? 'tripo' : 'gemini']);
@mkdir($out, 0777, true);
$prep = app(PhotoPrep::class);
$report = ['photo' => basename($photo), 'kind' => $kind, 'route' => $raw ? 'raw' : 'prep', 'cleaner' => $raw ? null : config('ai.photo_prep.cleaner'), 'texture' => (bool) config('ai.tripo.texture')];

// the photo as the page sends it: 2 000 px at most
[$mime, $bytes] = GeminiImage::scaled($photo, 2000);
$rel = 'photos/figures/trial-'.Str::uuid().($mime === 'image/png' ? '.png' : '.jpg');
Storage::disk('local')->put($rel, $bytes);
file_put_contents($out.'/photo.jpg', $bytes);

if (! empty($opt['count'])) {
    $t = microtime(true);
    $seen = $prep->subjects(Storage::disk('local')->path($rel));
    $report['count'] = ['seen' => $seen, 'question' => PhotoPrep::question($kind, $seen), 'seconds' => round(microtime(true) - $t, 1)];
}
$subjects = ($opt['subjects'] ?? '') === 'all' ? 'all' : null;
$people = (int) ($report['count']['seen']['people'] ?? ($opt['people'] ?? 0));
$req = GenerationRequest::create([
    'token' => Str::lower(Str::random(12)), 'type' => 'image', 'engine' => 'tripo', 'status' => 'queued', 'progress' => 0, 'image_path' => $rel, 'prompt' => $kind,
    'target_mm' => (int) ($opt['size'] ?? 120),
    'description' => array_filter(['kind' => $kind, 'name_en' => $kind === 'pet' ? 'pet figurine' : 'figure', 'pedestal' => $kind === 'pet' ? 'oval' : 'round',
        'style' => $kind === 'pet' ? 'realistic' : null, 'subjects' => $subjects, 'with_person' => $kind === 'pet' && $subjects === 'all' && $people > 0 ? true : null]),
]);

$finish = function () use (&$report, $out, $req, $rel) {
    $report['ai_calls'] = AiCall::orderBy('id')->get()->map(fn ($c) => ['kind' => $c->kind, 'engine' => $c->engine, 'czk' => (float) $c->cost_czk, 'ms' => (int) $c->duration_ms])->all();
    file_put_contents($out.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    Storage::disk('local')->delete(array_filter([$rel, $req->fresh()?->image_path]));
};

if (! empty($opt['clean_only'])) {
    $t = microtime(true);
    if (config('ai.photo_prep.cleaner') === 'gemini') {
        $ok = $prep->clean($req);
        $req->refresh();
        $report['clean'] = ['ok' => $ok, 'seconds' => round(microtime(true) - $t, 1), 'prep' => $req->description['prep'] ?? null];
        if ($ok) {
            copy(Storage::disk('local')->path($req->image_path), $out.'/clean.png');
        }
    } else {
        $tripo = app(ModelGenerator::class);
        $words = ['pet' => GenerateModel::CLEAN_PROMPT, 'figure' => GenerateModel::CLEAN_FIGURE_PROMPT][$kind];
        if ($kind === 'pet' && $subjects === 'all') {
            $words = GenerateModel::CLEAN_PET_OWNER_PROMPT;
        }
        $h = $tripo->restyle(Storage::disk('local')->path($rel), $words);
        do {
            sleep(4);
            $s = $tripo->pollImage($h);
        } while (! in_array($s->state, ['done', 'failed'], true) && microtime(true) - $t < 300);
        $report['clean'] = ['ok' => $s->state === 'done', 'seconds' => round(microtime(true) - $t, 1), 'error' => $s->error, 'credits' => 5];
        if ($s->state === 'done') {
            rename((string) $s->previewPath, $out.'/clean.png');
        }
    }
    $finish();
    exit(0);
}

$started = microtime(true);
$marks = [];
$last = '';
while (true) {
    (new GenerateModel($req->id))->handle(app(ModelGenerator::class), app(ModelNormalizer::class));
    $req->refresh();
    $state = $req->status.'/'.($req->description['stage'] ?? '-').'/'.($req->description['prep']['retries'] ?? 0);
    if ($state !== $last) {
        $marks[] = [round(microtime(true) - $started, 1), $state, (int) $req->progress];
        fwrite(STDERR, sprintf("%6.1fs %s %d%%\n", microtime(true) - $started, $state, $req->progress));
        $last = $state;
        if (! file_exists($out.'/clean.png') && ($req->description['prep']['clean'] ?? '') === 'gemini' && is_file(Storage::disk('local')->path((string) $req->image_path))) {
            copy(Storage::disk('local')->path((string) $req->image_path), $out.'/clean.png');
        }
    }
    if (in_array($req->status, ['done', 'failed'], true) || microtime(true) - $started > 900) {
        break;
    }
    sleep(5);
}
$report += ['status' => $req->status, 'error' => $req->error, 'seconds' => round(microtime(true) - $started, 1), 'marks' => $marks, 'credits' => (int) $req->cost_cents,
    'prep' => $req->description['prep'] ?? null, 'clean_failed' => $req->description['clean_failed'] ?? null];
if ($file = $req->resultFile) {
    $dir = dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path));
    copy($dir.'/original.stl', $out.'/model.stl');
    foreach (['raw.glb', 'raw.light.glb'] as $f) {
        if (is_file($dir.'/'.$f)) {
            copy($dir.'/'.$f, $out.'/'.$f);
        }
    }
    $report['bbox'] = $file->bbox ?? null;
    File::deleteDirectory($dir);
}
$finish();
