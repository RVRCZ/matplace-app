<?php

namespace App\Engines\Vision;

use App\Engines\Exceptions\EngineException;
use App\Support\AiUsage;
use Illuminate\Support\Facades\Http;

/**
 * Photo → structured description of the part (what it is, size guess, material hint, search queries).
 * Anthropic Messages API with an image block. Cheap (Haiku); the caller enforces daily quotas.
 * Returns an array; never throws for "model said something odd" — only for transport/config failures.
 */
final class VisionDescriber
{
    /**
     * Said to every check of a pet photo: a cat lying on its back with its legs in the air came out a twisted lump on its
     * plinth (request 373, 25 Nov 2026). Roman, 8 Dec 2026: such a photo is refused with the reason, an animal lying on its
     * belly or curled up is fine.
     */
    // Roman, 12 Dec 2026: a bear standing on its hind legs was refused as "lying on its back" (the belly faces the camera).
    // Tried on his photo, a meerkat and three animals really on their backs, three times each: the last sentences settle it.
    private const POSE = ' Also set ok=false with the reason "pose" when the animal lies on its back or on its side with the belly up and the legs in the air; '
        .'an animal lying on its belly, lying on its side with the legs on the ground, curled up, sitting or standing is fine and is NOT a reason to refuse. '
        .'An animal that stands or sits UPRIGHT on its hind legs with its hind feet on the ground (a bear standing up, a dog begging, a meerkat, a squirrel, a rabbit) '
        .'shows its belly to the camera, but it is standing: that is fine and is NOT "pose". Use "pose" only when the animal\'s back rests on the ground or on a seat. '
        // a puppy on its back with a hand on its belly passed 8 times of 8 without this sentence and was refused 3 of 3 with it
        .'A hand that rubs the belly of an animal lying on its back does not change that: it is still "pose".';

    /** The words for the main colour of a pet's coat (asked of the check with a pet's front photo; the order's page advises colours by it). */
    public const COATS = ['black', 'white', 'brown', 'golden', 'grey', 'ginger', 'cream', 'mixed'];

    public function __construct(private readonly array $config) {}

    public function available(): bool
    {
        return (string) ($this->config['api_key'] ?? '') !== '';
    }

