<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Farm\FarmRefusal;
use App\Domain\Tools\GiantInquiries;
use App\Http\Controllers\Controller;
use App\Models\GiantInquiry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * /admin/farm/giant-inquiries: the inquiries for a giant statue above the inquiry line (App\Domain\Tools\GiantInquiries, Roman 5 Dec 2026).
 * The calculated price of each is counted again when the list opens; one button sends the offer (an order of the cut file and the e-mail).
 */
class GiantInquiryController extends Controller
{
    public function index(GiantInquiries $inquiries): View
    {
        $rows = GiantInquiry::with(['modelFile', 'user', 'order'])->latest('id')->limit(200)->get();
        $prices = [];
        foreach ($rows->where('status', GiantInquiry::STATUS_NEW) as $i) {
            try {
                $prices[$i->id] = $i->modelFile ? $inquiries->calculated($i->modelFile, $i->user, $i->user ? null : $i->anonymousSession, $i->material) : null;
            } catch (\Throwable) {
                $prices[$i->id] = null;
            }
        }

        return view('admin.farm.giant_inquiries', ['rows' => $rows, 'prices' => $prices, 'line' => $inquiries->threshold()]);
    }

    /** "Odeslat nabídku": the order of the cut file for the inquirer and the e-mail with the price, the 60/40 terms and the link to pay. */
    public function offer(Request $request, GiantInquiry $inquiry, GiantInquiries $inquiries): RedirectResponse
    {
        try {
            $order = $inquiries->offer($inquiry, (int) $request->user()->id);
        } catch (\DomainException|FarmRefusal $e) {
            return back()->with('error', 'Nabídka nejde poslat: '.($e instanceof FarmRefusal ? $e->text() : $e->getMessage()));
        }

        return back()->with('status', 'Nabídka odeslána na '.$inquiry->email.', zakázka '.$order->number.'.');
    }

    /** "Uzavřít": the inquiry is answered some other way (a call, an e-mail) or nothing will come of it. */
    public function close(GiantInquiry $inquiry): RedirectResponse
    {
        $inquiry->forceFill(['status' => GiantInquiry::STATUS_CLOSED])->save();

        return back()->with('status', 'Poptávka uzavřena.');
    }
}
