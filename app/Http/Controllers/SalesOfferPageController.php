<?php

namespace App\Http\Controllers;

use App\Domain\Sales\SalesOffers;
use App\Domain\Tools\MapBuilder;
use App\Mail\SalesOfferMail;
use App\Models\SalesOffer;
use App\Support\CuzkCredit;
use App\Support\MeshResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * /nabidka/{token}: the public page of a salesperson's offer (docs/W.md section 17), behind an unguessable token, never indexed. The
 * model in 3D once it is built (else the picture), what it shows, the price as it was sent, and the two answers: "Máme zájem" (with a
 * message and the invoice details) and "Zatím ne". No payment here: an interest is invoiced by the office.
 */
class SalesOfferPageController extends Controller
{
    public function show(string $token, SalesOffers $offers): View
    {
        $offer = $this->offer($token);
        $model = $offer->modelFile;
        $design = SalesOffers::design($offer);
        app()->setLocale($offer->locale ?: 'cs');

        return view('sales.public', SalesOfferMail::facts($offer) + [
            'offer' => $offer, 'seller' => $offer->user, 'credit' => CuzkCredit::line(), 'terms' => CuzkCredit::TERMS,
            'picture' => $offers->picture($offer) ? route('sales.public.picture', $offer->token).'?v='.($model?->updated_at?->timestamp ?? 0) : null,
            'model' => $design ? route('sales.public.model', $offer->token).'?v='.MeshResponse::version($design) : null,
            'groups' => $design ? array_values((array) ($model->tool_params['notes']['groups'] ?? [])) : [],
            'building' => ! $design && $model && ! in_array($model->status, ['failed', 'deleted'], true),
            'design' => MapBuilder::DESIGN,
        ]);
    }

    public function picture(string $token, SalesOffers $offers): BinaryFileResponse
    {
        $path = $offers->picture($this->offer($token));
        abort_unless($path !== null, 404);

        return response()->file($path, ['Content-Type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg', 'Cache-Control' => 'public, max-age=3600']);
    }

    public function model(Request $request, string $token): BinaryFileResponse
    {
        $path = SalesOffers::design($this->offer($token));
        abort_unless($path !== null, 404);

        return MeshResponse::make($request, $path);
    }

    /** "Máme zájem": the interest, an optional message and the invoice details; the office and the salesperson are told. */
    public function interested(Request $request, string $token, SalesOffers $offers): RedirectResponse
    {
        $offer = $this->offer($token);
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
            'invoice' => ['nullable', 'array:name,ico,address,contact'], 'invoice.name' => ['nullable', 'string', 'max:200'], 'invoice.ico' => ['nullable', 'string', 'max:20', 'regex:/^[0-9 ]*$/'],
            'invoice.address' => ['nullable', 'string', 'max:300'], 'invoice.contact' => ['nullable', 'string', 'max:300'],
        ]);
        $offers->answer($offer, 'interested', $data);

        return redirect()->route('sales.public', $offer->token)->with('status', __('sales.public.thanks.interested'));
    }

    /** "Zatím ne": the answer, with an optional reason; the office and the salesperson are told. */
    public function declined(Request $request, string $token, SalesOffers $offers): RedirectResponse
    {
        $offer = $this->offer($token);
        $data = $request->validate(['message' => ['nullable', 'string', 'max:2000']]);
        $offers->answer($offer, 'declined', $data);

        return redirect()->route('sales.public', $offer->token)->with('status', __('sales.public.thanks.declined'));
    }

    /** A sent offer by its token; a draft or a wrong token is not found. */
    private function offer(string $token): SalesOffer
    {
        $offer = SalesOffer::where('token', $token)->whereNotNull('sent_at')->first();
        abort_unless($offer !== null, 404);

        return $offer;
    }
}
