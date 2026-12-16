<?php

namespace Tests\Feature\Housing\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Support\HousingProcurementLots;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 注文住宅の 2 画面（編集・契約一覧から開く契約の編集）で、区画の欄が隠れるときに出す理由の判定
 * （HousingProcurementLots::lotlessNote()。設計書 2026-12-08-housing-lotless-note-design.md §5.1）。
 *
 * 出すのは「保存済みの土地元がこの仕入れ案件・保存済みの区画が無い・その土地に区画がある・選べる区画が 1 つも無い」とき。
 * - 住宅事業は区画をステータスで絞らない（未販売・成約でも、取られていなければ選べる）
 * - 区画を取るのは 不動産の契約・建売（契約の前から）・契約以降の注文住宅。見積り以前の注文住宅は取らない
 * - 持ち主の「今」は保存済みの値で読む（保存前の属性は見ない）
 * - 土地が読み取り専用か（契約以降か）はここでは見ない（コントローラが決める）
 *
 * ⚠ 期待の文は定数を引かずに直書きする（文を変えたら、このテストが落ちる）。
 * ⚠ どの形も「選べる区画が無い」土地を判定に渡す — 条件を 1 つ外したときに、ほかの条件が同じ結果を返して緑のままにならないように
 *   （区画を選んでいる形に「ほかの土地の区画」・別の土地元に「使わない欄に同じ仕入れ案件の id が残る形」を入れてある）。
 */
class HousingLotlessNoteTest extends HousingScreenTestCase
{
    private const NOTE = '区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画を選ぶときは、仕入れ案件の区画管理の画面で区画を足してから、この画面を開き直して選んでください。';

