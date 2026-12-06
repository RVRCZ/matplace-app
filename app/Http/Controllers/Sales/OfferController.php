<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\SalesOffers;
use App\Domain\Sales\SalesPrices;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapDataUnavailable;
use App\Domain\Tools\MapVillage;
use App\Http\Controllers\Controller;
use App\Models\SalesOffer;
use App\Support\CuzkCredit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * /nabidky: a field salesperson's offers of municipality models (docs/W.md section 17), on a phone or a tablet on the spot. One page
 * makes an offer (the place from the ČÚZK search, the cut-out, the preview and the 3D model of the map tool, the price at once, the
 * recipient, "Odeslat nabídku"); the list keeps the state in one tap, a note and the next step's day. A salesperson sees only their own
 * offers; an admin sees everybody's (the overview with totals is /admin/sales).
 */
class OfferController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $status = in_array($request->query('stav'), SalesOffer::STATUSES, true) ? (string) $request->query('stav') : null;
        $offers = SalesOffer::where('user_id', $user->id)->when($status, fn ($q) => $q->where('status', $status))
            ->orderByRaw('case when next_step_on is null then 1 else 0 end')->orderBy('next_step_on')->latest('id')->paginate(50)->withQueryString();

        return view('sales.index', ['offers' => $offers, 'status' => $status,
            'counts' => SalesOffer::where('user_id', $user->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all()]);
    }

    public function create(SalesPrices $prices): View
    {
        return $this->form(null, $prices);
    }

    public function show(Request $request, SalesOffer $offer, SalesPrices $prices): View
    {
        $this->authorizeOffer($request, $offer);

        return $this->form($offer, $prices);
    }

    private function form(?SalesOffer $offer, SalesPrices $prices): View
    {
        $model = $offer?->modelFile;

        return view('sales.form', [
            'offer' => $offer, 'list' => $prices->list(), 'sides' => MapBuilder::SIDES['place'], 'ownSide' => MapBuilder::OWN_SIDE, 'tileSides' => MapVillage::SIDES, 'plates' => SalesPrices::PLATES,
            'design' => MapBuilder::DESIGN, 'credit' => CuzkCredit::line(),
            'state' => $offer ? ['id' => $offer->id, 'sent' => (bool) $offer->sent_at, 'params' => $offer->params, 'place' => ['name' => $offer->place_name, 'lat' => $offer->lat, 'lon' => $offer->lon],
                'model' => $model?->uuid, 'frame' => $offer->frame, 'label' => $offer->label] : null,
        ]);
    }

    /** "Uložit rozpracované" or "Odeslat nabídku" of a new offer. */
    public function store(Request $request, SalesOffers $offers): RedirectResponse
    {
        return $this->keep($request, $offers, null);
    }

    public function update(Request $request, SalesOffer $offer, SalesOffers $offers): RedirectResponse
    {
        $this->authorizeOffer($request, $offer);

        return $this->keep($request, $offers, $offer);
    }

    private function keep(Request $request, SalesOffers $offers, ?SalesOffer $offer): RedirectResponse
    {
        $sending = $request->input('action') === 'send';
        $data = $request->validate([
            'municipality' => ['required', 'string', 'max:160'], 'contact_name' => ['nullable', 'string', 'max:160'], 'contact_role' => ['nullable', 'string', 'max:160'],
            'email' => [$sending ? 'required' : 'nullable', 'email', 'max:190'], 'phone' => ['nullable', 'string', 'max:60'],
            'message' => ['nullable', 'string', 'max:2000'], 'note' => ['nullable', 'string', 'max:4000'], 'next_step_on' => ['nullable', 'date'],
            'frame' => ['nullable', 'boolean'], 'label' => ['nullable', 'boolean'], 'model' => ['nullable', 'string', 'max:36'],
            'place_name' => [$offer?->sent_at ? 'nullable' : 'required', 'string', 'max:160'], 'params' => [$offer?->sent_at ? 'nullable' : 'required', 'string', 'max:20000'],
            'action' => ['nullable', 'in:save,send'],
        ], ['place_name.required' => __('sales.error.no_place'), 'params.required' => __('sales.error.no_place')]);
        if (! $offer?->sent_at) {
            $params = json_decode((string) $data['params'], true);
            $v = Validator::make(['params' => is_array($params) ? $params : null], MapBuilder::rules());
            if ($v->fails()) {
                throw ValidationException::withMessages(['params' => __('sales.error.no_place')]);
            }
            $data['params'] = $params;
        }
        $data['frame'] = $request->boolean('frame');
        $data['label'] = $request->boolean('label');
        try {
            $offer = $offers->save($offer?->user ?? $request->user(), $data, $offer);
        } catch (MapDataUnavailable $e) {
            throw ValidationException::withMessages(['params' => __('map.error.'.$e->reason, ['max' => MapVillage::MAX_TILES])]);
        }
        if (! $sending) {
            return redirect()->route('sales.offers.show', $offer)->with('status', __('sales.saved'));
        }
        try {
            $offers->send($offer);
        } catch (\DomainException $e) {
            return redirect()->route('sales.offers.show', $offer)->with('error', $e->getMessage());
        }

        return redirect()->route('sales.offers.index')->with('status', __('sales.sent', ['email' => $offer->email]));
    }

    /**
     * POST /api/sales/price {params, frame?, label?} → {price, facts}: the price of the model at once, by the price list (the tiles of a
     * whole village are counted by the survey's answers the preview already fetched).
     */
    public function price(Request $request, SalesPrices $prices, SalesOffers $offers): JsonResponse
    {
        $request->validate(MapBuilder::rules() + ['frame' => ['nullable', 'boolean'], 'label' => ['nullable', 'boolean']]);
        $clean = SalesOffers::clean((array) $request->input('params'));
        try {
            $facts = $offers->facts($clean, SalesOffers::modelFor($request->input('model'), $clean, $request->user()));
        } catch (MapDataUnavailable $e) {
            return response()->json(['error' => $e->reason, 'message' => __('map.error.'.$e->reason, ['max' => MapVillage::MAX_TILES])], in_array($e->reason, ['no_village', 'too_many_tiles'], true) ? 422 : 503);
        }

        return response()->json(['price' => $prices->quote($facts['plate'], $facts['tiles'], $request->boolean('frame'), $request->boolean('label')), 'facts' => $facts]);
    }

    /** One tap in the list: the state, and with it the note and the next step's day. */
    public function state(Request $request, SalesOffer $offer): RedirectResponse
    {
        $this->authorizeOffer($request, $offer);
        $data = $request->validate(['status' => ['nullable', Rule::in(SalesOffer::SETTABLE)], 'note' => ['nullable', 'string', 'max:4000'], 'next_step_on' => ['nullable', 'date']]);
        if (isset($data['status']) && ! $offer->sent_at) {
            return back()->with('error', __('sales.error.not_sent'));
        }
        $offer->forceFill(array_filter([
            'status' => $data['status'] ?? null,
        ]) + ($request->has('note') ? ['note' => trim((string) ($data['note'] ?? '')) ?: null] : [])
          + ($request->has('next_step_on') ? ['next_step_on' => $data['next_step_on'] ?? null] : []))->save();

        return back()->with('status', __('sales.updated', ['place' => $offer->municipality]));
    }

    /** "Poslat znovu" (or the first sending of a saved draft). */
    public function resend(Request $request, SalesOffer $offer, SalesOffers $offers): RedirectResponse
    {
        $this->authorizeOffer($request, $offer);
        try {
            $offers->send($offer);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('sales.sent', ['email' => $offer->email]));
    }

    /** A salesperson opens only their own offers; an admin any. */
    private function authorizeOffer(Request $request, SalesOffer $offer): void
    {
        abort_unless($offer->user_id === $request->user()->id || $request->user()->isAdmin(), 403);
    }
}
