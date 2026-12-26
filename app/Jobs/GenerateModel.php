<?php

namespace App\Jobs;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Generation\PhotoPrep;
use App\Domain\Generation\SourcePhotos;
use App\Domain\Tools\ModelPainter;
use App\Engines\Contracts\ImageRestyler;
use App\Engines\Contracts\ModelGenerator;
use App\Engines\DTO\GenerationHandle;
use App\Engines\DTO\GenerationOptions;
use App\Engines\DTO\GenerationStatus;
use App\Engines\Generator\GlbLight;
use App\Engines\Generator\MeshyGenerator;
use App\Engines\Generator\TripoGenerator;
use App\Mail\GenerationReady;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Text/photo → mesh through the configured ModelGenerator. Starts the remote task once, then re-queues itself
 * every few seconds until it finishes. The result enters the normal pipeline as a ModelFile (origin "generated").
 *
 * A cartoon pet figurine takes two tasks: the photo is redrawn as a toy-like figure first (ImageRestyler), then the
 * model is made of that picture. `description.stage` says which of the two is running.
 */
class GenerateModel implements ShouldQueue
{
    use Queueable;

    public int $tries = 120;     // × 5 s ≈ 10 minutes

    // the last attempt normalises the mesh: a detailed textured figure takes several minutes of pure geometry
    // (56 MB parrot, 22 Nov 2026), so the attempt must outlive PYTHON_TIMEOUT and stay under DB_QUEUE_RETRY_AFTER
    public int $timeout = 780;

    /**
     * What the photo of a pet becomes before the cartoon model is made of it. The thick legs and tail are the point:
     * they are what breaks off a print.
     */
    public const CARTOON_PROMPT = 'Turn this pet into a cute stylized cartoon character figurine: big head, large friendly eyes, simplified rounded shapes, '
        .'thick sturdy legs and tail, smooth surface, full body, same pose and breed, plain white background, 3D toy look. '.self::KEEP_SEX;

    /**
     * Said to every redraw of an animal (docs/AU.md §9): the image model drew male genitals on a female dog that had none on
     * the photo (order F26-000194 "Sára", 26 Nov 2026), and the print came out as a male. No anatomical word: Tripo refused
     * a cleaning that named them ("violation of content policy", 27 Nov 2026), and a refusal must not cost the figure.
     */
    public const KEEP_SEX = 'Keep the anatomy of the animal exactly as on the photo and add nothing under the belly or between the hind legs; '
        .'where that area is not clearly visible, show it plain, smooth and neutral.';

    /**
     * What the photo of a pet becomes before a generator without its own clean-up (Meshy) makes the model: the animal
     * alone. A hand on the tail, a leash or a shoe behind the legs would otherwise be modelled with it (tried 14 Nov 2026).
     */
    public const CLEAN_PROMPT = 'Photorealistic photo of exactly this same animal, unchanged: same breed, same coat pattern and colours, same pose, same proportions. '
        .'Show the whole animal alone, complete from head to paws and tail. Remove every person, hand, leg, shoe, leash, furniture, cushion, blanket and other object; '
        .'where something covered a part of the animal, restore that part naturally. Plain white studio background, soft even light, no shadow on the ground, no text. '.self::KEEP_SEX;

    /**
     * The same for a portrait (Roman, 14 Nov 2026: "budeme muset čistit i bustu"): the person alone, the face untouched.
     * Tried on three portraits: children round a woman, a garden and a studio backdrop went, the faces stayed. Nothing
     * the person wears is named here: an earlier wording that said "the glasses" drew glasses on a woman who had none.
     * Furniture is named because the back of an armchair became part of Roman's own bust; the eyes and the upright
     * pose are for a photo of somebody who has died, which people will send: nothing in the face may be made up.
     */
    public const CLEAN_BUST_PROMPT = 'Photorealistic photo of exactly this same person, unchanged: keep the face, its features and proportions, the expression, the age, '
        .'the hair, the head pose and everything the person wears precisely as they are; add nothing, do not beautify, do not change the identity. '
        .'Keep the eyes exactly as they are, open or closed. '
        .'Show this one person alone from the chest up, the whole head and both shoulders in the picture. '
        .'If the person is lying down or leaning back, show them upright as in a portrait, with the face itself unchanged. '
        .'Remove the background, every other person, all furniture (a chair back, a headrest, a sofa, a pillow, bedding), objects in front of the body, text and logos; '
        .'where something covered the shoulders or chest, restore them naturally with the same clothing. '
        .'Plain white studio background, soft even front light, no hard shadows.';

