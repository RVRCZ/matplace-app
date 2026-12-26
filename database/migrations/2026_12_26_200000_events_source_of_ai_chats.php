<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Visits from the AI chats have a source of their own since 26 Dec 2026 (App\Support\Track::CHATS). ChatGPT has marked
 * its links with utm_source=chatgpt.com all along, so what was written down as "other" can be named afterwards.
 */
return new class extends Migration
{
    private const MARKS = ['chatgpt' => 'chatgpt', 'claude' => 'claude', 'gemini' => 'gemini', 'perplexity' => 'perplexity', 'copilot' => 'copilot'];

    public function up(): void
    {
        foreach (self::MARKS as $source => $mark) {
            // found first and changed by their ids: an update that looks for its rows itself would lock the whole table,
            // and every page writes its visit there
            $ids = DB::table('events')->where('source', 'other')->whereNotNull('utm')->where('utm->utm_source', 'like', "%{$mark}%")->pluck('id');
            foreach ($ids->chunk(500) as $chunk) {
                DB::table('events')->whereIn('id', $chunk->values()->all())->update(['source' => $source]);
            }
        }
    }

    public function down(): void
    {
        DB::table('events')->whereIn('source', array_keys(self::MARKS))->update(['source' => 'other']);
    }
};
