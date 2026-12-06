<?php

namespace App\Domain\Tools;

/**
 * The lettering of one side of a trophy's base does not fit it (docs/AX.md §16): narrowed to the real width of that side its
 * capitals would be under the least that prints (TrophySeries::MIN_CAP_MM). Nothing is made; the page names the side and its width.
 */
final class TrophySideRefused extends \RuntimeException
{
    public function __construct(public readonly string $side, public readonly float $faceMm)
    {
        parent::__construct('side_too_long');
    }

    /** The first refused side of what the engine reported (mesh_tool.letter_sides: sides_refused {side: face mm}), if any. */
    public static function from(array $report): ?self
    {
        foreach ((array) ($report['sides_refused'] ?? []) as $side => $mm) {
            // the front too: a placing over the name and the second line that its front cannot hold (docs/AX.md §18.2)
            if (in_array($side, ['front', 'back', 'left', 'right'], true)) {
                return new self($side, (float) $mm);
            }
        }

        return null;
    }

    /** What the customer reads. */
    public function text(): string
    {
        return __('trophy.error.side_too_long', ['side' => __('trophy.side.'.$this->side.'.on'), 'mm' => (int) round($this->faceMm)]);
    }
}
