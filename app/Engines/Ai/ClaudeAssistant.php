<?php

namespace App\Engines\Ai;

use App\Engines\Exceptions\EngineException;
use App\Support\AiUsage;
use Illuminate\Support\Facades\Http;

/**
 * Claude over the Messages API, with the answer constrained to a JSON schema. The same plain HTTP call the
 * translator and the print advisor make; model and effort come from config/ai.php (`assistant_model`).
 */
final class ClaudeAssistant implements Assistant
{
    /** @param  array{api_key?: string, assistant_model?: string, assistant_effort?: string, kind_models?: array<string, ?string>, kind_efforts?: array<string, ?string>, kind_speeds?: array<string, ?string>, kind_timeouts?: array<string, int>, timeout?: int}  $config */
    public function __construct(private readonly array $config) {}

    public function available(): bool
    {
        return (string) ($this->config['api_key'] ?? '') !== '';
    }

    public function ask(string $kind, string $system, string $user, array $schema, array $images = [], array $context = []): array
    {
        $content = [];
        foreach ($images as $image) {
            if ($block = self::image($image)) {
                $content[] = $block;
            }
        }
        $content[] = ['type' => 'text', 'text' => $user];

        return $this->send($kind, $system, [['role' => 'user', 'content' => $content]], $schema, $context)['answer'];
    }

    public function converse(string $kind, array $system, array $messages, array $schema, array $context = []): array
    {
        return $this->send($kind, $system, $messages, $schema, $context);
    }

    /**
     * The one request both ways of asking make. What the current Opus, Sonnet and Fable models need (docs/AN.md §30.4): effort is the
     * only control of thinking and is sent explicitly (Opus 5.5 would run at its own default otherwise); the answer comes through
     * `output_config.format`, never through a forced tool (a 400 on these models); no `thinking`, no `temperature`, no prefill; the
     * server-side fallback answers when a safety classifier declines; `stop_reason` is read before the content.
     *
     * @param  string|list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @return array{answer: array<string, mixed>, usage: array<string, int>, model: string, ms: int}
     */
    private function send(string $kind, string|array $system, array $messages, array $schema, array $context): array
    {
        if (! $this->available()) {
            throw new EngineException('The assistant is not configured (ANTHROPIC_API_KEY).');
        }
        // a kind may have a cheaper model of its own (classify: one category out of 82 is a small model's job)
        $model = (string) (($this->config['kind_models'][$kind] ?? null) ?: ($this->config['assistant_model'] ?? 'claude-opus-5-5'));
        // effort and the server-side fallback exist on the current Opus / Sonnet / Fable models; a Haiku set in .env gets neither
        $current = (bool) preg_match('/^claude-(opus-5|sonnet-5|fable|mythos)/', $model);
        $format = ['type' => 'json_schema', 'schema' => $schema];
        // a kind may think harder than the admin's helper does (Maty's talk: medium, her weekly digest: high)
        $effort = (string) (($this->config['kind_efforts'][$kind] ?? null) ?: ($this->config['assistant_effort'] ?? 'low'));
        // the fast mode exists on Opus 5.5 (a top-level `speed`, no beta header); asked for a kind in config/ai.php `kind_speeds`
        $fast = ($this->config['kind_speeds'][$kind] ?? null) === 'fast' && str_starts_with($model, 'claude-opus-5-5');

        $started = microtime(true);
        // a kind a visitor waits for (the home page's router, Maty) has a short limit of its own
        $res = Http::timeout((int) (($this->config['kind_timeouts'][$kind] ?? null) ?: ($this->config['timeout'] ?? 120)))
            ->withHeaders(['x-api-key' => $this->config['api_key'], 'anthropic-version' => '2023-06-01'] + ($current ? ['anthropic-beta' => 'server-side-fallback-2026-07-01'] : []))
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => $model,
                'max_tokens' => 8000,
                'output_config' => $current ? ['effort' => $effort, 'format' => $format] : ['format' => $format],
                'system' => $system,
                'messages' => $messages,
            ] + ($current ? ['fallbacks' => 'default'] : []) + ($fast ? ['speed' => 'fast'] : []));
        if (! $res->ok()) {
            throw new EngineException('Assistant API HTTP '.$res->status().': '.mb_substr($res->body(), 0, 300));
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $usage = array_map('intval', array_filter((array) $res->json('usage'), 'is_numeric'));
        $answered = (string) ($res->json('model') ?? $model);
        AiUsage::record($kind, $answered, $usage, $ms, $context);
        if ($res->json('stop_reason') === 'refusal') {
            throw new EngineException('The model declined the request.');
        }
        $answer = json_decode(collect((array) $res->json('content'))->where('type', 'text')->pluck('text')->implode(''), true);
        if (! is_array($answer)) {
            throw new EngineException('The answer of the assistant was not readable.');
        }

        return ['answer' => $answer, 'usage' => $usage, 'model' => $answered, 'ms' => $ms];
    }

    /** A picture as a content block: by address when it is on the web, as data when it is a file here. */
    private static function image(string $image): ?array
    {
        if (preg_match('#^https://#', $image)) {
            return ['type' => 'image', 'source' => ['type' => 'url', 'url' => $image]];
        }
        if (! is_file($image) || filesize($image) > 4_500_000) {
            return null;
        }
        // the kind by what the file is, not by its name: thumbnails of the old catalogue are JPEGs called .png,
        // and the API refuses a picture whose declared type does not match its bytes
        $type = @getimagesize($image)['mime'] ?? null;

        return in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
            ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode((string) file_get_contents($image))]]
            : null;
    }
}
