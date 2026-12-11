<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Farm\FarmSettings;
use App\Domain\Maty\Maty;
use App\Domain\Maty\MatyNumbers;
use App\Domain\Maty\MatyTalks;
use App\Http\Controllers\Controller;
use App\Models\MatyDigest;
use App\Models\MatyMessage;
use App\Models\MatyTalk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * /admin/farm/maty: Maty, the guide of the pet figurine, for the staff (docs/AN.md §30.5): how often she was shown and
 * opened, the talks and how far their visitors got, the second looks at refused photos, what she cost by day and by talk,
 * the weekly digests, the list of the talks and one talk with everything said, pressed and noted. The day's limit of her
 * spending is changed here.
 */
class MatyAdminController extends Controller
{
    public const WINDOWS = ['24h' => 1, '7d' => 7, '30d' => 30, '90d' => 90];

    public function index(Request $request, MatyNumbers $numbers, MatyTalks $talks, FarmSettings $settings): View
    {
        $window = array_key_exists((string) $request->query('window'), self::WINDOWS) ? (string) $request->query('window') : '7d';
        $since = now()->subDays(self::WINDOWS[$window]);
        $staff = $request->boolean('staff');

        $list = MatyTalk::with(['order:id,number,token', 'user:id,email'])->where('created_at', '>=', $since)->when(! $staff, fn ($q) => $q->where('staff', false))
            ->orderByDesc('id')->paginate(50)->withQueryString();
        // what each listed talk told us (the signals of its answers) and how it began, so the list says which one to open
        $ids = collect($list->items())->pluck('id');
        $signals = MatyMessage::whereIn('maty_talk_id', $ids)->whereNotNull('signal_kind')->where('signal_kind', '!=', 'none')->get(['maty_talk_id', 'signal_kind'])
            ->groupBy('maty_talk_id')->map(fn ($rows) => $rows->pluck('signal_kind')->unique()->values()->all());
        $first = MatyMessage::whereIn('maty_talk_id', $ids)->where('role', MatyMessage::ROLE_USER)->orderBy('id')->get(['maty_talk_id', 'text'])->unique('maty_talk_id')->pluck('text', 'maty_talk_id');

        return view('admin.farm.maty', [
            'window' => $window,
            'staff' => $staff,
            'n' => $numbers->compute($since),
            'talks' => $list,
            'signalsOf' => $signals,
            'firstOf' => $first,
            'digests' => MatyDigest::orderByDesc('id')->limit(8)->get(),
            'on' => (bool) config('features.maty'),
            'recheckOn' => (bool) config('features.photo_recheck'),
            'budget' => (float) $settings->get('maty_daily_usd'),
            'spentToday' => $talks->spentToday(),
            'models' => ['maty' => config('ai.anthropic.kind_models.'.Maty::KIND), 'photo' => config('ai.anthropic.kind_models.'.Maty::KIND_PHOTO), 'digest' => config('ai.anthropic.kind_models.'.Maty::KIND_DIGEST)],
        ]);
    }

    public function show(MatyTalk $talk): View
    {
        return view('admin.farm.maty_talk', ['talk' => $talk->load(['order:id,number,token', 'user:id,email']), 'lines' => $talk->lines()->orderBy('id')->get()]);
    }

    /** The most her talks and second looks may cost a day, in USD; past it only the fixed texts answer until midnight. */
    public function budget(Request $request, FarmSettings $settings): RedirectResponse
    {
        $data = $request->validate(['maty_daily_usd' => ['required', 'numeric', 'min:0', 'max:500']]);
        $settings->set('maty_daily_usd', round((float) $data['maty_daily_usd'], 2));

        return back()->with('status', 'Denní strop Maty uložen.');
    }
}