    /**
     * Safety check before a photo of a person is turned into a figure: what is on it and whether it is acceptable.
     *
     * A further side (left, back, right) is judged for its content only: the back of a head shows no face and
     * no "clear subject", and that is exactly what such a photo should look like.
     *
     * @return array{ok: bool, subject: string, reason: string, coat?: string}
     */
    public function moderate(string $imagePath, string $view = 'front', ?string $want = null): array
    {
        if (! $this->available()) {
            return ['ok' => true, 'subject' => 'unknown', 'reason' => 'moderation_unavailable'];
        }
        $bytes = (string) file_get_contents($imagePath);
        $info = @getimagesizefromstring($bytes);
        $mime = $info['mime'] ?? 'image/jpeg';
        [$bytes, $mime] = self::legible($bytes, $info ?: null, $mime);
        $system = self::rules($view, $want);
        // the check has a model of its own (ANTHROPIC_MODERATE_MODEL): on 12 Dec 2026 the older small model judged the same
        // photo differently from one try to the next (a standing bear: "no_animal", "pose", ok), the newer one the same every time
        $old = (string) ($this->config['model'] ?? 'claude-haiku-4-5-20251001');
        $model = (string) (($this->config['moderate_model'] ?? '') ?: $old);
        $ask = function (string $model) use ($system, $mime, $bytes, $view) {
            // a model that thinks before it answers (Claude Haiku 5.5 and later) spends answer tokens on it: room for both, little thinking
            $thinks = ! str_starts_with($model, 'claude-haiku-4') && ! str_starts_with($model, 'claude-3');

            return Http::timeout((int) ($this->config['timeout'] ?? 45))
                ->withHeaders(['x-api-key' => $this->config['api_key'], 'anthropic-version' => '2023-06-01'])
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model,
                    'max_tokens' => $thinks ? 1024 : 120,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]],
                        ['type' => 'text', 'text' => $view === 'front' ? 'Screen this photo.' : 'Screen this photo (view from the '.$view.').'],
                    ]]],
                ] + ($thinks ? ['output_config' => ['effort' => 'low']] : []));
        };
        $res = $ask($model);
        if (! $res->ok() && $model !== $old) {
            $res = $ask($model = $old);   // the check's own model does not answer: the older one once, before the photo is let through
        }
        if (! $res->ok()) {
            return ['ok' => true, 'subject' => 'unknown', 'reason' => 'moderation_unavailable']; // fail open: the provider filters too
        }
        AiUsage::record('moderate', (string) ($res->json('model') ?? $model), (array) $res->json('usage'));
        // the answer is the text block, wherever it stands: a thinking block may come before it
        $text = (string) (collect((array) $res->json('content'))->first(fn ($b) => is_array($b) && ($b['type'] ?? 'text') === 'text' && isset($b['text']))['text'] ?? '');
        if (preg_match('/\{[\s\S]*\}/', $text, $m)) {
            $text = $m[0];
        }
        $d = json_decode($text, true);

        $coat = self::coat($d['coat'] ?? null);

        return ['ok' => (bool) ($d['ok'] ?? true), 'subject' => (string) ($d['subject'] ?? 'other'), 'reason' => (string) ($d['reason'] ?? '')] + ($coat !== '' ? ['coat' => $coat] : []);
    }

    /** The coat colour as one of the words the check may answer, else ''. */
    public static function coat(mixed $raw): string
    {
        $coat = is_string($raw) ? strtolower(trim($raw)) : '';

        return in_array($coat, self::COATS, true) ? $coat : '';
    }

    /**
     * What the check is told for a photo of this side and this use: the content rules, and for the front photo what the page
     * needs to see on it. The second opinion on a refused pet photo (App\Domain\Maty\PhotoRecheck) asks a stronger model
     * with the very same text.
     */
    public static function rules(string $view = 'front', ?string $want = null): string
    {
        $system = 'You screen photos for a service that turns a photo into a 3D-printable figure or bust. '
            .'Answer ONLY with JSON: {"ok": <bool>, "subject": "person|pet|object|character|other", "reason": "<short English reason when ok=false, else empty>"}. '
            .'Set ok=false for nudity or sexual content, violence or gore, hate symbols, weapons presented as the main subject, '
            .'or when no clear single subject is visible. Ordinary portraits, pets, toys and objects are ok.';
        if ($want === 'pet' && $view === 'front') {
            // a pet figurine is made of one animal. A person beside it is no reason to refuse any more (Roman, 15 Nov 2026:
            // a dog on a leash with its owner's legs behind it was refused): the photo is redrawn as the animal alone
            // before the model is made (GenerateModel, the cleaning stage). What still stops it is an animal that
            // cannot be seen whole
            $system .= ' This photo is for a figurine of a PET. Besides the content rules, set ok=false with exactly one of these words as the reason: '
                .'"no_animal" when no animal is the subject; "several" when there is more than one animal; '
                .'"cropped" when the frame cuts off the legs or most of the body, only the head is shown, or a person holding the animal hides most of its body. '
                .'People in the picture are fine and are NOT a reason to refuse: an owner standing behind or beside the animal, legs, hands, somebody holding the leash. '
                .'A collar, a leash, a toy, grass or furniture are fine too. One whole animal, sitting, standing or lying, is ok.'.self::POSE;
        }
        if ($want === 'pet_owner' && $view === 'front') {
            // a figurine of ONE animal TOGETHER WITH ONE person (the choice "pet with its owner", 15 Nov 2026): both have to be
            // there and whole, the page offers the animal alone when there is no person
            $system .= ' This photo is for a figurine of a PET TOGETHER WITH ITS OWNER: exactly one animal and exactly one person, side by side. '
                .'Besides the content rules, set ok=false with exactly one of these words as the reason: '
                .'"no_animal" when no animal is in the picture; "no_person" when no person is in the picture (a hand or a pair of legs only is no person); '
                .'"several" when there is more than one animal; "several_people" when there is more than one person; '
                .'"cropped" when the frame cuts off the person (the legs, the feet or the head) or the animal (the legs or most of the body), or the person or the animal is mostly hidden, or the person holds the animal in their arms or on their lap (its legs would hang in the air: Roman, 15 Nov 2026). '
                .'A person in the background, far behind the two, does not count as a second person only when they are clearly a passer-by; when in doubt about a second person use "several_people". '
                .'A collar, a leash, a toy, grass or furniture are fine. One whole animal and one whole person, each on the ground, sitting or standing, is ok.'.self::POSE;
        }
        if ($want === 'pet_any' && $view === 'front') {
            // the page asks who is to be on the statuette and the photo is drawn clean with that answer (PhotoPrep, docs/X.md §10):
            // several animals and people are no reason to refuse any more, only an animal that cannot be seen
            $system .= ' This photo is for a figurine of a PET, alone or together with the people and the other animals of the photo. '
                .'Besides the content rules, set ok=false with exactly one of these words as the reason: '
                .'"no_animal" when no animal is in the picture; '
                // a puppy sitting whole in front of the camera, only its paws cut off, was refused 3 times of 29 with "most of its
                // body is outside the frame or hidden" alone and its owner left (a guest, 26 Dec 2026). What the frame cuts off is
                // drawn in by PhotoPrep; with this wording he passed 16 of 16, a head or a head with a chest 0 of 24
                .'"cropped" when only the head of the animal is shown, or the head and the chest without any leg, or most of its body is outside the frame or hidden by something else than the animal itself. '
                .'It is NOT "cropped" when the head, the chest and at least one front leg are seen: the animal is then ok even when the edge of the photo cuts off its paws, its lower legs, its tail or a part of its back, '
                .'and even when its head or its long coat hides its hind part. Those parts are drawn in later. '
                .'Several animals, one or more people, somebody holding the animal, furniture, a room full of things, a collar, a leash and toys are fine and are NOT a reason to refuse; '
                .'do NOT use "no clear single subject" for this photo.'.self::POSE;
        }
        if ($want === 'bust' && $view === 'front') {
            // a bust is one person's head and shoulders: a bust was made of a photo of two dogs lying on a blanket (request 382,
            // 26 Nov 2026) and came out a flat slab of heads. Roman, 8 Dec 2026: refuse such a photo and say plainly why.
            // Other people around the one in front are no reason: the cleaning keeps the main person (GenerateModel::CLEAN_BUST_PROMPT)
            $system .= ' This photo is for a BUST: the head and shoulders of one person. Besides the content rules, set ok=false with exactly one of these words as the reason: '
                .'"no_person" when no real person is the subject: an animal, a toy, a figurine, an object, a drawing or a landscape; '
                .'"cropped" when the frame cuts off a part of the head (the top of the head, the chin or a side of the face) or the person is so far away that the face is tiny; '
                .'"face_hidden" when the face cannot be seen: the person is turned away or seen from behind, or most of the face is covered by a hand, a face mask over the nose and mouth, a scarf or another thing. '
                .'Glasses, sunglasses, a hat, a beard, a smile, a photo from the side and other people in the background are fine and are NOT a reason to refuse. '
                .'One person seen from the front or from the side, with the whole head visible, is ok.';
        }
        if ($want === 'figure_any' && $view === 'front') {
            $system .= ' This photo is for a figurine of the WHOLE subject, or of all the people and animals of the photo together. '
                .'Besides the content rules, set ok=false with exactly the word "cropped" as the reason when the main subject is a person '
                .'and the frame cuts the person off above the knees (a portrait, head and shoulders, a photo to the waist), or when most of a toy or an object is outside the frame. '
                .'A person seen down to the knees or lower, sitting or standing, is ok; so is any whole toy or object. '
                .'Several people or animals, furniture and a room full of things are fine and are NOT a reason to refuse; do NOT use "no clear single subject" when a person or an animal is clearly visible.';
        }
        if ($want === 'part') {
            // the tool page of a technical part (docs/AV.md, round 2): the part, the place it belongs to or the part beside a ruler. A machine,
            // a tool, a hand or a ruler in the frame belong to such a photo, so "no clear single subject" is no reason here
            $system .= ' This photo is for a TECHNICAL PART (a spare part, a gear, a bracket, a cap): the part itself, the machine or place it belongs to, or the part next to a ruler. '
                .'A machine, a device, a tool, a hand, a workbench or a ruler in the picture are fine and are NOT a reason to refuse; do NOT use "no clear single subject" for this photo. Refuse only for the content rules.';
        }
        if ($want === 'figure' && $view === 'front') {
            // a whole figure is made of what the photo shows: of a photo to the waist the generator invents the legs, and
            // of a bust's photo comes a stranger's body (15 Nov 2026). Such a photo is sent back with the advice to make
            // a bust of it, or to take a photo of the whole subject
            $system .= ' This photo is for a figurine of the WHOLE subject (a whole person from head to feet, a whole toy or a whole object). '
                .'Besides the content rules, set ok=false with exactly the word "cropped" as the reason when the subject is a person '
                .'and the frame cuts the person off above the knees (a portrait, head and shoulders, a photo to the waist), or when most of a toy or an object is outside the frame. '
                .'A person seen down to the knees or lower, sitting or standing, is ok; so is any whole toy or object.';
        }
        if ($view !== 'front') {
            $system .= ' This photo is an additional view of a subject whose front photo was already accepted: it shows the subject from the '
                .$view.'. The face may be hidden or turned away, and a back view shows only hair, the back of a head or the back of an object. '
                .'That is expected and ok. Do NOT set ok=false because the face or the subject is unclear, cropped or unrecognisable; '
                .'set ok=false only for the content reasons listed above.';
        }
        if ($view === 'front' && in_array($want, ['pet', 'pet_owner', 'pet_any'], true)) {
            // one more word for the colour advice on the order's page (Maty, docs/AN.md §30): no call of its own
            $system .= ' For this photo add one more key to the JSON, "coat": one lowercase English word for the main colour of the animal\'s coat, '
                .'one of '.implode(', ', self::COATS).', or an empty string if it cannot be told.';
        }

        return $system;
    }

    /**
     * A small picture is shown to the check larger and on white: a whole boy of 300 × 400 px (a cut-out on a clear
     * background) was refused as "cropped" six times of six, the same picture three times larger passed six of six
     * (Roman's photo, 5 Dec 2026). Pictures of 900 px and more go as they are.
     *
     * @param  array<int|string, mixed>|null  $info
     * @return array{0: string, 1: string}
     */
    private static function legible(string $bytes, ?array $info, string $mime): array
    {
        $w = (int) ($info[0] ?? 0);
        $h = (int) ($info[1] ?? 0);
        if ($w < 1 || $h < 1 || max($w, $h) >= 900 || ! function_exists('imagecreatefromstring')) {
            return [$bytes, $mime];
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            return [$bytes, $mime];
        }
        $k = 1200 / max($w, $h);
        $tw = max(1, (int) round($w * $k));
        $th = max(1, (int) round($h * $k));
        $out = imagecreatetruecolor($tw, $th);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagejpeg($out, null, 90);
        $jpeg = (string) ob_get_clean();

        return $jpeg !== '' ? [$jpeg, 'image/jpeg'] : [$bytes, $mime];
    }

    /**
     * @return array{name: string, query: string, queries: string[], category: string, bbox_mm: array{x:int,y:int,z:int}|null,
     *               size_known: bool, material: string, printable: bool, notes: string, lang: string}
     */
    public function describe(string $imagePath, string $locale = 'cs'): array
    {
        if (! $this->available()) {
            throw new EngineException('Vision is not configured (ANTHROPIC_API_KEY).');
        }
        if (! is_file($imagePath)) {
            throw new EngineException('Image not found: '.$imagePath);
        }
        $bytes = (string) file_get_contents($imagePath);
        $info = @getimagesizefromstring($bytes);
        $mime = $info['mime'] ?? 'image/jpeg';
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new EngineException('Unsupported image type: '.$mime);
        }

        $langName = ['cs' => 'Czech', 'en' => 'English', 'es' => 'Spanish'][$locale] ?? 'English';
        $system = <<<TXT
