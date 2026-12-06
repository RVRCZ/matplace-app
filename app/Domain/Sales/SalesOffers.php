<?php

namespace App\Domain\Sales;

use App\Domain\Farm\FarmSettings;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapDataUnavailable;
use App\Domain\Tools\MapProviders;
use App\Domain\Tools\MapVillage;
use App\Mail\SalesOfferAnswerMail;
use App\Mail\SalesOfferMail;
use App\Models\ModelFile;
use App\Models\SalesOffer;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Offers of field salespeople (docs/W.md section 17): a municipality's model from the map tool (ČÚZK measurements, a single window or a
 * composition of tiles), priced at once by the price list (SalesPrices), sent by e-mail with a link to a public page (unguessable token)
 * where the recipient answers "Máme zájem" or "Zatím ne". No farm order is made: an interest is a task for the office ("k vyřízení"),
 * invoiced by hand. The offer keeps the price it was sent with.
 */
final class SalesOffers
{
    /** the disk and folder the pictures of sent offers are kept in (the aerial photograph at the time of sending) */
    public const DISK = 'local';

    public function __construct(private readonly SalesPrices $prices, private readonly FarmSettings $settings) {}

    /** The settings of a map that decide what the model is: a built model fits an offer when these agree. */
    private const SHAPE = ['lat', 'lon', 'side', 'plate', 'ground', 'area', 'cols', 'rows', 'trees', 'monuments'];

    /**
     * The map's settings of an offer, cleaned as the map tool cleans them: always a place from measurements, without the name strip
     * (the label is a priced item of its own, not part of the model).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function clean(array $params): array
    {
        $clean = MapBuilder::clean(['type' => MapBuilder::PLACE, 'name' => ''] + $params);
        $clean['type'] = MapBuilder::PLACE;
        $clean['name'] = '';
        if ($clean['area'] !== 'rect') {
            $clean['cols'] = '1';
            $clean['rows'] = '1';
        }

        return $clean;
    }

    /**
     * What the model is made of: its tiles, their grid and sizes. One window is one tile; a rectangle is columns × rows; the whole
     * village is the tiles that hold its houses (MapVillage::plan, the survey's answers are kept from the preview).
     *
     * @return array{tiles: int, cols: int, rows: int, plate: int, side_m: int, assembled: array{x: int, y: int}, scale: string, village: string}
     *
     * @throws MapDataUnavailable
     */
    public function facts(array $clean, ?ModelFile $model = null): array
    {
        $plate = (int) $clean['plate'];
        $side = (int) $clean['side'];
        $cols = $rows = 1;
        $village = '';
        if (MapVillage::isComposition($clean)) {
            $notes = (array) ($model?->tool_params['notes'] ?? []);
            if (! empty($notes['tiles'])) {
                $tiles = count((array) $notes['tiles']);
                $cols = (int) ($notes['cols'] ?? 1);
                $rows = (int) ($notes['rows'] ?? 1);
                $village = (string) ($notes['village'] ?? '');
            } elseif ($clean['area'] === 'rect') {
                $cols = (int) $clean['cols'];
                $rows = (int) $clean['rows'];
                $tiles = $cols * $rows;
            } else {
                $plan = app(MapVillage::class)->plan($clean);
                $tiles = count($plan['tiles']);
                $cols = (int) $plan['cols'];
                $rows = (int) $plan['rows'];
                $village = (string) $plan['name'];
            }
        } else {
            $tiles = 1;
        }

        return ['tiles' => $tiles, 'cols' => $cols, 'rows' => $rows, 'plate' => $plate, 'side_m' => $side, 'assembled' => ['x' => $cols * $plate, 'y' => $rows * $plate],
            'scale' => MapBuilder::scaleOf($side, $plate), 'village' => $village];
    }

    /**
     * The salesperson's model for these settings: a map file of theirs whose shape agrees (a model built before the settings changed is
     * not the offer's model). Null when there is none.
     */
    public static function modelFor(?string $uuid, array $clean, User $seller): ?ModelFile
    {
        if ($uuid === null || ! preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
            return null;
        }
        $file = ModelFile::where('uuid', $uuid)->first();
        if (! $file || $file->origin !== 'tool' || $file->kind() !== MapBuilder::KIND || ($file->owner_user_id !== $seller->id && ! $seller->isAdmin())
            || in_array($file->status, [ModelFile::STATUS_FAILED, ModelFile::STATUS_DELETED], true)) {
            return null;
        }

        // (the page's own defaults differ from the offer's in keys that do not matter: both are cleaned the same way first)
        return trim((string) ($file->tool_params['name'] ?? '')) === '' && self::sameShape(self::clean((array) $file->tool_params), $clean) ? $file : null;
    }