    /**
     * The same for a pet WITH its owner (the choice "Mazlíček s páníčkem", 15 Nov 2026): this one animal and this one person,
     * both whole and in the same places to each other, nothing of either changed. Built on the lessons of the two above:
     * what must stay is said first and in general words (nothing the person wears is named), then what goes. The leash
     * between them may stay: it is the one thing that joins the two and it is thin, the page says so.
     */
    public const CLEAN_PET_OWNER_PROMPT = 'Photorealistic photo of exactly this same person and exactly this same animal, unchanged. '
        .'The person: keep the face, its features and proportions, the expression, the age, the hair and everything the person wears precisely as they are; '
        .'add nothing, do not beautify, do not change the identity, keep the eyes exactly as they are, open or closed. '
        .'The animal: keep its breed, coat pattern and colours, its pose and proportions precisely as they are. '
        .'Show both of them whole, the person from the head to the feet and the animal from the head to the paws and the tail, '
        .'standing or sitting as in the photo and in the same position to each other. '
        .'Remove the leash (Roman, 15 Nov 2026: the photo is cleaned anyway, and a leash is the thinnest thing of the print), the background, every other person, '
        .'all furniture (a bench, a chair, a sofa), objects on the ground and in the hands, text and logos; the hand that held the leash rests naturally; '
        .'where something covered a part of the person or of the animal, restore that part naturally with the same clothing and the same coat. '
        .'Plain white studio background, soft even light, no shadow on the ground. '.self::KEEP_SEX;

    public function __construct(public readonly int $requestId) {}

    /** Who redraws a photo: the generator itself, or Tripo's image model beside a generator that draws no pictures (Meshy). */
    private function restyler(ModelGenerator $generator): ?ImageRestyler
    {
        if ($generator instanceof ImageRestyler) {
            return $generator;
        }

        return $generator instanceof MeshyGenerator && config('ai.tripo.api_key') ? new TripoGenerator((array) config('ai.tripo')) : null;
    }

    /** AI_CLEAN_PHOTO: always (the default) | never | auto (= with Meshy only; Tripo's own `enable_image_autofix` left a chair back in a bust). */
    /**
     * The same for a whole figure (a person, a toy, an object): the subject alone and whole. Until 15 Nov 2026 a figure
     * was the only kind that went to the generator with its background, so a chair or a wall could become part of it.
     * Nothing is to be invented: what the photo does not show stays out (a figure asked of a photo to the waist is
     * refused by the photo check before it gets here).
     */
    public const CLEAN_FIGURE_PROMPT = 'Photorealistic photo of exactly this same main subject, unchanged: if it is a person, keep the face, its features and proportions, '
        .'the expression, the age, the hair, the pose and everything the person wears precisely as they are, the eyes as they are, add nothing and do not beautify; '
        .'if it is a toy or an object, keep its shape, proportions, colours and every detail precisely as they are. '
        .'Show this one subject alone and whole, in the same pose and from the same side. '
        .'Remove the background, every other person, furniture and other things that do not belong to the subject, text and logos; '
        .'where something covered a part of the subject, restore that part naturally. '
        .'Plain white studio background, soft even light, no shadow on the ground.';

    private function cleansPhoto(ModelGenerator $generator): bool
    {
        return match ((string) config('ai.clean_photo', 'always')) {
            'always' => true,
            'never' => false,
            default => $generator instanceof MeshyGenerator,
        };
    }

