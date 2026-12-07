<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementCost;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 区画の無い仕入れ案件を建売・注文住宅に使ったら、不動産の契約を作らせない（設計書 2026-12-04-landless-procurement-claims-design.md §2）。
 *
 * - 登録・編集画面の仕入れ案件の選択肢に、契約・建売（契約の前から）・契約以降の注文住宅に使われた案件を出さない（今の案件は残す）
 * - 古い画面から送ると「この仕入れ案件は…に紐づいています」で断る（不動産の契約のときは今の 2 件目の文だけを出す。Review Focus 4）
 * - 断られて戻った画面は、取られた案件を選んだままにせず、その案件が自動で入れた物件名・所在地・原価も外す（手で打った値は残す）
 *
 * ⚠ 送る値は描いた画面から取る（Bug #47）。「古い画面」は、何も付いていないあいだに画面を描いてフォームを組み、そのあとで取り手を作ってから送る。
 * ⚠ 案件の原価は 15,000,000（土台）・25,000,000（替え先）と違う値にする（戻した画面で「自動の値のまま」を見分けるため）。
 */
class ContractLandlessProcurementTest extends RealEstateScreenTestCase
{
    private const NOTE = '※ ステータスが「販売中」で、契約・建売・注文住宅に使われていない案件と、販売中・商談中の空いている区画のある土地を表示';

    private const UNIQUE = 'この仕入れ案件にはすでに契約があります。契約の一覧で確かめてください。';

    private function houseWithCost(string $code, string $name, int $cost = 15000000, string $address = '愛媛県松山市勝山町1-1'): ReProcurement
    {
        $procurement = $this->procurement(['procurement_code' => $code, 'property_name' => $name, 'address' => $address]);
        ReProcurementCost::create(['procurement_id' => $procurement->id, 'cost_item_id' => $this->surveyItem->id, 'estimated_amount' => $cost]);

        return $procurement;
    }

    private function buildingOn(ReProcurement $procurement, string $code = 'HS-001'): HsProperty
    {
        return HsProperty::create([
            'property_code' => $code, 'property_name' => '平井 建売 1', 'status' => 'construction',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町2-2', 'created_by' => $this->user->id,
        ]);
    }

    private function orderOn(ReProcurement $procurement, string $status, string $code = 'CO-001'): HsCustomOrder
    {
        return HsCustomOrder::create([
            'order_code' => $code, 'order_name' => '大西 注文 1', 'status' => $status, 'customer_name' => '大西 花子',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町3-3', 'created_by' => $this->user->id,
        ]);
    }

