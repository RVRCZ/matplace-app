<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Demands\DemandOffers;
use App\Http\Controllers\Controller;
use App\Models\Demand;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * /admin/demands (docs/AY.md): demands seen in groups and the offers made of them, as a dry run. The list (those
 * waiting for a verdict first), the field to paste a post in by hand, the detail with the offer, the five verdicts
 * and "again" after a tool or a prompt was changed. Nothing here sends anything to the person who asked.
 */
class DemandController extends Controller
{
    private const SHOWS = ['todo', 'rated', 'skipped', 'all'];

    public function index(Request $request): View
    {
        $show = in_array($request->query('show'), self::SHOWS, true) ? $request->query('show') : 'todo';
        $verdict = array_key_exists((string) $request->query('verdict'), Demand::VERDICTS) ? (string) $request->query('verdict') : null;
        $query = Demand::query()->orderByDesc('id');
        match ($show) {
            'todo' => $query->whereNull('verdict')->whereIn('status', [Demand::STATUS_NEW, Demand::STATUS_OFFERED, Demand::STATUS_FAILED]),
            'rated' => $query->whereNotNull('verdict')->when($verdict, fn ($q) => $q->where('verdict', $verdict)),
            'skipped' => $query->where('status', Demand::STATUS_SKIPPED)->whereNull('verdict'),
            default => null,
        };
        $counts = Demand::whereNotNull('verdict')->selectRaw('verdict, count(*) as n')->groupBy('verdict')->pluck('n', 'verdict');

        return view('admin.demands.index', [
            'demands' => $query->paginate(50)->withQueryString(),
            'show' => $show,
            'verdict' => $verdict,
            'counts' => $counts,
            'rated' => (int) $counts->sum(),
            'todo' => Demand::whereNull('verdict')->whereIn('status', [Demand::STATUS_NEW, Demand::STATUS_OFFERED, Demand::STATUS_FAILED])->count(),
            'skipped' => Demand::where('status', Demand::STATUS_SKIPPED)->whereNull('verdict')->count(),
            // which tools the rated offers went to and how they fared: where the tools need work
            'byTool' => Demand::whereNotNull('verdict')->selectRaw('coalesce(tool_key, \'\') as tool, verdict, count(*) as n')->groupBy('tool', 'verdict')->get()
                ->groupBy('tool')->map(fn ($rows) => $rows->pluck('n', 'verdict')->all())->sortByDesc(fn ($v) => array_sum($v))->all(),
        ]);
    }

    /** POST /admin/demands: a post pasted in by hand; the offer is made at once (three calls of the assistant) and shown. */
    public function store(Request $request, DemandOffers $offers): RedirectResponse
    {
        $data = $request->validate([
            'raw' => ['required', 'string', 'max:'.DemandOffers::RAW_MAX],
            'group_name' => ['nullable', 'string', 'max:190'],
            'author' => ['nullable', 'string', 'max:160'],
            'source_url' => ['nullable', 'url:https', 'max:2000'],
            'photo' => ['nullable', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:8192'],
        ]);
        $demand = Demand::create([
            'source' => Demand::SOURCE_MANUAL, 'raw' => trim($data['raw']), 'group_name' => $data['group_name'] ?? null, 'author' => $data['author'] ?? null,
            'source_url' => $data['source_url'] ?? null, 'status' => Demand::STATUS_NEW, 'received_at' => now(),
        ]);
        if ($photo = $request->file('photo')) {
            $ext = ['image/png' => 'png', 'image/webp' => 'webp'][$photo->getMimeType()] ?? 'jpg';
            $demand->forceFill(['photo_path' => $photo->storeAs(Demand::DIR.'/'.$demand->id, 'photo.'.$ext, DemandOffers::DISK)])->save();
        }
        $offers->make($demand);

        return redirect()->route('admin.demands.show', $demand);
    }

    public function show(Demand $demand): View
    {
        return view('admin.demands.show', ['demand' => $demand->load(['intake', 'ratedBy'])]);
    }

    /** POST /admin/demands/{demand}/rate {verdict, note}: what the operator thinks of the offer; an empty verdict takes it back. */
    public function rate(Request $request, Demand $demand): RedirectResponse
    {
        $data = $request->validate([
            'verdict' => ['nullable', Rule::in(array_keys(Demand::VERDICTS))],
            'verdict_note' => ['nullable', 'string', 'max:500'],
        ]);
        $verdict = $data['verdict'] ?? null;
        $demand->forceFill([
            'verdict' => $verdict, 'verdict_note' => $verdict ? ($data['verdict_note'] ?? null) : null,
            'rated_by' => $verdict ? $request->user()->id : null, 'rated_at' => $verdict ? now() : null,
        ])->save();

        return redirect()->route('admin.demands.show', $demand)->with('status', __('farm.admin.saved'));
    }

    /** POST /admin/demands/{demand}/again: the offer made anew (after a tool or a prompt changed); the old one goes to the history. */
    public function again(Demand $demand, DemandOffers $offers): RedirectResponse
    {
        $offers->again($demand);

        return redirect()->route('admin.demands.show', $demand);
    }

    public function photo(Demand $demand): BinaryFileResponse
    {
        abort_unless($demand->photo_path !== null, 404);
        $path = Storage::disk(DemandOffers::DISK)->path($demand->photo_path);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['X-Robots-Tag' => 'noindex, nofollow'])->setPrivate()->setMaxAge(0);
    }
}
