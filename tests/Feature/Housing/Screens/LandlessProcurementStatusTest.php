<?php

namespace Tests\Feature\Housing\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use Illuminate\Testing\TestResponse;

/**
 * 区画の無い仕入れ案件のステータスを、建売の契約・契約以降の注文住宅でも動かす（設計書 2026-12-04-landless-procurement-claims §4）。
 *
 * 直す前は、区画の無い案件のステータスを動かすのは不動産の契約だけで、建売の契約や注文住宅の「契約」では
 * 案件が「決済完了」のまま動かず、契約の登録画面の選択肢にも出続けた。
 * ⚠ 値は描いた画面のフォームから送る（建売の契約の登録・削除のフォーム・注文住宅は一覧の小窓の JS が組んだ要求）。
 */
class LandlessProcurementStatusTest extends HousingScreenTestCase
{
    private function land(string $status = 'settled'): ReProcurement
    {
        return $this->procurement(['status' => $status]);
    }

    private function buildingOn(ReProcurement $land, string $code = 'HS-001'): HsProperty
    {
        return $this->property(['property_code' => $code, 'land_source_type' => 'procurement', 're_procurement_id' => $land->id]);
    }

    private function orderOn(ReProcurement $land, array $overrides = []): HsCustomOrder
    {
        return $this->customOrder(array_merge(['land_source_type' => 'procurement', 're_procurement_id' => $land->id], $overrides));
    }

    private function statusOf(ReProcurement $land): string
    {
        return $land->fresh()->status->value;
    }

    /** 詳細画面が描いた DELETE のフォームを送る */
    private function deleteFrom(string $show, string $action): TestResponse
    {
        $form = $this->parseForm($this->htmlOf($show), 'action="' . $action . '"');
        $this->assertSame('DELETE', $form['method']);

        return $this->submit($form, $show);
    }

    private function deleteContractOf(HsProperty $property): void
    {
        $this->deleteFrom(route('housing.properties.show', $property), route('housing.contracts.destroy', $property));
    }

    /** 注文住宅の一覧の小窓でステータスを変える（画面の JS が組んだ要求をそのまま送る） */
    private function changeStatusFromList(HsCustomOrder $order, string $value, string $label): TestResponse
    {
        $html = $this->htmlOf(route('housing.custom-orders.index'));
        $steps = 'changeStatus(' . $order->id . ', ' . json_encode($order->order_code) . ', ' . json_encode($value) . ', ' . json_encode($label) . ');';
        $run = $this->driveAlpine($html, 'changeStatus', '({})', $steps);

        return $this->actingAs($this->user)->sendCaptured($run['requests'][0]);
    }

    /** 建売の契約の登録画面から契約を登録する */
    private function registerContract(HsProperty $property): void
    {
        $url = route('housing.contracts.create', $property);
        $buyer = $this->buyer();
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.contracts.store', $property) . '"', 'buyerSelect', '');
        // 買主の選択欄は入れ子の部品。選んだあとの値（customer_id・顧客名）を入れる（HousingBuyerChoiceTest の小窓のテストと同じ形）
        $form = $this->fill($form, ['customer_id' => (string) $buyer->id, 'customer_name' => $buyer->full_name,
            'selling_price_land' => '9000000', 'selling_price_building' => '21000000', 'contract_date' => '2026-10-01']);

        $html = $this->landed($this->submit($form, $url));
        $this->assertFlash($html, 'success', '契約を登録しました。物件のステータスが「成約」に更新されました。');
    }

    // ============================================================
    // 建売の契約
    // ============================================================

    public function test_registering_a_building_contract_marks_the_procurement_sold(): void
    {
        $land = $this->land();
        $property = $this->buildingOn($land);

        $this->registerContract($property);

        $this->assertSame('sold', $this->statusOf($land), '建売の契約を登録しても区画の無い案件が販売済にならない');
    }

    public function test_deleting_the_building_contract_returns_it_to_selling(): void
    {
        $land = $this->land('sold');
        $property = $this->buildingOn($land);
        $this->contract($property, $this->buyer());

        $this->deleteContractOf($property);

        $this->assertSame('selling', $this->statusOf($land), '建売の契約を削除しても案件が販売中に戻らない');
    }

