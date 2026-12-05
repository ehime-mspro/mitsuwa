<?php

namespace Tests\Feature\RealEstate;

use App\Models\HsContract;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Support\ProcurementLotClaims;
use Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase;

/**
 * 区画の無い仕入れ案件の「取られている」判定（設計書 2026-12-04-landless-procurement-claims-design.md §1）。
 * 区画のある案件は対象外（区画の判定は ProcurementLotClaimsTest）。
 */
class LandlessProcurementClaimsTest extends RealEstateScreenTestCase
{
    private ReProcurement $byContract;

    private ReProcurement $free;

    private ReProcurement $byProperty;

    private ReProcurement $byPropertyContract;

    private ReProcurement $byEstimate;

    private ReProcurement $byOrder;

    private ReProcurement $lotted;

    private ReContract $contract;

    private HsProperty $property;

    private HsProperty $contractedProperty;

    private HsCustomOrder $estimate;

    private HsCustomOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        // byContract を最初に作る（id 1。JSON の true が 1 と読まれることを見るため）
        $this->byContract = $this->procurement(['procurement_code' => 'RE-PRC-001', 'property_name' => '勝山の家']);
        $this->free = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '空いている家']);
        $this->byProperty = $this->procurement(['procurement_code' => 'RE-PRC-003']);
        $this->byPropertyContract = $this->procurement(['procurement_code' => 'RE-PRC-004']);
        $this->byEstimate = $this->procurement(['procurement_code' => 'RE-PRC-005']);
        $this->byOrder = $this->landProcurement(['procurement_code' => 'RE-PRC-006']);
        $this->lotted = $this->landProcurement(['procurement_code' => 'RE-PRC-007']);
        $this->procurementLot($this->lotted);

        $this->contract = $this->contractOn($this->byContract, '勝山の家');
        $this->property = $this->propertyOn($this->byProperty, 'HS-001');
        $this->contractedProperty = $this->propertyOn($this->byPropertyContract, 'HS-002');
        HsContract::create([
            'property_id' => $this->contractedProperty->id, 'customer_name' => '山田', 'selling_price_land' => 1,
            'selling_price_building' => 1, 'contract_date' => '2026-11-01', 'created_by' => $this->user->id,
        ]);
        $this->estimate = $this->orderOn($this->byEstimate, 'estimation', 'CO-001');
        $this->order = $this->orderOn($this->byOrder, 'contracted', 'CO-002');
        // #21 の形: 区画のある土地に、区画を選んでいない契約
        $this->contractOn($this->lotted, '区画のある土地');
    }

    private function contractOn(ReProcurement $procurement, string $name): ReContract
    {
        return ReContract::create([
            'department' => 'realestate',
            'contract_type' => 'procurement_land',
            'status' => 'contracted',
            'property_name' => $name,
            'procurement_id' => $procurement->id,
            'procurement_lot_id' => null,
            'buyer_id' => $this->buyer()->id,
            'created_by' => $this->user->id,
        ]);
    }

    private function propertyOn(ReProcurement $procurement, string $code): HsProperty
    {
        return HsProperty::create([
            'property_code' => $code,
            'property_name' => '平井 建売 1',
            'status' => 'construction',
            'land_source_type' => 'procurement',
            're_procurement_id' => $procurement->id,
            're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町2-2',
            'created_by' => $this->user->id,
        ]);
    }

    private function orderOn(ReProcurement $procurement, string $status, string $code): HsCustomOrder
    {
        return HsCustomOrder::create([
            'order_code' => $code,
            'order_name' => '大西 注文 1',
            'status' => $status,
            'customer_name' => '大西 花子',
            'land_source_type' => 'procurement',
            're_procurement_id' => $procurement->id,
            're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町3-3',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_taken_procurements_are_the_lotless_ones_with_a_taker(): void
    {
        $all = [
            $this->byContract->id, $this->free->id, $this->byProperty->id, $this->byPropertyContract->id,
            $this->byEstimate->id, $this->byOrder->id, $this->lotted->id,
        ];
        $expected = [
            $this->byContract->id, $this->byProperty->id, $this->byPropertyContract->id, $this->byOrder->id,
        ];
        sort($expected);

        $this->assertSame($expected, ProcurementLotClaims::takenProcurementIds($all));
        $this->assertSame([], ProcurementLotClaims::takenProcurementIds([]));
    }

    public function test_the_owner_itself_is_not_counted(): void
    {
        $this->assertSame([], ProcurementLotClaims::takenProcurementIds([$this->byProperty->id], $this->property));
        $this->assertSame([$this->byProperty->id], ProcurementLotClaims::takenProcurementIds([$this->byProperty->id], $this->contract));
    }

    public function test_the_taker_label_has_the_same_form_as_the_lot_one(): void
    {
        $this->assertSame('契約「勝山の家（山田 太郎 様）」', ProcurementLotClaims::procurementTakerLabel($this->byContract->id));
        $this->assertSame('建売物件「HS-001 平井 建売 1」', ProcurementLotClaims::procurementTakerLabel($this->byProperty->id));
        $this->assertSame('注文住宅「CO-002 大西 注文 1」', ProcurementLotClaims::procurementTakerLabel($this->byOrder->id));
        $this->assertNull(ProcurementLotClaims::procurementTakerLabel($this->free->id));
    }

    public function test_choosing_a_taken_procurement_is_refused(): void
    {
        $this->assertSame(
            'この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。',
            ProcurementLotClaims::procurementRefusal($this->byProperty->id, null, false),
        );
    }

    public function test_ids_are_read_like_the_integer_rule(): void
    {
        $this->assertSame(1, $this->byContract->id);
        $contractExpected = 'この仕入れ案件は契約「勝山の家（山田 太郎 様）」に紐づいています。ほかの仕入れ案件を選んでください。';
        $propertyExpected = 'この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。';

        $this->assertSame($propertyExpected, ProcurementLotClaims::procurementRefusal('+' . $this->byProperty->id, null, false));
        $this->assertSame($propertyExpected, ProcurementLotClaims::procurementRefusal((string) $this->byProperty->id . ' ', null, false));
        $this->assertSame($contractExpected, ProcurementLotClaims::procurementRefusal(true, null, false));

        foreach (['abc', ['1'], null, $this->lotted->id, 99999, $this->free->id] as $value) {
            $this->assertNull(ProcurementLotClaims::procurementRefusal($value, null, false), var_export($value, true));
        }
    }

    public function test_keeping_the_current_procurement_is_not_refused(): void
    {
        // 同じ案件にもう 1 件の建売が付いた食い違ったデータ
        $second = $this->propertyOn($this->byProperty, 'HS-009');

        $this->assertNull(ProcurementLotClaims::procurementRefusal($this->byProperty->id, $this->property, false));
        $this->assertNull(ProcurementLotClaims::procurementRefusal($this->byProperty->id, $second, false));
    }

    public function test_changing_to_a_taken_procurement_is_refused_for_an_owner(): void
    {
        $onFree = $this->propertyOn($this->free, 'HS-010');

        $this->assertSame(
            'この仕入れ案件は注文住宅「CO-002 大西 注文 1」に紐づいています。ほかの仕入れ案件を選んでください。',
            ProcurementLotClaims::procurementRefusal($this->byOrder->id, $onFree, false),
        );
    }

    public function test_an_estimate_entering_contract_is_refused_only_with_self_takes(): void
    {
        $estimate = $this->orderOn($this->byProperty, 'estimation', 'CO-011');
        $expected = 'この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。';

        $this->assertNull(ProcurementLotClaims::procurementRefusal($this->byProperty->id, $estimate, false));
        $this->assertSame($expected, ProcurementLotClaims::procurementRefusal($this->byProperty->id, $estimate, true));
    }

    public function test_sold_takers(): void
    {
        foreach ([$this->byContract, $this->byPropertyContract, $this->byOrder] as $procurement) {
            $this->assertTrue(ProcurementLotClaims::hasSoldTaker($procurement->id), (string) $procurement->id);
        }
        foreach ([$this->byProperty, $this->byEstimate, $this->free] as $procurement) {
            $this->assertFalse(ProcurementLotClaims::hasSoldTaker($procurement->id), (string) $procurement->id);
        }
        $this->assertFalse(ProcurementLotClaims::hasSoldTaker($this->byOrder->id, $this->order));
    }

    /** 変異 M3a・M3b: 土地元が仕入れ案件でない建売・注文住宅は、仕入れ案件の番号が残っていても取らない（古いデータの形） */
    public function test_a_building_or_order_on_another_land_source_does_not_take(): void
    {
        // 画面の保存は種別に合わない番号を空にするが、取込や手直しの古いデータには残りうる
        HsProperty::create([
            'property_code' => 'HS-020', 'property_name' => '残った番号の建売', 'status' => 'construction',
            'land_source_type' => 'customer_land', 're_procurement_id' => $this->free->id, 're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町4-4', 'created_by' => $this->user->id,
        ]);
        HsCustomOrder::create([
            'order_code' => 'CO-020', 'order_name' => '残った番号の注文住宅', 'status' => 'contracted', 'customer_name' => '大西 花子',
            'land_source_type' => 'customer_land', 're_procurement_id' => $this->free->id, 're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町5-5', 'created_by' => $this->user->id,
        ]);

        $this->assertSame([], ProcurementLotClaims::takenProcurementIds([$this->free->id]), '土地元が仕入れ案件でないものが案件を取った');
        $this->assertNull(ProcurementLotClaims::procurementRefusal($this->free->id, null, false));
        $this->assertFalse(ProcurementLotClaims::hasSoldTaker($this->free->id));
    }
}