    public function handle(ModelGenerator $generator, ModelNormalizer $normalizer): void
    {
        $req = GenerationRequest::find($this->requestId);
        if (! $req || in_array($req->status, ['done', 'failed'], true)) {
            return;
        }

        try {
            $kind = $req->description['kind'] ?? null;
            // a pet has its look; a bust or a figure only says "lowpoly" (the faceted one), nothing else is stored
            $style = $kind === 'pet' ? ($req->description['style'] ?? 'realistic') : (in_array($kind, ['bust', 'figure'], true) ? ($req->description['style'] ?? null) : null);
            $restyler = $this->restyler($generator);
            // the cartoon is drawn of the front photo; a realistic pet, a bust or a figure is cleaned, every side with the same
            // words (the sides keep the shape the generator needs). The customer's wish (docs/AU.md §9), read by WishReader into
            // one English instruction, is added to those words
            $wish = trim((string) ($req->description['wish_en'] ?? ''));
            $photos = $req->type === 'image' ? count($req->photoPaths()) : 0;
            $clean = fn () => match (true) {
                $kind === 'bust' => self::CLEAN_BUST_PROMPT,
                $kind === 'figure' => self::CLEAN_FIGURE_PROMPT,
                ! empty($req->description['with_person']) => self::CLEAN_PET_OWNER_PROMPT,
                default => self::CLEAN_PROMPT,
            };
            // every photo of a pet, a bust or a figure is cleaned, the further sides too (Roman, 8 Dec 2026: the sides went as
            // they were sent, and a room with its owner in it became part of the figure, requests 486 and 374)
            $redraw = match (true) {
                $style === 'cartoon' => self::CARTOON_PROMPT,
                in_array($kind, ['pet', 'bust', 'figure'], true) && $photos >= 1 && $this->cleansPhoto($generator) => $clean(),
                default => null,
            };
            // a pet the owner calls a girl is drawn as one in every picture the model is made of (the owner's words included)
            if ($redraw !== null && $kind === 'pet' && ($req->description['subjects'] ?? '') !== 'all') {
                $redraw = PhotoPrep::sexed($redraw, $req->description['sex'] ?? null);
            }
            if ($redraw !== null && $wish !== '') {
                $redraw .= ' The customer also asks for this change: '.$wish.' Make exactly that change and keep everything else as described above.';
            }
            $sides = $redraw !== null && $photos > 1 && $style !== 'cartoon';
            if (($req->description['stage'] ?? null) === 'reclean') {
                // the photo that could not be cleaned a minute ago (self::cleanOrStop): once more, then the customer is told
                if (! $this->recleanNow($req, $redraw)) {
                    app(PhotoPrep::class)->notPrepared($req, (string) ($req->description['prep']['clean_error'] ?? $req->description['clean_failed'] ?? 'not cleaned'));
                    $this->forgetPhoto($req);

                    return;
                }
            }
            // the photo of a pet or of a whole figure before and after the generator (PhotoPrep, docs/X.md §10; AI_PHOTO_PREP)
            $prep = $req->type === 'image' && PhotoPrep::applies($kind);
            if ($prep && PhotoPrep::cleaner() === 'gemini' && $redraw !== null && $style !== 'cartoon' && ! $sides && ! $req->external_id
                && empty($req->description['stage']) && empty($req->description['prep']['clean'])) {
                // the clean picture: the subject(s) alone and whole on white. Not drawn (a refusal, a timeout): the request says so
                // and goes on below exactly as before (the generator's own cleaning, then the photo as it is)
                // the pet with its owner keeps the owner also when nobody counted the subjects (the count failed, no question asked)
                app(PhotoPrep::class)->clean($req, $wish, self::ownWords($req) ? $redraw : null);
                $req->refresh();
            }
            if ($sides && ! $req->external_id && $restyler && empty($req->description['stage'])) {
                // every side redrawn with the same words, one after another (self::sidesDrawn starts them): Tripo draws one
                // picture at a time and refused the further sides sent at once, so the model was made of the front alone
                // (11 Dec 2026, requests 531-534); the model waits for all of them
                $req->update(['external_id' => 'sides', 'engine' => 'tripo-image', 'status' => 'running', 'cost_cents' => 5 * $photos,
                    'description' => ['stage' => 'images', 'image_tasks' => [], 'image_wait' => array_keys($req->photoPaths()), 'image_failed' => []] + $req->description]);
            }
            if (($req->description['stage'] ?? null) === 'images' && $restyler) {
                $drawn = $this->sidesDrawn($req, $restyler, (string) $redraw);
                if ($drawn === null) {
                    return;
                }
                if (! $drawn) {
                    $this->waitOrGiveUp($req);

                    return;
                }
                $req->refresh();
            }
            if (! $sides && ! $req->external_id && $redraw && $restyler && empty($req->description['stage'])) {
                // first task: the photo redrawn (as a cartoon figure, or as the animal alone)
                try {
                    $handle = $restyler->restyle(Storage::disk('local')->path((string) $req->image_path), $redraw);
                    $req->update(['external_id' => $handle->externalId, 'engine' => $handle->engine, 'status' => 'running',
                        'cost_cents' => (int) ($handle->meta['credits'] ?? 5), 'description' => ['stage' => 'image'] + $req->description]);
                } catch (\Throwable $e) {
                    // refused right away (Tripo "violation of content policy" on a clean photo of a dog, 27 Nov 2026): the
                    // picture is asked of the other cleaner, then the customer is told (self::cleanOrStop); busy = asked again below
                    if (self::busyGenerator($e)) {
                        throw $e;
                    }
                    Log::warning('Photo cleaning refused by the generator', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                    if (! $this->cleanOrStop($req, $e->getMessage(), $redraw)) {
                        return;
                    }
                }
            }
            if ($redraw !== null && ! $restyler && empty($req->description['stage']) && ! $req->external_id) {
                // nothing here cleans the photo (a generator without an image model, no Tripo key): never the photo as it was sent
                if (! $this->cleanOrStop($req, 'no image model to clean the photo with', $redraw)) {
                    return;
                }
            }
            if (($req->description['stage'] ?? null) === 'image' && $restyler) {
                $drawn = $restyler->pollImage(new GenerationHandle((string) $req->engine, (string) $req->external_id));
                // a cleaning the image model refuses or fails is asked of the other cleaner, now and once more a minute later;
                // then the customer is told to try again (self::cleanOrStop). Never a model of the photo as it was sent: it
                // made the monsters of 24 Nov – 7 Dec 2026 (Roman, 8 Dec 2026)
                // failed only because Tripo was busy (28 Nov 2026, a female dog: "You have exceeded the limit of generation",
                // the model was made of the photo as it was and the wish was lost): the picture is asked for again
                if ($drawn->state === GenerationStatus::FAILED && self::busyText((string) $drawn->error)
                    && (int) ($req->description['clean_retries'] ?? 0) < self::CLEAN_RETRIES && $this->attempts() < $this->tries - 12) {
                    $d = (array) $req->description;
                    unset($d['stage']);
                    $req->update(['external_id' => null, 'status' => 'running', 'description' => ['clean_retries' => (int) ($d['clean_retries'] ?? 0) + 1] + $d]);
                    $this->release(15);

                    return;
                }
                if ($drawn->state === GenerationStatus::FAILED) {
                    Log::warning('Photo cleaning failed at the generator', ['id' => $req->id, 'error' => $drawn->error]);
                    if (! $this->cleanOrStop($req, (string) $drawn->error, $redraw)) {
                        return;
                    }
                } elseif ($drawn->state !== GenerationStatus::DONE) {
                    // the picture is the first third of the way
                    $req->update(['progress' => max((int) $req->progress, min(30, (int) round($drawn->progress * 0.3)))]);
                    $this->waitOrGiveUp($req);

                    return;
                } else {
                    // the picture takes the place of the photo (and of the other sides: the model is made of it alone);
                    // it is a picture of the customer's pet, so it is deleted with the photos when the run ends
                    $rel = 'photos/figures/'.Str::uuid().'.png';
                    Storage::disk('local')->put($rel, (string) file_get_contents((string) $drawn->previewPath));
                    @unlink((string) $drawn->previewPath);
                    Storage::disk('local')->delete(array_values($req->photoPaths()));
                    $req->update(['image_path' => $rel, 'views' => null, 'external_id' => null, 'progress' => 30, 'description' => ['stage' => 'model'] + $req->description]);
                }
            }
            if (! $req->external_id) {
                // every figure takes the geometry the generator is set up with (detailed). AI_SMOOTH_FIGURES_STANDARD=true
                // brings back the half-price standard geometry for the figures that are smoothed anyway (miniature, cartoon)
                $cheap = config('ai.smooth_figures_standard') && in_array($style, ['miniature', 'cartoon'], true);
                // the faceted look is made of the geometry alone: no texture is asked for (and paid for) with it
                $options = new GenerationOptions(targetSizeMm: $req->target_mm ? (float) $req->target_mm : null, geometryQuality: $cheap ? 'standard' : null, texture: $style === 'lowpoly' ? false : null);
                $views = array_map(fn ($rel) => Storage::disk('local')->path($rel), $req->photoPaths());
                $handle = match (true) {
                    $req->type !== 'image' => $generator->fromText((string) $req->prompt, $options),
                    count($views) > 1 => $generator->fromImages($views, $req->prompt, $options),
                    default => $generator->fromImage($views['front'] ?? Storage::disk('local')->path((string) $req->image_path), $req->prompt, $options),
                };
                // the picture of a cartoon figure was paid already: the model comes on top of it
                $req->update(['external_id' => $handle->externalId, 'engine' => $handle->engine, 'status' => 'running', 'cost_cents' => (int) ($handle->meta['credits'] ?? $generator->estimatedCostCents()) + (($req->description['stage'] ?? null) === 'model' ? (int) $req->cost_cents : 0)]);
            }

            $status = $generator->poll(new GenerationHandle((string) $req->engine, (string) $req->external_id));

            if ($status->state === GenerationStatus::FAILED) {
                $req->update(['status' => 'failed', 'error' => $status->error]);
                $this->forgetPhoto($req);

                return;
            }
            if ($status->state !== GenerationStatus::DONE) {
                // after the picture of a cartoon figure the model is the other two thirds of the way
                $shown = ($req->description['stage'] ?? null) === 'model' ? 30 + (int) round($status->progress * 0.69) : $status->progress;
                $req->update(['progress' => max((int) $req->progress, min(99, $shown))]);
                $this->waitOrGiveUp($req);

                return;
            }

            // done: normalise to mm + Z-up and hand over to the standard file pipeline
            $uuid = (string) Str::uuid();
            $rel = 'files/'.$uuid.'/original.stl';
            $abs = Storage::disk(ModelFile::DISK)->path($rel);
            File::ensureDirectoryExists(dirname($abs));
            $options = in_array($kind, ['bust', 'figure', 'pet'], true) ? ['clean', 'pedestal', 'solid'] : ['clean', 'solid'];
            // the coloured model is on disk before the slow repair starts: the page shows it while the printable file is made,
            // in its light copy for the browser (GlbLight: a phone waited a minute for 57 MB, Roman 28 Nov 2026)
            $light = null;
            $glb = is_file((string) $status->meshPath) && str_ends_with(strtolower((string) $status->meshPath), '.glb');
            if ($glb) {
                $light = $status->meshPath.'.light.glb';
                if (! app(GlbLight::class)->make((string) $status->meshPath, $light)) {
                    $light = null;
                }
            }
            // before anything of the model is shown: which side is its front, and is it what the picture shows (PhotoPrep)
            $turn = null;
            // a bust is looked at too (two faces, a face at the back: request 621, 19 Dec 2026); its front stays the normaliser's
            $bustCheck = $req->type === 'image' && PhotoPrep::checksBust($kind);
            if ($prep || $bustCheck) {
                $judged = $prep ? app(PhotoPrep::class)->judge($req, (string) $status->meshPath, $light)
                    : app(PhotoPrep::class)->judgeBust($req, (string) $status->meshPath, $light);
                $req->refresh();
                if ($judged['verdict'] !== 'ok') {
                    @unlink((string) $status->meshPath);
                    if ($light !== null) {
                        @unlink($light);
                    }
                    if ($judged['verdict'] === 'retry') {
                        // one more model of the same picture, never more: each one costs the credits of a model (the cost adds up
                        // at `stage = model`)
                        $req->update(['external_id' => null, 'status' => 'running', 'progress' => 30, 'description' => ['stage' => 'model'] + (array) $req->description]);
                        $this->release(1);

                        return;
                    }
                    app(PhotoPrep::class)->reject($req, (string) $judged['code']);
                    $this->forgetPhoto($req);

                    return;
                }
                $turn = $judged['turn_deg'];
            }
            if ($glb) {
                $req->update(['description' => ['preview_glb' => $light ?? (string) $status->meshPath] + (array) $req->description]);
            }
            $normalizer->toPrintableStl((string) $status->meshPath, $abs, (float) ($req->target_mm ?: config('ai.default_target_mm', 80)), str_ends_with(strtolower((string) $status->meshPath), '.glb'), $options, array_filter([
                'pedestal' => $req->description['pedestal'] ?? null,
                'name' => $req->description['pedestal_name'] ?? null,
                'dedication' => $req->description['pedestal_dedication'] ?? null,
                // busts do not always arrive facing the front; the name belongs under the face
                'front' => $kind === 'bust' ? 'auto' : null,
                // a pet or a whole figure: the turn that brings the side the picture shows to the front (PhotoPrep::judge)
                'turn_deg' => $turn ?: null,
                // where the generator's own models look when the shape of the bust does not say (mesh_tool.face_front):
                // Tripo hands them over facing +X, three quarter turns from the front (eight busts of eight, Nov 2026)
                'front_prior' => $kind === 'bust' && str_starts_with((string) $req->engine, 'tripo') ? 3 : null,
                // cut flat across the chest like a sculpted bust, instead of arms that end at the elbows
                'cut' => $kind === 'bust' ? 'bust' : null,
                // the size asked for is the bust's height, base and all, not its longest side (a wide plate made it small)
                'height' => $kind === 'bust' ? true : null,
                'tidy' => in_array($kind, ['bust', 'figure'], true) ? true : null,
                // a whole figure stands on its lowest feet and sinks into the base only as far as a pet's paws (mesh_tool.feet_seat;
                // 9 Dec 2026: the seat of a bust's chest put the base over a sitting puppy's paws)
                'seat' => $kind === 'figure' ? 'feet' : null,
                // the closed figure without a base is kept: changing the base later needs no new generation
                'source_out' => in_array($kind, ['bust', 'figure', 'pet'], true) ? dirname($abs).'/source.stl' : null,
                // the whole bust before the chest cut: its cut can be moved and it can be tilted later without a new generation
                'full_out' => $kind === 'bust' ? dirname($abs).'/source_full.stl' : null,
                // a pet stands on four thin legs: its own bases, its thinnest place measured, the miniature grown (pet_kind.py)
                'pet' => $kind === 'pet' ? true : null,
                'style' => $style,
                // the faceted look: how many triangles the figure gets (mesh_tool.lowpoly)
                'faces' => $style === 'lowpoly' ? (int) ($req->description['faces'] ?? PedestalChanger::FACES_DEFAULT) : null,
                // the customer's own height of the base (mm); nothing = the automatic one
                'ped_h' => ! empty($req->description['pedestal_h']) ? (float) $req->description['pedestal_h'] : null,
                // a figure for the trophy page: the plinth holds its whole footprint and the square one carries the lines (docs/AX.md §8)
                'trophy' => $kind === 'figure' && ! empty($req->description['trophy']) ? true : null,
                // an animal and a person on one base: the footprint of both feet and the paws (pet_kind.stand), never the bust cut
                'person' => $kind === 'pet' && ! empty($req->description['with_person']) ? true : null,
                'roughness' => $style === 'miniature' ? (int) ($req->description['roughness'] ?? 2) : null,
                'name_side' => $kind === 'pet' ? ($req->description['name_side'] ?? null) : null,
                // a girl: what the generator hangs under her belly is cut off (pet_kind.smooth_belly; Roman, 14 Dec 2026)
                'sex' => $kind === 'pet' && ($req->description['sex'] ?? null) === 'female' && empty($req->description['with_person']) ? 'female' : null,
                // …and off the coloured copies the page shows too, or the customer sees what is not printed (26 Dec 2026)
                'glbs' => $kind === 'pet' && $glb && ($req->description['sex'] ?? null) === 'female' ? array_values(array_filter([(string) $status->meshPath, $light])) : null,
                // every triangle's part (figure, base, name): the model goes to print in colours without painting (ModelPainter::auto)
                'parts' => in_array($kind, ['bust', 'figure', 'pet'], true) && config('engines.paint.auto', true) ? true : null,
            ]));
            $normalized = $normalizer->report;
            // what was measured on a pet figurine stays with the request: the page warns about a thin leg or tail
            $measured = array_intersect_key($normalizer->report, array_flip(array_merge(
                $kind === 'pet' ? ['thinnest_mm', 'thinnest_before_mm', 'grown_mm', 'base_mm', 'pedestal', 'engraved_lines', 'stand_error', 'pet_error', 'stumps', 'belly', 'belly_pose', 'belly_cut_share', 'belly_error'] : [],
                // the height of the base as made and the triangles of a faceted figure: the page's sliders start from them
                in_array($kind, ['bust', 'figure', 'pet'], true) ? ['pedestal_h_mm', 'pedestal_auto_mm', 'lowpoly_faces', 'lowpoly_error', 'base_grown_for_stability'] : [],
                // how deep a whole figure's feet stand in its base and by what section they join it (mesh_tool.feet_seat)
                $kind === 'figure' ? ['overlap_mm', 'contact_mm2'] : [],
            )));
            // the paid result stays for a week next to the file: a better normalisation can be run again without new credits
            // where the coloured GLB lies over the STL, exactly (the browser draws it with this and clips it at the base)
            $glbFit = str_ends_with(strtolower((string) $status->meshPath), '.glb') ? $normalizer->glbFit() : null;
            $raw = dirname($abs).'/raw.'.(strtolower(pathinfo((string) $status->meshPath, PATHINFO_EXTENSION)) ?: 'glb');
            if (! @rename((string) $status->meshPath, $raw)) {
                @unlink((string) $status->meshPath);
            }
            // pruned with raw.glb (raw.*, engines.raw_keep_days); ModelFile::previewGlbPath() serves it
            if ($light !== null && ! @rename($light, dirname($abs).'/raw.light.glb')) {
                @unlink($light);
            }

            $name = Str::slug(Str::limit((string) ($req->description['name_en'] ?? $req->prompt ?? 'model'), 40, '')) ?: 'model';
            $file = ModelFile::create([
                'uuid' => $uuid, 'owner_user_id' => $req->owner_user_id, 'anonymous_session_id' => $req->anonymous_session_id,
                'original_name' => $name.'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
                'storage_path' => $rel, 'origin' => 'generated', 'origin_ref' => $req->token, 'status' => ModelFile::STATUS_UPLOADED,
                // tool_params: the file's own record, no new column; the changed-base files of this generation carry the same key (PedestalChanger)
                'tool_params' => ($glbFit || $style === 'lowpoly') ? array_filter(['glb' => $glbFit ?: null, 'lowpoly' => $style === 'lowpoly' ? true : null]) : null,
            ]);
            $req->update(['status' => 'done', 'progress' => 100, 'result_model_file_id' => $file->id] + ($measured ? ['description' => $measured + $req->description] : []));
            GenerationReady::sendFor($req);   // "send me the result": the one mail with the link, if the visitor asked for it
            // the front photo of a bust or a pet waits a day beside the model for the order's videos (SourcePhotos), then goes
            app(SourcePhotos::class)->hold($req, $file);
            $this->forgetPhoto($req);
            // processed, then painted in its parts' colours when the engine named them
            ModelPainter::process($file, $normalized);
        } catch (\Throwable $e) {
            // the generator takes only so many tasks at once (Tripo "You have exceeded the limit of generation", 24 Nov 2026:
            // two visitors from the ads within half a minute, the second one failed): the task waits its turn and is asked
            // for again, the photo stays, the page keeps showing it is being made
            if (self::busyGenerator($e) && $this->attempts() < $this->tries - 6) {
                $req->update(['status' => 'running']);
                $this->release(15);

                return;
            }
            Log::warning('GenerateModel failed', ['id' => $req->id, 'error' => $e->getMessage()]);
            $req->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->forgetPhoto($req);
        }
    }

    /** How many times a picture Tripo failed only for being busy is asked for again before the model is made without it. */
    public const CLEAN_RETRIES = 6;

    /** How many looks (5 s apart) a further side waits for a generator busy with somebody else's picture before it is left out. */
    public const SIDE_WAITS = 24;

    /** The same as busyGenerator for the error of a task that failed later (pollImage gives the words, not the exception). */
    private static function busyText(string $error): bool
    {
        return $error !== '' && self::busyGenerator(new \RuntimeException($error));
    }

    /** The generator refused a new task only because it is busy (too many at once): worth asking again in a moment. */
    public static function busyGenerator(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());

        return str_contains($m, 'exceeded the limit of generation') || str_contains($m, 'too many requests') || str_contains($m, 'rate limit')
            || (str_contains($m, 'task failed') && str_contains($m, '429'));
    }

