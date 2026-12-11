<?php

namespace Tests\Feature\RealEstate;

use App\Models\HsContract;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Models\ReProject;
use App\Models\ReProjectLot;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase;

/**
 * 紐付けが外れた区画は、案件のステータスに合わせて未販売か販売中に戻る（案件が販売中・販売済なら販売中、それ以外は未販売）。
 * 戻すきっかけは、契約の削除・区画の付け替え・建売の契約の削除・注文住宅を契約より前へ戻す・契約以降の注文住宅の削除。
 * ⚠ 送り方は各画面が描いたフォーム（小窓は画面の JS が組んだ PATCH）。
 */
class LotReleaseTest extends RealEstateScreenTestCase
{
    // ============================================================
    // 部品（markReleased）
    // ============================================================

    public static function landStatuses(): array
    {
        return [
            '決済完了' => ['settled', 'unsold', 'settled'],
            '情報入手' => ['info_obtained', 'unsold', 'info_obtained'],
            '販売中' => ['selling', 'on_sale', 'selling'],
            '販売済' => ['sold', 'on_sale', 'selling'],
            '不成約' => ['lost', 'unsold', 'lost'],
        ];
    }

    #[DataProvider('landStatuses')]
    public function test_a_released_land_lot_follows_the_case_status(string $caseStatus, string $lotExpected, string $caseExpected): void
    {
        $land = $this->landProcurement(['status' => $caseStatus]);
        $lot = $this->procurementLot($land, ['status' => 'sold']);

        ReProcurementLot::markReleased($lot->id);

        $this->assertSame([$lotExpected, $caseExpected], [$lot->fresh()->status->value, $land->fresh()->status->value]);
    }

    public static function projectStatuses(): array
    {
        return [
            '決済完了' => ['settled', 'unsold', 'settled'],
            '販売中' => ['selling', 'on_sale', 'selling'],
            '販売済' => ['sold_out', 'on_sale', 'selling'],
            '不成立' => ['lost', 'unsold', 'lost'],
        ];
    }

    #[DataProvider('projectStatuses')]
    public function test_a_released_project_lot_follows_the_case_status(string $caseStatus, string $lotExpected, string $caseExpected): void
    {
        $project = $this->project(['status' => $caseStatus]);
        $lot = $this->lot($project, 1, 12000000, 'sold');

        ReProjectLot::markReleased($lot->id);

        $this->assertSame([$lotExpected, $caseExpected], [$lot->fresh()->status->value, $project->fresh()->status->value]);
    }

    public function test_releasing_nothing_does_nothing(): void
    {
        $land = $this->landProcurement(['status' => 'settled']);
        $lot = $this->procurementLot($land, ['status' => 'sold']);
        $project = $this->project(['status' => 'settled']);
        $projectLot = $this->lot($project, 1, 12000000, 'sold');

        ReProcurementLot::markReleased(null);
        ReProcurementLot::markReleased(999999);
        ReProjectLot::markReleased(null);
        ReProjectLot::markReleased(999999);

        $this->assertSame(['sold', 'sold'], [$lot->fresh()->status->value, $projectLot->fresh()->status->value]);
        $this->assertSame(['settled', 'settled'], [$land->fresh()->status->value, $project->fresh()->status->value]);
    }

    // ============================================================
    // 呼び出し側（経路ごと）
    // ============================================================

    private function reContract(array $extra): ReContract
    {
        return ReContract::create($extra + [
            'department' => 'realestate', 'status' => 'contracted', 'contract_date' => '2026-09-01', 'property_name' => '契約の区画',
            'buyer_id' => $this->buyer()->id, 'contract_amount_land' => 12000000, 'cost_amount' => 9000000, 'created_by' => $this->user->id,
        ]);
    }

    private function deleteContract(ReContract $contract): void
    {
        $show = route('realestate.contracts.show', $contract);
        $form = $this->parseForm($this->htmlOf($show), 'action="' . route('realestate.contracts.destroy', $contract) . '"');
        $this->submit($form, $show);
    }

