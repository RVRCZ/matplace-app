<?php

namespace App\Models;

use App\Domain\Farm\ColorLimit;
use App\Domain\Farm\FarmSettings;
use App\Engines\DTO\Dimensions;
use App\Engines\Slicer\OrcaSlicer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/** One machine of the farm. The slicer profile, the calibration factors and the live state all live here. */
class FarmPrinter extends Model
{
    public const MODE_MANUAL = 'manual';   // operator downloads the G-code and changes the states by hand

    public const MODE_AGENT = 'agent';     // farm-agent uploads, starts and reports

    public const STATE_IDLE = 'idle';

    public const STATE_PRINTING = 'printing';

    public const STATE_PAUSED = 'paused';

    public const STATE_ERROR = 'error';

    public const STATE_UNKNOWN = 'unknown';

    /** The nozzle the shared profiles and the quality settings are written for. */
    public const REFERENCE_NOZZLE_MM = 0.4;

    /** The quality a machine with a finer nozzle is kept for (config/farm.php `qualities`). */
    public const FINE_QUALITY = 'fine';

    /** Spool positions a tool changer has by its build: the Prusa CORE One INDX carries 8 tools (docs/AM.md §12). */
    public const TOOL_CHANGER_POSITIONS = 8;

    /** Build plates as OrcaSlicer names them (process setting curr_bed_type) → what the operator calls them. */
    public const BED_TYPES = [
        'Textured PEI Plate' => 'texturovaná PEI',
        'High Temp Plate' => 'hladká PEI (High Temp)',
        'Cool Plate' => 'Cool Plate (PLA)',
        'Textured Cool Plate' => 'texturovaná Cool Plate',
        'Engineering Plate' => 'Engineering Plate',
        'Supertack Plate' => 'Supertack Plate',
    ];

    protected $fillable = [
        'name', 'code', 'model', 'key', 'farm_id', 'farm_agent_id', 'mode', 'enabled', 'bed_x', 'bed_y', 'bed_z', 'nozzle_mm',
        'machine_profile', 'process_profiles', 'machine_overrides', 'process_overrides', 'time_factor', 'weight_factor',
        'hourly_rate', 'bed_clear', 'bed_cleared_at', 'state', 'telemetry', 'last_seen_at', 'snapshot_path', 'snapshot_at',
        'offline_notified_at', 'offline_alerted_at', 'timelapse', 'message', 'message_at', 'files', 'files_at', 'changer_attached',
    ];

    protected $casts = [
        'changer_attached' => 'bool',
        'enabled' => 'bool', 'bed_clear' => 'bool', 'bed_x' => 'float', 'bed_y' => 'float', 'bed_z' => 'float',
        'nozzle_mm' => 'float', 'time_factor' => 'float', 'weight_factor' => 'float', 'hourly_rate' => 'float',
        'process_profiles' => 'array', 'machine_overrides' => 'array', 'process_overrides' => 'array', 'telemetry' => 'array',
        'bed_cleared_at' => 'datetime', 'last_seen_at' => 'datetime', 'snapshot_at' => 'datetime', 'offline_notified_at' => 'datetime', 'offline_alerted_at' => 'datetime',
        'timelapse' => 'array', 'message_at' => 'datetime', 'files' => 'array', 'files_at' => 'datetime',
    ];

    /** Layer-synced time-lapse: off | consent (only orders whose customer agreed to YouTube) | always. */
    public const TIMELAPSE_MODES = ['off', 'consent', 'always'];

    /**
     * The time-lapse settings with defaults: park in the back corner, one second still, centred square for Shorts.
     * A new printer starts with it on (Roman, 30 Sep 2026: the layer time-lapse Shorts get the views); a machine
     * saved before without a setting stays off.
     */
    public function timelapseSettings(): array
    {
        return array_merge([
            'mode' => $this->exists ? 'off' : 'consent', 'park_x' => (float) $this->bed_x, 'park_y' => (float) $this->bed_y, 'dwell_ms' => 1000, 'lift_mm' => 0.6,
            'travel_mm_s' => 200, 'sync' => false, 'crop_x' => null, 'crop_y' => null, 'crop_size' => null,
        ], array_filter((array) $this->timelapse, fn ($v) => $v !== null && $v !== ''));
    }

