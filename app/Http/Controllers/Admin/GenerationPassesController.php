<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Generation\KeptPhotos;
use App\Domain\Generation\Refusals;
use App\Http\Controllers\Controller;
use App\Mail\GenerationReady;
use App\Models\GenerationPass;
use App\Models\GenerationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * /admin/farm/passes: the texts of every pass through the model tools, newest first (the owner, 5 Dec 2026: "začneme si
 * nechávat i texty z průchodů") – what was typed, what the reader made of it, why a photo or a wish was refused and what the
 * customer was told. Written by App\Domain\Generation\PassLog, kept GenerationPass::KEEP_DAYS days. Filters: the page, how
 * it ended, whose attempts (everybody, customers only, the admin's own).
 */
class GenerationPassesController extends Controller
{
    public const WHO = ['all', 'customers', 'admin'];

    public const PER_PAGE = 100;

    public function __invoke(Request $request): View
    {
        $page = in_array((string) $request->query('page_key'), Refusals::PAGES, true) ? (string) $request->query('page_key') : null;
        $outcome = array_key_exists((string) $request->query('outcome'), GenerationPass::OUTCOMES) ? (string) $request->query('outcome') : null;
        $who = in_array((string) $request->query('who'), self::WHO, true) ? (string) $request->query('who') : 'all';
        $token = preg_match('/^[a-z0-9]{6,40}$/', (string) $request->query('generation')) ? (string) $request->query('generation') : null;
        $session = ctype_digit((string) $request->query('session')) ? (int) $request->query('session') : null;
        $photos = $request->boolean('photos');

        $passes = GenerationPass::with('user:id,email')
            ->when($page, fn ($q) => $q->where('page', $page))
            ->when($outcome, fn ($q) => $q->where('outcome', $outcome))
            ->when($who === 'customers', fn ($q) => $q->where('is_admin', false))
            ->when($who === 'admin', fn ($q) => $q->where('is_admin', true))
            ->when($token, fn ($q) => $q->where('generation_token', $token))
            ->when($session, fn ($q) => $q->where('anonymous_session_id', $session))
            ->when($photos, fn ($q) => $q->where('options', 'like', '%kept_photo%'))
            ->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();

        return view('admin.farm.passes', [
            'passes' => $passes,
            'pageKey' => $page, 'outcome' => $outcome, 'who' => $who, 'token' => $token, 'session' => $session, 'photos' => $photos,
            'keepDays' => KeptPhotos::days(),
            // finished models whose visitor left a contact and has no offer yet: one button sends it (GenerationReady::offer)
            'waiting' => GenerationRequest::where('status', 'done')->whereNull('offered_at')
                ->where(fn ($q) => $q->whereNotNull('notify_email')->orWhereNotNull('notify_phone'))->orderByDesc('id')->limit(50)->get(),
            'offerDays' => GenerationReady::OFFER_DAYS, 'offerPrices' => GenerationReady::prices(),
            'refusedToday' => GenerationPass::where('outcome', 'refused')->where('created_at', '>=', now()->startOfDay())->count(),
        ]);
    }

    /** "Poslat nabídku": the one offer with the prices and the link to the order, to the contact left under the viewer; the contact is wiped with it. */
    public function offer(Request $request, GenerationRequest $generation): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $to = (string) ($generation->notify_email ?: $generation->notify_phone);

        return GenerationReady::offer($generation, $data['note'] ?? null)
            ? back()->with('status', 'Nabídka odeslána na '.$to.'. Kontakt je smazaný.')
            : back()->with('error', 'Nabídku nejde poslat: kontakt už není uložený nebo nabídka už odešla.');
    }

    /** "Zahodit": the model is not worth an offer; the contact is wiped and nothing is sent. */
    public function drop(GenerationRequest $generation): RedirectResponse
    {
        $generation->forceFill(['notify_email' => null, 'notify_phone' => null])->save();

        return back()->with('status', 'Kontakt smazán, nic jsme neposlali.');
    }

    /** A kept photo of a pass, for the admin's eyes only: never cached, never sniffed into anything but a picture. */
    public function photo(string $name): BinaryFileResponse
    {
        $abs = KeptPhotos::path($name);
        $mime = $abs ? (string) (mime_content_type($abs) ?: '') : '';
        abort_unless($abs && str_starts_with($mime, 'image/'), 404);

        return response()->file($abs, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