    private function hsProperty(array $extra): HsProperty
    {
        $property = HsProperty::create($extra + [
            'property_code' => 'HS-001', 'property_name' => '平井 建売 1', 'status' => 'design',
            'address' => '愛媛県松山市平井町1-3', 'created_by' => $this->user->id,
        ]);
        $buyer = $this->buyer();
        HsContract::create([
            'property_id' => $property->id, 'customer_id' => $buyer->id, 'customer_name' => $buyer->full_name,
            'selling_price_land' => 10000000, 'selling_price_building' => 20000000, 'tax_rate' => 10,
            'contract_date' => '2026-09-01', 'created_by' => $this->user->id,
        ]);

        return $property;
    }

    private function hsOrder(array $extra): HsCustomOrder
    {
        return HsCustomOrder::create($extra + [
            'order_code' => 'CO-001', 'order_name' => '山田邸 新築工事', 'status' => 'contracted',
            'customer_name' => '山田 太郎', 'address' => '愛媛県松山市平井町1-2', 'tax_rate' => 10, 'created_by' => $this->user->id,
        ]);
    }

    /** @return array{0: string, 1: string} 土地の区画・分譲地の区画のステータス */
    public static function beforeAndAfterSelling(): array
    {
        return [
            '決済完了' => ['settled', 'unsold'],
            '販売中' => ['selling', 'on_sale'],
        ];
    }

    #[DataProvider('beforeAndAfterSelling')]
    public function test_deleting_a_land_lot_contract_releases_the_lot_by_case_status(string $caseStatus, string $expected): void
    {
        $land = $this->landProcurement(['status' => $caseStatus]);
        $lot = $this->procurementLot($land, ['status' => 'sold']);
        $contract = $this->reContract(['contract_type' => 'procurement_land', 'procurement_id' => $land->id, 'procurement_lot_id' => $lot->id]);

        $this->deleteContract($contract);

        $this->assertNull(ReContract::find($contract->id));
        $this->assertSame($expected, $lot->fresh()->status->value);
    }

    #[DataProvider('beforeAndAfterSelling')]
    public function test_deleting_a_subdivision_contract_releases_the_lot_by_case_status(string $caseStatus, string $expected): void
    {
        $project = $this->project(['status' => $caseStatus]);
        $lot = $this->lot($project, 1, 12000000, 'sold');
        $contract = $this->reContract(['contract_type' => 'subdivision_lot', 'project_id' => $project->id, 'lot_id' => $lot->id]);

        $this->deleteContract($contract);

        $this->assertNull(ReContract::find($contract->id));
        $this->assertSame($expected, $lot->fresh()->status->value);
    }

    public function test_switching_a_land_lot_releases_the_old_lot_and_sells_the_new_one(): void
    {
        $land = $this->landProcurement(['status' => 'selling']);
        $old = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
        $new = $this->procurementLot($land, ['lot_number' => 2]);
        $contract = $this->reContract(['contract_type' => 'procurement_land', 'procurement_id' => $land->id, 'procurement_lot_id' => $old->id]);
        $url = route('realestate.contracts.edit', $contract);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm',
            ' data.procurementLotId = "' . $new->id . '"; data.onProcurementLotChange();');
        $this->assertSame((string) $new->id, $form['fields']['procurement_lot_id'] ?? null, 'テストの前提: 新しい区画を選べていない');

        $this->submit($form, $url);

