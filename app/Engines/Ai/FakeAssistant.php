<?php

namespace App\Engines\Ai;

use App\Engines\Exceptions\EngineException;
use App\Support\AiUsage;

/**
 * Tests and local work without an API key. A test says what each kind of question is answered with; without that,
 * the answer is the simplest value of every field of the schema, so the caller's code path is still walked.
 */
final class FakeAssistant implements Assistant
{
    /** @var array<string, array<string, mixed>|\Closure> kind → the answer, or a closure (system, user, images) → answer */
    public static array $answers = [];

    /** @var list<array{kind: string, system: string, user: string, images: list<string>, context: array}> */
    public static array $calls = [];

    /** Set to a text: the next call fails with it. */
    public static ?string $fail = null;

    /** @var list<array{kind: string, system: list<array<string, mixed>>, messages: list<array<string, mixed>>, context: array}> the talks asked (converse) */
    public static array $talks = [];

    /** @var array<string, true> the cached parts of the system a talk was asked with before: the second call "reads" them from the cache */
    private static array $cached = [];

    public static function reset(): void
    {
        self::$answers = [];
        self::$calls = [];
        self::$fail = null;
        self::$talks = [];
        self::$cached = [];
    }

    public function available(): bool
    {
        return true;
    }

    public function ask(string $kind, string $system, string $user, array $schema, array $images = [], array $context = []): array
    {
        self::$calls[] = compact('kind', 'system', 'user', 'images', 'context');
        if (self::$fail !== null) {
            throw new EngineException(self::$fail);
        }
        AiUsage::record($kind, 'fake', ['input_tokens' => (int) ceil(mb_strlen($system.$user) / 4), 'output_tokens' => 50], 1, $context);
        $answer = self::$answers[$kind] ?? null;
        if ($answer instanceof \Closure) {
            return (array) $answer($system, $user, $images);
        }

        return is_array($answer) ? $answer : self::blank($schema);
    }

    /**
     * A talk: the answer is the kind's array, or a closure (system blocks, messages) → answer. The usage is made up the way the API
     * counts it, so the caller's bookkeeping is walked: the blocks marked `cache_control` are written to the cache by the first call
     * and read from it by every later one with the same text.
     */
    public function converse(string $kind, array $system, array $messages, array $schema, array $context = []): array
    {
        self::$talks[] = compact('kind', 'system', 'messages', 'context');
        if (self::$fail !== null) {
            throw new EngineException(self::$fail);
        }
        $tokens = fn (string $text): int => (int) ceil(mb_strlen($text) / 4);
        $stable = '';
        $rest = '';
        $marked = false;
        foreach (array_reverse($system) as $block) {
            $marked = $marked || isset($block['cache_control']);   // a breakpoint caches its block and everything before it
            $marked ? $stable = (string) ($block['text'] ?? '').$stable : $rest = (string) ($block['text'] ?? '').$rest;
        }
        $key = sha1($kind.'|'.$stable);
        $hit = $stable !== '' && isset(self::$cached[$key]);
        if ($stable !== '') {
            self::$cached[$key] = true;
        }
        $usage = [
            'input_tokens' => $tokens($rest.json_encode($messages)),
            'cache_read_input_tokens' => $hit ? $tokens($stable) : 0,
            'cache_creation_input_tokens' => $hit ? 0 : $tokens($stable),
            'output_tokens' => 50,
        ];
        AiUsage::record($kind, 'fake', $usage, 1, $context);
        $answer = self::$answers[$kind] ?? null;
        if ($answer instanceof \Closure) {
            $answer = (array) $answer($system, $messages);
        }

        return ['answer' => is_array($answer) ? $answer : self::blank($schema), 'usage' => $usage, 'model' => 'fake', 'ms' => 1];
    }

    /** The emptiest value that fits a schema. */
    private static function blank(array $schema): mixed
    {
        return match ($schema['type'] ?? 'object') {
            'object' => array_map(fn (array $p) => self::blank($p), (array) ($schema['properties'] ?? [])),
            'array' => [],
            'number', 'integer' => 0,
            'boolean' => false,
            default => (string) (($schema['enum'][0] ?? '') ?: 'fake'),
        };
    }
}
