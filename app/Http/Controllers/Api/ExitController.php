<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExitAnswer;
use App\Models\FarmOrder;
use App\Support\Locales;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * POST /api/exit — the answer of a visitor who was asked why they leave (resources/js/calc/exit_survey.ts,
 * resources/views/partials/exit_survey.blade.php; Roman, 29 Nov 2026). One click sends the reason; words written
 * afterwards come with the `ref` of that answer and are added to it (within the hour). The staff's
 * answers are not kept (Track::staff). In the admin: /admin/farm/exits and the stream (`exit_answer`).
 */
class ExitController extends Controller
{
    public const TYPE = 'exit_answer';

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'in:'.implode(',', array_keys(ExitAnswer::REASONS))],
            'page' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,23}$/'],
            'step' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_-]{0,23}$/'],
            'trigger' => ['nullable', 'in:'.implode(',', ExitAnswer::TRIGGERS)],
            'ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'text' => ['nullable', 'string', 'max:1000'],
            'order' => ['nullable', 'string', 'max:64'],
            'ref' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{24}$/'],
        ]);
        if (Track::staff($request)) {
            return response()->json(['ref' => null]);
        }
        $session = $request->attributes->get('anon_session')?->id;
        $text = trim((string) ($data['text'] ?? ''));

        // the words that follow the click: the same answer (its ref is known to that page only), within the hour
        $answer = isset($data['ref']) ? ExitAnswer::where('ref', $data['ref'])->where('created_at', '>=', now()->subHour())->first() : null;
        if ($answer) {
            $answer->update(['reason' => $data['reason'], 'text' => $text !== '' ? $text : $answer->text]);

            return response()->json(['ref' => $answer->ref]);
        }

        $order = isset($data['order']) ? FarmOrder::where('token', $data['order'])->value('id') : null;
        // the order page's question (partials/order_question) is answered once per order: a second answer (another tab, another
        // device) is not kept, the first one's ref comes back
        $question = ($data['trigger'] ?? null) === ExitAnswer::TRIGGER_QUESTION;
        if ($question && $order && ($first = ExitAnswer::where('farm_order_id', $order)->where('trigger', ExitAnswer::TRIGGER_QUESTION)->first())) {
            return response()->json(['ref' => $first->ref]);
        }
        // "closed without an answer" only exists for that question
        if ($data['reason'] === ExitAnswer::CLOSED && ! $question) {
            return response()->json(['message' => 'closed is an answer of the order question only'], 422);
        }
        $answer = ExitAnswer::create([
            'ref' => Str::random(24),
            'anonymous_session_id' => $session,
            'user_id' => $request->user()?->id,
            'farm_order_id' => $order,
            'page' => $data['page'],
            'step' => $data['step'] ?? null,
            'trigger' => $data['trigger'] ?? null,
            'ms' => $data['ms'] ?? null,
            'reason' => $data['reason'],
            'text' => $text !== '' ? $text : null,
            'locale' => Locales::current(),
        ]);
        // a question closed without an answer says nothing about why: no line in the admin's stream
        if ($data['reason'] !== ExitAnswer::CLOSED) {
            Track::event(self::TYPE, $answer, array_filter(['tool' => $data['page'], 'step' => $data['step'] ?? null, 'code' => $data['reason'], 'order' => $order]));
        }

        return response()->json(['ref' => $answer->ref]);
    }
}