You identify physical objects in photos for a 3D-printing service. The user usually photographs a broken or missing part
(a lid, a knob, a bracket, a clip, a holder, a toy piece) or an object they want reproduced.
Answer ONLY with a JSON object:
{
  "name": "<short name of the object in {$langName}, 2-6 words>",
  "name_en": "<short English name>",
  "category": "spare_part|holder|decor|toy|tool|enclosure|other",
  "queries": ["<3 short English search queries a maker would type on Printables, most specific first>"],
  "bbox_mm": {"x": <int>, "y": <int>, "z": <int>} or null,
  "size_known": <true if a reference object/scale is visible, else false>,
  "material": "PLA|PETG|ASA|TPU|PA",
  "printable": <true if a plain FDM print could replace it>,
  "notes": "<one sentence in {$langName}: what it is and what matters for printing (threads, flexibility, outdoor use)>"
}
Estimate bbox_mm from context (hands, coins, furniture); when unsure, give a typical size for that object and size_known=false.
TXT;

        $payload = [
            'model' => $this->config['model'] ?? 'claude-haiku-4-5-20251001',
            'max_tokens' => 400,
            'system' => $system,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bytes)]],
                    ['type' => 'text', 'text' => 'Identify the object in the photo.'],
                ],
            ]],
        ];
        $res = Http::timeout((int) ($this->config['timeout'] ?? 45))
            ->withHeaders(['x-api-key' => $this->config['api_key'], 'anthropic-version' => '2023-06-01'])
            ->post('https://api.anthropic.com/v1/messages', $payload);
        if (! $res->ok()) {
            throw new EngineException('Vision API HTTP '.$res->status().': '.mb_substr($res->body(), 0, 300));
        }
        AiUsage::record('describe', (string) ($res->json('model') ?? ($this->config['model'] ?? 'claude-haiku')), (array) $res->json('usage'));
        $text = (string) ($res->json('content.0.text') ?? '');
        if (preg_match('/\{[\s\S]*\}/', $text, $m)) {
            $text = $m[0];
        }
        $d = json_decode($text, true);
        if (! is_array($d)) {
            $d = [];
        }

        $queries = array_values(array_filter(array_map(fn ($q) => trim((string) $q), (array) ($d['queries'] ?? [])), fn ($q) => $q !== ''));
        $name = trim((string) ($d['name'] ?? ''));
        $nameEn = trim((string) ($d['name_en'] ?? ''));
        if (! $queries && $nameEn !== '') {
            $queries = [$nameEn];
        }
        $bbox = null;
        if (is_array($d['bbox_mm'] ?? null) && (int) ($d['bbox_mm']['x'] ?? 0) > 0) {
            $bbox = ['x' => (int) $d['bbox_mm']['x'], 'y' => (int) ($d['bbox_mm']['y'] ?? 0), 'z' => (int) ($d['bbox_mm']['z'] ?? 0)];
        }

        return [
            'name' => $name !== '' ? $name : ($nameEn !== '' ? $nameEn : ''),
            'name_en' => $nameEn,
            'query' => $queries[0] ?? $nameEn,
            'queries' => $queries,
            'category' => (string) ($d['category'] ?? 'other'),
            'bbox_mm' => $bbox,
            'size_known' => (bool) ($d['size_known'] ?? false),
            'material' => in_array($d['material'] ?? '', ['PLA', 'PETG', 'ASA', 'TPU', 'PA'], true) ? $d['material'] : 'PLA',
            'printable' => (bool) ($d['printable'] ?? true),
            'notes' => (string) ($d['notes'] ?? ''),
            'lang' => $locale,
            'engine' => $payload['model'],
        ];
    }
}
