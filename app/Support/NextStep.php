<?php

namespace App\Support;

use App\Domain\Farm\FarmGate;
use App\Domain\Farm\FarmState;
use App\Domain\Farm\OrderService;
use App\Domain\Files\DownloadGate;
use App\Domain\Tools\ToolVisibility;
use Illuminate\Support\Facades\Lang;

/**
 * What happens after the price. The tool pages promise the next step, so they have to promise the one that exists:
 * an inquiry to printers (marketplace), a print on our farm, or a download for the customer's own printer.
 */
final class NextStep
{
    public const INQUIRY = 'inquiry';

    public const FARM = 'farm';

    public const DOWNLOAD = 'download';

    public const MODES = [self::INQUIRY, self::FARM, self::DOWNLOAD];

    /** The mode a request names instead of the visitor's own (the calculator's cached JSON, ConfigController::calc); null = the visitor's. */
    private static ?string $forced = null;

    public static function force(?string $mode): void
    {
        self::$forced = $mode !== null && in_array($mode, self::MODES, true) ? $mode : null;
    }

    /** The mode forced for this request (the calculator's cached JSON), or null. */
    public static function forced(): ?string
    {
        return self::$forced;
    }

    public static function mode(): string
    {
        if (self::$forced !== null) {
            return self::$forced;
        }
        if (config('features.marketplace')) {
            return self::INQUIRY;
        }
        if (FarmGate::offered(auth()->user())) {
            return self::FARM;
        }

        return self::DOWNLOAD;
    }

    /**
     * A tool's page makes the order itself and opens its page, the calculation left out (docs/AN.md §26): the farm is
     * offered to this visitor, orders wait for the customer's word (farm.slice_on_demand: the order page then has the
     * choices and the button for the price, so nothing is sliced by the step), and the tool is a public one (a hidden
     * tool an admin tries out goes through the calculation as before). A paused farm still takes orders (FarmState):
     * the pause is said on both pages. Whatever refuses the order later (closed meanwhile, a limit) sends the visitor
     * to the calculation with the reason (tool_page.ts Stage.leave).
     */
    public static function direct(?string $tool): bool
    {
        return $tool !== null && self::mode() === self::FARM && OrderService::sliceOnDemand() && ToolVisibility::isPublic($tool);
    }

    /**
     * A 3D file dropped on the home page's router goes straight to its order the same way (docs/AN.md §27): the
     * calculator opens it with `go=1`, waits for the file to be processed and makes the order itself. Whatever refuses
     * the order leaves the visitor on the calculator with the reason next to its button.
     */
    public static function directFile(): bool
    {
        return self::mode() === self::FARM && OrderService::sliceOnDemand();
    }

    /**
     * The text for this mode: "<key>.<mode>" when a variant exists, otherwise the plain key (written for the marketplace).
     * With `$tool` whose page goes straight to the order (direct), "<key>.order" first.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function text(string $key, array $replace = [], ?string $tool = null): string
    {
        if (self::direct($tool) && Lang::has($key.'.order')) {
            return __($key.'.order', $replace);
        }
        $mode = self::mode();
        // a closed farm (FarmState) names no price of a print: "<key>.closed" where the download wording does
        if ($mode === self::DOWNLOAD && FarmState::isClosed() && Lang::has($key.'.closed')) {
            // the tools that generate a model hand it out after signing in (DownloadGate): no "without registration" there
            $account = $key.'.closed.account';

            return __(DownloadGate::promised($tool) && Lang::has($account) ? $account : $key.'.closed', $replace);
        }
        $variant = $key.'.'.$mode;

        return Lang::has($variant) ? __($variant, $replace) : __($key, $replace);
    }
}