    private function contractOn(ReProcurement $procurement, string $type = 'procurement_house'): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => $type, 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => $procurement->property_name, 'address' => $procurement->address,
            'procurement_id' => $procurement->id, 'procurement_lot_id' => null, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 15000000, 'created_by' => $this->user->id,
        ]);
    }

    private function storeNeedle(): string
    {
        return 'action="' . route('realestate.contracts.store') . '"';
    }

    private function editNeedle(ReContract $contract): string
    {
        return 'action="' . route('realestate.contracts.update', $contract) . '"';
    }

    private function choose(ReProcurement $procurement): string
    {
        return ' data.procurementId = "' . $procurement->id . '"; data.onProcurementChange();';
    }

    /** 登録画面で種別と仕入れ案件を選び、手で土地の契約額・契約日・買主を入れたフォーム */
    private function createForm(string $html, ReProcurement $procurement, string $type = 'procurement_house'): array
    {
        $form = $this->browserForm($html, $this->storeNeedle(), 'contractForm',
            'data.contractType = "' . $type . '"; data.onTypeChange();' . $this->choose($procurement),
            [$this->apiResponse(route('api.realestate.procurement-cost', $procurement))]);

        return $this->fill($form, [
            'contract_date' => '2026-10-01', 'buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_amount_land' => '18000000',
        ]);
    }

    /** 編集画面で仕入れ案件を $to に替え、手で土地の契約額を打ったフォーム */
    private function switchedEditForm(ReContract $contract, ReProcurement $to): array
    {
        $form = $this->browserForm($this->htmlOf(route('realestate.contracts.edit', $contract)), $this->editNeedle($contract), 'contractEditForm',
            $this->choose($to), [$this->apiResponse(route('api.realestate.procurement-cost', $to))]);

        return $this->fill($form, ['contract_amount_land' => '18000000']);
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: mixed} 仕入れ案件・物件名・所在地・原価・土地の契約額 */
    private function procurementFields(array $form): array
    {
        $fields = $form['fields'];

        return [$fields['procurement_id'] ?? null, $fields['property_name'] ?? null, $fields['address'] ?? null, $fields['cost_amount'] ?? null, $fields['contract_amount_land'] ?? null];
    }

    private function refusalFor(string $taker): string
    {
        return "この仕入れ案件は{$taker}に紐づいています。ほかの仕入れ案件を選んでください。";
    }

    // ============================================================
    // 選択肢
    // ============================================================

    /** @return array<string, array{0: string, 1: bool}> 取り手・区画の無い土地か */
    public static function takers(): array
    {
        return [
            '契約の前の建売' => ['building', false],
            '契約の注文住宅' => ['contracted_order', false],
            '区画の無い土地の建売' => ['building', true],
        ];
    }

    #[DataProvider('takers')]
    public function test_a_procurement_taken_by_a_building_is_not_offered(string $taker, bool $land): void
    {
        $taken = $land
            ? $this->landProcurement(['procurement_code' => 'RE-PRC-001', 'property_name' => '取られた土地'])
            : $this->houseWithCost('RE-PRC-001', '取られた家');
        $free = $this->houseWithCost('RE-PRC-002', '空いている家');
        $taker === 'building' ? $this->buildingOn($taken) : $this->orderOn($taken, 'contracted');

        $html = $this->htmlOf(route('realestate.contracts.create'));

        $this->assertStringContainsString('<option value="' . $free->id . '">RE-PRC-002 空いている家</option>', $html, 'テストの前提（空いている案件は出る）');
        $this->assertStringNotContainsString('<option value="' . $taken->id . '">', $html, '建売・注文住宅に使われた案件が選択肢に出ている');
    }

    public function test_an_estimate_does_not_take_the_procurement(): void
    {
        $procurement = $this->houseWithCost('RE-PRC-001', '見積りだけの家');
        $this->orderOn($procurement, 'estimation');

        $html = $this->htmlOf(route('realestate.contracts.create'));

        $this->assertStringContainsString('<option value="' . $procurement->id . '">RE-PRC-001 見積りだけの家</option>', $html, '見積りの注文住宅だけの案件が選択肢から消えた');
    }

    public function test_the_note_names_buildings_and_orders(): void
    {
        $html = $this->htmlOf(route('realestate.contracts.create'));

        $this->assertStringContainsString('<div class="fg-note">' . self::NOTE . '</div>', $html);
    }

    // ============================================================
    // 保存（古い画面）
    // ============================================================

    public function test_saving_from_a_stale_screen_is_refused(): void
    {
        $procurement = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $url = route('realestate.contracts.create');
        $stale = $this->createForm($this->htmlOf($url), $procurement);
        $this->buildingOn($procurement);   // 開いたあとで、建売がこの案件を使った

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, $this->refusalFor('建売物件「HS-001 平井 建売 1」'));
        $this->assertSame(0, ReContract::count());
    }

    /** Review Focus 4: 不動産の契約が付いた案件は、今の 2 件目の文だけを出す（新しい断りを重ねない） */
    public function test_a_real_estate_contract_keeps_the_unique_message_alone(): void
    {
        $procurement = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $url = route('realestate.contracts.create');
        $stale = $this->createForm($this->htmlOf($url), $procurement);
        // 開いたあとで、不動産の契約と建売の両方が付いた（食い違ったデータ）
        $this->contractOn($procurement);
        $this->buildingOn($procurement);

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, self::UNIQUE);
        $this->assertStringNotContainsString('この仕入れ案件は', $html, '2 件目の文に新しい断りが重なった');
        $this->assertSame(1, ReContract::count());
    }

    /** Review Focus 1: 今の案件は、あとから建売にも使われた食い違ったデータでも、選択肢に残してそのまま保存できる（Bug #130） */
    public function test_the_edit_screen_keeps_the_current_procurement(): void
    {
        $procurement = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $contract = $this->contractOn($procurement);
        $this->buildingOn($procurement);
        $url = route('realestate.contracts.edit', $contract);

        $html = $this->htmlOf($url);

        $this->assertStringContainsString('<option value="' . $procurement->id . '" selected>RE-PRC-001 勝山の家</option>', $html, '今の案件が選択肢から消えた');
        $form = $this->fill($this->browserForm($html, $this->editNeedle($contract), 'contractEditForm'), ['memo' => '鍵は 2 本']);
        $this->assertSame([(string) $procurement->id, '勝山の家', '愛媛県松山市勝山町1-1', '15000000', '20000000'], $this->procurementFields($form));

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '契約情報を更新しました。');
        $this->assertSame([$procurement->id, '鍵は 2 本'], [$contract->fresh()->procurement_id, $contract->fresh()->memo]);
    }

    public function test_moving_to_a_taken_procurement_on_edit_is_refused(): void
    {
        $current = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $other = $this->houseWithCost('RE-PRC-002', '石井の家', 25000000, '愛媛県松山市石井町5-5');
        $contract = $this->contractOn($current);
        $url = route('realestate.contracts.edit', $contract);
        $stale = $this->switchedEditForm($contract, $other);
        $this->buildingOn($other);   // 開いたあとで、建売が替え先の案件を使った

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, $this->refusalFor('建売物件「HS-001 平井 建売 1」'));
        $this->assertSame([$current->id, '勝山の家'], [$contract->fresh()->procurement_id, $contract->fresh()->property_name]);
    }

    // ============================================================
    // 断られて戻った画面
    // ============================================================

    public function test_the_returned_screen_drops_the_taken_procurement(): void
    {
        $procurement = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $url = route('realestate.contracts.create');
        $stale = $this->createForm($this->htmlOf($url), $procurement);
        $this->assertSame([(string) $procurement->id, '勝山の家', '愛媛県松山市勝山町1-1', '15000000', '18000000'], $this->procurementFields($stale), 'テストの前提');
        $this->buildingOn($procurement);

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, $this->refusalFor('建売物件「HS-001 平井 建売 1」'));

        // 戻った画面はそのまま組める（x-model の値が選択肢に無い形にしない）。取られた案件の自動の値は外し、手で打った値は残す
        $again = $this->browserForm($html, $this->storeNeedle(), 'contractForm');
        $this->assertSame(['', '', '', '', '18000000'], $this->procurementFields($again), '戻った画面が取られた案件（か、その案件の自動の値）を残している');
    }

    public function test_the_returned_edit_screen_drops_a_taken_procurement(): void
    {
        $current = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $other = $this->houseWithCost('RE-PRC-002', '石井の家', 25000000, '愛媛県松山市石井町5-5');
        $contract = $this->contractOn($current);
        $url = route('realestate.contracts.edit', $contract);
        $stale = $this->switchedEditForm($contract, $other);
        $this->assertSame([(string) $other->id, '石井の家', '愛媛県松山市石井町5-5', '25000000', '18000000'], $this->procurementFields($stale), 'テストの前提');
        $this->buildingOn($other);

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, $this->refusalFor('建売物件「HS-001 平井 建売 1」'));

        // 今の案件へは戻さず空（選び直してもらう）。替え先の案件が自動で入れた値は外し、手で打った値は残す
        $again = $this->browserForm($html, $this->editNeedle($contract), 'contractEditForm');
        $this->assertSame(['', '', '', '', '18000000'], $this->procurementFields($again), '戻った画面が取られた案件（か、その案件の自動の値）を残している');
    }

    /** 変異 J3c: 断られて戻った登録画面は、取られた案件の自動の値だけを外し、手で打ち直した原価は残す（物件名・所在地は案件から入る hidden） */
    public function test_the_returned_screen_keeps_a_hand_typed_cost(): void
    {
        $procurement = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $url = route('realestate.contracts.create');
        $stale = $this->fill($this->createForm($this->htmlOf($url), $procurement), ['cost_amount' => '14000000']);
        $this->buildingOn($procurement);

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, $this->refusalFor('建売物件「HS-001 平井 建売 1」'));

        $again = $this->browserForm($html, $this->storeNeedle(), 'contractForm');
        $this->assertSame(['', '', '', '14000000', '18000000'], $this->procurementFields($again), '戻った画面が手で打った原価まで外した');
    }

    /** 変異 J3e: 編集画面でも、替え先の案件の自動の値だけを外し、手で打ち直した原価は残す */
    public function test_the_returned_edit_screen_keeps_a_hand_typed_cost(): void
    {
        $current = $this->houseWithCost('RE-PRC-001', '勝山の家');
        $other = $this->houseWithCost('RE-PRC-002', '石井の家', 25000000, '愛媛県松山市石井町5-5');
        $contract = $this->contractOn($current);
        $url = route('realestate.contracts.edit', $contract);
        $stale = $this->fill($this->switchedEditForm($contract, $other), ['cost_amount' => '24000000']);
        $this->buildingOn($other);

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, $this->refusalFor('建売物件「HS-001 平井 建売 1」'));

        $again = $this->browserForm($html, $this->editNeedle($contract), 'contractEditForm');
        $this->assertSame(['', '', '', '24000000', '18000000'], $this->procurementFields($again), '戻った画面が手で打った原価まで外した');
    }
}
