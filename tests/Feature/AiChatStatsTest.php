<?php

namespace Tests\Feature;

use App\Domain\Stats\Funnel;
use App\Domain\Stats\Humans;
use App\Domain\Stats\Overview;
use App\Domain\Stats\WeeklyReport;
use App\Models\AnonymousSession;
use App\Models\Event;
use App\Models\User;
use App\Support\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What the AI chats bring: their visits have a source of their own and a table in /admin/stats (docs/O.md). */
class AiChatStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Humans::forget();
    }

    private function did(string $source, array $types, array $visit = [], int $daysAgo = 1): AnonymousSession
    {
        $session = AnonymousSession::create(['token' => bin2hex(random_bytes(16)), 'user_agent' => 'Mozilla/5.0']);
        foreach (['visit' => $visit + ['path' => '/', 'js' => true]] + $types as $type => $meta) {
            Event::create(['session_id' => $session->id, 'type' => $type, 'source' => $source, 'locale' => 'cs', 'meta' => $meta ?: null])
                ->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        }

        return $session;
    }

    public function test_every_chat_is_told_by_its_mark_or_by_its_address_and_the_searches_stay_searches(): void
    {
        foreach ([
            ['chatgpt.com', '', 'chatgpt'], ['', 'https://chatgpt.com/', 'chatgpt'], ['', 'https://chat.openai.com/c/1', 'chatgpt'],
            ['', 'https://claude.ai/', 'claude'], ['', 'https://gemini.google.com/app', 'gemini'], ['', 'https://www.perplexity.ai/', 'perplexity'], ['perplexity', '', 'perplexity'],
            ['', 'https://copilot.microsoft.com/', 'copilot'], ['', 'https://grok.com/', 'ai_other'], ['', 'https://chat.mistral.ai/', 'ai_other'],
            ['', 'https://www.google.com/', 'google'], ['', 'https://www.bing.com/', 'bing'], ['google', '', 'google'], ['', 'https://example.com/claude.html', 'other'], ['', '', 'direct'],
        ] as [$utm, $referer, $source]) {
            $this->assertSame($source, Track::classify($utm, $referer, 'matplace.com'), $utm.$referer);
        }
        foreach (array_keys(Track::CHATS) as $chat) {
            $this->assertContains($chat, Funnel::SOURCES);
            $this->assertArrayHasKey($chat, WeeklyReport::SOURCES);
            $this->assertLessThanOrEqual(20, strlen($chat), 'events.source holds 20 characters');
        }
    }

    public function test_the_table_counts_the_people_of_each_chat_their_steps_and_the_readers_of_the_page(): void
    {
        $this->did('chatgpt', ['upload' => [], 'calculation' => [], 'order_created' => [], 'order_paid' => []], ['path' => '/tools/sign']);
        $this->did('chatgpt', ['upload' => []], ['path' => '/tools/sign']);
        $this->did('chatgpt', [], [], 10);
        $this->did('chatgpt', ['upload' => []], ['staff' => true]);
        $this->did('claude', ['page' => ['path' => '/print-ai-model']], ['path' => '/print-ai-model']);
        $this->did('direct', ['page' => ['path' => '/print-ai-model'], 'upload' => []]);
        $this->did('google', ['upload' => []]);

        $chats = app(Overview::class)->compute(7)['chats'];
        $this->assertSame(['chatgpt', 'claude'], array_keys($chats['rows']));
        $this->assertSame(['people' => 2, 'before' => 1, 'steps' => ['upload' => 2, 'calculation' => 1, 'order_created' => 1, 'order_paid' => 1]], $chats['rows']['chatgpt']);
        $this->assertSame(1, $chats['rows']['claude']['people']);
        $this->assertSame(['people' => 2, 'before' => 0, 'steps' => ['upload' => 1, 'calculation' => 0, 'order_created' => 0, 'order_paid' => 0]], $chats['page']);
        $this->assertSame(['/tools/sign' => 2, '/print-ai-model' => 1], $chats['landing']);

        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get('/admin/stats')->assertOk()
            ->assertSee('id="stats-chats"', false)->assertSee('data-chat="chatgpt"', false)->assertSee('/tools/sign (2)')->assertSee('<option value="chatgpt"', false);
        $report = app(WeeklyReport::class)->build(7, now()->addDay());
        $lines = collect($report['sections'])->firstWhere('title', 'Z AI chatů (ChatGPT, Claude…)')['lines'];
        $this->assertSame('ChatGPT: 2 (minule 1, +100 %), z toho nahráli model 2, spočítali cenu 1, založili zakázku 1, zaplatili 1', $lines[0]);
    }

    public function test_the_visits_written_as_other_get_their_chat_and_nothing_else_moves(): void
    {
        $make = fn (string $source, ?array $utm) => Event::create(['type' => 'visit', 'source' => $source, 'locale' => 'cs', 'utm' => $utm])->id;
        $ids = [$make('other', ['utm_source' => 'chatgpt.com']), $make('designer', ['utm_source' => 'chatgpt.com']), $make('other', ['utm_source' => 'newsletter']), $make('other', null)];
        (require database_path('migrations/2026_12_26_200000_events_source_of_ai_chats.php'))->up();
        $this->assertSame(['chatgpt', 'designer', 'other', 'other'], array_map(fn (int $id) => Event::find($id)->source, $ids));
    }
}