        $this->assertSame($new->id, $contract->fresh()->procurement_lot_id);
        $this->assertSame(['on_sale', 'sold'], [$old->fresh()->status->value, $new->fresh()->status->value]);
    }

    public function test_switching_a_project_lot_releases_the_old_lot_and_sells_the_new_one(): void
    {
        $project = $this->project(['status' => 'selling']);
        $old = $this->lot($project, 1, 12000000, 'sold');
        $new = $this->lot($project, 2, 11000000);
        $contract = $this->reContract(['contract_type' => 'subdivision_lot', 'project_id' => $project->id, 'lot_id' => $old->id]);
        $url = route('realestate.contracts.edit', $contract);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm', 'data.lotId = "' . $new->id . '";');
        $this->assertSame((string) $new->id, $form['fields']['lot_id'], 'テストの前提: 新しい区画を選べていない');

        $this->submit($form, $url);

        $this->assertSame($new->id, $contract->fresh()->lot_id);
        $this->assertSame(['on_sale', 'sold'], [$old->fresh()->status->value, $new->fresh()->status->value]);
    }

    private function deleteProperty(HsProperty $property): void
    {
        $show = route('housing.properties.show', $property);
        $form = $this->parseForm($this->htmlOf($show), 'action="' . route('housing.contracts.destroy', $property) . '"');
        $this->submit($form, $show);
    }

    #[DataProvider('beforeAndAfterSelling')]
    public function test_deleting_a_building_contract_releases_both_kinds_of_lot_by_case_status(string $caseStatus, string $expected): void
    {
        $land = $this->landProcurement(['status' => $caseStatus]);
        $landLot = $this->procurementLot($land, ['status' => 'sold']);
        $landBuilding = $this->hsProperty(['land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $landLot->id]);

        $project = $this->project(['status' => $caseStatus]);
        $projectLot = $this->lot($project, 1, 12000000, 'sold');
        $projectBuilding = $this->hsProperty(['property_code' => 'HS-002', 'land_source_type' => 'project_lot', 're_project_lot_id' => $projectLot->id]);

        $this->deleteProperty($landBuilding);
        $this->deleteProperty($projectBuilding);

        $this->assertSame([$expected, $expected], [$landLot->fresh()->status->value, $projectLot->fresh()->status->value]);
    }

    /** 一覧の小窓のステップバーでステータスを変える（画面の JS が組んだ PATCH をそのまま送る） */
    private function changeStatusFromList(HsCustomOrder $order, string $value, string $label): void
    {
        $html = $this->htmlOf(route('housing.custom-orders.index'));
        $steps = 'changeStatus(' . $order->id . ', ' . json_encode($order->order_code) . ', ' . json_encode($value) . ', ' . json_encode($label) . ');';
        $run = $this->driveAlpine($html, 'changeStatus', '({})', $steps);
        $this->assertSame(['PATCH', route('housing.custom-orders.update-status', $order)], [$run['requests'][0]['method'], $run['requests'][0]['url']]);

        $this->actingAs($this->user)->sendCaptured($run['requests'][0]);
    }

    #[DataProvider('beforeAndAfterSelling')]
    public function test_putting_an_order_back_before_the_contract_releases_both_kinds_of_lot_by_case_status(string $caseStatus, string $expected): void
    {
        $land = $this->landProcurement(['status' => $caseStatus]);
        $landLot = $this->procurementLot($land, ['status' => 'sold']);
        $landOrder = $this->hsOrder(['land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $landLot->id]);

        $project = $this->project(['status' => $caseStatus]);
        $projectLot = $this->lot($project, 1, 12000000, 'sold');
        $projectOrder = $this->hsOrder(['order_code' => 'CO-002', 'land_source_type' => 'project_lot', 're_project_lot_id' => $projectLot->id]);

        $this->changeStatusFromList($landOrder, 'estimation', '見積り');
        $this->changeStatusFromList($projectOrder, 'estimation', '見積り');

        $this->assertSame(['estimation', 'estimation'], [$landOrder->fresh()->status->value, $projectOrder->fresh()->status->value], 'テストの前提: 見積りへ戻せていない');
        $this->assertSame([$expected, $expected], [$landLot->fresh()->status->value, $projectLot->fresh()->status->value]);
    }

    public function test_deleting_a_contracted_order_releases_both_kinds_of_lot_by_case_status(): void
    {
        $land = $this->landProcurement(['status' => 'selling']);
        $landLot = $this->procurementLot($land, ['status' => 'sold']);
        $landOrder = $this->hsOrder(['land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $landLot->id]);

        $project = $this->project(['status' => 'selling']);
        $projectLot = $this->lot($project, 1, 12000000, 'sold');
        $projectOrder = $this->hsOrder(['order_code' => 'CO-002', 'land_source_type' => 'project_lot', 're_project_lot_id' => $projectLot->id]);

        foreach ([$landOrder, $projectOrder] as $order) {
            $show = route('housing.custom-orders.show', $order);
            $form = $this->parseForm($this->htmlOf($show), 'action="' . route('housing.custom-orders.destroy', $order) . '"');
            $this->submit($form, $show);
        }

        $this->assertSame(0, HsCustomOrder::count());
        $this->assertSame(['on_sale', 'on_sale'], [$landLot->fresh()->status->value, $projectLot->fresh()->status->value]);
    }
}
