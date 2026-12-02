<?php

namespace Tests\Unit;

use App\Engines\DTO\Dimensions;
use App\Engines\Slicer\OrcaSlicer;
use App\Jobs\PrepareFarmOrder;
use PHPUnit\Framework\TestCase;

/**
 * The prime tower's place on a plate of several filaments and the colours the slicer gets (docs/AL.md §10.8b): Orca
 * stops when the tower lands on a part and falls over when a filament has no colour of its own.
 */
final class OnePlateTowerTest extends TestCase
{
    private Dimensions $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bed = new Dimensions(260, 260, 260);
    }

    public function test_the_tower_goes_behind_small_parts_in_the_middle(): void
    {
        $spot = PrepareFarmOrder::towerSpot([60.0, 60.0, 3.0], $this->bed, 5.0, 2);
        // behind the parts, at the far edge: the cameras look from the front (Roman, 29 Nov 2026: the tower stood before the bust);
        // 20 mm deep for two filaments, the least Orca 2.5 lets a tower be
        $this->assertSame(['x' => 117.5, 'y' => 230.0, 'shift' => [0.0, 0.0]], $spot);
    }

    public function test_the_medal_keeps_its_place_and_the_tower_takes_the_band_behind(): void
    {
        // the medal of 19 Oct 2026: 195 × 176.5 mm on the Kobra X; the band behind it is 36.75 mm with a 5 mm margin
        $spot = PrepareFarmOrder::towerSpot([195.0, 176.5, 4.4], $this->bed, 5.0, 2);
        $this->assertSame([0.0, 0.0], $spot['shift']);
        $this->assertSame(230.0, $spot['y']);
        $this->assertGreaterThan(130 + 176.5 / 2, $spot['y'] - 5, 'the tower with its brim stays off the medal');
        $this->assertLessThanOrEqual(260 - 5, $spot['y'] + 20 + 5, 'and on the bed');
    }

    public function test_tall_parts_send_the_tower_to_the_left_band(): void
    {
        $spot = PrepareFarmOrder::towerSpot([100.0, 240.0, 10.0], $this->bed, 5.0, 2);
        $this->assertSame([0.0, 0.0], $spot['shift']);
        $this->assertSame(10.0, $spot['x']);
        $this->assertSame(120.0, $spot['y'], 'centred along the band, half its depth up');
    }

    public function test_a_tight_plate_is_pushed_off_the_band_the_tower_takes(): void
    {
        // 210 deep: 20 mm free in front and behind, the tower of two filaments needs 33 behind; the parts move 13 to the front
        $spot = PrepareFarmOrder::towerSpot([200.0, 210.0, 10.0], $this->bed, 5.0, 2);
        $this->assertSame(['x' => 117.5, 'y' => 230.0, 'shift' => [0.0, -13.0]], $spot);
        // 230 deep: 10 mm free, 20 together is too little behind; 25 mm left and right, 50 together take the 38 the tower needs
        $spot = PrepareFarmOrder::towerSpot([200.0, 230.0, 10.0], $this->bed, 5.0, 2);
        $this->assertSame(['x' => 10.0, 'y' => 120.0, 'shift' => [13.0, 0.0]], $spot);
    }

    public function test_more_filaments_need_a_deeper_band(): void
    {
        $two = PrepareFarmOrder::towerSpot([200.0, 200.0, 10.0], $this->bed, 5.0, 2);
        $four = PrepareFarmOrder::towerSpot([200.0, 200.0, 10.0], $this->bed, 5.0, 4);
        $this->assertSame([0.0, -8.0], $two['shift'], '20 + 13 = 33 mm needed, 25 free: pushed to the front by 8');
        $this->assertSame([0.0, -24.0], $four['shift'], '36 + 13 = 49 mm needed, 25 free: pushed to the front by 24');
        $this->assertSame(214.0, $four['y']);
    }

    public function test_a_tall_plate_needs_the_deeper_tower_orca_checks_for(): void
    {
        // Orca 2.5's least depth by the height of the plate (WipeTower::min_depth_per_height): 20 mm up to 100 mm, 40 at 250
        $this->assertSame(20.0, PrepareFarmOrder::towerDepth(2, 3.0));
        $this->assertSame(20.0, PrepareFarmOrder::towerDepth(2, 100.0));
        $this->assertSame(26.67, PrepareFarmOrder::towerDepth(2, 150.0));
        $this->assertSame(40.0, PrepareFarmOrder::towerDepth(2, 250.0));
        $this->assertSame(40.0, PrepareFarmOrder::towerDepth(2, 300.0));
        $this->assertSame(48.0, PrepareFarmOrder::towerDepth(5, 150.0), 'more filaments than the height asks for: their own depth');
    }

    public function test_the_painted_bear_of_order_616_gets_its_tower_on_the_bed(): void
    {
        // 2 Dec 2026: 78 × 58 mm, 150 mm tall, two filaments on the Kobra X with 2 mm to the edge. The tower went to y 241 for a
        // 12 mm depth; Orca 2.5 estimated 26.7 mm with a 5 mm brim, 260.7 > 260, and refused the plate (it failed at 229 too)
        $bed = new Dimensions(260, 260, 260);
        $spot = PrepareFarmOrder::towerSpot([78.0, 58.0, 150.0], $bed, 2.0, 2);
        $this->assertSame([0.0, 0.0], $spot['shift']);
        $this->assertLessThan(229.0, $spot['y']);
        $this->assertLessThanOrEqual(260.0 - 2.0, $spot['y'] + 26.67 + 5.0, 'the estimate with its brim stays on the bed');
        $this->assertGreaterThan(130 + 58 / 2, $spot['y'] - 5.0, 'and off the bear');
    }

    public function test_a_plate_the_parts_fill_has_no_room_for_the_tower(): void
    {
        $this->assertNull(PrepareFarmOrder::towerSpot([250.0, 250.0, 10.0], $this->bed, 5.0, 2));
    }

    public function test_every_filament_gets_its_own_colour(): void
    {
        $this->assertSame(['#F4F4F0', '#C01818'], OrcaSlicer::filamentColours([['colour' => '#f4f4f0'], ['colour' => 'C01818']]));
        $this->assertSame(['#F2754E', '#2E86DE'], OrcaSlicer::filamentColours([['colour' => null], ['colour' => 'no colour']]), 'the palette where the spool has none');
        $this->assertSame(['#AABBCC', '#ABBCCD'], OrcaSlicer::filamentColours([['colour' => '#abc'], ['colour' => '#AABBCC']]), 'a twin is nudged a shade');
        $this->assertSame(['#F2754E', '#2E86DE', '#F3764F'], OrcaSlicer::filamentColours([['colour' => '#F2754E'], [], ['colour' => '#F2754E']]), 'the palette goes by position, a twin of a spool is nudged');
    }
}
