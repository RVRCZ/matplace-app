<?php

namespace App\Engines\Ai;

use App\Engines\Exceptions\EngineException;
use App\Support\AiUsage;
use Illuminate\Support\Facades\Http;

/**
 * Gemini with pictures (generateContent): a photo drawn again by the picture model (`redraw`, the model of the trophy
 * gallery's concepts, scripts/trophy_variants.py), and a question about one or more pictures answered in JSON (`look`).
 * Every call is booked in ai_calls with its tokens, like GeminiText. The key never leaves the header.
 */
final class GeminiImage
{
    /** @var array{api_key?: string, base_url?: string, text_model?: string, image_model?: string, vision_model?: ?string, timeout?: int} */
    private readonly array $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? (array) config('ai.gemini');
    }

    public function available(): bool
    {
        return (string) ($this->config['api_key'] ?? '') !== '';
    }

    public function imageModel(): string
    {
        return (string) (($this->config['image_model'] ?? '') ?: 'gemini-2.5-flash-image');
    }

    public function visionModel(): string
    {
        return (string) (($this->config['vision_model'] ?? '') ?: (($this->config['text_model'] ?? '') ?: 'gemini-2.5-flash'));
    }

    /**
     * The picture drawn again by the words: the bytes of the new picture (PNG or JPEG, as the model sends it).
     *
     * @param  array{subject_type?: string, subject_id?: int, user_id?: int, session_id?: int}  $context  who to book the call on
     *
     * @throws EngineException no key, a refusal, no picture in the answer, a timeout
     */
    public function redraw(string $kind, string $imagePath, string $prompt, array $context = [], ?int $timeout = null): string
    {
        $model = $this->imageModel();
        $res = $this->send($model, [
            'contents' => [['role' => 'user', 'parts' => [self::picture($imagePath, 2000), ['text' => $prompt]]]],
            'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']],
        ], $kind, $context, $timeout);
        foreach ((array) ($res['candidates'][0]['content']['parts'] ?? []) as $part) {
            $data = $part['inlineData']['data'] ?? $part['inline_data']['data'] ?? null;
            if (is_string($data) && $data !== '') {
                $bytes = base64_decode($data, true);
                if ($bytes !== false && strlen($bytes) > 500) {
                    return $bytes;
                }
            }
        }
        $why = (string) ($res['candidates'][0]['finishReason'] ?? 'no picture');

        throw new EngineException('Gemini drew no picture: '.mb_substr($why, 0, 80));
    }

    /**
     * One JSON answer about the pictures, in the shape of the schema.
     *
     * @param  list<string>  $imagePaths
     * @param  array<string, mixed>  $schema  the subset of JSON schema Gemini takes (type, properties, required, enum)
     * @return array<string, mixed>
     *
     * @throws EngineException
     */
    public function look(string $kind, string $system, array $imagePaths, string $question, array $schema, array $context = [], ?int $timeout = null): array
    {
        $model = $this->visionModel();
        $parts = array_map(fn (string $p) => self::picture($p, 1280), $imagePaths);
        $parts[] = ['text' => $question];
        $body = [
            'system_instruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => $schema, 'temperature' => 0.1, 'maxOutputTokens' => 1024],
        ];
        // no thinking, as in GeminiText: the Flash models take the budget, a refusal (HTTP 400) is tried once without
        try {
            $res = $this->send($model, array_replace_recursive($body, ['generationConfig' => ['thinkingConfig' => ['thinkingBudget' => 0]]]), $kind, $context, $timeout);
        } catch (EngineException $e) {
            if (! str_contains($e->getMessage(), 'HTTP 400')) {
                throw $e;
            }
            $res = $this->send($model, $body, $kind, $context, $timeout);
        }
        $text = collect((array) ($res['candidates'][0]['content']['parts'] ?? []))->pluck('text')->filter()->implode('');
        $answer = json_decode($text, true);
        if (! is_array($answer)) {
            throw new EngineException('The answer of Gemini was not readable JSON: '.mb_substr($text, 0, 200));
        }

        return $answer;
    }

    /** @return array<string, mixed> the decoded answer */
    private function send(string $model, array $body, string $kind, array $context, ?int $timeout): array
    {
        if (! $this->available()) {
            throw new EngineException('Gemini is not configured (GEMINI_API_KEY).');
        }
        $started = microtime(true);
        try {
            $res = Http::timeout($timeout ?? (int) ($this->config['timeout'] ?? 90))
                ->withHeaders(['x-goog-api-key' => (string) $this->config['api_key']])
                ->post(rtrim((string) ($this->config['base_url'] ?? 'https://generativelanguage.googleapis.com/v1beta'), '/')."/models/{$model}:generateContent", $body);
        } catch (\Throwable $e) {
            // a timeout or a broken line: said without the address (it carries nothing secret, the key is in the header, but stays short)
            throw new EngineException('Gemini did not answer: '.mb_substr(class_basename($e).' '.$e->getMessage(), 0, 160));
        }
        if (! $res->ok()) {
            throw new EngineException('Gemini HTTP '.$res->status().': '.mb_substr((string) ($res->json('error.message') ?? $res->body()), 0, 240));
        }
        $meta = (array) $res->json('usageMetadata');
        AiUsage::record($kind, (string) ($res->json('modelVersion') ?: $model),
            ['input_tokens' => (int) ($meta['promptTokenCount'] ?? 0), 'output_tokens' => (int) ($meta['candidatesTokenCount'] ?? 0) + (int) ($meta['thoughtsTokenCount'] ?? 0)],
            (int) round((microtime(true) - $started) * 1000), $context);
        if ($reason = $res->json('promptFeedback.blockReason')) {
            throw new EngineException('Gemini declined the request: '.$reason);
        }

        return (array) $res->json();
    }

    /**
     * A picture as a part of the request: as it is when it is small enough, else scaled down to `$max` px as a JPEG.
     *
     * @return array{inlineData: array{mimeType: string, data: string}}
     */
    public static function picture(string $path, int $max): array
    {
        [$mime, $bytes] = self::scaled($path, $max);

        return ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($bytes)]];
    }

    /**
     * @return array{0: string, 1: string} the mime type and the bytes
     *
     * @throws EngineException
     */
    public static function scaled(string $path, int $max): array
    {
        $bytes = is_file($path) ? (string) file_get_contents($path) : '';
        $info = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if ($info === false) {
            throw new EngineException('Picture not readable: '.basename($path));
        }
        $mime = (string) $info['mime'];
        if (max($info[0], $info[1]) <= $max && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && strlen($bytes) <= 6 * 1024 * 1024) {
            return [$mime, $bytes];
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            throw new EngineException('Picture not readable: '.basename($path));
        }
        $k = min(1.0, $max / max($info[0], $info[1]));
        $w = max(1, (int) round($info[0] * $k));
        $h = max(1, (int) round($info[1] * $k));
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start();
        imagejpeg($dst, null, 90);
        $out = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return ['image/jpeg', $out];
    }
}
