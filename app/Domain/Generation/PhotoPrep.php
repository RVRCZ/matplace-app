<?php

namespace App\Domain\Generation;

use App\Engines\Ai\GeminiImage;
use App\Engines\Exceptions\EngineException;
use App\Engines\Repair\PythonTool;
use App\Jobs\GenerateModel;
use App\Models\Event;
use App\Models\GenerationRequest;
use App\Support\AiUsage;
use App\Support\Locales;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The photo of a pet figurine or of a whole figure before and after the generator (docs/X.md §10). Guest order 643
 * (4 Dec 2026): a woman in an armchair with a dog at her feet, a wall of photographs, a TV and cables behind them; the
 * generator made the sides and the back of the statuette out of that room (a second dog's head, straps, boxes), the page
 * showed it from behind and offered it for ordering.
 *
 *   1. clean():    the clean picture, drawn of the photo before the model is made: the subject(s) alone and whole on white
 *   2. question(): who is to be on the statuette, asked when the photo holds more than one (subjects() counts them)
 *   3. judge():    which side of the finished model the picture shows (engines/python/front_tool.py): that side is the front
 *   4. judge():    the model compared with the picture from four sides; a fault = one more generation, then no order
 *
 * One switch, `ai.photo_prep.enabled` (AI_PHOTO_PREP): off, none of this runs. Every outside call is booked in ai_calls
 * (kinds photo_count, photo_clean, photo_check) and what happened is kept in `description.prep` of the request.
 */
final class PhotoPrep
{
    /** The kinds this is for: the bust has its own cleaning, its own front (mesh_tool.face_front) and one person by nature. */
    public const KINDS = ['pet', 'figure'];

    /** What the page may send as `subjects`: ask (the page can show the question), or the answer. */
    public const ANSWERS = ['ask', 'pet', 'main', 'all'];

    /** The faults the comparison knows, in the order they are named when there are several. */
    public const FAULTS = ['missing_subject', 'extra_parts', 'foreign_objects', 'incomplete'];

    /**
     * Faults of the finished model that make it once more but never cost the customer the model: a stick out of the mouth,
     * a leg hanging in the air. The vision sees them less surely than the faults above, so a second model that has one is
     * offered all the same and the fault stays in `description.prep.check` for the owner (16 Dec 2026, the whippet Gumička).
     */
    public const SOFT_FAULTS = ['loose_parts', 'hanging_limb', 'other_pose'];

    /**
     * A soft fault nobody is asked about: it is measured (front_tool). The side of the model that fits the picture best
     * fits it poorly, or lies behind the generator's own front. Roman, 19 Dec 2026: the sitting dog Aki (request 620)
     * came out standing, another dog, with its back over the name; its match was 0.5 while the 22 statuettes before it
     * had 0.67 and more, and the second model of the same picture sat as on the photo (0.94).
     */
    public const WEAK_MATCH = 'weak_match';

    /** The faults of a bust (judgeBust): two faces, a face that is not at the front or is smeared, somebody else. */
    public const BUST_FAULTS = ['extra_parts', 'bad_face', 'missing_subject'];

    /**
     * The most of each part one animal of the model may have; more is `extra_parts` whatever the comparison said. The
     * comparison counts them on all eight views (16 Dec 2026: two whippets with two tails each were judged "no fault",
     * the second tail lay flat on the ground behind the body). Arms of an animal that stands like a man are counted as legs.
     */
    public const MOST_PARTS = ['heads' => 1, 'tails' => 1, 'ears' => 2, 'legs' => 4];

    /** The error of a request whose model failed the comparison twice: the page has its own words for it (`pet.unfit`). */
    public const UNFIT = 'photo_unfit';

    /**
     * The error of a request whose photo could not be cleaned, not even a minute later (Roman, 8 Dec 2026: a model of the
     * photo as it was sent made the monsters of requests 486 and 374, the owner standing beside the pet). Nothing is
     * generated; the page says why and to try again in a few minutes (`refusal.*.not_prepared`).
     */
    public const NOT_PREPARED = 'photo_not_prepared';

    private const COMPLETE = 'If the edge of the photo cuts off a part of a subject that stays (feet, legs, paws, a tail, an arm, the top of the head), '
        .'complete that part plausibly and in the same look, so that every subject is whole in the picture; change nothing of what the photo shows. ';

    /** Paws and feet the ground hid (Roman, 12 Dec 2026: a dog in snow came out with two hind legs ending in stumps). */
    private const GROUND = 'If snow, grass, sand, water, a blanket, a cushion or a fluffy bed hides the paws or the feet of a subject, draw them complete and natural '
        .'at the end of their legs, on flat ground, the posture of the body unchanged, so that no leg ends where the cover began. ';

    private const NOT_SUBJECTS = 'Faces and figures on photographs, posters or paintings on a wall and on a screen belong to the background, they are not subjects: remove them. ';

    private const SEAT = 'If a subject sits or lies on furniture, remove the furniture and leave only a plain low block of one light grey colour, without any detail, '
        .'exactly where the subject rests on it, so that the pose is supported; a subject that stands, sits or lies on the ground needs nothing under it. ';

    private const FRAME = 'Show everything from the same side and at the same angle as the photo; '.self::PAGE;

    private const PAGE = 'what stays fills most of the picture, with only a small empty margin around it. '
        .'Plain pure white background, soft even light, no shadow on the ground, no text, no frame.';

    /**
     * Where the camera of a pet's photo stood, as the vision names it. Phone photos are taken by a person standing over the
     * animal or straight in front of it (Roman, 13 Dec 2026: "all are deformed, people's photos are bad"): the generator
     * believes the picture, so a view from above made a big head on short legs (request 564) and a view straight from the
     * front left it to invent the body and the hind legs (566). `level` is the view a statuette can be made of.
     */
    public const VIEWS = ['level', 'above', 'front', 'behind'];

    /** What is said of the photo's view before the picture is drawn anew from another one (the fault is named: a soft "if" changed nothing). */
    private const VIEW_FAULT = [
        'above' => 'This photo was taken from above, by a person standing over the animal and looking down at it.',
        'front' => 'This photo was taken straight from the front: the head and the chest hide the body and the hind legs.',
        'behind' => 'This photo was taken from behind the animal: its face and its chest are not seen.',
    ];

    private const VIEW_LEVEL = 'Do not repeat that view. Draw a new picture of the same animal, standing, sitting or lying on level ground as it does on the photo, '
        .'taken by a camera that sits at the height of the animal\'s chest and looks horizontally: the back of the animal is seen from the side and not from the top, '
        .'every leg is seen in its full length down to the paw, and the animal is turned three quarters to the camera, with its head towards the camera. '
        .'The head is no larger against the body, and the legs are no shorter, than they really are on this animal. '
        .'A part the photo does not show is drawn plain and natural for this animal, nothing striking is invented. ';

    /**
     * The posture of a pet, as the vision names it on the photo and again on the clean picture. A picture drawn from another
     * side lost it: the sitting Aki (request 620, 19 Dec 2026) and the sitting dog of request 732 (26 Dec 2026) came back
     * standing, and the model was then compared with that picture, so nobody noticed.
     */
    public const POSES = ['standing', 'sitting', 'lying'];

    private const POSE_WORDS = [
        'standing' => 'The animal on the photo STANDS, and it stands in the new picture too: all its paws on the ground, the body carried by the legs, never sitting or lying. ',
        'sitting' => 'The animal on the photo SITS, and it sits in the new picture too: the rump rests on the ground, the hind legs are folded beside the belly, '
            .'the front legs stand upright under the chest and the back slopes down from the shoulders to the ground. Never draw it standing or walking. ',
        'lying' => 'The animal on the photo LIES, and it lies in the new picture too: the chest and the belly rest on the ground, the legs are folded or stretched out along it. Never draw it standing or sitting. ',
    ];

    private const POSE_LOST = 'An earlier try drew the animal in another posture. That was wrong: the posture is the first thing that must be right. ';

    /**
     * How an ear is carried. The puppy Jack (a guest, 26 Dec 2026) has one ear up and one folded; two clean pictures of two
     * gave him a tidy pair of folded ones. It is said only of ears that differ: a pair that is alike came back right.
     */
    public const EARS = ['up', 'folded', 'hanging'];

    private const EAR_WORDS = [
        'up' => 'stands straight up, its tip pointing upwards',
        'folded' => 'is folded over, its tip pointing down or to the side',
        'hanging' => 'hangs down along the head',
    ];

    private const EARS_LOST = 'An earlier try gave the animal two ears that are alike. That was wrong: its two different ears are the first thing that must be right. ';

    /** What the pet page may send as `sex`: the owner's answer to "a boy or a girl?" (not asked = nothing). */
    public const SEXES = ['male', 'female'];

    /**
     * Said of a pet the owner calls a girl (Roman, 14 Dec 2026: the female Meggy, request 579, came out of the generator
     * as a male; every standing dog of the days before did). The generator does not take words, only the picture: the
     * picture must show her as a female, the belly seen smooth. No anatomical word (Tripo's own image model refused one,
     * GenerateModel::KEEP_SEX). Tried on Meggy and on Kobe, a male photo, the same evening (docs/X.md §10.2).
     */
    public const FEMALE = 'This animal is a female (a girl): show her as a female of her kind. The line of her belly runs smooth from the chest to the hind legs, '
        .'and under the belly and between the hind legs there is only plain smooth coat, nothing else; where that area is seen, it is clearly smooth.';

    /** The room added at a cut edge, as a share of the picture's size there. */
    private const ROOM = 0.6;

    public function __construct(private readonly PythonTool $python) {}

    public static function enabled(): bool
    {
        return (bool) config('ai.photo_prep.enabled', true);
    }

    public static function applies(?string $kind): bool
    {
        return self::enabled() && in_array($kind, self::KINDS, true);
    }

    /** The finished bust is looked at from eight sides too (judgeBust); its picture is still cleaned its own way. */
    public static function checksBust(?string $kind): bool
    {
        return $kind === 'bust' && self::enabled() && (bool) config('ai.photo_prep.bust_check', true);
    }

    /**
     * The match of the model's best side with the picture is too poor to be the same subject in the same pose, or that
     * side lies behind where the generator puts its front. Only a coloured model is measured: the score of a grey one is
     * the outline alone, on another scale. `ai.photo_prep.min_match` 0 = never.
     *
     * @param  array<string, mixed>  $front  what front_tool.py found
     */
    public static function weakMatch(array $front, ?string $engine): bool
    {
        $least = (float) config('ai.photo_prep.min_match', 0.6);
        if ($least <= 0 || empty($front['matched']) || empty($front['colour']) || ! is_numeric($front['score'] ?? null)) {
            return false;
        }
        if ((float) $front['score'] < $least) {
            return true;
        }
        $az = fmod((float) ($front['azimuth'] ?? 0) + 360.0, 360.0);

        // Tripo's front is at azimuth 0 (judge: prior): the picture's side found in the back half is a model that went wrong
        return str_starts_with((string) $engine, 'tripo') && $az > 90.0 && $az < 270.0;
    }

    /** gemini = the clean picture is drawn here; tripo = by the generator's own image model, as before. */
    public static function cleaner(): string
    {
        return config('ai.photo_prep.cleaner') === 'tripo' ? 'tripo' : 'gemini';
    }

    private static function vision(): string
    {
        return config('ai.photo_prep.vision') === 'anthropic' ? 'anthropic' : 'gemini';
    }

    private static function timeout(): int
    {
        return max(10, (int) config('ai.photo_prep.timeout', 75));
    }

    /**
     * How many people and animals the photo holds (one cheap call). Null when nobody could say: then nothing is asked.
     *
     * @return array{people: int, animals: int}|null
     */
    public function subjects(string $imagePath): ?array
    {
        try {
            $a = $this->ask('photo_count',
                'You look at a photo sent to a service that makes a 3D-printed statuette of a pet or of a person from it. Count the living subjects that could stand on the statuette. '
                .'"people": persons really present in the scene and clearly visible (at least the head and the upper body). '
                .'"animals": pets and other animals really present in the scene and clearly visible. '
                .'Do NOT count faces or figures on photographs, posters, paintings or screens, toys and statues, people far in the background, '
                .'or a person of whom only a hand, an arm or the legs are in the frame.',
                [$imagePath], 'Count the people and the animals in this photo.',
                ['type' => 'OBJECT', 'properties' => ['people' => ['type' => 'INTEGER'], 'animals' => ['type' => 'INTEGER']], 'required' => ['people', 'animals']]);
        } catch (\Throwable $e) {
            Log::warning('The subjects of a photo were not counted, nothing is asked', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if (! isset($a['people'], $a['animals']) || ! is_numeric($a['people']) || ! is_numeric($a['animals'])) {
            return null;
        }

        return ['people' => max(0, min(20, (int) $a['people'])), 'animals' => max(0, min(20, (int) $a['animals']))];
    }

    /**
     * Where the camera of a pet's photo stood: one of self::VIEWS (one cheap look). Null when the switch is off or nobody
     * could say: the picture is then drawn from the photo's own side, as before.
     */
    public function view(string $imagePath, array $context = []): ?string
    {
        return $this->look($imagePath, $context)['view'];
    }

    /**
     * The same look, with the posture of the animal (self::POSES). Each is null when nobody could say it.
     *
     * @return array{view: ?string, pose: ?string, ears: ?string} ears: "up-folded" (left-right in the picture) when the two differ, else null
     */
    private function look(string $imagePath, array $context = []): array
    {
        $nothing = ['view' => null, 'pose' => null, 'ears' => null];
        if (! config('ai.photo_prep.view', true)) {
            return $nothing;
        }
        try {
            $a = $this->ask('photo_view',
                'You look at a photo of a pet sent to a service that makes a 3D-printed statuette of the animal from it. Say where the camera stood against the main animal. '
                .'"above": the camera looked down at the animal from clearly above it (a person standing over a pet on the ground): the top of the head and the back are seen, the legs look short or are hidden under the body. '
                .'"front": the camera stood straight in front of the animal, which faces it: the head and the chest hide most of the body, the hind legs are hidden or barely seen. '
                .'"behind": the camera stood behind the animal: its face is not seen. '
                .'"level": anything else, the camera was about at the height of the animal and its body is seen from the side or from a three-quarter angle. '
                .'When two answers fit, "above" goes first. When in doubt, answer "level". '
                .'Then say in "pose" what the animal does: "sitting": its rump is on the ground or on a seat and the front legs are upright; "lying": its chest or its side is on the ground; '
                .'"standing": the body is carried by the legs, also when it walks. When the hind part is hidden, judge by the slope of the back and by the height of the rump. "unknown" only when nothing tells. '
                .'Then say how each ear is carried, "ear_left" for the ear on the left side of the picture and "ear_right" for the one on the right side of the picture: '
                .'"up": it stands, its tip points upwards; "folded": it rises and then bends over, the tip points down or to the side; "hanging": it hangs down from its root along the head; '
                .'"unknown": it is hidden, cut off, blurred, or you are not sure. A turned or tilted head alone does not make two ears different.',
                [$imagePath], 'Where did the camera stand against the animal, does the animal stand, sit or lie, and how does it carry each ear?',
                ['type' => 'OBJECT', 'properties' => ['view' => ['type' => 'STRING', 'enum' => self::VIEWS], 'pose' => ['type' => 'STRING', 'enum' => [...self::POSES, 'unknown']],
                    'ear_left' => ['type' => 'STRING', 'enum' => [...self::EARS, 'unknown']], 'ear_right' => ['type' => 'STRING', 'enum' => [...self::EARS, 'unknown']]], 'required' => ['view', 'pose', 'ear_left', 'ear_right']], $context);
        } catch (\Throwable $e) {
            Log::warning('The view of a pet photo was not told, the picture keeps the side of the photo', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return $nothing;
        }
        $said = fn (string $k, array $known): ?string => is_string($a[$k] ?? null) && in_array($w = strtolower(trim($a[$k])), $known, true) ? $w : null;

        [$left, $right] = [$said('ear_left', self::EARS), $said('ear_right', self::EARS)];
        // only an ear that stands beside one that does not: folded and hanging are too near to each other to make a point of them
        $differ = $left !== null && $right !== null && ($left === 'up') !== ($right === 'up');

        return ['view' => $said('view', self::VIEWS), 'pose' => $said('pose', self::POSES), 'ears' => $differ ? $left.'-'.$right : null];
    }

    /** The two different ears of a pet said by name, '' when there is nothing to say. */
    public static function eared(string $ears): string
    {
        [$left, $right] = explode('-', $ears.'-');
        if (! isset(self::EAR_WORDS[$left], self::EAR_WORDS[$right])) {
            return '';
        }

        return 'The two ears of this animal are carried DIFFERENTLY and that is what its owner knows it by: the ear on the left side of the picture '.self::EAR_WORDS[$left]
            .'; the ear on the right side of the picture '.self::EAR_WORDS[$right].'. Draw them exactly so in the new picture too, never as a matching pair. ';
    }

    /**
     * The question for the page, or null when there is nothing to ask (one subject; on the pet page no animal at all: the
     * photo check says that). The first option is the one preselected.
     *
     * @param  array{people: int, animals: int}|null  $seen
     * @return array{options: list<string>, default: string, people: int, animals: int}|null
     */
    public static function question(string $kind, ?array $seen): ?array
    {
        if ($seen === null) {
            return null;
        }
        $many = $kind === 'pet' ? ($seen['animals'] >= 1 && $seen['people'] + $seen['animals'] >= 2) : ($seen['people'] + $seen['animals'] >= 2);
        if (! $many) {
            return null;
        }
        $one = $kind === 'pet' ? 'pet' : 'main';

        return ['options' => [$one, 'all'], 'default' => $one, 'people' => $seen['people'], 'animals' => $seen['animals']];
    }

    /**
     * The words the clean picture is drawn by. Built on the lessons of the cleaning prompts in GenerateModel: what stays is
     * said first and in general words (nothing a person wears is named: a wording that said "the glasses" drew glasses),
     * then what goes. New here: who stays (the answer to the question), parts cut off by the frame are completed, pictures
     * on the wall are no subjects, and a sitting person keeps a plain seat (a statuette cannot sit on air).
     *
     * @param  string  $subjects  all | anything else = the one main subject (the pet alone on the pet page)
     */
    public static function instruction(string $kind, string $subjects = '', string $wish = '', string $view = '', string $sex = '', string $pose = '', string $ears = ''): string
    {
        $posed = (self::POSE_WORDS[$pose] ?? '').self::eared($ears);
        if ($kind === 'pet' && $subjects !== 'all' && isset(self::VIEW_FAULT[$view])) {
            return self::wished(self::sexed(self::levelled($view, $posed), $sex), $wish);
        }
        $person = 'keep the face, its features and proportions, the expression, the age, the hair and everything the person wears precisely as they are; '
            .'add nothing, do not beautify, do not change the identity, keep the eyes exactly as they are, open or closed';
        $animal = 'keep its breed, coat pattern and colours, its pose and proportions precisely as they are';
        $words = match (true) {
            $subjects === 'all' => 'Photorealistic picture of exactly the same people and animals as in this photo, unchanged. '
                .'Every person: '.$person.'. Every animal: '.$animal.'. '
                .'Show all of them together, each one whole (a person from the head to the feet, an animal from the head to the paws and the tail), '
                .'in the same poses and in the same places to each other as in the photo. '
                .'Remove the whole background, the room, all furniture, every object on the ground, on the walls and in the hands, leashes, text and logos; '
                .'where something covered a part of a person or of an animal, restore that part naturally with the same clothing and the same coat. '
                .self::SEAT.self::COMPLETE.self::GROUND.self::NOT_SUBJECTS.self::FRAME.' '.GenerateModel::KEEP_SEX,
            $kind === 'pet' => 'Photorealistic picture of exactly this same animal, unchanged: same breed, same coat pattern and colours, same pose, same proportions. '
                .'If the photo holds more than one animal, take the one that is the main subject: the largest and the nearest to the middle. '
                .'Show this one animal alone, complete from head to paws and tail. '.$posed
                .'Remove every person, hand, leg, shoe, leash, all furniture, cushions, blankets, every other animal and object and the whole background; '
                .'where something covered a part of the animal, restore that part naturally. '
                .self::COMPLETE.self::GROUND.self::NOT_SUBJECTS.self::FRAME.' '.GenerateModel::KEEP_SEX,
            default => 'Photorealistic picture of exactly this same main subject, unchanged: if it is a person, '.$person.', and keep the pose; '
                .'if it is an animal, '.$animal.'; if it is a toy or an object, keep its shape, proportions, colours and every detail precisely as they are. '
                .'If the photo holds more than one, take the one that is the main subject: the largest and the nearest to the middle. '
                .'Show this one subject alone and whole. '
                .'Remove the whole background, every other person and animal, furniture and other things that do not belong to the subject, text and logos; '
                .'where something covered a part of the subject, restore that part naturally. '
                .self::SEAT.self::COMPLETE.self::GROUND.self::NOT_SUBJECTS.self::FRAME,
        };

        return self::wished($kind === 'pet' && $subjects !== 'all' ? self::sexed($words, $sex) : $words, $wish);
    }

    /** The words of a pet's picture with what the owner said of its sex (self::FEMALE for a girl; a boy or nothing said: as they were). */
    public static function sexed(string $words, ?string $sex): string
    {
        return $sex === 'female' ? rtrim($words).' '.self::FEMALE : $words;
    }

    /** The words with the customer's wish at their end (already in English, PhotoWish). */
    private static function wished(string $words, string $wish): string
    {
        if ($wish !== '') {
            $words .= ' The customer also asks for this change: '.$wish.' Make exactly that change and keep everything else as described above.';
        }

        return $words;
    }

    /**
     * The words for a pet whose photo was taken from a side no statuette can be made of (self::VIEWS): who it is stays, the
     * camera moves. Tried on the pictures of requests 564 and 566 (13 Dec 2026): the same dog, seen level and whole, and
     * the generator made a dog with its true body of it.
     */
    private static function levelled(string $view, string $posed = ''): string
    {
        return 'Photorealistic picture of exactly this same animal: same breed, the same coat in its length, pattern and colours, same markings, same face, ears and expression. '
            .'If the photo holds more than one animal, take the one that is the main subject: the largest and the nearest to the middle. '
            .'Show this one animal alone, complete from head to paws and tail. '
            .'Remove every person, hand, leg, shoe, leash, all furniture, cushions, blankets, every other animal and object and the whole background. '
            .self::VIEW_FAULT[$view].' '.self::VIEW_LEVEL.$posed
            .self::GROUND.self::NOT_SUBJECTS.ucfirst(self::PAGE).' '.GenerateModel::KEEP_SEX;
    }

    /**
     * Step 1: the clean picture takes the place of the photo (and is deleted with it when the run ends). True when it did;
     * false when it could not be drawn: the request then says why (`prep.clean = failed`) and goes on with the generator's
     * own cleaning; when that fails too, GenerateModel asks here once more and then stops (self::NOT_PREPARED). Never throws.
     *
     * @param  string|null  $words  other words than self::instruction (a bust, a cartoon, the pet with its owner: the words of GenerateModel)
     * @param  bool  $complete  whether a picture still cut off at an edge is completed (not for a bust: it is cut across the chest by nature)
     */
    public function clean(GenerationRequest $req, string $wish = '', ?string $words = null, bool $complete = true): bool
    {
        $d = (array) $req->description;
        $abs = Storage::disk('local')->path((string) $req->image_path);
        // a pet alone, in the words of this class: a photo taken from above, head-on or from behind is drawn anew from the pet's own height
        // and its posture is said by name and looked for in the picture that comes back
        ['view' => $view, 'pose' => $pose, 'ears' => $ears] = $words === null && ($d['kind'] ?? null) === 'pet' && ($d['subjects'] ?? '') !== 'all'
            ? $this->look($abs, self::context($req)) : ['view' => null, 'pose' => null, 'ears' => null];
        $said = $words ?? self::instruction((string) ($d['kind'] ?? ''), (string) ($d['subjects'] ?? ''), $wish, (string) $view, (string) ($d['sex'] ?? ''), (string) $pose, (string) $ears);
        $kept = null;
        try {
            $bytes = app(GeminiImage::class)->redraw('photo_clean', $abs, $said, self::context($req), self::timeout());
            if (@getimagesizefromstring($bytes) === false) {
                throw new EngineException('the answer is not a picture');
            }
            if ($pose !== null && $wish === '') {      // a wish may ask for another posture
                [$bytes, $kept] = $this->inPose($bytes, $abs, $said, $pose, $req);
            }
            [$bytes, $whole] = $complete ? $this->completed($bytes, $req) : [$bytes, null];
            $eared = null;
            if ($ears !== null && $wish === '') {
                [$bytes, $eared] = $this->withEars($bytes, $abs, $said, $ears, $pose, $req);
            }
        } catch (\Throwable $e) {
            Log::warning('The clean picture was not drawn, the photo goes on as before', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            $req->update(['description' => ['prep' => ['clean' => 'failed', 'clean_error' => mb_substr($e->getMessage(), 0, 200)] + (array) ($d['prep'] ?? [])] + $d]);

            return false;
        }
        $rel = 'photos/figures/'.Str::uuid().(str_starts_with($bytes, "\x89PNG") ? '.png' : '.jpg');
        Storage::disk('local')->put($rel, $bytes);
        Storage::disk('local')->delete(array_values($req->photoPaths()));
        $req->update(['image_path' => $rel, 'views' => null, 'status' => 'running', 'progress' => 30,
            'description' => ['stage' => 'model', 'prep' => array_filter(['clean' => 'gemini', 'cut' => $whole, 'view' => $view, 'pose' => $pose, 'pose_kept' => $kept, 'ears' => $ears, 'ears_kept' => $eared]) + (array) ($d['prep'] ?? [])] + $d]);

        return true;
    }

    /**
     * Whether the clean picture shows the animal in the posture of the photo; when it does not, it is drawn once more with
     * the mistake named, and the second picture is taken when its posture is right. Nobody to ask = the picture as it is.
     *
     * @return array{0: string, 1: ?string} the picture and what happened: yes, redrawn, lost (wrong twice), or null (not known)
     */
    private function inPose(string $bytes, string $photo, string $words, string $pose, GenerationRequest $req): array
    {
        $poseOf = function (string $picture) use ($req): ?string {
            $tmp = sys_get_temp_dir().'/mp_prep_'.Str::random(10).(str_starts_with($picture, "\x89PNG") ? '.png' : '.jpg');
            try {
                file_put_contents($tmp, $picture);

                return $this->look($tmp, self::context($req))['pose'];
            } finally {
                @unlink($tmp);
            }
        };
        $drawn = $poseOf($bytes);
        if ($drawn === null || $drawn === $pose) {
            return [$bytes, $drawn === null ? null : 'yes'];
        }
        try {
            $again = app(GeminiImage::class)->redraw('photo_clean', $photo, self::POSE_LOST.self::POSE_WORDS[$pose].$words, self::context($req), self::timeout());
            if (@getimagesizefromstring($again) !== false && $poseOf($again) === $pose) {
                return [$again, 'redrawn'];
            }
        } catch (\Throwable $e) {
            Log::warning('A clean picture in another posture was not drawn again', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return [$bytes, 'lost'];
    }

    /**
     * Whether the clean picture carries two different ears as the photo does. Said beforehand it was right twice of four times
     * (once mirrored, once both up), so the finished picture is looked at and one more is drawn when it is wrong: a mirrored
     * pair is put right in the picture itself; two ears alike stayed alike there (0 of 4), so the photo is drawn once more.
     *
     * @return array{0: string, 1: string} the picture and what happened: yes, redrawn, or lost (as it was drawn first)
     */
    private function withEars(string $bytes, string $photo, string $words, string $ears, ?string $pose, GenerationRequest $req): array
    {
        $up = fn (?string $e): ?string => $e === null ? null : (str_starts_with($e, 'up-') ? 'left' : 'right');
        $tmp = sys_get_temp_dir().'/mp_prep_'.Str::random(10);
        try {
            file_put_contents($tmp.'a', $bytes);
            $drawn = $up($this->look($tmp.'a', self::context($req))['ears']);
            if ($drawn === $up($ears)) {
                return [$bytes, 'yes'];
            }
            $again = $drawn !== null
                ? app(GeminiImage::class)->redraw('photo_clean', $tmp.'a',
                    'Change only the ears of the animal in this picture. '.self::eared($ears)
                    .'Everything else stays precisely as it is: the head and the face, the coat with its colours and markings, the body, the pose, the legs, the paws and the tail, '
                    .'the size and the place of the animal in the picture and the plain background. Do not mirror the picture.',
                    self::context($req), self::timeout())
                : app(GeminiImage::class)->redraw('photo_clean', $photo, self::EARS_LOST.self::eared($ears).$words, self::context($req), self::timeout());
            if (@getimagesizefromstring($again) !== false) {
                file_put_contents($tmp.'b', $again);
                $seen = $this->look($tmp.'b', self::context($req));
                // the new picture has to be as good in the rest: the same posture, and no more cut off than the first one
                if ($up($seen['ears']) === $up($ears) && ($pose === null || $seen['pose'] === null || $seen['pose'] === $pose)
                    && count(self::cutSides($again)) <= count(self::cutSides($bytes))) {
                    return [$again, 'redrawn'];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('The ears of a clean picture were not put right', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        } finally {
            foreach (array_filter([$tmp.'a', $tmp.'b'], 'is_file') as $file) {
                @unlink($file);
            }
        }

        return [$bytes, 'lost'];
    }

    /**
     * The picture draughtsman keeps the framing of the photo: two dogs photographed from the chest up came back clean, but
     * still from the chest up, and a statuette of that is two torsos (trial of 4 Dec 2026). So a picture whose subject still
     * runs out of an edge gets empty white room added at that edge and is drawn once more, with the room to be filled by
     * the missing parts. The second picture is taken when it is whole there (or less cut); never more than one more call.
     *
     * @return array{0: string, 1: ?string} the picture and what happened: null (was whole), completed, or still (cut as before)
     */
    private function completed(string $bytes, GenerationRequest $req): array
    {
        $sides = self::cutSides($bytes);
        if ($sides === [] || ! function_exists('imagecreatefromstring')) {
            return [$bytes, null];
        }
        $tmp = sys_get_temp_dir().'/mp_prep_'.Str::random(10).'.png';
        try {
            $im = imagecreatefromstring($bytes);
            [$w, $h] = [imagesx($im), imagesy($im)];
            $pad = ['left' => 0, 'right' => 0, 'top' => 0, 'bottom' => 0];
            foreach ($sides as $side) {
                $pad[$side] = (int) round(self::ROOM * (in_array($side, ['left', 'right'], true) ? $w : $h));
            }
            $wide = imagecreatetruecolor($w + $pad['left'] + $pad['right'], $h + $pad['top'] + $pad['bottom']);
            imagefill($wide, 0, 0, imagecolorallocate($wide, 255, 255, 255));
            imagecopy($wide, $im, $pad['left'], $pad['top'], 0, 0, $w, $h);
            imagepng($wide, $tmp);
            $more = app(GeminiImage::class)->redraw('photo_clean', $tmp,
                'This picture is cut off at its '.implode(' and its ', $sides).' edge: the people and animals in it are not whole there. '
                .'Empty white room was added at that edge. Draw the missing parts of every person and animal into that room '
                .'(the body, the legs, the feet or paws, the tail, the arms, the top of the head), continuing naturally from what is visible, in the same look, the same coat or clothing and the same pose, '
                .'so that each one is whole and stands, sits or lies on the ground. Change nothing of what the picture already shows and add nobody and nothing else. '
                .'Remove any piece of wall, ground or furniture that is left. Plain pure white background, soft even light, no shadow on the ground, no text, no frame.',
                self::context($req), self::timeout());
            if (@getimagesizefromstring($more) !== false && count(self::cutSides($more)) < count($sides)) {
                return [$more, 'completed'];
            }
        } catch (\Throwable $e) {
            Log::warning('A cut-off clean picture was not completed', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        } finally {
            @unlink($tmp);
        }

        return [$bytes, 'still'];
    }

    /**
     * The edges of a clean picture (white background) that its subject runs out of: more than a seventh of the edge is not white.
     *
     * @return list<string> of left, right, top, bottom
     */
    public static function cutSides(string $bytes): array
    {
        if (! function_exists('imagecreatefromstring') || ! ($im = @imagecreatefromstring($bytes))) {
            return [];
        }
        $n = 160;
        $small = imagecreatetruecolor($n, $n);
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $im, 0, 0, 0, 0, $n, $n, imagesx($im), imagesy($im));
        $dark = function (int $x, int $y) use ($small): bool {
            $c = imagecolorat($small, $x, $y);

            return min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) < 215;
        };
        $out = [];
        foreach (['left' => fn (int $i) => $dark(1, $i), 'right' => fn (int $i) => $dark($n - 2, $i), 'top' => fn (int $i) => $dark($i, 1), 'bottom' => fn (int $i) => $dark($i, $n - 2)] as $side => $at) {
            $hits = 0;
            for ($i = 0; $i < $n; $i++) {
                $hits += $at($i) ? 1 : 0;
            }
            if ($hits > $n / 7) {
                $out[] = $side;
            }
        }

        return count($out) < 4 ? $out : [];   // all four: the background is not white at all, nothing to tell
    }

    /**
     * Steps 3 and 4 on the generator's finished mesh, before anything of it is shown: where its front is, and whether it is
     * what the picture shows. What was found is written to `description.prep`.
     *
     * @param  ?string  $light  the thinned coloured copy (GlbLight), when there is one
     * @return array{verdict: string, turn_deg: ?float, code: ?string} verdict: ok | retry (make the model once more) | reject
     */
    public function judge(GenerationRequest $req, string $mesh, ?string $light = null): array
    {
        $d = (array) $req->description;
        $prep = (array) ($d['prep'] ?? []);
        $picture = Storage::disk('local')->path((string) $req->image_path);
        if (! $req->image_path || ! is_file($picture) || ! is_file($mesh)) {
            return ['verdict' => 'ok', 'turn_deg' => null, 'code' => null];
        }
        $sheet = sys_get_temp_dir().'/mp_prep_'.Str::random(10).'.png';
        $began = microtime(true);
        $front = [];
        try {
            $front = $this->python->runScript('front_tool.py', ['front', $mesh, $picture, $sheet, json_encode([
                'yup' => str_ends_with(strtolower($mesh), '.glb'),
                // Tripo's models look to +X, where the camera of the picture stood (docs/AX.md §11): the tie-breaker of a round subject
                'prior' => str_starts_with((string) $req->engine, 'tripo') ? 0 : null,
                'light' => $light,
            ])], 150);
        } catch (\Throwable $e) {
            Log::warning('The front of a generated model was not found', ['id' => $req->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
        $turn = isset($front['turn_deg']) && is_numeric($front['turn_deg']) ? fmod((float) $front['turn_deg'] + 360.0, 360.0) : null;
        $code = null;
        $check = 'skipped';
        $note = '';
        $counts = null;
        if (! empty($front['ok']) && is_file($sheet)) {
            try {
                $seen = $this->compareAgain($picture, $sheet, $req);
                $counts = self::counts($seen);
                $faults = array_values(array_filter(self::FAULTS, fn (string $f) => ! empty($seen[$f]) || ($f === 'extra_parts' && self::tooMany($counts))));
                $soft = array_values(array_filter(self::SOFT_FAULTS, fn (string $f) => ! empty($seen[$f])));
                $code = $faults[0] ?? $soft[0] ?? null;
                $check = $code ?? 'ok';
                $note = mb_substr(trim((string) ($seen['note'] ?? '')), 0, 200);
                // an outline that fits from the front and from behind alike (no colours to tell a face from a back): the
                // comparison saw the picture's side in the view we drew as the back, so the model is turned round
                $scores = (array) ($front['scores'] ?? []);
                $az = (int) round((float) ($front['azimuth'] ?? 0));
                $opposite = $scores[(string) (($az + 180) % 360)] ?? null;
                if ($turn !== null && empty($front['colour']) && ! empty($front['matched']) && (int) ($seen['same_side_view'] ?? 1) === 3
                    && is_numeric($opposite) && (float) ($front['score'] ?? 1) - (float) $opposite < 0.06) {
                    $turn = fmod($turn + 180.0, 360.0);
                    $front['flipped'] = true;
                }
            } catch (\Throwable $e) {
                // nobody to compare: the model goes on, as it did before this step existed
                $check = 'unavailable';
                $note = mb_substr($e->getMessage(), 0, 200);
                Log::warning('A generated model was not compared with its picture', ['id' => $req->id, 'error' => $note]);
            }
        }
        @unlink($sheet);
        // measured, not asked: counts when nothing worse was seen, also when nobody answered the comparison
        if ($code === null && self::weakMatch($front, $req->engine)) {
            $code = $check = self::WEAK_MATCH;
        }
        $retries = (int) ($prep['retries'] ?? 0);
        $verdict = match (true) {
            $code === null => 'ok',
            $retries < min(1, (int) config('ai.photo_prep.retries', 1)) => 'retry',
            // the second model with a stick, a hanging leg, another pose or a poor match is offered: the customer sees it and decides
            in_array($code, [...self::SOFT_FAULTS, self::WEAK_MATCH], true) => 'ok',
            default => 'reject',
        };
        $prep['counts'] = $counts;
        $prep['front'] = array_filter(['turn_deg' => $turn, 'azimuth' => $front['azimuth'] ?? null, 'matched' => $front['matched'] ?? null,
            'score' => $front['score'] ?? null, 'colour' => $front['colour'] ?? null, 'flipped' => $front['flipped'] ?? null], fn ($v) => $v !== null);
        $prep['check'] = $check;
        $prep['judge_ms'] = (int) round((microtime(true) - $began) * 1000);
        $prep['check_note'] = $note !== '' ? $note : null;
        if ($verdict === 'retry') {
            $prep['retries'] = $retries + 1;
            $prep['first_fault'] = $code;
        }
        $req->update(['description' => ['prep' => array_filter($prep, fn ($v) => $v !== null)] + $d]);

        return ['verdict' => $verdict, 'turn_deg' => $turn, 'code' => $code];
    }

    /**
     * The finished bust, before anything of it is shown (Roman, 19 Dec 2026: request 621 had two faces, the real one at
     * the back with a T-shirt nobody wore and the photo's face smeared over the back of the head, which the page showed as
     * the front). Eight views drawn from the generator's own front (no matching: a head has the same outline from the
     * front and from behind), then the vision counts the faces and says where the face is. A fault = one more model, a
     * second fault = no order (BUST_FAULTS are all gross). Nobody to ask = the bust goes on, as before this step.
     *
     * @param  ?string  $light  the thinned coloured copy (GlbLight), when there is one
     * @return array{verdict: string, turn_deg: null, code: ?string}
     */
    public function judgeBust(GenerationRequest $req, string $mesh, ?string $light = null): array
    {
        $d = (array) $req->description;
        $prep = (array) ($d['prep'] ?? []);
        $picture = Storage::disk('local')->path((string) $req->image_path);
        if (! $req->image_path || ! is_file($picture) || ! is_file($mesh)) {
            return ['verdict' => 'ok', 'turn_deg' => null, 'code' => null];
        }
        $sheet = sys_get_temp_dir().'/mp_prep_'.Str::random(10).'.png';
        $began = microtime(true);
        $code = null;
        $check = 'skipped';
        $note = '';
        $seen = [];
        try {
            // Tripo's models look to +X (azimuth 0, a turn of 270 degrees): the view "1 FRONT" is where the page puts the face
            $drawn = $this->python->runScript('front_tool.py', ['sheet', $mesh, $sheet, json_encode([
                'yup' => str_ends_with(strtolower($mesh), '.glb'), 'light' => $light,
                'turn_deg' => str_starts_with((string) $req->engine, 'tripo') ? 270.0 : 0.0,
            ])], 150);
            if (! empty($drawn['ok']) && is_file($sheet)) {
                $seen = $this->compareBustAgain($picture, $sheet, $req);
                $faces = isset($seen['faces']) && is_numeric($seen['faces']) ? (int) $seen['faces'] : null;
                $at = isset($seen['face_view']) && is_numeric($seen['face_view']) ? (int) $seen['face_view'] : null;
                $faults = array_values(array_filter(self::BUST_FAULTS, fn (string $f) => ! empty($seen[$f])
                    || ($f === 'extra_parts' && $faces !== null && $faces > 1)
                    // only Tripo's front is known for sure: a face seen in another view there is a bust that looks away
                    || ($f === 'bad_face' && ($faces === 0 || ($at !== null && $at !== 1 && str_starts_with((string) $req->engine, 'tripo'))))));
                $code = $faults[0] ?? null;
                $check = $code ?? 'ok';
                $note = mb_substr(trim((string) ($seen['note'] ?? '')), 0, 200);
            }
        } catch (\Throwable $e) {
            $check = 'unavailable';
            $note = mb_substr($e->getMessage(), 0, 200);
            Log::warning('A generated bust was not looked at', ['id' => $req->id, 'error' => $note]);
        }
        @unlink($sheet);
        $retries = (int) ($prep['retries'] ?? 0);
        $verdict = match (true) {
            $code === null => 'ok',
            $retries < min(1, (int) config('ai.photo_prep.retries', 1)) => 'retry',
            default => 'reject',
        };
        $prep['faces'] = isset($seen['faces']) && is_numeric($seen['faces']) ? (int) $seen['faces'] : null;
        $prep['face_view'] = isset($seen['face_view']) && is_numeric($seen['face_view']) ? (int) $seen['face_view'] : null;
        $prep['check'] = $check;
        $prep['judge_ms'] = (int) round((microtime(true) - $began) * 1000);
        $prep['check_note'] = $note !== '' ? $note : null;
        if ($verdict === 'retry') {
            $prep['retries'] = $retries + 1;
            $prep['first_fault'] = $code;
        }
        $req->update(['description' => ['prep' => array_filter($prep, fn ($v) => $v !== null)] + $d]);

        return ['verdict' => $verdict, 'turn_deg' => null, 'code' => $code];
    }

    /**
     * The model that failed twice: the request ends with its own error (the page says plainly that this photo did not work)
     * and the owner sees it in the admin's activity stream beside the photos refused before a generation.
     */
    public function reject(GenerationRequest $req, string $code): void
    {
        $req->update(['status' => 'failed', 'error' => self::UNFIT]);
        try {
            Event::create([
                'session_id' => $req->anonymous_session_id, 'user_id' => $req->owner_user_id, 'locale' => Locales::current(), 'type' => 'photo_rejected',
                'subject_type' => 'generation_request', 'subject_id' => $req->id,
                'meta' => array_filter(['step' => 'check', 'code' => $code, 'kind' => ! empty($req->description['with_person']) ? 'pet_owner' : ($req->description['kind'] ?? null)]),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Event was not recorded', ['type' => 'photo_rejected', 'error' => $e->getMessage()]);
        }
        // production keeps no info lines (project memory: prod log level is warning)
        Log::warning('A generated model did not match its photo twice, no order is offered', ['id' => $req->id, 'code' => $code]);
    }

    /**
     * The request stops before any model is made: its photo could not be cleaned (self::NOT_PREPARED). The page tells the
     * customer why and to try again in a few minutes; the owner sees it in the activity stream (step `clean`).
     */
    public function notPrepared(GenerationRequest $req, string $why): void
    {
        $req->update(['status' => 'failed', 'error' => self::NOT_PREPARED,
            'description' => ['clean_failed' => mb_substr($why, 0, 200)] + array_diff_key((array) $req->description, array_flip(['stage', 'reclean']))]);
        try {
            Event::create([
                'session_id' => $req->anonymous_session_id, 'user_id' => $req->owner_user_id, 'locale' => Locales::current(), 'type' => 'photo_rejected',
                'subject_type' => 'generation_request', 'subject_id' => $req->id,
                'meta' => array_filter(['step' => 'clean', 'code' => 'not_prepared', 'kind' => ! empty($req->description['with_person']) ? 'pet_owner' : ($req->description['kind'] ?? null)]),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Event was not recorded', ['type' => 'photo_rejected', 'error' => $e->getMessage()]);
        }
        Log::warning('The photo could not be cleaned, no model is made of it', ['id' => $req->id, 'why' => mb_substr($why, 0, 200)]);
    }

    /**
     * The comparison, asked again when nobody answered (Gemini "high demand"): config ai.photo_prep.check_tries times,
     * check_wait seconds apart. The last failure is thrown.
     *
     * @return array<string, mixed>
     *
     * @throws \Throwable
     */
    private function compareAgain(string $picture, string $sheet, GenerationRequest $req): array
    {
        $tries = max(1, (int) config('ai.photo_prep.check_tries', 3));
        for ($i = 1; ; $i++) {
            try {
                return $this->compare($picture, $sheet, $req);
            } catch (\Throwable $e) {
                if ($i >= $tries) {
                    throw $e;
                }
                Log::warning('A generated model was not compared with its picture, asked again', ['id' => $req->id, 'try' => $i, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                sleep(max(0, (int) config('ai.photo_prep.check_wait', 20)));
            }
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \Throwable
     */
    private function compareBustAgain(string $picture, string $sheet, GenerationRequest $req): array
    {
        $tries = max(1, (int) config('ai.photo_prep.check_tries', 3));
        for ($i = 1; ; $i++) {
            try {
                return $this->compareBust($picture, $sheet, $req);
            } catch (\Throwable $e) {
                if ($i >= $tries) {
                    throw $e;
                }
                Log::warning('A generated bust was not looked at, asked again', ['id' => $req->id, 'try' => $i, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                sleep(max(0, (int) config('ai.photo_prep.check_wait', 20)));
            }
        }
    }

    /**
     * @return array{faces?: int, face_view?: int, extra_parts?: bool, bad_face?: bool, missing_subject?: bool, note?: string}
     *
     * @throws \Throwable
     */
    private function compareBust(string $picture, string $sheet, GenerationRequest $req): array
    {
        return $this->ask('photo_check',
            'You look at a 3D model of one person that was generated from a portrait photo, for a service that 3D-prints busts: only the head, the neck and the shoulders are printed, the model is cut across the chest later, so a body that reaches to the waist or the legs is fine. '
            .'Picture 1 is the reference portrait. Picture 2 shows the generated model from eight sides, each view numbered: the first row nearly level, 1 FRONT, 2 SIDE, 3 BACK, 4 SIDE; '
            .'the second row from above, 5 FROM ABOVE, 6 BACK FROM ABOVE, 7 and 8 the two SIDES FROM ABOVE. The names of the views are only where the camera stood: the model itself may look another way. '
            .'The generator sometimes builds the head the wrong way round and paints the face of the photo over the back of the head as well, so that the head has two faces. '
            .'"faces": how many faces the head of the model has, putting all eight views together. A face is eyes, a nose and a mouth, sculpted or only painted; '
            .'a blurred or smeared face painted on the back of the head counts as a face too. A normal head has 1, a head with a face at the front and another at the back has 2, a head without any face has 0. '
            .'"face_view": the number (1 to 4) of the view of the first row in which the true, sculpted face with its nose is seen straight from the front; 0 when no view shows it. '
            .'"extra_parts": the model has a second face or head, an extra ear or nose, or a second smaller head growing out of it. '
            .'"bad_face": the face of the model is plainly ruined: smeared or blurred so that the eyes, the nose or the mouth are missing, melted, or without any features. A simplified or slightly different face is NOT bad. '
            .'"missing_subject": the model shows no person, or plainly somebody else than the reference (another sex, another age group, an animal or a thing). '
            .'Other clothing, a neck or shoulders the reference does not show, a simplified surface and hair that differs a little are fine and are no faults. '
            .'"note": a few English words on what is wrong, empty when nothing is.',
            [$picture, $sheet], 'Picture 1 is the reference portrait, picture 2 the eight views of the bust. Count the faces, then say where the face is and what is wrong.',
            ['type' => 'OBJECT', 'properties' => ['faces' => ['type' => 'INTEGER'], 'face_view' => ['type' => 'INTEGER']]
                + array_fill_keys(self::BUST_FAULTS, ['type' => 'BOOLEAN']) + ['note' => ['type' => 'STRING']],
                'required' => ['faces', 'face_view', ...self::BUST_FAULTS, 'note']],
            self::context($req));
    }

    /**
     * What the comparison counted on the model (null when it counted nothing): animals, and the most heads, tails, ears and
     * legs that any one animal has.
     *
     * @param  array<string, mixed>  $seen
     * @return ?array<string, int>
     */
    public static function counts(array $seen): ?array
    {
        $counts = [];
        foreach (['animals', ...array_keys(self::MOST_PARTS)] as $k) {
            if (isset($seen[$k]) && is_numeric($seen[$k])) {
                $counts[$k] = max(0, (int) $seen[$k]);
            }
        }

        return $counts ?: null;
    }

    /** @param  ?array<string, int>  $counts  an animal of the model has a part more than any animal has (MOST_PARTS) */
    public static function tooMany(?array $counts): bool
    {
        foreach (self::MOST_PARTS as $part => $most) {
            if (($counts[$part] ?? 0) > $most) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{extra_parts?: bool, foreign_objects?: bool, missing_subject?: bool, incomplete?: bool, loose_parts?: bool, hanging_limb?: bool, animals?: int, heads?: int, tails?: int, ears?: int, legs?: int, same_side_view?: int, note?: string}
     *
     * @throws \Throwable
     */
    private function compare(string $picture, string $sheet, GenerationRequest $req): array
    {
        $faults = [...self::FAULTS, ...self::SOFT_FAULTS];
        $counted = ['animals', ...array_keys(self::MOST_PARTS)];
        // "Všichni na fotce" (request 638, 21 Dec 2026: three cats of the photo, three cats of the model, judged "two extra cats")
        $several = (((array) $req->description)['subjects'] ?? '') === 'all'
            ? 'The customer asked for ALL the people and animals of the reference on one statuette, so the reference may show several of them, also several that look alike. '
                .'Count the subjects of the reference and those of the model: a whole separate person or animal of the model that stands for one of the reference is wanted, '
                .'it is NO extra part and NO copy, however much it resembles another one. Only a whole subject MORE than the reference shows is "extra_parts". '
            : '';

        return $this->ask('photo_check',
            'You compare a 3D model with the picture it was generated from, for a service that 3D-prints statuettes made from photos. '
            .'Picture 1 is the reference: the subject or subjects the statuette is to show. '
            .$several
            .'Picture 2 shows the generated 3D model from eight sides, each view numbered: the first row nearly level, 1 FRONT, 2 SIDE, 3 BACK, 4 SIDE; '
            .'the second row from above, 5 FROM ABOVE, 6 BACK FROM ABOVE, 7 and 8 the two SIDES FROM ABOVE (drawn in grey when the model has no colours). '
            .'The generator had to invent the sides and the back, which the reference does not show, and it often invents things that are not there: '
            .'a second tail lying on the ground, an extra leg, a third ear, a stick in the mouth. '
            // counted first, on all eight views (16 Dec 2026: "no fault" for two whippets with two tails each)
            .'First count. "animals": how many animals the model shows. Then, for each animal of the model on its own, putting all eight views together '
            .'(a part seen in several views is still one part; look at every view, above all the views from above, where a tail or a leg lying flat on the ground shows), '
            .'count its heads, tails, ears and legs (legs with their paws, arms included); "heads", "tails", "ears", "legs": the highest number that any one animal has. '
            .'Count what the model has, not what the animal ought to have. When the model shows no animal, all counts are 0. '
            .'Then look for gross faults: '
            .'"extra_parts": a subject has a body part too many, such as a second head or face (also on its back or side), an extra arm, leg, ear or tail, or a second smaller copy of a subject growing out of it. '
            .'"foreign_objects": things that are not on the reference and belong to no person or animal, such as boxes, cables, straps, a bag or a backpack, pieces of furniture, slabs of wall, shapeless lumps on the back or the side. '
            .'NOT foreign: a plain block or seat under a sitting subject, a thin flat plate of ground under the feet, clothing, hair, a collar, and whatever a subject clearly holds or wears on the reference. '
            .'"loose_parts": a thin stick, rod, strand, spike, blade or fin that sticks out of the mouth, the face, a paw, a leg or the body and is not on the reference '
            .'(whiskers, a tongue, a collar and its tag are no loose parts), or a piece lying apart beside the body. '
            .'"hanging_limb": a leg or a paw that hangs in the air, away from the ground and from the body, or is bent in a way no animal can bend, while the reference shows that leg resting. '
            // 19 Dec 2026, request 620: the sitting dog of the reference came out standing and was judged "no fault"
            .'"other_pose": a subject of the model is in a plainly different posture than on the reference: it stands where the reference sits or lies, '
            .'sits where the reference stands or lies, or lies where the reference stands or sits. A head turned another way, a paw, an arm or a tail held differently are NOT another posture. '
            .'"missing_subject": a person or an animal of the reference is missing in the model, or the model shows something else than the reference. '
            .'"incomplete": a person or an animal of the model is plainly not whole although the reference shows it whole: the body ends in a flat cut or an open hole, '
            .'a torso without its legs, a head or a limb missing. A subject the reference itself shows only in part is NOT incomplete for that part. '
            .'A rough or simplified surface, plain fingers or fur, a slightly different pose in the same posture, other colours and a back that simply continues the clothing or the coat are fine and are no faults. '
            .'"same_side_view": the number (1 to 4) of the view of the first row that shows the model from the same side as the reference. "note": a few English words on what is wrong, empty when nothing is.',
            [$picture, $sheet], 'Picture 1 is the reference, picture 2 the eight views of the model. Count, then compare them.',
            ['type' => 'OBJECT', 'properties' => array_fill_keys($counted, ['type' => 'INTEGER']) + array_fill_keys($faults, ['type' => 'BOOLEAN'])
                + ['same_side_view' => ['type' => 'INTEGER'], 'note' => ['type' => 'STRING']], 'required' => [...$counted, ...$faults, 'same_side_view', 'note']],
            self::context($req));
    }

    /**
     * One question about pictures, answered in JSON, by the provider of `ai.photo_prep.vision`.
     *
     * @param  list<string>  $images
     * @return array<string, mixed>
     *
     * @throws \Throwable
     */
    private function ask(string $kind, string $system, array $images, string $question, array $schema, array $context = []): array
    {
        if (self::vision() === 'gemini') {
            return app(GeminiImage::class)->look($kind, $system, $images, $question, $schema, $context, self::timeout());
        }
        $c = (array) config('ai.anthropic');
        if ((string) ($c['api_key'] ?? '') === '') {
            throw new EngineException('Vision is not configured (ANTHROPIC_API_KEY).');
        }
        $model = (string) (config('ai.photo_prep.anthropic_model') ?: ($c['vision_model'] ?? 'claude-haiku-4-5-20251001'));
        $keys = implode(', ', array_map(fn (string $k, array $p) => '"'.$k.'": <'.strtolower((string) $p['type']).'>', array_keys($schema['properties']), $schema['properties']));
        $content = [];
        foreach ($images as $path) {
            [$mime, $bytes] = GeminiImage::scaled($path, 1280);
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]];
        }
        $content[] = ['type' => 'text', 'text' => $question];
        $started = microtime(true);
        $res = Http::timeout(self::timeout())->withHeaders(['x-api-key' => $c['api_key'], 'anthropic-version' => '2023-06-01'])
            ->post('https://api.anthropic.com/v1/messages', ['model' => $model, 'max_tokens' => 300, 'system' => $system.' Answer ONLY with a JSON object: {'.$keys.'}.',
                'messages' => [['role' => 'user', 'content' => $content]]]);
        if (! $res->ok()) {
            throw new EngineException('Vision API HTTP '.$res->status());
        }
        AiUsage::record($kind, (string) ($res->json('model') ?? $model), (array) $res->json('usage'), (int) round((microtime(true) - $started) * 1000), $context);
        $text = (string) ($res->json('content.0.text') ?? '');
        if (preg_match('/\{[\s\S]*\}/', $text, $m)) {
            $text = $m[0];
        }
        $answer = json_decode($text, true);
        if (! is_array($answer)) {
            throw new EngineException('The vision answer was not readable JSON.');
        }

        return $answer;
    }

    /** @return array{subject_type: string, subject_id: int, user_id?: int, session_id?: int} who a call is booked on */
    private static function context(GenerationRequest $req): array
    {
        return array_filter(['subject_type' => 'generation_request', 'subject_id' => (int) $req->id, 'user_id' => $req->owner_user_id, 'session_id' => $req->anonymous_session_id]);
    }
}
