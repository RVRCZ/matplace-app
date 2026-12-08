<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\StepController;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\ExitAnswer;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * /admin/farm/exits: why visitors leave (Roman, 29 Nov 2026) – the answers to the question shown to a visitor about to
 * leave a tool's page or an unpaid order (ExitController, exit_survey.ts): how many were asked, how many answered, the
 * reasons by their count on the tools and on the order, and the answers themselves with the visitors' own words.
 */
class ExitAnswersController extends Controller
{
    public const WINDOWS = ['24h' => 1, '7d' => 7, '30d' => 30, '90d' => 90];

    public function __invoke(Request $request): View
    {
        $window = array_key_exists((string) $request->query('window'), self::WINDOWS) ? (string) $request->query('window') : '30d';
        $since = now()->subDays(self::WINDOWS[$window]);

        // a question of the order page closed without an answer is no reason: counted apart, not listed (ExitAnswer::CLOSED)
        $answers = ExitAnswer::with(['order:id,number,token', 'user:id,email'])->where('created_at', '>=', $since)->where('reason', '!=', ExitAnswer::CLOSED)->orderByDesc('id')->limit(500)->get();
        $question = ExitAnswer::where('created_at', '>=', $since)->where('trigger', ExitAnswer::TRIGGER_QUESTION);
        $steps = fn (string $step) => Event::where('type', StepController::TYPE)->where('created_at', '>=', $since)
            ->whereNull('meta->staff')->whereNull('meta->bot')->where('meta->step', $step)->count();

        $tally = ['tool' => [], 'order' => []];
        foreach ($answers as $a) {
            $where = $a->page === 'order' ? 'order' : 'tool';
            $tally[$where][$a->reason] = ($tally[$where][$a->reason] ?? 0) + 1;
        }
        arsort($tally['tool']);
        arsort($tally['order']);

        return view('admin.farm.exits', [
            'answers' => $answers,
            'tally' => $tally,
            'asked' => $steps('exit_seen'),
            'skipped' => $steps('exit_skip'),
            // "Proč zatím neobjednáváte?" under the price of an order (8 Dec 2026): shown, answered, closed without an answer
            'oq' => ['shown' => $steps('oq_seen'), 'answered' => (clone $question)->where('reason', '!=', ExitAnswer::CLOSED)->count(), 'closed' => (clone $question)->where('reason', ExitAnswer::CLOSED)->count()],
            'window' => $window,
        ]);
    }
}
