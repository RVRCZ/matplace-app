<?php

namespace App\Jobs;

use App\Domain\Design\ScadDesigner;
use App\Domain\Intake\IntakeDesign;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Mesh\StlFile;
use App\Engines\Scad\ScadRenderer;
use App\Engines\Scad\ScadResolution;
use App\Engines\Scad\ScadResult;
use App\Mail\GenerationReady;
use App\Models\GenerationRequest;
use App\Models\Intake;
use App\Models\ModelFile;
use App\Support\Locales;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A technical part of the AI designer (docs/AV.md): the model writes the OpenSCAD script (a first design, or a change in
 * words of an earlier one), the server renders it, and the STL goes on as an uploaded file does. A script that does not
 * render, an STL with no body in it or a validation refusal goes back to the model as a repair, twice at most (three
 * renders in all). `engine = openscad+params` is the same script with other values from the customer's sliders: no model.
 */
class RenderScadDesign implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Three renders of 120 s and the model's three answers of 90 s at the worst; the job gives up on its own before this. */
    public int $timeout = 760;

    /** Repairs by the model after the first answer. */
    public const FIXES = 2;

    /** An STL with fewer triangles than a box has holds no part. */
    public const MIN_TRIANGLES = 12;

    /** The job stops asking for repairs after this many seconds, so it never meets its own timeout in the middle of a render. */
    private const BUDGET_SECONDS = 560;

    public function __construct(public readonly int $requestId) {}

    public function handle(ScadRenderer $renderer, ScadDesigner $designer, MeshRepair $mesh): void
    {
        $req = GenerationRequest::find($this->requestId);
        if (! $req || $req->type !== 'scad' || in_array($req->status, ['done', 'failed'], true)) {
            return;
        }
        $started = microtime(true);
        $d = (array) $req->description;
        $locale = Locales::supported((string) ($d['locale'] ?? '')) ? (string) $d['locale'] : 'cs';
        $withModel = $req->engine !== 'openscad+params';
        $req->update(['status' => 'running', 'progress' => 5]);

        $material = $this->material($req, $d);
        $context = ['subject_type' => 'generation', 'subject_id' => $req->id, 'user_id' => $req->owner_user_id];
        $fixes = $withModel ? 0 : self::FIXES;   // a render with other values asks the model for nothing, not even a repair
        $calls = 0;
        $renders = 0;
        $problem = null;
        $clean = null;
        $lastScript = '';

        // 1. the script: the customer's sliders come with one, a first design and a change in words ask the model
        if (! $withModel) {
            $clean = ['ok' => true, 'script' => (string) ($d['script'] ?? ''), 'params' => (array) ($d['params'] ?? []), 'name_en' => (string) ($d['name_en'] ?? 'part'),
                'summary' => (array) ($d['summary'] ?? []), 'notes' => $d['notes'] ?? null, 'why' => []];
        }
        try {
            while (true) {
                if ($withModel && ($clean === null || $problem !== null)) {
                    if ($problem !== null) {
                        if ($fixes >= self::FIXES || microtime(true) - $started > self::BUDGET_SECONDS) {
                            $this->fail($req, $locale, 'repairs used up: '.$problem);

                            return;
                        }
                        $fixes++;
                        $answer = $designer->fix($material, $lastScript, $problem, $context);
                    } else {
                        $req->update(['progress' => 10]);
                        $source = $req->source_request_id ? GenerationRequest::find($req->source_request_id) : null;
                        $answer = ! empty($d['instruction']) && $source && ! empty($source->description['script'])
                            ? $designer->revise($material, (string) $source->description['script'], (array) ($source->description['values'] ?? []), (string) $d['instruction'], $context)
                            : $designer->first($material, $context);
                    }
                    $calls++;
                    [$clean, $problem] = ScadDesigner::validate($answer);
                    if ($clean !== null && ! $clean['ok']) {
                        // "cannot be done": the reason in the visitor's language, nothing is rendered
                        $this->save($req, $d, $clean, [], $calls, $renders);
                        $req->update(['status' => 'failed', 'error' => mb_substr(ScadDesigner::pick((array) $clean['why'], $locale) ?: __('ai_designer.failed', [], $locale), 0, 500)]);
                        $this->forgetPhotos($req);

                        return;
                    }
                    if ($problem !== null) {
                        $lastScript = (string) ($answer['script'] ?? '');
                        $clean = null;

                        continue;
                    }
                    $lastScript = $clean['script'];
                }
                $values = $withModel ? $this->defaults($clean['params']) : $this->values($d, $clean['params']);

                // 2. the render
                $req->update(['progress' => 40]);
                $uuid = (string) Str::uuid();
                $rel = 'files/'.$uuid.'/original.stl';
                $abs = Storage::disk(ModelFile::DISK)->path($rel);
                File::ensureDirectoryExists(dirname($abs));
                $renders++;
                [$result, $coarse] = $this->renderSmooth($renderer, $clean['script'], $values, $abs);
                $renders += $coarse ? 1 : 0;
                $triangles = $result->ok ? (int) StlFile::binaryCount($abs) : 0;
                if (! $result->ok || $triangles < self::MIN_TRIANGLES) {
                    File::deleteDirectory(dirname($abs));
                    $problem = $result->timedOut ? 'The render took longer than the limit; simplify the script (fewer facets, no minkowski, no hull of complex shapes).'
                        : ($result->ok ? 'The render produced no solid (an empty or almost empty STL). Check that the top-level geometry is a 3D solid with a volume.' : (trim($result->stderr) !== '' ? $result->stderr : 'OpenSCAD failed without a message.'));
                    $lastScript = $clean['script'];
                    if (! $withModel) {
                        $this->fail($req, $locale, 'render with other values failed: '.$problem);

                        return;
                    }

                    continue;
                }

                // 3. the check an uploaded file gets: a mesh that is not closed is one more repair, while one is left
                $req->update(['progress' => 70]);
                try {
                    $report = $mesh->check($abs);
                } catch (\Throwable $e) {
                    Log::warning('RenderScadDesign mesh check failed', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                    $report = null;
                }
                if ($report !== null && ! $report->watertight && $fixes < self::FIXES && $withModel) {
                    File::deleteDirectory(dirname($abs));
                    $problem = 'The rendered solid is not watertight (open edges or self-intersections: '.implode(', ', $report->issues).'). Make the bodies overlap by 0.01 mm where they join, cut holes through with an overshoot and avoid zero-thickness walls.';
                    $lastScript = $clean['script'];

                    continue;
                }

                // 4. a file like any other, handed to the ordinary preparation
                $name = Str::slug(Str::limit((string) $clean['name_en'], 40, '')) ?: 'part';
                $file = ModelFile::create([
                    'uuid' => $uuid, 'owner_user_id' => $req->owner_user_id, 'anonymous_session_id' => $req->anonymous_session_id,
                    'original_name' => $name.'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
                    'storage_path' => $rel, 'origin' => 'generated', 'origin_ref' => $req->token, 'status' => ModelFile::STATUS_UPLOADED,
                    'tool_params' => ['scad' => true] + self::inheritedColors($req),
                ]);
                if ($coarse) {
                    $clean['notes'] = self::withCoarseNote($clean['notes'] ?? null);
                }
                $this->save($req, $d, $clean, $values, $calls, $renders, self::echoes($result->echoes));
                $req->update(['status' => 'done', 'progress' => 100, 'result_model_file_id' => $file->id]);
                $this->forgetPhotos($req);
                GenerationReady::sendFor($req);
                ProcessModelFile::dispatch($file->id);

                return;
            }
        } catch (\Throwable $e) {
            Log::warning('RenderScadDesign failed', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $this->fail($req, $locale, $e->getMessage());
        }
    }

    /**
     * The render at the shop's fine resolution (ScadResolution, docs/AV.md §9: every circle smooth, whatever the script set); when that
     * one runs out of time, once more at the coarser one. Returns the result and whether the coarse one was taken (the notes say so).
     *
     * @param  array<string, int|float>  $values
     * @return array{0: ScadResult, 1: bool}
     */
    private function renderSmooth(ScadRenderer $renderer, string $script, array $values, string $abs): array
    {
        $result = $renderer->render(ScadResolution::prepare($script), $values, $abs);
        if (! $result->timedOut) {
            return [$result, false];
        }
        $result = $renderer->render(ScadResolution::prepare($script, ScadResolution::COARSE), $values, $abs);

        return [$result, $result->ok];
    }

    /**
     * The colour the customer picked on the part this one is made from (PartController::color on its file): a render with other
     * values or a change in words keeps it, so the page shows the part in that colour at once (Roman, 1 Dec 2026).
     *
     * @return array<string, mixed>
     */
    private static function inheritedColors(GenerationRequest $req): array
    {
        $source = $req->source_request_id ? GenerationRequest::find($req->source_request_id) : null;
        $colors = $source?->resultFile?->tool_params['part_colors'] ?? null;

        return is_array($colors) && $colors !== [] ? ['part_colors' => $colors] : [];
    }

    /**
     * The notes with the sentence that the part was drawn a little coarser (the fine render ran out of time), in the three languages.
     *
     * @return array<string, string>
     */
    public static function withCoarseNote(mixed $notes): array
    {
        $out = is_array($notes) ? $notes : [];
        foreach (Locales::SUPPORTED as $l) {
            $line = __('ai_designer.coarse', [], $l);
            $out[$l] = trim(trim((string) ($out[$l] ?? '')).' '.$line);
        }

        return $out;
    }

    /** The queue killed the job (its timeout, a crash): the page must not wait for ever. */
    public function failed(\Throwable $e): void
    {
        $req = GenerationRequest::find($this->requestId);
        if ($req && ! in_array($req->status, ['done', 'failed'], true)) {
            $d = (array) $req->description;
            $this->fail($req, (string) ($d['locale'] ?? 'cs'), $e->getMessage());
        }
    }

    private function fail(GenerationRequest $req, string $locale, string $detail): void
    {
        Log::warning('RenderScadDesign gave up', ['id' => $req->id, 'detail' => mb_substr($detail, 0, 300)]);
        $req->update(['status' => 'failed', 'error' => mb_substr(__('ai_designer.failed', [], $locale), 0, 500)]);
        $this->forgetPhotos($req);
    }

    /** The run's own copies of the customer's photos are not kept once it is over (as a bust's are not); the intake keeps its own for 30 days. */
    private function forgetPhotos(GenerationRequest $req): void
    {
        if (! empty(((array) $req->description)['delete_photo']) && $req->photoPaths()) {
            $req->forgetPhotos();
        }
    }

    /**
     * The `echo()` lines of the render for the page: without the ECHO prefix, at most 10 lines of 120 characters.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function echoes(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = trim((string) preg_replace('/^ECHO:\s*/', '', $line));
            // echo(str(...)) prints one quoted string: its quotes go, those of `name = value` echoes stay
            if (preg_match('/^"([^"]*)"$/', $line, $m)) {
                $line = $m[1];
            }
            if ($line !== '') {
                $out[] = mb_substr($line, 0, 120);
            }
        }

        return array_slice($out, 0, 10);
    }

    /**
     * What the model is told about the wish: the visitor's words and answers (the intake keeps them), the router's sentence.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function material(GenerationRequest $req, array $d): array
    {
        $intake = ! empty($d['intake']) ? Intake::where('token', $d['intake'])->first() : null;
        // the photos of this very run (the tool page of a part) first; a change in words has none of its own and takes the intake's
        $own = [];
        foreach (array_values((array) ($d['photo_roles'] ?? [])) as $i => $role) {
            $rel = array_values($req->photoPaths())[$i] ?? null;
            if ($rel !== null && Storage::disk('local')->exists($rel)) {
                $own[(string) $role] = Storage::disk('local')->path($rel);
            }
        }
        $photos = $own ?: ($intake ? IntakeDesign::paramPhotos($intake) : []);

        return [
            'locale' => (string) ($d['locale'] ?? $intake?->locale ?? 'cs'),
            'text' => (string) ($intake?->text ?? $req->prompt ?? ''),
            'sentence' => (string) ($intake?->answer['design']['was']['summary'] ?? $intake?->summary ?? ''),
            'questions' => array_values((array) ($intake?->answer['questions'] ?? [])),
            'answers' => (array) ($d['answers'] ?? []),
            'images' => array_values($photos),
            'roles' => array_keys($photos),
            'dimensions' => $this->dimensions($intake, (array) ($d['answers'] ?? [])),
        ];
    }

    /**
     * The dimensions the customer confirmed or typed on the tool page of a part (answers by key): with the question they answered
     * (`answer.part_ask`), and whether the number is the estimate offered or their own.
     *
     * @param  array<int|string, mixed>  $answers
     * @return list<array<string, mixed>>
     */
    private function dimensions(?Intake $intake, array $answers): array
    {
        $asked = collect((array) ($intake?->answer['part_ask']['questions'] ?? []))->keyBy('key');
        $out = [];
        foreach ($answers as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]{0,30}$/', $key) || ! is_numeric($value)) {
                continue;   // an answer to a question of the router (by its number) is read by ScadDesigner::material from the intake
            }
            $q = $asked->get($key);
            $out[] = ['key' => $key, 'value' => (float) $value, 'unit' => (string) ($q['unit'] ?? ''), 'label' => ScadDesigner::pick((array) ($q['label'] ?? []), 'en') ?: $key,
                'source' => (string) ($q['source'] ?? 'default'), 'edited' => $q === null || abs((float) $q['estimate'] - (float) $value) > 1e-9];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $params
     * @return array<string, int|float>
     */
    private function defaults(array $params): array
    {
        $out = [];
        foreach ($params as $p) {
            $out[$p['key']] = $p['value'];
        }

        return $out;
    }

    /**
     * The values of a render with sliders: the customer's, for every parameter of the script.
     *
     * @param  array<string, mixed>  $d
     * @param  list<array<string, mixed>>  $params
     * @return array<string, int|float>
     */
    private function values(array $d, array $params): array
    {
        return array_intersect_key((array) ($d['values'] ?? []) + $this->defaults($params), $this->defaults($params));
    }

    /**
     * What the request keeps of the answer: the script with its parameters, the values it was rendered with, the sentences.
     *
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $clean
     * @param  array<string, int|float>  $values
     */
    private function save(GenerationRequest $req, array $d, array $clean, array $values, int $calls, int $renders, array $echoes = []): void
    {
        $req->update(['description' => [
            'script' => $clean['script'], 'params' => $clean['params'], 'values' => $values, 'summary' => $clean['summary'], 'notes' => $clean['notes'],
            'name_en' => $clean['name_en'], 'attempts' => $renders, 'echoes' => $echoes,
        ] + $d]);
    }
}