    private static function sameShape(array $a, array $b): bool
    {
        foreach (self::SHAPE as $key) {
            $x = $a[$key] ?? null;
            $y = $b[$key] ?? null;
            if (in_array($key, ['lat', 'lon'], true) ? abs((float) $x - (float) $y) > 1e-6 : (string) json_encode($x) !== (string) json_encode($y)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An offer made or changed by its salesperson: the place, the model's settings and its model, the recipient, the price counted now.
     * A sent offer keeps its price and its model; only the recipient's details and the notes change.
     *
     * @param  array{params: array<string, mixed>, place_name: string, model?: ?string, frame?: bool, label?: bool, municipality: string, contact_name?: ?string, contact_role?: ?string, email?: ?string, phone?: ?string, message?: ?string, note?: ?string, next_step_on?: ?string}  $in
     *
     * @throws MapDataUnavailable when the village's tiles cannot be counted
     */
    public function save(User $seller, array $in, ?SalesOffer $offer = null): SalesOffer
    {
        $offer ??= new SalesOffer(['user_id' => $seller->id, 'status' => SalesOffer::STATUS_DRAFT, 'locale' => app()->getLocale()]);
        $recipient = [
            'municipality' => self::text($in['municipality'] ?? '', 160) ?? '', 'contact_name' => self::text($in['contact_name'] ?? null, 160),
            'contact_role' => self::text($in['contact_role'] ?? null, 160), 'email' => ($e = self::text($in['email'] ?? null, 190)) ? strtolower($e) : null,
            'phone' => self::text($in['phone'] ?? null, 60), 'message' => self::text($in['message'] ?? null, 2000), 'note' => self::text($in['note'] ?? null, 4000),
        ];
        if (array_key_exists('next_step_on', $in)) {
            $recipient['next_step_on'] = $in['next_step_on'] ?: null;
        }
        $offer->fill($recipient);
        if (! $offer->sent_at) {
            $clean = self::clean((array) $in['params']);
            $owner = $offer->exists ? ($offer->user ?? $seller) : $seller;
            $model = self::modelFor($in['model'] ?? null, $clean, $owner);
            $facts = $this->facts($clean, $model);
            $frame = (bool) ($in['frame'] ?? false);
            $label = (bool) ($in['label'] ?? false);
            $price = $this->prices->quote($facts['plate'], $facts['tiles'], $frame, $label) + ['facts' => $facts];
            $offer->fill([
                'place_name' => self::text($in['place_name'] ?? '', 160) ?: ($recipient['municipality'] ?: '?'), 'lat' => $clean['lat'], 'lon' => $clean['lon'], 'params' => $clean,
                'area' => $clean['area'], 'tiles' => $facts['tiles'], 'plate_mm' => $facts['plate'], 'side_m' => $facts['side_m'], 'frame' => $frame, 'label' => $label,
                'model_file_id' => $model?->id, 'price' => $price, 'price_net' => $price['net'], 'price_gross' => $price['gross'], 'currency' => $price['currency'],
            ]);
            if ($offer->municipality === '') {
                $offer->municipality = $offer->place_name;
            }
        }
        $offer->save();

        return $offer;
    }

    /**
     * Sends the offer (again): the model is built when none is (the public page shows it once it is ready), the aerial photograph is
     * kept for the mail, the validity starts with the first sending, the e-mail goes to the recipient (reply to the salesperson).
     *
     * @throws \DomainException when the offer cannot go out (no e-mail, the price list not confirmed)
     */
    public function send(SalesOffer $offer): void
    {
        if (! $offer->email) {
            throw new \DomainException(__('sales.error.no_email'));
        }
        if (! $offer->sent_at && ! $this->prices->confirmed()) {
            throw new \DomainException(__('sales.error.placeholder'));
        }
        $seller = $offer->user;
        if (! $offer->modelFile && $seller) {
            // the model behind the public page: built in the queue as any map of the salesperson's
            $model = app(MapBuilder::class)->create((array) $offer->params, null, $seller);
            $offer->model_file_id = $model->id;
        }
        $this->keepAerial($offer);
        $offer->forceFill([
            'sent_at' => $offer->sent_at ?? now(), 'last_sent_at' => now(), 'sent_count' => $offer->sent_count + 1,
            'valid_until' => $offer->valid_until ?? now()->addDays((int) ($offer->price['valid_days'] ?? 30))->toDateString(),
            'status' => $offer->status === SalesOffer::STATUS_DRAFT ? SalesOffer::STATUS_SENT : $offer->status,
        ])->save();
        Mail::to($offer->email)->locale($offer->locale ?: config('app.locale'))->queue(new SalesOfferMail($offer->refresh()));
    }

    /**
     * The recipient's click on the public page: `interested` (with an optional message and the invoice details) or `declined`. The
     * state follows (an offer already marked ordered stays ordered); the office and the salesperson are told by e-mail.
     *
     * @param  array{message?: ?string, invoice?: array<string, ?string>}  $data
     */
    public function answer(SalesOffer $offer, string $answer, array $data = []): void
    {
        $invoice = array_filter(array_map(fn ($v) => self::text(is_string($v) ? $v : null, 300), (array) ($data['invoice'] ?? [])));
        $offer->forceFill([
            'response' => $answer, 'responded_at' => now(), 'response_message' => self::text($data['message'] ?? null, 2000),
            'invoice' => $answer === 'interested' && $invoice ? $invoice : $offer->invoice,
            'status' => $offer->status === SalesOffer::STATUS_ORDERED ? $offer->status : ($answer === 'interested' ? SalesOffer::STATUS_INTERESTED : SalesOffer::STATUS_DECLINED),
            'handled_at' => $answer === 'interested' ? null : $offer->handled_at,
        ])->save();
        $to = array_values(array_unique(array_filter([(string) $this->settings->get('admin_email'), (string) $offer->user?->email])));
        foreach ($to as $address) {
            try {
                Mail::to($address)->locale('cs')->queue(new SalesOfferAnswerMail($offer));
            } catch (\Throwable $e) {
                Log::warning('Sales offer answer mail failed', ['offer' => $offer->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** The picture of the offer: the coloured model from above once it is built (a single window), else the aerial photograph kept at sending. */
    public function picture(SalesOffer $offer): ?string
    {
        $model = $offer->modelFile;
        if ($model && $model->isReady()) {
            $top = Storage::disk(ModelFile::DISK)->path($model->storage_path).'.top.png';
            if (is_file($top)) {
                return $top;
            }
        }
        $disk = Storage::disk(self::DISK);
        $rel = 'sales_offers/'.$offer->token.'/aerial.jpg';

        return $disk->exists($rel) ? $disk->path($rel) : null;
    }

    /** The model's coloured solid for the public page's viewer (MapApiController::design's file), or null while it is not ready. */
    public static function design(SalesOffer $offer): ?string
    {
        $f = $offer->modelFile;
        if (! $f || ! $f->isReady() || ($f->tool_params['notes']['method'] ?? '') !== 'measured') {
            return null;
        }
        $path = Storage::disk(ModelFile::DISK)->path($f->storage_path);

        return is_file($path) ? $path : null;
    }

    /** The aerial photograph of the offer's area (the preview's own, kept by the survey's cache), copied beside the offer. */
    private function keepAerial(SalesOffer $offer): void
    {
        $disk = Storage::disk(self::DISK);
        $rel = 'sales_offers/'.$offer->token.'/aerial.jpg';
        if ($disk->exists($rel)) {
            return;
        }
        $clean = (array) $offer->params;
        try {
            if (MapVillage::isComposition($clean)) {
                $village = app(MapVillage::class);
                $jpg = $village->picture($village->plan($clean));
            } else {
                $jpg = app(MapProviders::class)->for((float) $clean['lat'], (float) $clean['lon'])?->aerial((float) $clean['lat'], (float) $clean['lon'], (int) $clean['side']);
            }
            if ($jpg && is_file($jpg)) {
                $disk->put($rel, (string) file_get_contents($jpg));
            }
        } catch (\Throwable $e) {
            // the mail goes without the picture; the public page still shows the model when it is built
            Log::warning('Sales offer: no aerial photograph', ['offer' => $offer->id, 'error' => $e->getMessage()]);
        }
    }

    private static function text(?string $text, int $max): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