    /** G-code options for this order's print, or null when the head should not move away for pictures. */
    public function timelapseFor(FarmOrder $order): ?array
    {
        $t = $this->timelapseSettings();
        $on = in_array($order->kind, [FarmOrder::KIND_PRINT, FarmOrder::KIND_SHOWCASE], true) && $this->mode === self::MODE_AGENT
            && ($t['mode'] === 'always' || ($t['mode'] === 'consent' && $order->video_consent));

        return $on ? array_intersect_key($t, array_flip(['park_x', 'park_y', 'dwell_ms', 'lift_mm', 'travel_mm_s', 'sync'])) : null;
    }

    /** The place the machine stands at (docs/AQ.md); null = not assigned to a farm yet. */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(FarmAgent::class, 'farm_agent_id');
    }

    /** The plate this machine prints on right now (slicer name), null when the profile does not say. */
    public function bedType(): ?string
    {
        $t = $this->process_overrides['curr_bed_type'] ?? null;

        return is_string($t) && $t !== '' ? $t : null;
    }

    public function bedTypeLabel(): string
    {
        $t = $this->bedType();

        return $t ? (self::BED_TYPES[$t] ?? $t) : '—';
    }

    public function slots(): HasMany
    {
        return $this->hasMany(FarmPrinterSlot::class)->orderBy('slot');
    }

    /**
     * How many colours one print on this machine may take: as many as it has spool positions (the Kobra X 7, a Kobra S1
     * 4), capped by config farm.max_colors_ceiling (App\Domain\Farm\ColorLimit, docs/AL.md §19).
     */
    public function colorLimit(): int
    {
        return ColorLimit::of($this);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(FarmOrder::class);
    }

    public function printJobs(): HasMany
    {
        return $this->hasMany(FarmPrintJob::class);
    }

    public function isAgentDriven(): bool
    {
        return $this->mode === self::MODE_AGENT;
    }

    /** The position of the spool fed straight into the head of a machine whose changer was taken off: position 1 (T0). */
    public const DIRECT_SLOT = 0;

    /**
     * Has this machine a changer a person can take off (docs/AL.md §24)? A Kobra S1 or a Kobra 3 Max feeds from an ACE
     * box that unplugs; without it the machine prints from one spool led straight into the head. Not so the Kobra X
     * (its rack is part of the machine and the positions would have to be renumbered: 3 + 4 with the ACE, 4 without, docs/AM.md
     * §6), nor a tool changer (Prusa INDX: the tools are the machine), nor a machine we know nothing about: those get no switch.
     */
    public function hasDetachableChanger(): bool
    {
        $model = $this->machineName();

        return ! $this->isToolChanger() && preg_match('/kobra/i', $model) && ! preg_match('/kobra\s*x\b|indx/i', $model);
    }

    /**
     * The changer (ACE) is off this machine (the admin's switch `changer_attached`, never set by the agent): only the
     * directly fed spool in position 1 prints, the other positions keep their rows and are not offered, one print takes
     * one colour, and a kind that breaks in the changer (FarmMaterial::manual_only) may print from it by itself.
     */
    public function withoutChanger(): bool
    {
        return $this->changer_attached === false;
    }

    /**
     * May this machine print `$file` in its colours on one plate? A machine that changes spools by itself, and for a file
     * that prints in colour on a tool changer alone (a map in its colours, ModelFile::toolChangerOnly) only a tool changer.
     */
    public function printsColoursOf(?ModelFile $file): bool
    {
        return $file?->toolChangerOnly() ? $this->isToolChanger() && $this->changesSpools() : $this->changesSpools();
    }

    /** Does this machine change spools by itself during a print (run by the agent, with its changer on)? */
    public function changesSpools(): bool
    {
        return $this->isAgentDriven() && ! $this->withoutChanger();
    }

    /**
     * Does the copy of the G-code for this machine select no spool position at all (GcodeSlot::retarget with no slot)?
     * Without a changer there is nothing to select; config farm.direct_spool_tool_line brings the `T0` line back should
     * a firmware turn out to want it (unverified on a real machine, docs/AL.md §24).
     */
    public function printsWithoutToolLine(): bool
    {
        return $this->withoutChanger() && ! config('farm.direct_spool_tool_line', false);
    }

    /**
     * What the printer itself says about its changer: true = an ACE answers, false = none does, null = the agent does
     * not tell (an older agent, another driver, the printer offline). From the telemetry key `ace_units` (agent 0.2.14).
     */
    public function reportedChanger(): ?bool
    {
        $units = $this->telemetry['ace_units'] ?? null;

        return is_numeric($units) && $this->isAgentDriven() && $this->isOnline() ? (int) $units > 0 : null;
    }

    /** The printer reports the opposite of the switch: the admin is told, the switch stays as a person set it. */
    public function changerMismatch(): bool
    {
        $reported = $this->reportedChanger();

        return $reported !== null && $this->hasDetachableChanger() && $reported === $this->withoutChanger();
    }

    /**
     * Can this machine print the order as it stands? Without a changer only what comes from the direct spool alone: an
     * order sliced for another position, for several filaments or with a change by height waits (Dispatcher::kick) until
     * the changer is back or the order is moved.
     */
    public function canFeed(FarmOrder $order): bool
    {
        if (! $this->withoutChanger()) {
            return true;
        }
        foreach ($order->printSlots() as $slot) {
            if ($slot !== self::DIRECT_SLOT) {
                return false;
            }
        }

        return true;
    }

    /**
     * Paid and queued orders of this machine it cannot print without its changer (canFeed), for the admin's notice.
     *
     * @return Collection<int, FarmOrder>
     */
    public function ordersWaitingForChanger(): Collection
    {
        if (! $this->withoutChanger()) {
            return collect();
        }

        return FarmOrder::where('farm_printer_id', $this->id)->whereIn('status', [FarmOrder::STATUS_PAID, FarmOrder::STATUS_QUEUED])
            ->orderBy('id')->get()->reject(fn (FarmOrder $o) => $this->canFeed($o))->values();
    }

    /** A manual printer is "online" whenever it is enabled: a person stands behind it. */
    public function isOnline(): bool
    {
        if (! $this->enabled) {
            return false;
        }
        if (! $this->isAgentDriven()) {
            return true;
        }
        $limit = (int) app(FarmSettings::class)->get('offline_after_seconds');

        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds($limit));
    }

    /** What people see: the reported state, or offline when the agent went silent. */
    public function displayState(): string
    {
        if (! $this->enabled) {
            return 'disabled';
        }

        return $this->isOnline() ? ($this->isAgentDriven() ? $this->state : 'manual') : 'offline';
    }

    /**
     * The layer this machine really prints when the customer asks for a quality worth `$layer` on a 0.4 nozzle.
     * A nozzle can lay down roughly three quarters of its width per layer, so the whole ladder moves with it:
     * on a 0.2 mm nozzle the qualities 0.28/0.20/0.12 become 0.14/0.10/0.06.
     */
    public function layerFor(float $layer): float
    {
        $nozzle = (float) ($this->nozzle_mm ?: self::REFERENCE_NOZZLE_MM);
        $scaled = round($layer * $nozzle / self::REFERENCE_NOZZLE_MM, 2);

        return max(0.04, min($scaled, round(0.75 * $nozzle, 2)));
    }

    /**
     * Does this machine take work of this quality? A nozzle finer than the farm's standard is kept for fine work:
     * the same part takes it two to three times longer, which is worth it only when the customer asked for detail.
     * (Roman's decision of 26 Sep 2026, when the second S1 got a 0.2 mm nozzle.) Test prints are not customer work
     * and go wherever the admin sends them.
     */
    public function takesQuality(string $quality): bool
    {
        return $this->nozzle_mm >= self::REFERENCE_NOZZLE_MM || $quality === self::FINE_QUALITY;
    }

    /** Would a model of this size go on the plate (turned any way round), keeping the bed margin? */
    public function fits(Dimensions $d): bool
    {
        $margin = 2 * (float) app(FarmSettings::class)->get('bed_margin_mm');

        return $d->fits($this->bed_x - $margin, $this->bed_y - $margin, $this->bed_z);
    }

    /** What a code looks like: the farm's letter and the printer's number ("U3", "B7", "X1"); a spool adds its slot. */
    public const CODE_PATTERN = '/^[A-Z][0-9]{1,3}$/';

    /**
     * The code a machine's name suggests: "Farm U #3" → U3, otherwise the first letter of the name and the next
     * number free for that letter ("Kobra X" → K1, a second Kobra → K2; a taken "Farm U #3" → the next free U).
     *
     * @param  list<string>  $taken  codes already in use
     */
    public static function suggestCode(string $name, array $taken = []): string
    {
        $taken = array_map('strtoupper', $taken);
        $farm = preg_match('/^\s*farm\s+([a-z])\s*#?\s*([0-9]{1,3})(?![0-9])/i', $name, $m);
        if ($farm && ! in_array($code = strtoupper($m[1]).(int) $m[2], $taken, true)) {
            return $code;
        }
        $ascii = (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $letter = $farm ? strtoupper($m[1]) : (preg_match('/[A-Za-z]/', $ascii, $l) ? strtoupper($l[0]) : 'P');
        for ($n = 1; in_array($letter.$n, $taken, true); $n++);

        return $letter.$n;
    }

    /**
     * The machine as its slicer profile names it ("Anycubic Kobra S1", "Anycubic Kobra 3 Max"): what the profile
     * library, the inheritance of tuned rows and the spreading of settings go by. The free text in `model` is what
     * somebody typed into the form (on 17 Oct 2026 eleven machines said "Printer Cr"); the profile is what slices.
     */
    public function machineName(): string
    {
        static $names = [];
        $file = (string) $this->machine_profile;
        if ($file !== '' && ! array_key_exists($file, $names)) {
            $names[$file] = null;
            foreach ([config('farm.profiles_dir').'/'.$file, config('engines.orca.profiles').'/'.$file] as $path) {
                if (is_file($path)) {
                    $json = json_decode((string) file_get_contents($path), true);
                    $names[$file] = is_array($json) && ! empty($json['printer_model']) ? (string) $json['printer_model'] : null;
                    break;
                }
            }
        }

        return $names[$file] ?? (string) $this->model;
    }

    /**
     * A tool changer (Prusa CORE One INDX, machine_coreone_indx8t.json): every position is a tool with its own nozzle, the
     * slicer selects it by the T<n> it writes, and the printer purges at its own station (docs/AM.md §12). Told by the
     * machine profile's name, so no column is needed.
     */
    public function isToolChanger(): bool
    {
        return OrcaSlicer::isToolChangerProfile((string) $this->machine_profile);
    }

    /** How many spool positions the admin forms offer for this machine at least (the names: App\Domain\Farm\SpoolPositions). */
    public function positionRows(): int
    {
        return $this->isToolChanger() ? self::TOOL_CHANGER_POSITIONS : 4;
    }

    /** The same machine for tuning: the same slicer machine profile and the same nozzle. */
    public function sameMachineAs(self $other): bool
    {
        return (string) $this->machine_profile === (string) $other->machine_profile && abs((float) $this->nozzle_mm - (float) $other->nozzle_mm) < 0.001;
    }

    protected static function booted(): void
    {
        // every machine has a code of its own from the start (a copy of another machine gets a new one); the admin may
        // change it on the printer's page
        static::creating(function (FarmPrinter $printer): void {
            $taken = self::whereNotNull('code')->pluck('code')->all();
            if (! $printer->code || in_array($printer->code, $taken, true)) {
                $printer->code = self::suggestCode((string) $printer->name, $taken);
            }
        });
    }

    /** The machine's code ("U3"): the one the admin set, else the one its name suggests. */
    public function shortCode(): string
    {
        return $this->code ?: self::suggestCode((string) $this->name);
    }

    /** Plate volume: the bigger machine wins a model the small one cannot take. */
    public function bedVolume(): float
    {
        return (float) $this->bed_x * (float) $this->bed_y * (float) $this->bed_z;
    }

    /** May a queued job start right now without a person touching anything? */
    public function readyForAutoStart(): bool
    {
        return $this->isAgentDriven() && $this->isOnline() && $this->bed_clear && $this->state === self::STATE_IDLE
            && ! $this->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->exists();
    }

    /** Something is on the plate right now: a job of ours, or the machine itself says it prints (e.g. a test started on the touchscreen). */
    public function isPrintingNow(): bool
    {
        if ($this->activeJob()) {
            return true;
        }

        return $this->isAgentDriven() && $this->isOnline() && in_array($this->state, [self::STATE_PRINTING, self::STATE_PAUSED], true);
    }

    /**
     * The cancel this printer has not confirmed or did not carry out (FarmCommand::cancelState), with its state in
     * `cancel_state`; null when there is none. The order is "cancelled" on the web meanwhile, so this is the one place
     * the operator sees that the machine still holds the print (F26-000158, docs/AM.md §13).
     */
    public function unconfirmedCancel(): ?FarmCommand
    {
        $command = FarmCommand::with('printJob.order')->where('farm_printer_id', $this->id)->where('type', FarmCommand::TYPE_CANCEL)->latest('id')->first();
        $state = $command?->setRelation('printer', $this)->cancelState();
        if ($state === null) {
            return null;
        }
        $command->cancel_state = $state;

        return $command;
    }

    public function activeJob(): ?FarmPrintJob
    {
        return $this->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->latest('id')->first();
    }
}
