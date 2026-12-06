<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Farm\FarmSettings;
use App\Domain\Sales\SalesPrices;
use App\Http\Controllers\Controller;
use App\Models\SalesOffer;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /admin/sales: every salesperson's offers (docs/W.md section 17), filtered by salesperson, state and date, with the totals per salesperson
 * (sent, interested, ordered, the sum of the prices sent), the interests waiting for the office ("k vyřízení"), a CSV export, and the
 * price list the offers are priced by (the farm setting `sales_prices`).
 */
class SalesAdminController extends Controller
{
    public function index(Request $request): View
    {
        $rows = $this->filtered($request)->with('user')->latest('id')->paginate(100)->withQueryString();
        $totals = $this->filtered($request)->selectRaw('user_id, count(*) as offers, sum(case when sent_at is not null then 1 else 0 end) as sent,
            sum(case when status in (?, ?) then 1 else 0 end) as interested, sum(case when status = ? then 1 else 0 end) as ordered,
            sum(case when sent_at is not null then price_net else 0 end) as net', [SalesOffer::STATUS_INTERESTED, SalesOffer::STATUS_ORDERED, SalesOffer::STATUS_ORDERED])
            ->groupBy('user_id')->get()->keyBy('user_id');

        return view('admin.sales.index', [
            'rows' => $rows, 'totals' => $totals, 'sellers' => $this->sellers(), 'filters' => $request->only(['user', 'status', 'from', 'to', 'waiting']),
            'waiting' => SalesOffer::where('status', SalesOffer::STATUS_INTERESTED)->whereNull('handled_at')->count(),
            'confirmed' => app(SalesPrices::class)->confirmed(),
        ]);
    }

    /** The same rows as CSV (semicolons, UTF-8 with BOM: Excel opens it as it is). */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request)->with('user')->latest('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['id', 'vytvořeno', 'obchodník', 'stav', 'k vyřízení', 'obec', 'místo modelu', 'kontakt', 'funkce', 'e-mail', 'telefon', 'dílů', 'deska mm', 'okno m', 'rámeček', 'štítek',
                'cena bez DPH', 'cena s DPH', 'odesláno', 'platnost do', 'odpověď', 'odpověď kdy', 'zpráva', 'IČO', 'fakturační název', 'adresa', 'další krok', 'poznámka', 'odkaz'], ';');
            $query->chunk(500, function ($offers) use ($out) {
                foreach ($offers as $o) {
                    fputcsv($out, [$o->id, $o->created_at?->format('Y-m-d H:i'), $o->user?->name, $o->status, $o->waiting() ? 'ano' : '', $o->municipality, $o->place_name, $o->contact_name, $o->contact_role,
                        $o->email, $o->phone, $o->tiles, $o->plate_mm, $o->side_m, $o->frame ? 'ano' : '', $o->label ? 'ano' : '', number_format($o->price_net, 2, ',', ''), number_format($o->price_gross, 2, ',', ''),
                        $o->sent_at?->format('Y-m-d H:i'), $o->valid_until?->format('Y-m-d'), $o->response, $o->responded_at?->format('Y-m-d H:i'), $o->response_message,
                        $o->invoice['ico'] ?? '', $o->invoice['name'] ?? '', $o->invoice['address'] ?? '', $o->next_step_on?->format('Y-m-d'), $o->note, $o->sent_at ? $o->publicUrl() : ''], ';');
                }
            });
            fclose($out);
        }, 'nabidky-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** "Vyřízeno": the office has dealt with an interest (invoice sent, a call made). */
    public function handled(SalesOffer $offer): RedirectResponse
    {
        $offer->forceFill(['handled_at' => now()])->save();

        return back()->with('status', 'Nabídka '.$offer->municipality.' je vyřízená.');
    }

    public function prices(SalesPrices $prices): View
    {
        return view('admin.sales.prices', ['list' => $prices->list(), 'defaults' => (array) config('farm.settings.'.SalesPrices::KEY), 'set' => app(FarmSettings::class)->get(SalesPrices::KEY) !== config('farm.settings.'.SalesPrices::KEY)]);
    }

    public function savePrices(Request $request, FarmSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'tile' => ['required', 'array:'.implode(',', SalesPrices::PLATES)], 'tile.*' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'discounts' => ['nullable', 'string', 'max:500'],
            'frame' => ['required', 'numeric', 'min:0', 'max:1000000'], 'label' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'vat_percent' => ['required', 'numeric', 'min:0', 'max:50'], 'valid_days' => ['required', 'integer', 'min:1', 'max:365'],
            'delivery' => ['required', 'string', 'max:200'], 'vat_note' => ['nullable', 'string', 'max:300'],
        ]);
        // "4:5, 9:10" = from 4 tiles 5 %, from 9 tiles 10 %
        $discounts = [];
        foreach (preg_split('/[,;\n]+/', (string) ($data['discounts'] ?? '')) as $pair) {
            if (trim($pair) === '') {
                continue;
            }
            if (! preg_match('/^\s*(\d+)\s*[:=]\s*(\d+(?:[.,]\d+)?)\s*%?\s*$/', $pair, $m) || (int) $m[1] < 1 || (float) str_replace(',', '.', $m[2]) > 90) {
                return back()->withInput()->with('error', 'Slevy pište jako „od kolika dílů: procent“, oddělené čárkou, např. 4:5, 9:10 (nejvýš 90 %).');
            }
            $discounts[] = [(int) $m[1], (float) str_replace(',', '.', $m[2])];
        }
        usort($discounts, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $settings->set(SalesPrices::KEY, [
            'tile' => array_map('floatval', $data['tile']), 'discounts' => $discounts, 'frame' => (float) $data['frame'], 'label' => (float) $data['label'],
            'vat_percent' => (float) $data['vat_percent'], 'valid_days' => (int) $data['valid_days'], 'delivery' => trim($data['delivery']), 'vat_note' => trim((string) ($data['vat_note'] ?? '')),
            'confirmed' => $request->boolean('confirmed'),
        ]);

        return redirect()->route('admin.sales.prices')->with('status', 'Ceník uložen'.($request->boolean('confirmed') ? ' a potvrzen: nabídky jdou odeslat.' : '. Ceny NEJSOU potvrzené, nabídky nepůjde odeslat.'));
    }

    /** @return Builder<SalesOffer> */
    private function filtered(Request $request): Builder
    {
        $status = $request->query('status');

        return SalesOffer::query()
            ->when($request->filled('user'), fn ($q) => $q->where('user_id', (int) $request->query('user')))
            ->when(in_array($status, SalesOffer::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($request->query('waiting') === '1', fn ($q) => $q->where('status', SalesOffer::STATUS_INTERESTED)->whereNull('handled_at'))
            ->when($this->day($request->query('from')), fn ($q, $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($this->day($request->query('to')), fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'));
    }

    private function day(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    /** Everybody who has the role or an offer (a role switched off keeps the person's offers in the list). */
    private function sellers()
    {
        $ids = UserRole::where('role', User::ROLE_SALES)->pluck('user_id')->merge(SalesOffer::distinct()->pluck('user_id'))->unique();

        return User::whereIn('id', $ids)->orderBy('name')->get();
    }
}
