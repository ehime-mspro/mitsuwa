<?php

namespace Tests\Feature\RealEstate;

use App\Models\ReProcurement;
use App\Models\ReProcurementCost;
use App\Support\ProcurementLotTable;
use Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase;

/** 土地の区画管理の表と合計の値（原価額・粗利額・粗利率）。分譲地の区画管理と同じ丸め。 */
class ProcurementLotTableTest extends RealEstateScreenTestCase
{
    private function landWithCost(int $cost): ReProcurement
    {
        $land = $this->landProcurement();
        ReProcurementCost::create([
            'procurement_id' => $land->id,
            'cost_item_id' => $this->surveyItem->id,
            'estimated_amount' => $cost,
        ]);

        return $land->fresh();
    }

    public function test_a_single_lot_without_price_gets_the_full_cost(): void
    {
        $land = $this->landWithCost(15000000);
        $this->procurementLot($land, ['selling_price' => null]);

        $table = ProcurementLotTable::build($land->fresh());

        $this->assertSame(15000000, $table['rows'][0]['cost']);
        $this->assertNull($table['rows'][0]['profit']);
        $this->assertSame(1, $table['totals']['count']);
        $this->assertNull($table['totals']['sellingPrice']);
        $this->assertSame(15000000, $table['totals']['cost']);
        $this->assertNull($table['totals']['profit']);
        $this->assertNull($table['totals']['profitRate']);
    }

    public function test_a_single_priced_lot(): void
    {
        $land = $this->landWithCost(15000000);
        $this->procurementLot($land);

        $table = ProcurementLotTable::build($land->fresh());
        $row = $table['rows'][0];

        $this->assertEqualsWithDelta(40.13, $row['tsubo'], 0.001);
        $this->assertStringContainsString('62.3', $row['perTsuboLabel']);
        $this->assertSame(15000000, $row['cost']);
        $this->assertSame(10000000, $row['profit']);
        $this->assertSame(25000000, $table['totals']['sellingPrice']);
        $this->assertSame(15000000, $table['totals']['cost']);
        $this->assertSame(10000000, $table['totals']['profit']);
        $this->assertEquals(40, $table['totals']['profitRate']);
    }

    public function test_two_priced_lots_split_the_cost_by_price(): void
    {
        $land = $this->landWithCost(30000000);
        $this->procurementLot($land, ['lot_number' => 1, 'selling_price' => 20000000]);
        $this->procurementLot($land, ['lot_number' => 2, 'selling_price' => 40000000]);

        $table = ProcurementLotTable::build($land->fresh());

        $this->assertSame([10000000, 20000000], array_column($table['rows'], 'cost'));
        $this->assertSame([10000000, 20000000], array_column($table['rows'], 'profit'));
        $this->assertSame(30000000, $table['totals']['cost']);
        $this->assertSame(30000000, $table['totals']['profit']);
        $this->assertEquals(50, $table['totals']['profitRate']);
    }

    public function test_a_missing_price_makes_every_cost_a_dash(): void
    {
        $land = $this->landWithCost(30000000);
        $this->procurementLot($land, ['lot_number' => 1, 'selling_price' => 20000000]);
        $this->procurementLot($land, ['lot_number' => 2, 'selling_price' => null]);

        $table = ProcurementLotTable::build($land->fresh());

        $this->assertSame([null, null], array_column($table['rows'], 'cost'));
        $this->assertSame([null, null], array_column($table['rows'], 'profit'));
        $this->assertSame(20000000, $table['totals']['sellingPrice']);
        $this->assertNull($table['totals']['cost']);
        $this->assertNull($table['totals']['profit']);
        $this->assertNull($table['totals']['profitRate']);
    }

    public function test_no_lots(): void
    {
        $table = ProcurementLotTable::build($this->landWithCost(30000000));

        $this->assertSame([], $table['rows']);
        $this->assertSame(0, $table['totals']['count']);
        $this->assertSame(0.0, $table['totals']['areaSqm']);
        $this->assertNull($table['totals']['sellingPrice']);
        $this->assertNull($table['totals']['cost']);
        $this->assertNull($table['totals']['profit']);
        $this->assertNull($table['totals']['profitRate']);
    }

    public function test_area_total_and_order(): void
    {
        $land = $this->landWithCost(30000000);
        $this->procurementLot($land, ['lot_number' => 2, 'area_sqm' => 100.00]);
        $this->procurementLot($land, ['lot_number' => 1, 'area_sqm' => 32.69]);

        $table = ProcurementLotTable::build($land->fresh());

        $this->assertSame([1, 2], array_map(fn (array $r) => (int) $r['lot']->lot_number, $table['rows']));
        $this->assertEqualsWithDelta(132.69, $table['totals']['areaSqm'], 0.001);
    }
}
