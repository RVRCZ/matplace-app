<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Generation\GenerationService;
use App\Domain\Intake\IntakeDesign;
use App\Domain\Intake\IntakeHintCheck;
use App\Domain\Intake\IntakeHints;
use App\Domain\Intake\IntakeService;
use App\Engines\Contracts\ModelGenerator;
use App\Http\Controllers\Controller;
use App\Mail\PlainMessage;
use App\Models\Intake;
use App\Models\IntakeRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * /admin/intake (TODO #78, docs/AN.md §22 E): what the home page's router took in, newest first; the requests a person
 * has to answer on top. The detail shows the photo, the words, the assistant's decision and its cost, and takes the
 * reply: one mail to the customer, written here.
 */
class IntakeController extends Controller
{
    public function index(Request $request): View
    {
        $filter = in_array($request->query('show'), ['requests', 'all'], true) ? $request->query('show') : 'requests';
        // what the rules against advertising held stays out of both lists until "show spam too" is on (docs/AN.md §23.2)
        $spam = $request->boolean('spam');
        $query = Intake::query()->with(['request', 'modelFile'])->orderByDesc('id');
        if ($filter === 'requests') {
            $query->whereHas('request');
        }
        if (! $spam) {
            $query->where('status', '!=', Intake::STATUS_SPAM);
        }

        return view('admin.intake.index', [
            'intakes' => $query->paginate(50)->withQueryString(),
            'filter' => $filter,
            'spam' => $spam,
            'held' => Intake::where('status', Intake::STATUS_SPAM)->count(),
            'open' => IntakeRequest::where('status', IntakeRequest::STATUS_NEW)->whereHas('intake', fn ($q) => $q->where('status', '!=', Intake::STATUS_SPAM))->count(),
        ]);
    }

    /** POST /admin/intake/{token}/spam {spam: 1|0}: held as advertising by hand, or given back (then decided by the model after all). */
    public function spam(Request $request, Intake $intake, IntakeService $service): RedirectResponse
    {
        $service->markSpam($intake, $request->boolean('spam'));

        return redirect()->route('admin.intake.show', $intake)->with('status', __('farm.admin.saved'));
    }

    /** GET /admin/intake/hints: the calendar of the examples under the first screen's field (docs/AN.md §23.3). */
    public function hints(): View
    {
        return view('admin.intake.hints', [
            'events' => IntakeHints::table(),
            // the rule of docs/AN.md §25 on the texts as they stand (the admin's own included): the examples whose page would not match their sentence
            'unmatched' => collect(IntakeHintCheck::all())->filter(fn (array $h) => $h['lost'] !== [])->groupBy(fn (array $h) => explode('.', $h['code'])[0])->all(),
            'now' => ['cs' => IntakeHints::chips('cs'), 'en' => IntakeHints::chips('en'), 'es' => IntakeHints::chips('es')],
        ]);
    }

    /** POST /admin/intake/hints: per event on/off, the dates (D.M.), the examples per language (lines "label | wish"); empty = as the code says. */
    public function saveHints(Request $request): RedirectResponse
    {
        $keep = [];
        foreach (array_keys(IntakeHints::events()) as $key) {
            $in = (array) $request->input('events.'.$key, []);
            [$one, $error] = IntakeHints::parse($key, ['off' => empty($in['on']), 'from' => $in['from'] ?? '', 'to' => $in['to'] ?? '', 'texts' => (array) ($in['texts'] ?? [])]);
            if ($error !== null) {
                return back()->withInput()->withErrors(['events' => (IntakeHints::events()[$key]['name'] ?? $key).': '.$error]);
            }
            if ($one) {
                $keep[$key] = $one;
            }
        }
        IntakeHints::save($keep);

        return redirect()->route('admin.intake.hints')->with('status', __('farm.admin.saved'));
    }

    /** GET /admin/intake/design: the free design of the home page: the switch, the counts, the confidence a tool opens from (docs/AN.md §24.4). */
    public function design(GenerationService $generations, ModelGenerator $generator): View
    {
        // what one run costs by the price list of config/ai.php (the generator's own estimate in credits is not money)
        $cost = null;
        foreach ((array) config('ai.prices.models') as $prefix => $price) {
            if (str_starts_with($generator->name(), (string) $prefix) && isset($price['call'])) {
                $cost = (float) $price['call'] * (float) config('ai.prices.usd_czk', 23);
                break;
            }
        }

        return view('admin.intake.design', [
            'settings' => IntakeDesign::settings(),
            'generator' => $generator->name(),
            'ready' => $generations->enabled(),
            'today' => IntakeDesign::startedToday(),
            'scadReady' => app(\App\Engines\Scad\ScadRenderer::class)->available(),
            'costCzk' => $cost,
        ]);
    }

    public function saveDesign(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'param_enabled' => ['nullable', 'boolean'],
            'free_guest' => ['required', 'integer', 'min:0', 'max:1000'],
            'free_user' => ['required', 'integer', 'min:0', 'max:1000'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'per_day' => ['required', 'integer', 'min:0', 'max:5000'],
            'direct_confidence' => ['required', 'numeric', 'min:0', 'max:1'],
        ]);
        IntakeDesign::save(['enabled' => $request->boolean('enabled'), 'param_enabled' => $request->boolean('param_enabled')] + $data);

        return redirect()->route('admin.intake.design')->with('status', __('farm.admin.saved'));
    }

    public function show(Intake $intake): View
    {
        return view('admin.intake.show', ['intake' => $intake->load(['request.repliedBy', 'modelFile', 'user'])]);
    }

    /** The picture of an intake, for the admin's eyes (the public address needs the token only; this one the role). */
    public function photo(Intake $intake): BinaryFileResponse
    {
        abort_unless($intake->hasPhoto(), 404);
        $path = Storage::disk(IntakeService::DISK)->path((string) $intake->picturePath());
        abort_unless(is_file($path), 404);

        return response()->file($path, ['X-Robots-Tag' => 'noindex, nofollow'])->setPrivate()->setMaxAge(0);
    }

    /** The operator's answer: one plain mail to the customer in their language, the request marked as answered. */
    public function reply(Request $request, Intake $intake): RedirectResponse
    {
        $made = $intake->request;
        abort_unless($made, 404);
        $data = $request->validate(['subject' => ['required', 'string', 'max:150'], 'text' => ['required', 'string', 'max:5000']]);
        Mail::to($made->email)->locale($made->locale)->queue(new PlainMessage($data['subject'], $data['text']));
        $made->forceFill(['reply' => $data['text'], 'replied_at' => now(), 'replied_by' => $request->user()->id, 'status' => IntakeRequest::STATUS_ANSWERED])->save();

        return redirect()->route('admin.intake.show', $intake)->with('status', __('farm.admin.saved'));
    }

    /** Closed by hand (done, no answer needed) or opened again. */
    public function status(Request $request, Intake $intake): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', [IntakeRequest::STATUS_NEW, IntakeRequest::STATUS_ANSWERED, IntakeRequest::STATUS_CLOSED])]]);
        if ($made = $intake->request) {
            $made->forceFill(['status' => $data['status']])->save();
        }
        $intake->forceFill(['status' => $data['status'] === IntakeRequest::STATUS_CLOSED ? Intake::STATUS_CLOSED : Intake::STATUS_HUMAN])->save();

        return redirect()->route('admin.intake.show', $intake)->with('status', __('farm.admin.saved'));
    }
}
