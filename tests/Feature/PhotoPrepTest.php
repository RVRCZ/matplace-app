<?php

namespace Tests\Feature;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PhotoPrep;
use App\Domain\Generation\Refusals;
use App\Domain\Stats\ActivityStream;
use App\Engines\Contracts\ModelGenerator;
use App\Engines\Generator\FakeGenerator;
use App\Engines\Repair\PythonTool;
use App\Jobs\GenerateModel;
use App\Models\AiCall;
use App\Models\Event;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * The photo of a pet figurine or of a whole figure before and after the generator (App\Domain\Generation\PhotoPrep,
 * docs/X.md §10): the clean picture, the question who is to be on the statuette, the turn to the front, the comparison
 * of the model with the picture and its one retry. Nothing is paid for: the generator is the fake one and every outside
 * service (the photo check, the picture model, the vision) is Http::fake; a request to anything else fails the test.
 */
class PhotoPrepTest extends TestCase
{
    use RefreshDatabase;

    /** What the faked vision answers, in order: the counts of the subjects, then the comparisons of a model with its picture. */
    private array $counts = [];

    private array $checks = [];

    /** What the faked vision says of the view of a pet's photo, in order (default: level, the view that is left as it is). */
    private array $views = [];

    /** The words the picture model was asked with, and how many times each service was called. */
    private array $cleaned = [];

    /** The words each comparison of a model with its picture was asked with. */
    private array $checked = [];

    private array $calls = ['count' => 0, 'clean' => 0, 'check' => 0, 'moderate' => 0, 'view' => 0];

    private array $moderated = [];

    private bool $cleanFails = false;

    private ?string $picture = null;