    /** Not ready yet: look again in five seconds, for ten minutes at most. */
    private function waitOrGiveUp(GenerationRequest $req): void
    {
        if ($this->attempts() >= $this->tries - 1) {
            $req->update(['status' => 'failed', 'error' => 'timeout']);
            $this->forgetPhoto($req);

            return;
        }
        $this->release(5);
    }

    /**
     * The photo was not cleaned by the generator's own image model (refused, failed, still busy after its retries). Never a
     * model of the photo as it was sent (Roman, 8 Dec 2026): the clean picture is asked of PhotoPrep now (unless that failed
     * a moment ago), else once more a minute later (stage `reclean`); when that fails too, the request stops with
     * PhotoPrep::NOT_PREPARED and the page tells the customer to try again in a few minutes.
     *
     * @return bool true = a clean picture is there and the model is made of it; false = the run waits or is over (return)
     */
    private function cleanOrStop(GenerationRequest $req, string $why, ?string $redraw): bool
    {
        $gemini = PhotoPrep::enabled() && PhotoPrep::cleaner() === 'gemini' && $req->image_path;
        if ($gemini && (($req->description['prep']['clean'] ?? null) !== 'failed') && $this->recleanNow($req, $redraw)) {
            return true;
        }
        $d = (array) $req->refresh()->description;
        if ($gemini && empty($d['reclean']) && $this->attempts() < $this->tries - 12) {
            $req->update(['external_id' => null, 'status' => 'running',
                'description' => ['stage' => 'reclean', 'reclean' => 1, 'clean_failed' => mb_substr($why, 0, 200)] + $d]);
            $this->release(max(0, (int) config('ai.photo_prep.reclean_wait', 60)));

            return false;
        }
        app(PhotoPrep::class)->notPrepared($req, $why);
        $this->forgetPhoto($req);

        return false;
    }

