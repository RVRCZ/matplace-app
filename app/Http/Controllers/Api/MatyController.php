<?php

namespace App\Http\Controllers\Api;

use App\Domain\Intake\IntakeService;
use App\Domain\Maty\Maty;
use App\Domain\Maty\MatyOrder;
use App\Domain\Maty\MatyState;
use App\Domain\Maty\MatyTalks;
use App\Http\Controllers\Controller;
use App\Models\Intake;
use App\Models\MatyTalk;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Maty's side of the page's script (resources/js/site/maty.ts, docs/AN.md §30):
 *
 *   POST /api/maty/message   one message of the visitor with the state of the page → her sentence and at most two buttons
 *   POST /api/maty/event     what the visitor did with her: the bubble shown, the panel opened, a button pressed, a step of the guide
 *   POST /api/maty/question  "leave a question for Matplace": an e-mail and the words, kept where the home page's requests are
 *
 * All of them answer 404 while Maty is off (config features.maty; an admin who opened a page with ?maty=1 is let through).
 */
class MatyController extends Controller
{
    /** What the page may report: the bubble shown, the panel opened, a button of hers pressed, a fixed bubble of the guide written. */
    public const EVENTS = ['seen', 'open', 'action', 'guide'];

    public function message(Request $request, MatyTalks $talks): JsonResponse
    {
        abort_unless(Maty::on($request), 404);
        $page = $this->page($request);
        // a message over the limit is not cut and sent on: the visitor is told, in the page's words
        if (is_string($request->input('text')) && mb_strlen($request->input('text')) > MatyTalks::MAX_CHARS) {
            return response()->json(['talk' => null, 'say' => __('maty.too_long', ['n' => MatyTalks::MAX_CHARS]), 'actions' => [], 'fixed' => true, 'closed' => false], 422);
        }
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:'.MatyTalks::MAX_CHARS],
            'state' => ['nullable', 'array'],
            'talk' => ['nullable', 'string', 'max:32'],
            'stall' => ['nullable', 'boolean'],
            // a browser driven by a script says so (navigator.webdriver): it talks, and is not counted
            'robot' => ['nullable', 'boolean'],
        ]);

        return response()->json($talks->reply($request, (string) ($data['text'] ?? ''), (array) ($data['state'] ?? []), $page, $data['talk'] ?? null, (bool) ($data['stall'] ?? false)));
    }

    public function event(Request $request, MatyTalks $talks): Response
    {
        abort_unless(Maty::on($request), 404);
        $page = $this->page($request);
        $data = $request->validate([
            'name' => ['required', Rule::in(self::EVENTS)],
            'code' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,31}$/'],
            'talk' => ['nullable', 'string', 'max:32'],
            'version' => ['nullable', 'string', 'regex:/^[a-f0-9]{8}$/'],
        ]);
        $code = $data['code'] ?? null;
        match ($data['name']) {
            'seen' => Track::event('maty_seen', null, ['tool' => $page]),
            'open' => Track::event('maty_open', null, array_filter(['tool' => $page, 'code' => $code])),
            'guide' => Track::event('maty_guide', null, array_filter(['tool' => $page, 'step' => in_array($code, MatyState::GUIDE, true) ? $code : null])),
            'action' => Track::event('maty_action', null, array_filter(['tool' => $page, 'code' => $code])),
        };
        if ($data['name'] === 'action' && $code !== null) {
            // the transcript keeps which button was pressed; a consent with the version of the wording it was given to
            $talks->pressed($request, $data['talk'] ?? null, $code, array_filter(['version' => $data['version'] ?? null, 'via' => str_starts_with($code, 'consent') ? 'maty' : null]));
        }

        return response()->noContent();
    }

    /**
     * "Leave a question for Matplace": kept as a wish of the home page that a person takes over (Intake + IntakeRequest), so
     * the staff sees it in /admin/intake with everything else that waits for an answer, and the visitor gets the same
     * confirmation by e-mail. The e-mail is the only personal thing Maty ever keeps, and only when it is typed here.
     */
    public function question(Request $request, IntakeService $intakes, MatyTalks $talks): JsonResponse
    {
        abort_unless(Maty::on($request), 404);
        $page = $this->page($request);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'text' => ['required', 'string', 'min:3', 'max:'.MatyTalks::MAX_CHARS],
            'talk' => ['nullable', 'string', 'max:32'],
        ], ['email.required' => __('maty.question.need_email'), 'email.email' => __('maty.question.need_email'), 'text.required' => __('maty.question.need_text'), 'text.min' => __('maty.question.need_text')]);
        $talk = $talks->find($request, $data['talk'] ?? null);
        $text = trim(mb_scrub($data['text'], 'UTF-8'));
        $intake = Intake::create([
            'token' => Intake::newToken(),
            'anonymous_session_id' => $request->attributes->get('anon_session')?->id,
            'user_id' => $request->user()?->id,
            'kind' => Intake::KIND_TEXT,
            'text' => mb_substr('[Maty · '.__('tools.pet.title', [], 'cs').($page === MatyTalk::PAGE_ORDER ? ' · objednávka' : '').'] '.$text, 0, 1000),
            'locale' => app()->getLocale(),
            'route' => Intake::ROUTE_HUMAN,
            'summary' => __('maty.question.summary', [], 'cs'),
            'confidence' => 1.0,
            'model' => 'maty',
            // where it came from, for the admin: the talk it was left in and the order it is about
            'answer' => array_filter(['maty' => array_filter(['talk' => $talk?->token, 'page' => $page, 'order' => $request->attributes->get('maty_order')?->number])]),
            'status' => Intake::STATUS_NEW,
        ]);
        $made = $intakes->requestHuman($intake, ['email' => $data['email']]);
        Track::event('maty_action', null, ['tool' => $page, 'code' => 'question_sent']);
        $talks->pressed($request, $data['talk'] ?? null, 'question_sent', ['intake' => $intake->token]);

        return response()->json(['ok' => true, 'message' => __('maty.question.sent', ['email' => $made->email])]);
    }

    /** The page the script is on; the order's page names its order, which has to be this visitor's unpaid order of a pet statue. */
    private function page(Request $request): string
    {
        $page = $request->input('page');
        abort_unless(in_array($page, MatyTalk::PAGES, true), 422);
        if ($page === MatyTalk::PAGE_ORDER) {
            $order = MatyOrder::of($request, $request->input('order'));
            abort_if($order === null, 404);
            $request->attributes->set('maty_order', $order);
        }

        return $page;
    }
}
