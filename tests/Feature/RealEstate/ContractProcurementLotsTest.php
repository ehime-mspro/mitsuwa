<?php

namespace Tests\Feature\RealEstate;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Support\ContractProcurementLots;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase;

/**
 * 不動産の契約で新しく選べる土地の区画の決まりと、土地の詳細に出す「選べない理由」の 1 行
 * （設計書 2026-12-07-land-lot-unselectable-note §5.1）。
 *
 * ⚠ 紐付けはモデルを直接作る（コントローラを通さないので、仕入れ案件のステータスは販売中のまま＝② ③ の形を作れる）。
 */
class ContractProcurementLotsTest extends RealEstateScreenTestCase
{
    private const NOTE_1 = '空いている区画（1号地）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画管理の画面で区画を「販売中」にしてください。';

    private const LOTLESS_1 = '区画を選べません。空いている区画（1号地）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の区画管理の画面で区画を「販売中」にしてから、この画面を開き直して選んでください。';

    /** 区画を選んでいない契約（#21 の形）。値は contractOn() と同じで procurement_lot_id だけ null */
    private function lotlessContractOn(ReProcurement $land): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'procurement_lot_id' => null, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 20000000, 'created_by' => $this->user->id,
        ]);
    }

    /** その区画に付いた不動産の契約（ContractProcurementLotTest::contractOn() と同じ形） */
    private function contractOn(ReProcurement $land, ReProcurementLot $lot, string $status = 'contracted'): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => $status, 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'procurement_lot_id' => $lot->id, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 20000000, 'created_by' => $this->user->id,
        ]);
    }

    /** その区画に建つ建売（契約の前＝区画を取る） */
    private function buildingOn(ReProcurement $land, ReProcurementLot $lot): HsProperty
    {
        return HsProperty::create([
            'property_code' => 'HS-LOT-001', 'property_name' => '区画の建売', 'status' => 'construction', 'address' => '松山市石井町1-2-3',
            'land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id,
            'created_by' => $this->user->id,
        ]);
    }

    /** その区画に付いた注文住宅（ProcurementLotScreensTest::order() と同じ形） */
    private function orderOn(ReProcurement $land, ReProcurementLot $lot, string $status): HsCustomOrder
    {
        return HsCustomOrder::create([
            'order_code' => 'CO-001', 'order_name' => '勝山の注文住宅', 'status' => $status, 'customer_name' => '大西 花子',
            'land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id,
            'address' => '愛媛県松山市勝山町3-3', 'created_by' => $this->user->id,
        ]);
    }

    public function test_an_unsold_free_lot_gives_the_not_on_sale_note(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);

        $this->assertSame(self::NOTE_1, ContractProcurementLots::unselectableNote($land->fresh()));
    }

    public function test_free_lot_numbers_are_listed_in_lot_order(): void
    {
        $land = $this->landProcurement();
        foreach ([3, 10, 1, 2, 4, 5, 6, 7, 8, 9] as $n) {   // わざと号地の順でなく作る
            $this->procurementLot($land, ['lot_number' => $n, 'status' => 'unsold']);
        }

        $this->assertSame(
            '空いている区画（1号地・2号地・3号地・4号地・5号地・6号地・7号地・8号地・9号地・10号地）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画管理の画面で区画を「販売中」にしてください。',
            ContractProcurementLots::unselectableNote($land->fresh()),
        );
    }

    /** #21 の形（区画を足したときに成約で作られ、何にもつながっていない区画）も空いている区画に数える */
    public function test_a_sold_lot_without_a_link_counts_as_free(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'sold']);

        $this->assertSame(self::NOTE_1, ContractProcurementLots::unselectableNote($land->fresh()));
    }

    public function test_only_free_lots_are_listed_when_some_are_linked(): void
    {
        $land = $this->landProcurement();
        $first = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => 'unsold']);
        $this->procurementLot($land, ['lot_number' => 3, 'status' => 'unsold']);
        $this->contractOn($land, $first);

        $this->assertSame(str_replace('1号地', '2号地・3号地', self::NOTE_1), ContractProcurementLots::unselectableNote($land->fresh()));
    }

    public function test_all_linked_lots_give_the_all_taken_note(): void
    {
        $land = $this->landProcurement();
        $first = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'on_sale']);   // 契約の前の建売（区画は販売中のまま）
        $second = $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']);     // 契約
        $this->buildingOn($land, $first);
        $this->contractOn($land, $second);

        $this->assertSame(ContractProcurementLots::ALL_TAKEN, ContractProcurementLots::unselectableNote($land->fresh()));
        $this->assertSame('区画がどれも契約・建売・注文住宅に紐づいているため、不動産の契約の登録画面では選べません。', ContractProcurementLots::ALL_TAKEN);
    }

    public static function selectableStatuses(): array
    {
        return ['販売中' => ['on_sale'], '商談中' => ['negotiating']];
    }

    #[DataProvider('selectableStatuses')]
    public function test_a_selectable_free_lot_gives_no_note(string $status): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['lot_number' => 1, 'status' => 'unsold']);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => $status]);

        $this->assertNull(ContractProcurementLots::unselectableNote($land->fresh()));
    }

    public static function closedLandShapes(): array
    {
        $shapes = [];
        foreach (['決済完了' => 'settled', '販売済' => 'sold', '交渉中' => 'negotiating'] as $label => $status) {
            $shapes["{$label}・空いた区画が未販売"] = [$status, 'unsold'];
            $shapes["{$label}・全区画が取られている"] = [$status, 'all_linked'];
        }

        return $shapes;
    }

    /** ① 仕入れ案件が販売中でなければ、② ③ の形でも出さない */
    #[DataProvider('closedLandShapes')]
    public function test_a_land_not_on_sale_gives_no_note(string $procurementStatus, string $shape): void
    {
        $land = $this->landProcurement(['status' => $procurementStatus]);
        $lot = $this->procurementLot($land, ['status' => $shape === 'unsold' ? 'unsold' : 'on_sale']);
        if ($shape === 'all_linked') {
            $this->buildingOn($land, $lot);
        }

        $this->assertNull(ContractProcurementLots::unselectableNote($land->fresh()));
    }

    public function test_a_land_without_lots_gives_no_note(): void
    {
        $this->assertNull(ContractProcurementLots::unselectableNote($this->landProcurement()->fresh()));
    }

    /** 見積りの注文住宅は区画を取らない（空いている区画のまま） */
    public function test_an_estimation_order_does_not_take_a_lot(): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land, ['status' => 'unsold']);
        $this->orderOn($land, $lot, 'estimation');

        $this->assertSame(self::NOTE_1, ContractProcurementLots::unselectableNote($land->fresh()));
    }

    public function test_selectable_drops_taken_and_off_sale_lots(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['lot_number' => 1, 'status' => 'unsold']);
        $second = $this->procurementLot($land, ['lot_number' => 2, 'status' => 'on_sale']);
        $third = $this->procurementLot($land, ['lot_number' => 3, 'status' => 'negotiating']);
        $this->procurementLot($land, ['lot_number' => 4, 'status' => 'sold']);
        $fifth = $this->procurementLot($land, ['lot_number' => 5, 'status' => 'on_sale']);

        $this->assertSame(
            [$third->id, $fifth->id],
            ContractProcurementLots::selectable($land->fresh()->lots, [$second->id])->pluck('id')->all(),
        );
    }

    public function test_selectable_keeps_the_held_lot_whatever_its_status(): void
    {
        $land = $this->landProcurement();
        $first = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => 'unsold']);
        $third = $this->procurementLot($land, ['lot_number' => 3, 'status' => 'on_sale']);

        $this->assertSame(
            [$first->id, $third->id],
            ContractProcurementLots::selectable($land->fresh()->lots, [$first->id], $first->id)->pluck('id')->all(),
        );
    }

    // ── 区画を選んでいない契約の編集画面に出す理由（設計書 2026-12-07-contract-edit-lot-note §5.1）──

    public function test_a_lotless_contract_on_an_unsold_lot_gets_the_not_on_sale_reason(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);

        $this->assertSame(self::LOTLESS_1, ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
        $this->assertSame(self::LOTLESS_1, str_replace(':numbers', '1号地', ContractProcurementLots::LOTLESS_NOT_ON_SALE));
    }

    public function test_lotless_reason_lists_only_free_lots_in_lot_order(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['lot_number' => 3, 'status' => 'unsold']);   // わざと号地の順でなく作る
        $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);     // 紐付けの無い成約＝空いている
        $this->contractOn($land, $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']));

        $this->assertSame(
            str_replace('1号地', '1号地・3号地', self::LOTLESS_1),
            ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)),
        );
    }

    public function test_a_lotless_contract_on_all_taken_lots_gets_the_all_taken_reason(): void
    {
        $land = $this->landProcurement();
        $this->buildingOn($land, $this->procurementLot($land, ['lot_number' => 1, 'status' => 'on_sale']));   // 契約の前の建売
        $this->contractOn($land, $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']));

        $this->assertSame(
            ContractProcurementLots::LOTLESS_ALL_TAKEN,
            ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)),
        );
        $this->assertSame(
            '区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画につなぐときは、仕入れ案件の区画管理の画面で区画を足してください（足した区画は、区画を選んでいない契約・建売・注文住宅のどれかに紐づきます）。',
            ContractProcurementLots::LOTLESS_ALL_TAKEN,
        );
    }

    #[DataProvider('selectableStatuses')]
    public function test_a_selectable_free_lot_gives_no_lotless_reason(string $status): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['lot_number' => 1, 'status' => 'unsold']);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => $status]);

        $this->assertNull(ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
    }

    public function test_the_land_status_is_not_looked_at(): void
    {
        $land = $this->landProcurement(['status' => 'sold']);
        $this->procurementLot($land, ['status' => 'unsold']);

        $this->assertSame(self::LOTLESS_1, ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
        $this->assertNull(ContractProcurementLots::unselectableNote($land->fresh()), '土地の詳細の 1 行は今どおり販売中でなければ出ない');
    }

    public function test_a_contract_with_a_lot_or_on_another_land_gets_no_lotless_reason(): void
    {
        $land = $this->landProcurement();
        $held = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => 'unsold']);
        $other = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $elsewhere = $this->lotlessContractOn($other);

        $this->assertNull(ContractProcurementLots::lotlessContractNote($land->fresh(), $this->contractOn($land, $held)), '区画を選んでいる契約');
        $this->assertNull(ContractProcurementLots::lotlessContractNote($land->fresh(), $elsewhere), 'ほかの土地の契約');
        $this->assertNull(ContractProcurementLots::lotlessContractNote($other->fresh(), $elsewhere), '区画の無い土地');
    }

    public function test_an_estimation_order_does_not_take_a_lot_for_the_lotless_reason(): void
    {
        $land = $this->landProcurement();
        $this->orderOn($land, $this->procurementLot($land, ['status' => 'unsold']), 'estimation');

        $this->assertSame(self::LOTLESS_1, ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
    }
}