    /**
     * The clean picture of PhotoPrep, in the words the generator's image model was asked with (a bust, a cartoon, the pet
     * with its owner), else in PhotoPrep's own (a realistic pet or figure: they know who is to stay). True when it is there.
     */
    private function recleanNow(GenerationRequest $req, ?string $redraw): bool
    {
        $d = (array) $req->description;
        $ok = app(PhotoPrep::class)->clean($req, trim((string) ($d['wish_en'] ?? '')), self::ownWords($req) ? $redraw : null,
            ($d['kind'] ?? null) !== 'bust' && ($d['style'] ?? null) !== 'cartoon');
        $req->refresh();
        if ($ok) {
            // the image model's task is over: the model is made of the clean picture
            $req->update(['external_id' => null, 'description' => array_diff_key((array) $req->description, array_flip(['reclean']))]);
        }

        return $ok;
    }

    /**
     * Whether PhotoPrep cleans in this job's words instead of its own: a bust, a cartoon, and the pet with its owner when the
     * page did not answer "everybody" (PhotoPrep::instruction would keep the animal alone and drop the owner the customer chose).
     */
    private static function ownWords(GenerationRequest $req): bool
    {
        $d = (array) $req->description;

        return ($d['kind'] ?? null) === 'bust' || ($d['style'] ?? null) === 'cartoon' || (! empty($d['with_person']) && ($d['subjects'] ?? '') !== 'all');
    }

