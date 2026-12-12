<?php

namespace Tests\Feature;

use App\Domain\Farm\AgentService;
use App\Domain\Farm\OrderFlow;
use App\Models\FarmOrder;
use Tests\TestCase;

/**
 * What a finished print takes from the spools (Roman, 12 Dec 2026: "podle mě se špatně odečítají barvy při vícebarevném
 * tisku"). The whole print left the first colour's spool and the other spools never got lighter; and the Kobra X reported
 * a running total, so a statue of 76 g took 1 535 g from the black spool, which then read 0 g with the spool still on it.
 */
class FarmSpoolUseTest extends TestCase
{
    private function order(array $attributes): FarmOrder
    {
        return (new FarmOrder)->forceFill($attributes);
    }

    public function test_a_print_in_one_colour_takes_everything_from_its_spool(): void
    {
        $this->assertSame([7 => 12.2], OrderFlow::spoolUse($this->order(['farm_printer_slot_id' => 7, 'est_grams' => 11.7, 'actual_grams' => 12.2])));
        $this->assertSame([7 => 11.7], OrderFlow::spoolUse($this->order(['farm_printer_slot_id' => 7, 'est_grams' => 11.7])));
        $this->assertSame([], OrderFlow::spoolUse($this->order(['farm_printer_slot_id' => 7])));
    }

    public function test_one_plate_in_several_colours_takes_from_every_spool_and_counts_a_shared_filament_once(): void
    {
        // the beagle F26-000254: the base black (33.5 g), the figure and the name in one copper filament (42.4 g, said twice)
        $parts = [
            ['part' => 'color_1', 'slot_id' => 47, 'extruder' => 1, 'grams' => 33.5],
            ['part' => 'color_2', 'slot_id' => 65, 'extruder' => 2, 'grams' => 42.4],
            ['part' => 'color_3', 'slot_id' => 65, 'extruder' => 2, 'grams' => 42.4],
        ];
        $order = $this->order(['farm_printer_slot_id' => 47, 'by_parts' => true, 'part_plates' => $parts, 'slice_params' => ['one_plate' => true], 'est_grams' => 75.9]);
        $this->assertSame([47 => 33.5, 65 => 42.4], OrderFlow::spoolUse($order));

        // what the printer really used is shared in the slice's proportion
        $order->actual_grams = 151.8;
        $this->assertSame([47 => 67.0, 65 => 84.8], OrderFlow::spoolUse($order));
    }

    public function test_parts_on_plates_of_their_own_add_up_and_a_slice_without_grams_falls_to_the_first_spool(): void
    {
        $parts = [['part' => 'body', 'slot_id' => 3, 'grams' => 20.0], ['part' => 'lid', 'slot_id' => 4, 'grams' => 10.0], ['part' => 'knob', 'slot_id' => 3, 'grams' => 10.0]];
        $this->assertSame([3 => 30.0, 4 => 10.0], OrderFlow::spoolUse($this->order(['farm_printer_slot_id' => 3, 'by_parts' => true, 'part_plates' => $parts, 'est_grams' => 40.0])));

        $bare = [['part' => 'body', 'slot_id' => 3], ['part' => 'lid', 'slot_id' => 4]];
        $this->assertSame([3 => 40.0], OrderFlow::spoolUse($this->order(['farm_printer_slot_id' => 3, 'by_parts' => true, 'part_plates' => $bare, 'est_grams' => 40.0])));
    }

    public function test_a_running_total_of_a_printer_is_not_believed(): void
    {
        $this->assertTrue(AgentService::plausible(37.9, 33.5));      // a little over the slice
        $this->assertTrue(AgentService::plausible(10.7, 2.0));       // a small print with a long purge
        $this->assertTrue(AgentService::plausible(400.0, 0.0));      // nothing to hold it against
        $this->assertFalse(AgentService::plausible(1535.5, 75.8));   // F26-000254 on the Kobra X
        $this->assertFalse(AgentService::plausible(1613.9, 10.0));
    }
}