    /** Whether the next clean pictures come back cut off at the bottom edge. */
    private array $cut = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.gemini.api_key' => 'g', 'ai.daily_limits.generate_guest' => 50,
            'ai.clean_photo' => 'always', 'ai.photo_prep.enabled' => true, 'ai.photo_prep.cleaner' => 'gemini', 'ai.photo_prep.vision' => 'gemini',
            'ai.photo_prep.check_wait' => 0, 'ai.photo_prep.reclean_wait' => 0]);
        Storage::fake('models');
        Storage::fake('local');
        FakeGenerator::$restyled = [];
        FakeGenerator::$stl = null;
        FakeGenerator::$models = 0;
        FakeGenerator::$imageFails = false;
        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => function (Request $r) {
                $this->calls['moderate']++;
                $this->moderated[] = (string) $r['system'];

                return Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'pet', 'reason' => ''])]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 20]]);
            },
            'generativelanguage.googleapis.com/*' => function (Request $r) {
                if (str_contains($r->url(), 'flash-image')) {
                    $this->calls['clean']++;
                    $this->cleaned[] = (string) collect($r['contents'][0]['parts'])->pluck('text')->filter()->implode(' ');
                    if ($this->cleanFails) {
                        return Http::response(['error' => ['message' => 'The model is overloaded.']], 503);
                    }

                    return Http::response(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($this->cleanPicture())]]]]]],
                        'usageMetadata' => ['promptTokenCount' => 1300, 'candidatesTokenCount' => 1290], 'modelVersion' => 'gemini-2.5-flash-image']);
                }
                $system = (string) ($r['system_instruction']['parts'][0]['text'] ?? '');
                if (str_contains($system, 'Count the living subjects')) {
                    $this->calls['count']++;
                    $answer = array_shift($this->counts) ?? ['people' => 0, 'animals' => 1];
                } elseif (str_contains($system, 'Say where the camera stood')) {
                    $this->calls['view']++;
                    $answer = array_shift($this->views) ?? ['view' => 'level'];
                } else {
                    $this->calls['check']++;
                    $this->checked[] = $system;
                    $answer = array_shift($this->checks) ?? self::fine();
                }
                if ($answer === 'down') {
                    return Http::response(['error' => ['message' => 'unavailable']], 500);
                }

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]]]], 'usageMetadata' => ['promptTokenCount' => 800, 'candidatesTokenCount' => 30], 'modelVersion' => 'gemini-3.8-flash']);
            },
        ]);
    }

    protected function tearDown(): void
    {
        FakeGenerator::$stl = null;
        FakeGenerator::$models = 0;
        parent::tearDown();
    }

    private static function fine(): array
    {
        return ['extra_parts' => false, 'foreign_objects' => false, 'missing_subject' => false, 'incomplete' => false, 'same_side_view' => 1, 'note' => ''];
    }

    private static function faulty(string $fault, string $note = 'a second dog head on the back'): array
    {
        return [$fault => true, 'note' => $note] + self::fine();
    }

    /** The "clean picture" the picture model sends: a dark figure on white (or the picture a test has drawn of its model). */
    private function cleanPicture(): string
    {
        if ($this->picture !== null) {
            return (string) file_get_contents($this->picture);
        }
        $img = imagecreatetruecolor(240, 240);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        // $cut: the figure runs out of the bottom edge, as a dog photographed from the chest up does
        imagefilledrectangle($img, 70, 60, 170, array_shift($this->cut) ? 239 : 200, imagecolorallocate($img, 90, 70, 50));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function make(array $more = [], string $kind = 'pet')
    {
        return $this->post('/api/generate', ['image' => UploadedFile::fake()->image('rex.jpg', 800, 600), 'kind' => $kind, 'consent' => 1] + $more, ['Accept' => 'application/json']);
    }

    /** A pet's photo sent, and the request it made. */
    private function made(): GenerationRequest
    {
        $this->make()->assertCreated();

        return GenerationRequest::query()->latest('id')->firstOrFail();
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    private function again(GenerationRequest $req): GenerationRequest
    {
        (new GenerateModel($req->id))->handle(app(ModelGenerator::class), app(ModelNormalizer::class));

        return $req->refresh();
    }

    public function test_one_subject_on_the_photo_is_never_asked_about(): void
    {
        $this->python();
        $this->counts = [['people' => 0, 'animals' => 1]];
        $this->make(['subjects' => 'ask'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame(1, $this->calls['count']);
        $req = GenerationRequest::firstOrFail();
        $this->assertArrayNotHasKey('subjects', $req->description);
        $this->assertArrayNotHasKey('with_person', $req->description);
        // the clean picture was drawn of the one animal, and the model made of it once
        $this->assertSame(1, $this->calls['clean']);
        $this->assertStringContainsString('Show this one animal alone', $this->cleaned[0]);
        $this->assertSame('gemini', $req->description['prep']['clean']);
        $this->assertSame(1, FakeGenerator::$models);
        // a page that does not ask (the trophy page, an older page in a browser's store) gets no question and no count at all
        $this->make()->assertCreated();
        $this->assertSame(1, $this->calls['count']);
        // a person alone on the figure page: no question either
        $this->counts = [['people' => 1, 'animals' => 0]];
        $this->make(['subjects' => 'ask'], 'figure')->assertCreated();
        $this->assertStringContainsString('Show this one subject alone and whole', end($this->cleaned));
        // nobody could count (the vision is down): nothing is asked, the one subject is made
        $this->counts = ['down'];
        $this->make(['subjects' => 'ask'])->assertCreated();
        $this->assertNull(PhotoPrep::question('pet', null));
        // the calls are booked like every other AI call
        $this->assertSame(2, AiCall::where('kind', 'photo_count')->count(), 'the two counts that were answered');
        $this->assertGreaterThan(0.5, (float) AiCall::where('kind', 'photo_clean')->firstOrFail()->cost_czk);
        $this->assertSame(1, AiCall::where('kind', 'photo_check')->where('subject_type', 'generation_request')->where('subject_id', $req->id)->count());
    }

    public function test_several_subjects_are_asked_about_once_and_both_answers_reach_the_clean_picture(): void
    {
        $this->python();
        // a woman in an armchair with a dog at her feet (order 643): the question, the pet alone preselected, nothing kept meanwhile
        $this->counts = [['people' => 1, 'animals' => 1]];
        $this->make(['subjects' => 'ask'])->assertStatus(409)->assertJsonPath('error', 'ask_subjects')
            ->assertJsonPath('question.options', ['pet', 'all'])->assertJsonPath('question.default', 'pet')->assertJsonPath('question.people', 1)->assertJsonPath('question.animals', 1);
        $this->assertSame(0, GenerationRequest::count());
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));
        $this->assertSame(0, $this->calls['clean']);
        // the photo check did not refuse the person or a second animal: the page asks instead
        $this->assertStringContainsString('NOT a reason to refuse', $this->moderated[0]);
        $this->assertStringNotContainsString('"several" when there is more than one animal', $this->moderated[0]);

        // "Jen mazlíček": the animal alone, as the page always made it
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame(1, $this->calls['count'], 'the answer is not counted again');
        $alone = GenerationRequest::latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('subjects', $alone->description);
        $this->assertStringContainsString('Show this one animal alone', $this->cleaned[0]);
        $this->assertStringContainsString('Remove every person', $this->cleaned[0]);

        // "Všichni na fotce": the person stands beside the pet (the figurine with its owner, the consent of a person)
        $this->make(['subjects' => 'all', 'with_person' => '1', 'style' => 'cartoon'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $all = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('all', $all->description['subjects']);
        $this->assertTrue($all->description['with_person']);
        $this->assertSame('person', $all->description['consent_kind']);
        $this->assertSame('realistic', $all->description['style']);
        $words = $this->cleaned[1];
        $this->assertStringContainsString('exactly the same people and animals', $words);
        $this->assertStringContainsString('Show all of them together', $words);
        foreach (['plain low block', 'complete that part plausibly', 'on a screen belong to the background', 'Plain pure white background', 'add nothing, do not beautify'] as $must) {
            $this->assertStringContainsString($must, $words);
        }
        // nothing a person wears is named (GenerateModel::CLEAN_BUST_PROMPT: "the glasses" drew glasses)
        $this->assertDoesNotMatchRegularExpression('/\b(glasses|hat|jacket|beard)\b/i', $words);
        $this->assertSame('1', $this->getJson('/api/generate/'.$all->token)->json('generation.options.with_person'));
        // the comparison knows that all of them were wanted (request 638: three cats judged "two extra cats"); the pet alone is not told so
        $this->assertStringContainsString('asked for ALL the people and animals', end($this->checked));
        $this->assertStringContainsString('NO extra part and NO copy', end($this->checked));
        $this->assertStringNotContainsString('asked for ALL', $this->checked[0]);

        // two dogs and nobody else: the same question; a person and a dog on the figure page: the main figure or everybody
        $this->assertSame(['options' => ['pet', 'all'], 'default' => 'pet', 'people' => 0, 'animals' => 2], PhotoPrep::question('pet', ['people' => 0, 'animals' => 2]));
        $this->assertNull(PhotoPrep::question('pet', ['people' => 2, 'animals' => 0]), 'no animal: the photo check says so, not this question');
        $this->counts = [['people' => 2, 'animals' => 0]];
        $this->make(['subjects' => 'ask'], 'figure')->assertStatus(409)->assertJsonPath('question.options', ['main', 'all'])->assertJsonPath('question.default', 'main');
        $this->make(['subjects' => 'all'], 'figure')->assertCreated();
        $this->assertSame('all', GenerationRequest::latest('id')->firstOrFail()->description['subjects']);
        $this->make(['subjects' => 'main'], 'figure')->assertCreated();
        $this->assertStringContainsString('take the one that is the main subject', end($this->cleaned));
        $this->make(['subjects' => 'everybody'])->assertStatus(422);
        // a bust is one person by nature: never asked, never counted
        $before = $this->calls['count'];
        $this->make(['subjects' => 'ask'], 'bust')->assertCreated();
        $this->assertSame($before, $this->calls['count']);
        // what is kept of it is only the look at the finished bust (judgeBust, 19 Dec 2026)
        $this->assertSame([], array_diff(array_keys((array) (GenerationRequest::latest('id')->firstOrFail()->description['prep'] ?? [])), ['check', 'judge_ms', 'faces', 'face_view', 'check_note']));
    }

    public function test_a_pet_photographed_from_above_or_head_on_is_drawn_anew_from_its_own_height(): void
    {
        // Roman, 13 Dec 2026: "all are deformed, people's photos are bad". The picture kept the side of the photo, so a dog
        // taken from above (request 564) or straight from the front (566) reached the generator with that view
        foreach (['above' => 'taken from above', 'front' => 'straight from the front', 'behind' => 'from behind the animal'] as $view => $said) {
            $this->views = [['view' => $view]];
            $this->cleaned = [];
            $req = $this->made();
            $words = (string) end($this->cleaned);
            $this->assertStringContainsString($said, $words, $view);
            $this->assertStringContainsString('Do not repeat that view', $words);
            $this->assertStringContainsString('at the height of the animal\'s chest', $words);
            $this->assertStringContainsString('standing, sitting or lying on level ground as it does on the photo', $words);
            $this->assertStringNotContainsString('same side and at the same angle', $words, 'the view of the photo is not kept');
            $this->assertStringNotContainsString('same pose, same proportions', $words);
            $this->assertStringContainsString('Plain pure white background', $words);
            $this->assertStringContainsString(GenerateModel::KEEP_SEX, $words);
            $this->assertSame($view, $req->description['prep']['view'] ?? null, 'the request says what was seen');
        }
        $this->assertSame(3, $this->calls['view']);

        // a photo taken level stays as it was: the same side, the same pose
        $this->cleaned = [];
        $req = $this->made();
        $this->assertStringContainsString('same side and at the same angle', (string) end($this->cleaned));
        $this->assertStringContainsString('same pose, same proportions', (string) end($this->cleaned));
        $this->assertStringNotContainsString('Do not repeat that view', (string) end($this->cleaned));
        $this->assertSame('level', $req->description['prep']['view'] ?? null);

        // nobody could say (the vision is down): the picture is drawn as before, and it is drawn
        $this->views = ['down'];
        $this->cleaned = [];
        $req = $this->made();
        $this->assertStringContainsString('same side and at the same angle', (string) end($this->cleaned));
        $this->assertSame('gemini', $req->description['prep']['clean'] ?? null);
        $this->assertArrayNotHasKey('view', (array) $req->description['prep']);

        // the customer's wish goes with the new view
        $this->assertStringEndsWith('The customer also asks for this change: tail down Make exactly that change and keep everything else as described above.',
            PhotoPrep::instruction('pet', '', 'tail down', 'above'));
    }

    public function test_a_pet_with_one_ear_up_keeps_its_two_different_ears(): void
    {
        // 26 Dec 2026, the puppy Jack: one ear up, one folded; the clean picture gave him a pair of folded ones
        $ears = fn (string $left, string $right): array => ['view' => 'level', 'pose' => 'unknown', 'ear_left' => $left, 'ear_right' => $right];
        $prep = function (array $views, array $extra = []): array {
            $this->views = $views;
            $this->cleaned = [];
            $this->make($extra)->assertCreated()->assertJsonPath('generation.status', 'done');

            return (array) GenerationRequest::latest('id')->firstOrFail()->description['prep'];
        };
        $said = 'The two ears of this animal are carried DIFFERENTLY';

        $right = $prep([$ears('folded', 'up'), $ears('folded', 'up')]);
        $this->assertSame(['folded-up', 'yes'], [$right['ears'], $right['ears_kept']]);
        $this->assertCount(1, $this->cleaned);
        $this->assertStringContainsString($said, $this->cleaned[0]);
        $this->assertStringContainsString('on the left side of the picture is folded over', $this->cleaned[0]);
        $this->assertStringContainsString('on the right side of the picture stands straight up', $this->cleaned[0]);

        // drawn mirrored: the ears alone are put right in the finished picture
        $again = $prep([$ears('folded', 'up'), $ears('up', 'folded'), $ears('hanging', 'up')]);
        $this->assertSame('redrawn', $again['ears_kept']);
        $this->assertCount(2, $this->cleaned);
        $this->assertStringStartsWith('Change only the ears of the animal in this picture', $this->cleaned[1]);

        // two ears alike: the photo is drawn once more with the mistake named; in another posture it is not taken
        $this->assertSame('redrawn', $prep([$ears('folded', 'up'), $ears('up', 'up'), $ears('folded', 'up')])['ears_kept']);
        $this->assertStringStartsWith('An earlier try gave the animal two ears that are alike', $this->cleaned[1]);
        $this->assertStringContainsString('Remove every person', $this->cleaned[1]);
        $sits = ['pose' => 'sitting'];
        $this->assertSame(['yes', 'lost'], array_values(array_intersect_key($prep([$sits + $ears('folded', 'up'), $sits + $ears('up', 'up'), $sits + $ears('up', 'up'),
            ['pose' => 'standing'] + $ears('folded', 'up')]), ['pose_kept' => 1, 'ears_kept' => 1])));

        // not put right: the first picture stays, never a third one
        $this->assertSame('lost', $prep([$ears('folded', 'up'), $ears('up', 'up'), $ears('up', 'up')])['ears_kept']);
        $this->assertCount(2, $this->cleaned);

        // a matching pair, or an ear nobody sees: nothing is said and nothing is looked for
        foreach ([$ears('up', 'up'), $ears('folded', 'hanging'), $ears('up', 'unknown'), ['view' => 'level', 'pose' => 'unknown']] as $look) {
            $plain = $prep([$look]);
            $this->assertSame([false, false], [isset($plain['ears']), isset($plain['ears_kept'])]);
            $this->assertCount(1, $this->cleaned);
            $this->assertStringNotContainsString($said, $this->cleaned[0]);
        }
    }

    public function test_a_sitting_pet_is_drawn_sitting_and_a_picture_in_another_posture_is_drawn_again(): void
    {
        // 26 Dec 2026, request 732: the dog sat on the photo, the clean picture (and so the statue) showed it standing
        $sits = ['view' => 'above', 'pose' => 'sitting'];
        $stands = ['view' => 'level', 'pose' => 'standing'];
        $prep = function (array $views, array $extra = []): array {
            $this->views = $views;
            $this->cleaned = [];
            $this->make($extra)->assertCreated()->assertJsonPath('generation.status', 'done');

            return (array) GenerationRequest::latest('id')->firstOrFail()->description['prep'];
        };
        $said = 'The animal on the photo SITS';

        $right = $prep([$sits, ['view' => 'level', 'pose' => 'sitting']]);
        $this->assertSame(['sitting', 'yes'], [$right['pose'], $right['pose_kept']]);
        $this->assertCount(1, $this->cleaned);
        $this->assertStringContainsString($said, $this->cleaned[0]);
        $this->assertStringContainsString('Do not repeat that view', $this->cleaned[0]);

        // wrong once: drawn again with the mistake named
        $again = $prep([$sits, $stands, ['view' => 'level', 'pose' => 'sitting']]);
        $this->assertSame('redrawn', $again['pose_kept']);
        $this->assertCount(2, $this->cleaned);
        $this->assertStringStartsWith('An earlier try drew the animal in another posture', $this->cleaned[1]);

        // wrong twice: never a third picture, the request says so
        $this->assertSame('lost', $prep([$sits, $stands, $stands])['pose_kept']);
        $this->assertCount(2, $this->cleaned);

        // the posture not told: nothing is said and nothing is looked for
        $unknown = $prep([['view' => 'level', 'pose' => 'unknown']]);
        $this->assertSame([false, false], [isset($unknown['pose']), isset($unknown['pose_kept'])]);
        $this->assertCount(1, $this->cleaned);
        $this->assertStringNotContainsString('The animal on the photo', $this->cleaned[0]);

        // a photo from the side keeps its side, and the posture is said there too
        $this->assertStringContainsString($said, PhotoPrep::instruction('pet', '', '', 'level', '', 'sitting'));
    }

    public function test_the_view_is_asked_only_of_a_pet_alone_and_only_with_the_switch_on(): void
    {
        // a whole figure of a person: nobody asks where the camera stood, a person from the front is what the generator wants
        $before = $this->calls['view'];
        $this->views = [['view' => 'above']];
        $this->make([], 'figure')->assertCreated();
        $this->assertSame($before, $this->calls['view']);
        $this->assertStringContainsString('same side and at the same angle', (string) end($this->cleaned));
        $this->assertSame('same', str_contains(PhotoPrep::instruction('figure', '', '', 'above'), 'Do not repeat') ? 'new' : 'same');
        $this->assertSame('same', str_contains(PhotoPrep::instruction('pet', 'all', '', 'above'), 'Do not repeat') ? 'new' : 'same', 'several subjects keep their places to each other');
        $this->assertSame('same', str_contains(PhotoPrep::instruction('pet', '', '', 'sideways'), 'Do not repeat') ? 'new' : 'same', 'only the views that are named');

        // AI_PHOTO_PREP_VIEW=false: as before 13 Dec 2026
        config(['ai.photo_prep.view' => false]);
        $this->views = [['view' => 'above']];
        $req = $this->made();
        $this->assertSame($before, $this->calls['view']);
        $this->assertStringContainsString('same side and at the same angle', (string) end($this->cleaned));
        $this->assertArrayNotHasKey('view', (array) $req->description['prep']);
    }

    public function test_a_clean_picture_that_fails_falls_back_to_what_was_done_before_and_says_so(): void
    {
        $this->python();
        $this->cleanFails = true;
        // with the generator's own cleaning switched on (production): that one is used, as before
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::firstOrFail();
        $this->assertSame('failed', $req->description['prep']['clean']);
        $this->assertStringContainsString('503', $req->description['prep']['clean_error']);
        $this->assertCount(1, FakeGenerator::$restyled);
        $this->assertSame(GenerateModel::CLEAN_PROMPT, FakeGenerator::$restyled[0]);
        $this->assertSame(1, $this->calls['clean'], 'asked once, not at every look of the job');
        $this->assertNotNull($req->result_model_file_id);

        // that one fails too (order 643, most likely): never the photo as it is (Roman, 8 Dec 2026: the monsters of requests
        // 486, 374, 501). The clean picture is asked once more a minute later; still nothing: no model, the customer is told
        FakeGenerator::$imageFails = true;
        $models = FakeGenerator::$models;
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'running');
        $wait = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['reclean', 1, 'fake_image_failed'], [$wait->description['stage'], $wait->description['reclean'], $wait->description['clean_failed']]);
        $this->assertSame(2, $this->calls['clean'], 'not asked again at once: it failed a moment ago');
        $this->again($wait);
        $this->assertSame(['failed', PhotoPrep::NOT_PREPARED], [$wait->status, $wait->error]);
        $this->assertSame(3, $this->calls['clean'], 'asked once more, a minute later');
        $this->assertSame($models, FakeGenerator::$models, 'no model of the photo as it was sent');
        $this->assertNull($wait->image_path);
        $this->assertSame(1, Event::where('type', 'photo_rejected')->where('meta->step', 'clean')->where('meta->code', 'not_prepared')->count());
        // the page shows the sentence of this reason, the log keeps what the services said
        $this->assertSame(PhotoPrep::NOT_PREPARED, $this->getJson('/api/generate/'.$wait->token)->json('generation.error'));
        $this->assertStringContainsString('zkuste to prosím za pár minut', Refusals::message('pet', 'not_prepared'));

        // the picture model is back a minute later: the model is made of its clean picture
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'running');
        $this->cleanFails = false;
        $back = $this->again(GenerationRequest::latest('id')->firstOrFail());
        FakeGenerator::$imageFails = false;
        $this->assertSame(['done', 'gemini', 'model'], [$back->status, $back->description['prep']['clean'], $back->description['stage']]);
        $this->assertArrayNotHasKey('reclean', $back->description);
        $this->assertNotNull($back->result_model_file_id);
        $this->assertCount(3, FakeGenerator::$restyled);

        // the choice "tripo" as the cleaner: the picture model is never asked, the photo goes to nobody new
        config(['ai.clean_photo' => 'always', 'ai.photo_prep.cleaner' => 'tripo']);
        $before = $this->calls['clean'];
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame($before, $this->calls['clean']);
        $this->assertCount(4, FakeGenerator::$restyled);
        $this->assertArrayNotHasKey('clean', GenerationRequest::latest('id')->firstOrFail()->description['prep']);
    }

    public function test_a_clean_picture_still_cut_off_at_an_edge_is_given_room_and_drawn_once_more(): void
    {
        $this->python();
        $this->cut = [true, false];
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::firstOrFail();
        $this->assertSame(2, $this->calls['clean']);
        $this->assertStringContainsString('cut off at its bottom edge', $this->cleaned[1]);
        $this->assertSame('completed', $req->description['prep']['cut']);
        // drawn again and cut again: the first picture stays, and nobody is asked a third time
        $this->cut = [true, true];
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame(4, $this->calls['clean']);
        $this->assertSame('still', GenerationRequest::latest('id')->firstOrFail()->description['prep']['cut']);
        // a whole picture is drawn once
        $this->make(['subjects' => 'pet'])->assertCreated();
        $this->assertSame(5, $this->calls['clean']);
        $this->assertArrayNotHasKey('cut', GenerationRequest::latest('id')->firstOrFail()->description['prep']);
        $this->assertSame([], PhotoPrep::cutSides($this->cleanPicture()));
    }

    public function test_the_model_is_turned_so_that_the_side_of_the_picture_is_its_front(): void
    {
        $this->python();
        $dir = sys_get_temp_dir().'/mp_prep_'.uniqid();
        File::ensureDirectoryExists($dir);
        // a person and a dog side by side; the "photo" was taken from behind them (the camera at +Y, 90 degrees)
        MeshFixtures::personAndDogStl($dir.'/pair.stl');
        $drawn = app(PythonTool::class)->runScript('front_tool.py', ['picture', $dir.'/pair.stl', $dir.'/behind.png', json_encode(['azimuth' => 90])]);
        $this->assertTrue($drawn['ok'] ?? false, json_encode($drawn));

        // the tool alone: no prior, the outline says where the camera stood; the four views are drawn
        $found = app(PythonTool::class)->runScript('front_tool.py', ['front', $dir.'/pair.stl', $dir.'/behind.png', $dir.'/sheet.png', json_encode(['yup' => false, 'prior' => null])]);
        $this->assertTrue($found['ok']);
        $this->assertTrue($found['matched']);
        $this->assertEqualsWithDelta(90.0, $found['azimuth'], 15.0);
        $this->assertEqualsWithDelta(180.0, $found['turn_deg'], 15.0);
        $this->assertFileExists($dir.'/sheet.png');
        $this->assertSame(4 * 420, getimagesize($dir.'/sheet.png')[0]);
        // a photo as it was sent (no plain background): nothing to match, the generator's usual front decides
        $noise = imagecreatetruecolor(200, 200);
        // stripes and bands of very different colours: no edge of it is one plain colour (random dots sometimes were)
        for ($i = 0; $i < 20; $i++) {
            imagefilledrectangle($noise, $i * 10, 0, $i * 10 + 9, 199, imagecolorallocate($noise, ($i * 97) % 256, ($i * 53 + 80) % 256, ($i * 151 + 30) % 256));
        }
        for ($i = 0; $i < 20; $i += 2) {
            imagefilledrectangle($noise, 0, $i * 10, 199, $i * 10 + 9, imagecolorallocate($noise, ($i * 61 + 200) % 256, ($i * 131) % 256, ($i * 17 + 120) % 256));
        }
        imagepng($noise, $dir.'/noise.png');
        $prior = app(PythonTool::class)->runScript('front_tool.py', ['front', $dir.'/pair.stl', $dir.'/noise.png', '-', json_encode(['yup' => false, 'prior' => 0])]);
        $this->assertFalse($prior['matched']);
        $this->assertEqualsWithDelta(270.0, $prior['turn_deg'], 0.01);

        // the normaliser turns by any angle and says so; the matrix of the coloured preview carries the same turn
        $n = app(ModelNormalizer::class);
        $n->toPrintableStl($dir.'/pair.stl', $dir.'/turned.stl', 100, false, ['clean'], ['turn_deg' => 180.0]);
        $this->assertEqualsWithDelta(180.0, $n->report['turned'], 0.01);
        $this->assertLessThan(0, $n->report['to_out'][0], 'x is mirrored by a half turn');
        $n->toPrintableStl($dir.'/pair.stl', $dir.'/kept.stl', 100, false, ['clean'], []);
        $this->assertArrayNotHasKey('turned', $n->report);
        $this->assertGreaterThan(0, $n->report['to_out'][0]);

        // the whole way: the generator hands this model over, the clean picture shows it from behind
        FakeGenerator::$stl = $dir.'/pair.stl';
        $this->picture = $dir.'/behind.png';
        $this->make(['subjects' => 'all', 'with_person' => '1', 'target_mm' => 100])->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::latest('id')->firstOrFail();
        $front = $req->description['prep']['front'];
        $this->assertTrue($front['matched']);
        $this->assertEqualsWithDelta(180.0, $front['turn_deg'], 15.0);
        // the page turns the coloured preview by the same angle (in quarter turns), and the printable file is the turned one
        $this->assertEqualsWithDelta($front['turn_deg'] / 90, $this->getJson('/api/generate/'.$req->token)->json('generation.preview_turns'), 0.001);
        $this->assertNotNull($req->result_model_file_id);
        File::deleteDirectory($dir);
    }

    public function test_a_model_that_matches_its_picture_is_offered_at_once(): void
    {
        $this->python();
        $r = $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::firstOrFail();
        $this->assertSame('ok', $req->description['prep']['check']);
        $this->assertArrayNotHasKey('retries', $req->description['prep']);
        $this->assertSame(1, $this->calls['check']);
        $this->assertSame(1, FakeGenerator::$models);
        $this->assertNotNull($r->json('generation.file.uuid'));
        $this->assertSame(0, Event::where('type', 'photo_rejected')->count());
        // the personal pictures are gone when the run ends, the clean picture with them
        $this->assertNull($req->image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));

        // nobody to compare once (Gemini "high demand", request 501, 7 Dec 2026): asked again, and that answer counts
        $this->checks = ['down', self::faulty('extra_parts'), self::faulty('extra_parts')];
        $this->make(['subjects' => 'pet'])->assertCreated();
        $faulty = $this->again(GenerationRequest::latest('id')->firstOrFail());   // the one more model after the fault
        $this->assertSame(PhotoPrep::UNFIT, $faulty->error, 'the fault found on the second asking counts like any other');
        // nobody to compare three times: the model of the clean picture is offered, as it was before the comparison existed
        $this->checks = ['down', 'down', 'down'];
        $calls = $this->calls['check'];
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame('unavailable', GenerationRequest::latest('id')->firstOrFail()->description['prep']['check']);
        $this->assertSame($calls + 3, $this->calls['check']);
    }

    public function test_a_bust_the_generator_could_not_clean_is_cleaned_by_the_picture_model_in_its_own_words(): void
    {
        // Roman's portrait (15 Nov 2026): Tripo's image model failed twice. The bust is cleaned by the picture model with the
        // bust's own words, and a portrait cut across the chest is not "completed" with legs
        $this->python();
        FakeGenerator::$imageFails = true;
        try {
            $this->make([], 'bust')->assertCreated()->assertJsonPath('generation.status', 'done');
        } finally {
            FakeGenerator::$imageFails = false;
        }
        $bust = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('gemini', $bust->description['prep']['clean']);
        $this->assertSame(1, $this->calls['clean'], 'one picture, no completion of a bust');
        $this->assertStringStartsWith(GenerateModel::CLEAN_BUST_PROMPT, $this->cleaned[0]);
        $this->assertNotNull($bust->result_model_file_id);
        // the pet with its owner is cleaned in its own words too, the cartoon is drawn as a cartoon
        FakeGenerator::$imageFails = true;
        try {
            $this->make(['with_person' => '1'])->assertCreated()->assertJsonPath('generation.status', 'done');
            $this->assertStringStartsWith(GenerateModel::CLEAN_PET_OWNER_PROMPT, end($this->cleaned));
            $this->make(['style' => 'cartoon'])->assertCreated()->assertJsonPath('generation.status', 'done');
            $this->assertStringStartsWith(GenerateModel::CARTOON_PROMPT, end($this->cleaned));
        } finally {
            FakeGenerator::$imageFails = false;
        }
    }

    public function test_a_model_that_fails_once_is_made_once_more_and_then_offered(): void
    {
        $this->python();
        $this->checks = [self::faulty('extra_parts'), self::fine()];
        $r = $this->make(['subjects' => 'pet'])->assertCreated();
        $req = GenerationRequest::firstOrFail();
        // the first model is thrown away unseen: nothing to show, no file, the request still running
        $this->assertSame('running', $req->status);
        $this->assertNull($req->result_model_file_id);
        $this->assertNull($req->external_id);
        $this->assertSame(1, $req->description['prep']['retries']);
        $this->assertSame('extra_parts', $req->description['prep']['first_fault']);
        $this->assertNull($this->getJson('/api/generate/'.$req->token)->json('generation.preview_glb_url'));
        $this->assertNull($this->getJson('/api/generate/'.$req->token)->json('generation.file'));
        $this->assertSame(1, $this->calls['clean'], 'the same clean picture, not a new one');

        $req = $this->again($req);
        $this->assertSame('done', $req->status);
        $this->assertSame('ok', $req->description['prep']['check']);
        $this->assertSame('extra_parts', $req->description['prep']['first_fault']);
        $this->assertSame(2, FakeGenerator::$models);
        $this->assertSame(2, $this->calls['check']);
        $this->assertSame(1, $this->calls['clean']);
        $this->assertNotNull($this->getJson('/api/generate/'.$req->token)->json('generation.file.uuid'));
        $this->assertSame(0, Event::where('type', 'photo_rejected')->count());
    }

    public function test_a_model_that_fails_twice_is_not_offered_and_the_customer_is_told_plainly(): void
    {
        $this->python();
        $this->checks = [self::faulty('foreign_objects', 'boxes and cables on the back'), self::faulty('extra_parts'), self::fine()];
        $this->make(['subjects' => 'pet'])->assertCreated();
        $req = $this->again(GenerationRequest::firstOrFail());
        $this->assertSame('failed', $req->status);
        $this->assertSame(PhotoPrep::UNFIT, $req->error);
        $this->assertNull($req->result_model_file_id);
        $this->assertSame('extra_parts', $req->description['prep']['check']);
        $this->assertSame('foreign_objects', $req->description['prep']['first_fault']);
        // never a third model
        $this->again($req);
        $this->assertSame(2, FakeGenerator::$models);
        $this->assertSame(2, $this->calls['check']);
        // the page gets the reason, no file and no preview: nothing to order
        $shown = $this->getJson('/api/generate/'.$req->token)->assertOk();
        $shown->assertJsonPath('generation.status', 'failed')->assertJsonPath('generation.error', 'photo_unfit')->assertJsonPath('generation.file', null)->assertJsonPath('generation.preview_glb_url', null);
        $this->assertSame(0, ModelFile::count());
        // the photos are gone
        $this->assertNull($req->refresh()->image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));
        // a failed try gave the visitor nothing: the daily limit does not count it
        $this->assertSame(0, GenerationRequest::usedToday('127.0.0.1', null, null));

        // the owner sees it in the activity stream, beside the photos refused before a generation
        $event = Event::where('type', 'photo_rejected')->firstOrFail();
        $this->assertSame(['step' => 'check', 'code' => 'extra_parts', 'kind' => 'pet'], $event->meta);
        $this->assertSame('generation_request', $event->subject_type);
        $this->assertSame($req->id, $event->subject_id);
        $line = collect(app(ActivityStream::class)->lines(24, null, true))->firstWhere('label', 'Fotka odmítnuta');
        $this->assertNotNull($line);
        $this->assertStringContainsString('objednat nejde', implode(' ', $line['detail']));
        $this->assertStringContainsString('část těla navíc', implode(' ', $line['detail']));

        // the words of the page, in the three languages, on both pages: plain, with what to do, no promise of a person's help
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $lang => $prefix) {
            app()->setLocale($lang);
            foreach (['pet.unfit' => '/tools/pet-figurine', 'figure.unfit' => '/tools/figure'] as $key => $path) {
                $this->assertNotSame($key, __($key), $lang);
                $this->get($prefix.$path)->assertOk()->assertSee('"figure.unfit"', false);
            }
        }
        app()->setLocale('cs');
        $this->assertStringContainsString('Zkuste prosím jinou fotku', __('pet.unfit'));
        $this->assertDoesNotMatchRegularExpression('/designér|grafik|ručně|náš tým/iu', __('pet.unfit').__('figure.unfit'));
    }

    public function test_a_second_tail_counted_on_the_model_is_a_part_too_many_even_when_the_comparison_saw_no_fault(): void
    {
        // the whippet Gumička (16 Dec 2026): two tails, the second lying flat on the ground, judged "no fault" twice
        $this->python();
        $counted = fn (int $tails, int $animals = 1) => ['animals' => $animals, 'heads' => 1, 'tails' => $tails, 'ears' => 2, 'legs' => 4] + self::fine();
        $this->checks = [$counted(2), $counted(2)];
        $this->make(['subjects' => 'pet'])->assertCreated();
        $req = GenerationRequest::firstOrFail();
        $this->assertSame('running', $req->status, 'the model with two tails is made once more, unseen');
        $this->assertSame('extra_parts', $req->description['prep']['first_fault']);
        $this->assertSame(2, $req->description['prep']['counts']['tails']);
        $req = $this->again($req);
        $this->assertSame(PhotoPrep::UNFIT, $req->error, 'two tails again: not offered, as any other part too many');

        // two dogs with a tail each: counted for each animal on its own, no fault
        $this->checks = [$counted(1, 2)];
        $this->make(['subjects' => 'pet'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame('ok', GenerationRequest::latest('id')->firstOrFail()->description['prep']['check']);
        $this->assertFalse(PhotoPrep::tooMany(['animals' => 2, 'heads' => 1, 'tails' => 1, 'ears' => 2, 'legs' => 4]));
        $this->assertTrue(PhotoPrep::tooMany(['ears' => 3]));
        $this->assertTrue(PhotoPrep::tooMany(['legs' => 5]));
        $this->assertFalse(PhotoPrep::tooMany(null));
    }

    public function test_a_stick_out_of_the_mouth_makes_the_model_once_more_and_the_second_is_offered_all_the_same(): void
    {
        $this->python();
        $this->checks = [self::faulty('loose_parts', 'a stick out of the mouth'), self::faulty('hanging_limb', 'a hind leg in the air')];
        $this->make(['subjects' => 'pet'])->assertCreated();
        $req = GenerationRequest::firstOrFail();
        $this->assertSame('running', $req->status);
        $this->assertSame('loose_parts', $req->description['prep']['first_fault']);
        $req = $this->again($req);
        $this->assertSame('done', $req->status, 'a soft fault never costs the customer the model');
        $this->assertNotNull($req->result_model_file_id);
        $this->assertSame('hanging_limb', $req->description['prep']['check']);
        $this->assertSame('a hind leg in the air', $req->description['prep']['check_note']);
        $this->assertSame(2, FakeGenerator::$models);
        $this->assertSame(0, Event::where('type', 'photo_rejected')->count());
    }

    public function test_another_pose_makes_the_model_once_more_and_the_second_is_offered_all_the_same(): void
    {
        // Roman, 19 Dec 2026 (request 620): the sitting dog Aki came out standing and the comparison said "no fault"
        $this->python();
        $this->checks = [self::faulty('other_pose', 'standing instead of sitting'), self::faulty('other_pose', 'standing instead of sitting')];
        $this->make(['subjects' => 'pet'])->assertCreated();
        $req = GenerationRequest::firstOrFail();
        $this->assertSame('running', $req->status);
        $this->assertSame('other_pose', $req->description['prep']['first_fault']);
        $req = $this->again($req);
        $this->assertSame('done', $req->status, 'another pose never costs the customer the model');
        $this->assertSame('other_pose', $req->description['prep']['check']);
        $this->assertSame(2, FakeGenerator::$models);
        $this->assertSame(0, Event::where('type', 'photo_rejected')->count());
        $this->assertContains('other_pose', PhotoPrep::SOFT_FAULTS);
        $this->assertStringContainsString('jiné póze', (new \ReflectionClassConstant(ActivityStream::class, 'REASONS'))->getValue()['other_pose']);
    }

    public function test_a_poor_match_of_a_coloured_model_is_measured_not_asked(): void
    {
        // Aki: 0.5 at azimuth 195; the 22 statuettes before it 0.67 and more, near the generator's front
        $aki = ['matched' => true, 'colour' => true, 'score' => 0.5, 'azimuth' => 195.0];
        $this->assertTrue(PhotoPrep::weakMatch($aki, 'tripo'));
        $this->assertTrue(PhotoPrep::weakMatch(['score' => 0.9] + $aki, 'tripo'), 'the side of the picture found at the back of a Tripo model');
        $this->assertFalse(PhotoPrep::weakMatch(['score' => 0.9] + $aki, 'meshy'), 'only Tripo\'s front is known');
        $this->assertFalse(PhotoPrep::weakMatch(['score' => 0.67, 'azimuth' => 345.0] + $aki, 'tripo'));
        $this->assertFalse(PhotoPrep::weakMatch(['score' => 0.70, 'azimuth' => 60.0] + $aki, 'tripo'));
        $this->assertFalse(PhotoPrep::weakMatch(['colour' => false] + $aki, 'tripo'), 'a grey model is scored by its outline alone');
        $this->assertFalse(PhotoPrep::weakMatch(['matched' => false] + $aki, 'tripo'));
        config(['ai.photo_prep.min_match' => 0]);
        $this->assertFalse(PhotoPrep::weakMatch($aki, 'tripo'), '0 switches it off');
        $this->assertNotContains(PhotoPrep::WEAK_MATCH, PhotoPrep::FAULTS, 'a soft fault: the second model is offered');
    }

    public function test_a_bust_with_two_faces_is_made_once_more_and_then_not_offered(): void
    {
        // Roman, 19 Dec 2026 (request 621): the sculpted face at the back, the photo's face smeared over the back of the head
        $this->python();
        $twoFaces = ['faces' => 2, 'face_view' => 3, 'extra_parts' => true, 'bad_face' => false, 'missing_subject' => false, 'note' => 'head is backwards, a smeared face on view 1'];
        $good = ['faces' => 1, 'face_view' => 1, 'extra_parts' => false, 'bad_face' => false, 'missing_subject' => false, 'note' => ''];
        // a good bust: looked at once, offered
        $this->checks = [$good];
        $this->make([], 'bust')->assertCreated()->assertJsonPath('generation.status', 'done');
        $bust = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('ok', $bust->description['prep']['check']);
        $this->assertSame(1, $bust->description['prep']['faces']);
        $this->assertSame(1, $this->calls['check']);
        $this->assertSame(1, AiCall::where('kind', 'photo_check')->where('subject_id', $bust->id)->count());

        // two faces, then a good one: the first is thrown away unseen, the second offered
        $this->checks = [$twoFaces, $good];
        $this->make([], 'bust')->assertCreated();
        $bust = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('running', $bust->status);
        $this->assertNull($bust->result_model_file_id);
        $this->assertSame('extra_parts', $bust->description['prep']['first_fault']);
        $this->assertSame(2, $bust->description['prep']['faces']);
        $bust = $this->again($bust);
        $this->assertSame('done', $bust->status);
        $this->assertNotNull($bust->result_model_file_id);

        // two faces twice: no order, the customer is told plainly
        $this->checks = [$twoFaces, $twoFaces];
        $this->make([], 'bust')->assertCreated();
        $bust = $this->again(GenerationRequest::latest('id')->firstOrFail());
        $this->assertSame('failed', $bust->status);
        $this->assertSame(PhotoPrep::UNFIT, $bust->error);
        $this->assertNull($bust->result_model_file_id);
        $this->assertSame('extra_parts', Event::where('type', 'photo_rejected')->latest('id')->firstOrFail()->meta['code']);

        // a face that is not at the generator's front is a fault of a Tripo bust only (nobody knows the fake's front)
        $this->checks = [['faces' => 1, 'face_view' => 3] + $good];
        $this->make([], 'bust')->assertCreated()->assertJsonPath('generation.status', 'done');
        // nobody to ask: the bust goes on as before
        $this->checks = ['down', 'down', 'down'];
        $this->make([], 'bust')->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame('unavailable', GenerationRequest::latest('id')->firstOrFail()->description['prep']['check']);
        // and with its own switch off nobody looks
        config(['ai.photo_prep.bust_check' => false]);
        $calls = $this->calls['check'];
        $this->make([], 'bust')->assertCreated()->assertJsonPath('generation.status', 'done');
        $this->assertSame($calls, $this->calls['check']);
    }

    public function test_with_the_switch_off_everything_is_as_it_was(): void
    {
        $this->python();
        config(['ai.photo_prep.enabled' => false]);
        // a page still in a browser's store sends "ask": ignored, no count, no question
        $this->counts = [['people' => 1, 'animals' => 1]];
        $this->make(['subjects' => 'ask'])->assertCreated()->assertJsonPath('generation.status', 'done')->assertJsonPath('generation.preview_turns', 0);
        $req = GenerationRequest::firstOrFail();
        $this->assertSame(['count' => 0, 'clean' => 0, 'check' => 0, 'moderate' => 1, 'view' => 0], $this->calls);
        $this->assertArrayNotHasKey('prep', $req->description);
        $this->assertArrayNotHasKey('subjects', $req->description);
        // the photo check of a pet as it was (several animals refused), the generator's own cleaning with its own words
        $this->assertStringContainsString('"several" when there is more than one animal', $this->moderated[0]);
        $this->assertSame([GenerateModel::CLEAN_PROMPT], FakeGenerator::$restyled);
        $this->assertSame(1, FakeGenerator::$models);
        $this->assertSame(0, AiCall::whereIn('kind', ['photo_count', 'photo_clean', 'photo_check'])->count());
        // the pages carry neither the question nor its field
        foreach (['/tools/pet-figurine', '/tools/figure'] as $path) {
            $this->get($path)->assertOk()->assertDontSee('id="figure-subjects"', false)->assertDontSee('name="subjects"', false);
        }
        // and the figure page's request too
        $this->make(['subjects' => 'all'], 'figure')->assertCreated();
        $this->assertStringContainsString('WHOLE subject (a whole person from head to feet', end($this->moderated));
        $this->assertSame([GenerateModel::CLEAN_PROMPT, GenerateModel::CLEAN_FIGURE_PROMPT], FakeGenerator::$restyled);
        $this->assertSame(0, $this->calls['count'] + $this->calls['clean'] + $this->calls['check']);
    }

    public function test_the_pages_carry_the_question_in_three_languages(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $lang => $prefix) {
            app()->setLocale($lang);
            $pet = $this->get($prefix.'/tools/pet-figurine')->assertOk();
            $pet->assertSee('id="figure-subjects"', false)->assertSee('name="subjects" value="ask"', false)->assertSee('name="figure_subjects" value="one" checked', false);
            foreach (['pet.subjects.title', 'pet.subjects.lead', 'pet.subjects.one', 'pet.subjects.one_of', 'pet.subjects.one.hint', 'pet.subjects.all', 'pet.subjects.all.hint', 'figure.subjects.go', 'figure.subjects.cancel', 'pet.consent.owner'] as $key) {
                $this->assertNotSame($key, __($key), $lang.' '.$key);
                $pet->assertSee(__($key));
            }
            $figure = $this->get($prefix.'/tools/figure')->assertOk();
            $figure->assertSee('id="figure-subjects"', false)->assertSee('name="subjects" value="ask"', false);
            foreach (['figure.subjects.title', 'figure.subjects.one', 'figure.subjects.one.hint', 'figure.subjects.all', 'figure.subjects.all.hint'] as $key) {
                $this->assertNotSame($key, __($key), $lang.' '.$key);
                $figure->assertSee(__($key));
            }
            // the question stands outside the form: its radios are not the form's fields
            $html = (string) $pet->getContent();
            $this->assertGreaterThan(strpos($html, '</form>', strpos($html, 'id="figure-form"')), strpos($html, 'id="figure-subjects"'));
        }
        app()->setLocale('cs');
        $this->assertSame('Jen mazlíček', __('pet.subjects.one'));
        $this->assertSame('Všichni na fotce', __('pet.subjects.all'));
    }

    public function test_the_vision_can_be_the_provider_of_the_photo_check_instead(): void
    {
        config(['ai.photo_prep.vision' => 'anthropic']);
        $asked = [];
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => function (Request $r) use (&$asked) {
            $asked[] = $r->data();

            return Http::response(['model' => 'claude-haiku-4-5', 'content' => [['type' => 'text', 'text' => 'Here: {"people": 1, "animals": 2}']], 'usage' => ['input_tokens' => 700, 'output_tokens' => 15]]);
        }]);
        $path = Storage::disk('local')->path('photos/x.png');
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $this->cleanPicture());
        $this->assertSame(['people' => 1, 'animals' => 2], app(PhotoPrep::class)->subjects($path));
        $this->assertCount(1, $asked);
        $this->assertSame('image', $asked[0]['messages'][0]['content'][0]['type']);
        $this->assertStringContainsString('"people": <integer>', $asked[0]['system']);
        $this->assertSame(1, AiCall::where('kind', 'photo_count')->where('engine', 'claude-haiku-4-5')->count());
    }
}