    /**
     * The sides redrawn one by one with the same words (docs/AU.md §9). True when every side has its answer: the drawn ones
     * then take the place of the photos (the front, or the first drawn side when the front failed, is the main picture); a
     * side not drawn is left out. When none could be drawn: self::cleanOrStop, and null (the run waits or is over). False
     * while some are still drawn.
     */
    private function sidesDrawn(GenerationRequest $req, ImageRestyler $restyler, string $redraw): ?bool
    {
        $d = (array) $req->description;
        $done = (array) ($d['image_done'] ?? []);
        $failed = (array) ($d['image_failed'] ?? []);
        $tasks = (array) ($d['image_tasks'] ?? []);
        $retries = (array) ($d['image_retries'] ?? []);
        $wait = array_values((array) ($d['image_wait'] ?? []));
        $waits = (int) ($d['image_waits'] ?? 0);
        $photos = $req->photoPaths();
        while (true) {
            $progress = [];
            foreach ($tasks as $view => $id) {
                if (isset($done[$view]) || isset($failed[$view])) {
                    continue;
                }
                $drawn = $restyler->pollImage(new GenerationHandle('tripo-image', (string) $id));
                if ($drawn->state === GenerationStatus::DONE && is_file((string) $drawn->previewPath)) {
                    $rel = 'photos/figures/'.Str::uuid().'.png';
                    Storage::disk('local')->put($rel, (string) file_get_contents((string) $drawn->previewPath));
                    @unlink((string) $drawn->previewPath);
                    $done[$view] = $rel;
                } elseif ($drawn->state === GenerationStatus::FAILED) {
                    // four sides at once meet Tripo's limit easily: a side failed only for that is drawn again
                    $again = null;
                    if (self::busyText((string) $drawn->error) && (int) ($retries[$view] ?? 0) < self::CLEAN_RETRIES && $redraw !== '' && isset($photos[$view])
                        && $this->attempts() < $this->tries - 12) {
                        try {
                            $again = $restyler->restyle(Storage::disk('local')->path((string) $photos[$view]), $redraw)->externalId;
                        } catch (\Throwable) {
                            $again = null;   // still busy: asked again on the next look
                            $retries[$view] = (int) ($retries[$view] ?? 0) + 1;
                            $progress[] = 0;

                            continue;
                        }
                    }
                    if ($again !== null) {
                        $tasks[$view] = $again;
                        $retries[$view] = (int) ($retries[$view] ?? 0) + 1;
                        $progress[] = 0;
                    } else {
                        $failed[$view] = (string) $drawn->error;
                    }
                } else {
                    $progress[] = (int) $drawn->progress;
                }
            }
            // nothing is being drawn: the next side is asked for, and looked at right away. A generator that is still busy
            // (another visitor's picture) is asked again on the next look, SIDE_WAITS times, then that side is left out
            if ($progress !== [] || $wait === []) {
                break;
            }
            $view = (string) array_shift($wait);
            if ($redraw === '' || ! isset($photos[$view])) {
                continue;
            }
            try {
                $tasks[$view] = $restyler->restyle(Storage::disk('local')->path((string) $photos[$view]), $redraw)->externalId;
                $waits = 0;
            } catch (\Throwable $e) {
                if (self::busyGenerator($e) && $waits < self::SIDE_WAITS && $this->attempts() < $this->tries - 12) {
                    $waits++;
                    array_unshift($wait, $view);
                    $progress[] = 0;
                    break;
                }
                $failed[$view] = mb_substr($e->getMessage(), 0, 200);   // refused for itself, or busy for too long: that side is left out
            }
        }
        $req->update(['description' => ['image_tasks' => $tasks, 'image_wait' => $wait, 'image_waits' => $waits, 'image_retries' => $retries, 'image_done' => $done, 'image_failed' => $failed] + $d]);
        if ($progress !== []) {
            $req->update(['progress' => max((int) $req->progress, min(30, (int) round(min($progress) * 0.3)))]);

            return false;
        }
        $rest = array_diff_key((array) $req->description, array_flip(['stage', 'image_tasks', 'image_wait', 'image_waits', 'image_done', 'image_failed', 'image_retries']));
        if ($done === []) {
            Log::warning('No side could be cleaned by the generator', ['id' => $req->id, 'failed' => $failed]);
            $req->update(['external_id' => null, 'description' => $rest]);

            return $this->cleanOrStop($req, implode('; ', $failed) ?: 'no side cleaned', $redraw) ? true : null;
        }
        $front = $done['front'] ?? reset($done);
        $views = array_intersect_key($done, array_flip(['left', 'back', 'right']));
        if (! isset($done['front'])) {
            $views = [];   // without its front the sides are not a set the generator can place: the one drawn picture alone
        }
        Storage::disk('local')->delete(array_values(array_diff($req->photoPaths(), array_values($done))));
        $req->update(['image_path' => $front, 'views' => $views ?: null, 'external_id' => null, 'progress' => 30,
            'description' => ['stage' => 'model'] + ($failed !== [] ? ['clean_failed' => implode('; ', $failed)] : []) + $rest]);

        return true;
    }

    /** Personal photos (figures, busts) are not kept: delete the files and the paths once the run is over. */
    private function forgetPhoto(GenerationRequest $req): void
    {
        if (empty($req->description['delete_photo']) || ! $req->photoPaths()) {
            return;
        }
        $req->forgetPhotos();
    }
}