    /** 区画を取る不動産の契約（仕入れ土地販売） */
    private function takeByContract(ReProcurement $land, ReProcurementLot $lot): void
    {
        ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'procurement_lot_id' => $lot->id,
            'contract_amount_land' => 10000000, 'cost_amount' => 10000000, 'created_by' => $this->user->id,
        ]);
    }

    /** 区画を取る建売（契約の前。建売は契約の前から区画を取る） */
    private function takeByProperty(ReProcurement $land, ReProcurementLot $lot): void
    {
        HsProperty::create([
            'property_code' => 'HS-LOT-' . $lot->id, 'property_name' => '区画の建売', 'status' => 'construction', 'address' => '松山市石井町1-2-3',
            'land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id,
            'created_by' => $this->user->id,
        ]);
    }

    /** その区画に付く、ほかの注文住宅（契約以降なら区画を取る・見積り以前なら取らない） */
    private function otherOrderOn(ReProcurement $land, ReProcurementLot $lot, string $status): void
    {
        HsCustomOrder::create([
            'order_code' => 'CO-LOT-' . $lot->id, 'order_name' => '勝山の注文住宅', 'status' => $status, 'customer_name' => '大西 花子',
            'land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id,
            'address' => '愛媛県松山市勝山町3-3', 'created_by' => $this->user->id,
        ]);
    }

    /**
     * 3 区画を 不動産の契約・建売（契約の前）・契約の注文住宅 が 1 つずつ取っている土地（選べる区画が無い）。
     *
     * @return array{0: ReProcurement, 1: array<int, ReProcurementLot>}
     */
    private function allTakenLand(array $overrides = []): array
    {
        $land = $this->landProcurement($overrides);
        $lots = [
            $this->procurementLot($land, ['lot_number' => 1]),
            $this->procurementLot($land, ['lot_number' => 2]),
            $this->procurementLot($land, ['lot_number' => 3]),
        ];
        $this->takeByContract($land, $lots[0]);
        $this->takeByProperty($land, $lots[1]);
        $this->otherOrderOn($land, $lots[2], 'contracted');

        return [$land, $lots];
    }

    /** その土地を土地元にしていて、区画を選んでいない注文住宅（既定は見積り） */
    private function lotlessOrder(ReProcurement $land, array $overrides = []): HsCustomOrder
    {
        return $this->customOrder(array_merge([
            'status' => 'estimation',
            'land_source_type' => 'procurement',
            're_procurement_id' => $land->id,
            're_procurement_lot_id' => null,
        ], $overrides))->fresh();
    }

    public function test_the_note_is_returned_when_every_lot_is_taken(): void
    {
        [$land] = $this->allTakenLand();
        $order = $this->lotlessOrder($land);

        $this->assertSame(self::NOTE, HousingProcurementLots::lotlessNote($land, $order));
    }

    /** @return array<string, array{0: string}> */
    public static function freeLotStatuses(): array
    {
        return ['販売中' => ['on_sale'], '未販売' => ['unsold'], '成約' => ['sold'], '商談中' => ['negotiating']];
    }

    /** 住宅事業は区画をステータスで絞らない — 取られていない区画があれば、どのステータスでも選べる */
    #[DataProvider('freeLotStatuses')]
    public function test_no_note_while_a_free_lot_remains(string $status): void
    {
        $land = $this->landProcurement();
        $taken = $this->procurementLot($land, ['lot_number' => 1]);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => $status]);
        $this->takeByContract($land, $taken);
        $order = $this->lotlessOrder($land);

        $this->assertNull(HousingProcurementLots::lotlessNote($land, $order));
    }

    /** 見積り以前の注文住宅は区画を取らない — 付いているだけの区画は空いている */
    public function test_a_lot_held_only_by_an_estimate_is_free(): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land);
        $this->otherOrderOn($land, $lot, 'estimation');
        $order = $this->lotlessOrder($land);

        $this->assertNull(HousingProcurementLots::lotlessNote($land, $order));
    }

    /** @return array<string, array{0: string}> */
    public static function heldLots(): array
    {
        return [
            '同じ土地の区画 1 を選んでいる' => ['same'],
            'ほかの土地の区画を持つ食い違い' => ['other'],
        ];
    }

    /**
     * 区画を選んでいる注文住宅には出さない（区画の欄も隠れない）。
     * ⚠ 「ほかの土地の区画」の形は、選べる区画の一覧が空になる — 「保存済みの区画がある」の条件だけが止める
     */
    #[DataProvider('heldLots')]
    public function test_no_note_for_an_order_that_has_a_lot(string $held): void
    {
        [$land, $lots] = $this->allTakenLand();
        $otherLand = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $otherLot = $this->procurementLot($otherLand, ['lot_number' => 1]);
        $order = $this->lotlessOrder($land, ['re_procurement_lot_id' => $held === 'same' ? $lots[0]->id : $otherLot->id]);

        $this->assertNull(HousingProcurementLots::lotlessNote($land, $order));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function otherLandSources(): array
    {
        return [
            '別の仕入れ案件' => ['procurement', 'other'],
            '分譲地区画（使わない欄に同じ仕入れ案件の id が残る）' => ['project_lot', 'same'],
            'お客様の土地（使わない欄に同じ仕入れ案件の id が残る）' => ['customer_land', 'same'],
        ];
    }

    /** 保存済みの土地元がこの仕入れ案件でなければ出さない（判定に渡す土地は全区画が取られている） */
    #[DataProvider('otherLandSources')]
    public function test_no_note_for_another_land_source(string $type, string $procurement): void
    {
        [$land] = $this->allTakenLand();
        $otherLand = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $order = $this->lotlessOrder($land, [
            'land_source_type' => $type,
            're_procurement_id' => $procurement === 'same' ? $land->id : $otherLand->id,
        ]);
        $this->assertSame([$type, $procurement === 'same' ? $land->id : $otherLand->id],
            [$order->getRawOriginal('land_source_type'), (int) $order->getRawOriginal('re_procurement_id')], 'テストの前提: 土地元がそのまま保存されていない');

        $this->assertNull(HousingProcurementLots::lotlessNote($land, $order));
    }

    /** 区画の無い土地には区画の欄そのものが無い */
    public function test_no_note_for_a_land_without_lots(): void
    {
        $land = $this->landProcurement();
        $order = $this->lotlessOrder($land);

        $this->assertNull(HousingProcurementLots::lotlessNote($land, $order));
    }

    /** @return array<string, array{0: string}> */
    public static function unsavedChanges(): array
    {
        return [
            '区画の id' => ['re_procurement_lot_id'],
            '別の仕入れ案件の id' => ['re_procurement_id'],
            '土地元の種別' => ['land_source_type'],
        ];
    }

    /** 持ち主の「今」は保存済みの値で読む — 保存前の属性だけを変えても、理由は変わらない */
    #[DataProvider('unsavedChanges')]
    public function test_the_saved_link_decides_not_the_unsaved_one(string $attribute): void
    {
        [$land, $lots] = $this->allTakenLand();
        $otherLand = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $order = $this->lotlessOrder($land);

        $order->setAttribute($attribute, match ($attribute) {
            're_procurement_lot_id' => $lots[0]->id,
            're_procurement_id' => $otherLand->id,
            'land_source_type' => 'customer_land',
        });
        $this->assertTrue($order->isDirty($attribute), 'テストの前提: 保存前の属性が変わっていない');

        $this->assertSame(self::NOTE, HousingProcurementLots::lotlessNote($land, $order));
    }

    /** 土地が読み取り専用か（契約以降か）は、この判定では見ない（出すかはコントローラが決める） */
    public function test_the_note_does_not_look_at_the_status(): void
    {
        [$land] = $this->allTakenLand();
        $order = $this->lotlessOrder($land, ['order_code' => 'CO-021', 'status' => 'contracted']);

        $this->assertSame(self::NOTE, HousingProcurementLots::lotlessNote($land, $order));
    }
}