    public function test_deleting_a_contracted_building_returns_it_to_selling(): void
    {
        $land = $this->land('sold');
        $property = $this->buildingOn($land);
        $this->contract($property, $this->buyer());

        $this->deleteFrom(route('housing.properties.show', $property), route('housing.properties.destroy', $property));

        $this->assertSame('selling', $this->statusOf($land), '契約のある建売を削除しても案件が販売中に戻らない');
    }

    /** 契約の前の建売は案件のステータスを動かさない（守り） */
    public function test_a_building_before_contract_does_not_move_the_status(): void
    {
        $land = $this->land();
        $property = $this->buildingOn($land);

        $this->deleteFrom(route('housing.properties.show', $property), route('housing.properties.destroy', $property));

        $this->assertNull(HsProperty::find($property->id));
        $this->assertSame('settled', $this->statusOf($land), '契約の前の建売の削除で案件のステータスが動いた');
    }

    /** 食い違ったデータ（同じ案件に契約のある建売が 2 件）: もう 1 件が残るあいだは販売済のまま */
    public function test_it_stays_sold_while_another_sold_taker_remains(): void
    {
        $land = $this->land('sold');
        $first = $this->buildingOn($land, 'HS-001');
        $second = $this->buildingOn($land, 'HS-002');
        $this->contract($first, $this->buyer());
        $this->contract($second, $this->buyer('佐藤', '花子'));

        $this->deleteContractOf($first);
        $this->assertSame('sold', $this->statusOf($land), '売れたものが残っているのに販売中に戻った');

        $this->deleteContractOf($second);
        $this->assertSame('selling', $this->statusOf($land));
    }

    public function test_a_real_estate_contract_deleted_beside_a_building_contract_keeps_it_sold(): void
    {
        $land = $this->land('sold');
        $property = $this->buildingOn($land);
        $this->contract($property, $this->buyer());
        $contract = ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'buyer_id' => $this->buyer('佐藤', '花子')->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 20000000, 'created_by' => $this->user->id,
        ]);

        $this->deleteFrom(route('realestate.contracts.show', $contract), route('realestate.contracts.destroy', $contract));

        $this->assertNull(ReContract::find($contract->id));
        $this->assertSame('sold', $this->statusOf($land), '契約のある建売が残っているのに不動産の契約の削除で販売中に戻った');
    }

    /** 区画のある土地は今の区画の決まりのまま（区画の無い分岐に入らない・守り） */
    public function test_a_lotted_land_is_left_to_its_lots(): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land);
        $property = $this->property(['land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id]);

        $this->registerContract($property);

        $this->assertSame(['sold', 'sold'], [$lot->fresh()->status->value, $land->fresh()->status->value]);
    }

    // ============================================================
    // 注文住宅
    // ============================================================

    public function test_a_custom_order_entering_and_leaving_contract_moves_the_status(): void
    {
        $land = $this->land();
        $order = $this->orderOn($land, ['status' => 'estimation']);

        $this->changeStatusFromList($order, 'contracted', '契約')->assertOk();
        $this->assertSame('sold', $this->statusOf($land), '注文住宅が契約へ進んでも案件が販売済にならない');

        $this->changeStatusFromList($order->fresh(), 'estimation', '見積り')->assertOk();
        $this->assertSame('selling', $this->statusOf($land), '見積りへ戻しても案件が販売中に戻らない');
    }

    public function test_deleting_a_contracted_custom_order_returns_it_to_selling(): void
    {
        $land = $this->land('sold');
        $order = $this->orderOn($land, ['status' => 'contracted']);

        $this->deleteFrom(route('housing.custom-orders.show', $order), route('housing.custom-orders.destroy', $order));

        $this->assertNull(HsCustomOrder::find($order->id));
        $this->assertSame('selling', $this->statusOf($land), '契約の注文住宅を削除しても案件が販売中に戻らない');
    }
}
