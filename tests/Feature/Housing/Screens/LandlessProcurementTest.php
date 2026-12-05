<?php

namespace Tests\Feature\Housing\Screens;

use App\Models\Buyer;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 区画の無い仕入れ案件を、建売と注文住宅（と不動産の契約）が二重に取らない（設計書 2026-12-04-landless-procurement-claims §2・§3）。
 *
 * - 取るものは 不動産の契約・建売（契約の前から）・契約以降の注文住宅。見積り以前の注文住宅は取らない
 * - 取られた案件は建売・注文住宅の登録画面と、契約一覧から開く注文住宅の契約の編集の選択肢に出さない（今の案件は残す）
 * - 保存・一覧の小窓は、新しく選ぶ・変える（注文住宅は「契約」へ進める）ときだけ断る。今の案件のままの保存は断らない（Bug #130）
 *
 * ⚠ 送る値は描いた画面のフォームから取る（Bug #47）。「古い画面」は、取られていない状態で画面を描いてフォームを組み、
 *   そのあとで取るものを作ってから送る。
 */
class LandlessProcurementTest extends HousingScreenTestCase
{
    private const TAKEN_BY_BUILDING = 'この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。';

    private function buildingOn(ReProcurement $land, string $code = 'HS-001', string $name = '平井 建売 1'): HsProperty
    {
        return $this->property(['property_code' => $code, 'property_name' => $name, 'land_source_type' => 'procurement', 're_procurement_id' => $land->id]);
    }

    private function orderOn(ReProcurement $land, array $overrides = []): HsCustomOrder
    {
        return $this->customOrder(array_merge(['land_source_type' => 'procurement', 're_procurement_id' => $land->id], $overrides));
    }

    private function contractOn(ReProcurement $land): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'contract_amount_land' => 10000000, 'cost_amount' => 10000000,
            'created_by' => $this->user->id,
        ]);
    }

    private function selectProcurement(ReProcurement $land): string
    {
        return 'data.landSourceType = "procurement"; data.onSourceTypeChange(); data.selectedProcurementId = "' . $land->id . '"; data.onProcurementChange();';
    }

    /** 建売の登録画面で $land を選んだあとのフォーム（古い画面にするときは、このあとで取るものを作る） */
    private function propertyCreateForm(ReProcurement $land): array
    {
        return $this->browserForm($this->htmlOf(route('housing.properties.create')), 'action="' . route('housing.properties.store') . '"', 'housingPropertyForm',
            $this->selectProcurement($land), [$this->apiResponse(route('api.housing.procurement-info', $land))]);
    }

    /** 注文住宅の登録画面で買主と $land を選んだあとのフォーム */
    private function orderCreateForm(ReProcurement $land, Buyer $buyer, string $status): array
    {
        $form = $this->composedForm($this->htmlOf(route('housing.custom-orders.create')), route('housing.custom-orders.store'), 'customOrderForm', null,
            ['buyerSelect' => $this->chooseBuyer($buyer)], $this->selectProcurement($land), [$this->apiResponse(route('api.housing.procurement-info', $land))]);

        return $this->fill($form, ['order_name' => '佐藤邸 新築工事', 'status' => $status]);
    }

    /** 注文住宅の一覧の小窓でステータスを変える（画面の JS が組んだ PATCH をそのまま送り、応答を JS に戻す） */
    private function changeStatusFromList(HsCustomOrder $order, string $value, string $label): array
    {
        $html = $this->htmlOf(route('housing.custom-orders.index'));
        $steps = 'changeStatus(' . $order->id . ', ' . json_encode($order->order_code) . ', ' . json_encode($value) . ', ' . json_encode($label) . ');';

        $run = $this->driveAlpine($html, 'changeStatus', '({})', $steps);
        $this->assertSame(['PATCH', route('housing.custom-orders.update-status', $order)], [$run['requests'][0]['method'], $run['requests'][0]['url']]);
        $response = $this->actingAs($this->user)->sendCaptured($run['requests'][0]);

        return [$response, $this->driveAlpine($html, 'changeStatus', '({})', $steps, [$this->asFetchResponse($response)])];
    }

    /** 契約の編集の画面が保存に要る項目（契約日・金額）を持つ注文住宅 */
    private function orderForContractEdit(ReProcurement $land, array $overrides = []): HsCustomOrder
    {
        return $this->orderOn($land, array_merge([
            'contract_date' => '2026-09-10', 'building_contract_price' => 25000000, 'building_cost' => 20000000,
            'land_cost' => 5000000, 'is_land_cost_manual' => false,
        ], $overrides));
    }

    private function contractEditForm(HsCustomOrder $order, string $html, string $js = ''): array
    {
        return $this->composedForm($html, route('housing.contracts.update-custom-order', $order), 'customOrderEditForm', null,
            ['datePicker' => '', 'buyerSelect' => ''], $js);
    }

    /** @return array<int, int> 契約の編集の仕入れ案件の選択肢の id（空の選択肢を除く） */
    private function procurementOptionIds(string $html): array
    {
        $this->assertSame(1, preg_match('/<select name="re_procurement_id" class="hc-select"[^>]*>(.*?)<\/select>/su', $html, $m), '契約の編集に仕入れ案件の選択欄が無い');
        preg_match_all('/<option value="(\d+)"/u', $m[1], $values);

        return array_map('intval', $values[1]);
    }

    /** 登録画面の JS の仕入れ案件の選択肢の id */
    private function offeredOnCreate(string $routeName, string $factory): array
    {
        $run = $this->driveAlpine($this->htmlOf(route($routeName)), $factory, $factory . '()', '', evaluate: ['data.procurements.map(function (p) { return p.id; })']);

        return $run['evaluated'][0];
    }

    // ============================================================
    // 選択肢
    // ============================================================

    /** @return array<string, array{0: string, 1: string}> 取るもの・取られる案件の種類 */
    public static function takers(): array
    {
        return [
            '建売' => ['building', 'house'],
            '区画の無い土地の建売' => ['building', 'land'],
            '契約の注文住宅' => ['order', 'house'],
            '不動産の契約' => ['contract', 'house'],
        ];
    }

    #[DataProvider('takers')]
    public function test_a_taken_procurement_is_not_offered_to_buildings_and_orders(string $taker, string $kind): void
    {
        $taken = $kind === 'land'
            ? $this->landProcurement(['procurement_code' => 'RE-PRC-001'])
            : $this->procurement(['procurement_code' => 'RE-PRC-001']);
        $free = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '空いている案件']);
        match ($taker) {
            'building' => $this->buildingOn($taken),
            'order' => $this->orderOn($taken, ['order_code' => 'CO-009', 'status' => 'contracted']),
            'contract' => $this->contractOn($taken),
        };
        // 契約の編集に使う、空いている案件の見積り
        $estimate = $this->orderForContractEdit($free, ['order_code' => 'CO-001', 'status' => 'estimation']);

        $this->assertSame([$free->id], $this->offeredOnCreate('housing.properties.create', 'housingPropertyForm'), '建売の登録画面に取られた案件が出ている');
        $this->assertSame([$free->id], $this->offeredOnCreate('housing.custom-orders.create', 'customOrderForm'), '注文住宅の登録画面に取られた案件が出ている');
        $ids = $this->procurementOptionIds($this->htmlOf(route('housing.contracts.edit-custom-order', $estimate)));
        $this->assertNotContains($taken->id, $ids, '契約の編集に取られた案件が出ている');
        $this->assertContains($free->id, $ids);
    }

    public function test_an_estimate_keeps_its_procurement_offered(): void
    {
        $land = $this->procurement();
        $this->orderOn($land, ['order_code' => 'CO-001', 'status' => 'estimation']);

        $this->assertSame([$land->id], $this->offeredOnCreate('housing.properties.create', 'housingPropertyForm'));
        $this->assertSame([$land->id], $this->offeredOnCreate('housing.custom-orders.create', 'customOrderForm'));
    }

    // ============================================================
    // 保存（古い画面・手で組んだ送信）
    // ============================================================

    public function test_registering_a_second_building_from_a_stale_screen_is_refused(): void
    {
        $land = $this->procurement();
        $url = route('housing.properties.create');
        $stale = $this->fill($this->propertyCreateForm($land), ['property_name' => '平井 建売 2']);
        $this->buildingOn($land);

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertSame(1, HsProperty::count(), '2 件目の建売ができた');
    }

    /** Review Focus 3: 番号を「+N」で送っても断りをすり抜けない */
    public function test_a_plus_sign_id_does_not_bypass(): void
    {
        $land = $this->procurement();
        $url = route('housing.properties.create');
        $stale = $this->fill($this->propertyCreateForm($land), ['property_name' => '平井 建売 2']);
        $this->buildingOn($land);
        $stale['fields']['re_procurement_id'] = '+' . $land->id;

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertSame(1, HsProperty::count());
    }

    public function test_a_contracted_order_from_a_stale_screen_is_refused(): void
    {
        $land = $this->procurement();
        $url = route('housing.custom-orders.create');
        $stale = $this->orderCreateForm($land, $this->buyer('佐藤', '花子'), 'contracted');
        $this->buildingOn($land);

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertSame(0, HsCustomOrder::count());
    }

    /** Review Focus 2: 見積りは取らないので共有できる。ただし取られた案件を新しく選ぶのは断る */
    public function test_an_estimate_order_can_share_but_cannot_newly_take(): void
    {
        $land = $this->procurement();
        $url = route('housing.custom-orders.create');

        // 見積りどうし（取るものの無い案件に見積り 2 件）
        $this->orderOn($land, ['order_code' => 'CO-001', 'status' => 'estimation']);
        $form = $this->orderCreateForm($land, $this->buyer('佐藤', '花子'), 'estimation');
        $html = $this->landed($this->submit($form, $url));
        $this->assertStringNotContainsString('この仕入れ案件は', $html);
        $this->assertSame(2, HsCustomOrder::count(), '見積りどうしが登録できない');
        $this->flushSession();

        // 建売に取られた案件を、古い画面から見積りで新しく選ぶ
        $other = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '別の案件']);
        $stale = $this->orderCreateForm($other, $this->buyer('高橋', '一郎'), 'estimation');
        $this->buildingOn($other);

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertSame(2, HsCustomOrder::count());
    }

    public function test_an_estimate_entering_contract_on_the_list_is_refused(): void
    {
        $land = $this->procurement();
        $order = $this->orderOn($land, ['status' => 'estimation']);
        $this->buildingOn($land); // 食い違ったデータ（建売と見積りが同じ案件）

        [$response, $after] = $this->changeStatusFromList($order, 'contracted', '契約');

        $response->assertStatus(422);
        $this->assertSame(['success' => false, 'message' => self::TAKEN_BY_BUILDING], $response->json());
        $this->assertSame([self::TAKEN_BY_BUILDING], $after['alerts'], '小窓が理由の文を 1 つだけ出していない');
        $this->assertSame('estimation', $order->fresh()->status->value);
    }

    public function test_an_estimate_entering_contract_on_the_edit_screen_is_refused(): void
    {
        $land = $this->procurement();
        $order = $this->orderOn($land, ['status' => 'estimation']);
        $this->buildingOn($land);
        $edit = route('housing.custom-orders.edit', $order);
        $form = $this->fill($this->customOrderEditForm($order), ['status' => 'contracted']);

        $html = $this->landed($this->submit($form, $edit));

        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertSame('estimation', $order->fresh()->status->value);
    }

    /** Review Focus 1: 同じ案件に取るものが 2 件ある食い違ったデータでも、今の案件のまま何も変えずに保存できる */
    public function test_the_current_procurement_stays_on_every_edit_screen(): void
    {
        $land = $this->procurement();
        $first = $this->buildingOn($land);
        $this->buildingOn($land, 'HS-002', '平井 建売 2');

        // 建売の編集
        $url = route('housing.properties.edit', $first);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $first) . '"', 'housingPropertyForm');
        $html = $this->landed($this->submit($this->fill($form, ['notes' => '鍵は 2 本']), $url));
        $this->assertFlash($html, 'success', '建売物件「HS-001」を更新しました。');
        $this->assertSame('鍵は 2 本', $first->fresh()->notes);
        $this->flushSession();

        // 注文住宅の編集（見積り・同じ案件）
        $estimate = $this->orderOn($land, ['order_code' => 'CO-001', 'status' => 'estimation']);
        $url = route('housing.custom-orders.edit', $estimate);
        $html = $this->landed($this->submit($this->fill($this->customOrderEditForm($estimate), ['notes' => '見積り中']), $url));
        $this->assertErrorFree($html);
        $this->assertSame('見積り中', $estimate->fresh()->notes);
        $this->flushSession();

        // 契約一覧から開く注文住宅の契約の編集（契約の注文住宅と建売が同じ案件）
        $contracted = $this->orderForContractEdit($land, ['order_code' => 'CO-002', 'status' => 'contracted']);
        $url = route('housing.contracts.edit-custom-order', $contracted);
        // 契約済みの土地は読み取り専用（選択欄は無い）。選択欄のある見積りの契約の編集では、今の案件が選択肢に残る
        $estimateOnLand = $this->orderForContractEdit($land, ['order_code' => 'CO-003', 'status' => 'estimation']);
        $this->assertContains($land->id, $this->procurementOptionIds($this->htmlOf(route('housing.contracts.edit-custom-order', $estimateOnLand))), '契約の編集で今の案件が選択肢から消えた');
        $html = $this->landed($this->submit($this->fill($this->contractEditForm($contracted, $this->htmlOf($url)), ['notes' => '契約済み']), $url));
        $this->assertErrorFree($html);
        $this->assertSame([$land->id, '契約済み'], [$contracted->fresh()->re_procurement_id, $contracted->fresh()->notes]);
    }

    public function test_moving_an_order_to_a_taken_procurement_on_the_contract_list_is_refused(): void
    {
        $free = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '空いている案件']);
        $order = $this->orderForContractEdit($free, ['status' => 'estimation']);
        $url = route('housing.contracts.edit-custom-order', $order);
        $stale = $this->contractEditForm($order, $this->htmlOf($url));
        $taken = $this->procurement();
        $this->buildingOn($taken);
        $stale['fields']['re_procurement_id'] = (string) $taken->id;

        $html = $this->landed($this->submit($stale, $url));

        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertSame($free->id, $order->fresh()->re_procurement_id);
    }

    // ============================================================
    // 断られて戻った画面（取られた案件を選んだままにしない。Top trap #3）
    // ============================================================

    public function test_the_returned_building_screen_drops_the_taken_procurement(): void
    {
        $land = $this->costedProcurement(); // 原価あり＝取られた案件を選んだままなら土地原価が計算できる（7,850,000）
        $url = route('housing.properties.create');
        $stale = $this->fill($this->propertyCreateForm($land), ['property_name' => '平井 建売 2']);
        $this->buildingOn($land);

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertErrorUnderProcurement($html, '<p class="text-xs text-red-600 mt-1">');

        $returned = $this->browserForm($html, 'action="' . route('housing.properties.store') . '"', 'housingPropertyForm');
        $this->assertSame('', (string) $returned['fields']['re_procurement_id'], '取られた案件が選ばれたまま戻った');
        $run = $this->driveAlpine($html, 'housingPropertyForm', $this->xData($html, 'housingPropertyForm'), '', [], true, ['computedLandCost']);
        $this->assertSame([null], $run['evaluated'], '取られた案件から土地原価を計算した');
    }

    public function test_the_returned_order_screen_drops_the_taken_procurement(): void
    {
        $land = $this->costedProcurement(); // 原価あり＝取られた案件を選んだままなら土地原価が計算できる（7,850,000）
        $url = route('housing.custom-orders.create');
        $stale = $this->orderCreateForm($land, $this->buyer('佐藤', '花子'), 'contracted');
        $this->buildingOn($land);

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertErrorUnderProcurement($html, '<p class="text-xs text-red-600 mt-1">');

        $returned = $this->composedForm($html, route('housing.custom-orders.store'), 'customOrderForm', null, ['buyerSelect' => '']);
        $this->assertSame('', (string) $returned['fields']['re_procurement_id'], '取られた案件が選ばれたまま戻った');
        $run = $this->driveAlpine($html, 'customOrderForm', $this->xData($html, 'customOrderForm'), '', [], true, ['computedLandCost']);
        $this->assertSame([null], $run['evaluated'], '取られた案件から土地原価を計算した');
    }

    public function test_the_returned_contract_edit_drops_the_taken_procurement(): void
    {
        $free = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '空いている案件']);
        $order = $this->orderForContractEdit($free, ['status' => 'estimation']);
        $url = route('housing.contracts.edit-custom-order', $order);
        $stale = $this->contractEditForm($order, $this->htmlOf($url));
        $taken = $this->procurement();
        $this->buildingOn($taken);
        $stale['fields']['re_procurement_id'] = (string) $taken->id;

        $html = $this->landed($this->submit($stale, $url));
        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertErrorUnderProcurement($html, '<p class="error-msg">');

        $returned = $this->contractEditForm($order, $html);
        $this->assertSame('', (string) $returned['fields']['re_procurement_id'], '取られた案件が選ばれたまま戻った');
    }

    /** 変異 L5: 見積りの注文住宅の編集画面で、取られた案件へ替えて断られて戻った画面は、その案件を選んだままにしない */
    public function test_the_returned_order_edit_drops_the_taken_procurement(): void
    {
        $free = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '空いている案件']);
        $order = $this->orderOn($free, ['status' => 'estimation']);
        $edit = route('housing.custom-orders.edit', $order);
        $taken = $this->costedProcurement(); // 原価あり＝取られた案件を選んだままなら土地原価が計算できる（7,850,000）
        $stale = $this->customOrderEditForm($order, $this->selectProcurement($taken), null, '', [$this->apiResponse(route('api.housing.procurement-info', $taken))]);
        $this->assertSame((string) $taken->id, (string) $stale['fields']['re_procurement_id'], 'テストの前提');
        $this->buildingOn($taken);   // 開いたあとで、建売がこの案件を使った

        $html = $this->landed($this->submit($stale, $edit));
        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);
        $this->assertErrorUnderProcurement($html, '<p class="text-xs text-red-600 mt-1">');
        $this->assertSame($free->id, $order->fresh()->re_procurement_id);

        $returned = $this->customOrderEditForm($order, '', $html);
        $this->assertSame('', (string) $returned['fields']['re_procurement_id'], '取られた案件が選ばれたまま戻った');
        $run = $this->driveAlpine($html, 'customOrderForm', $this->xData($html, 'customOrderForm'), '', [], true, ['computedLandCost']);
        $this->assertSame([null], $run['evaluated'], '取られた案件から土地原価を計算した');
    }

    /** 変異 L4: 建売の編集画面（土地は読み取り専用）に、取られた案件を手で書き換えて送って断られて戻った画面は、その案件を選ばない */
    public function test_the_returned_building_edit_does_not_select_the_taken_procurement(): void
    {
        $land = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '今の案件']);
        $building = $this->buildingOn($land, 'HS-005', '今の建売');
        $url = route('housing.properties.edit', $building);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $building) . '"', 'housingPropertyForm');
        $taken = $this->costedProcurement(); // 原価あり（7,850,000）
        $this->buildingOn($taken);
        $form['fields']['re_procurement_id'] = (string) $taken->id;   // 手で組んだ送信

        $html = $this->landed($this->submit($form, $url));
        $this->assertErrorItem($html, self::TAKEN_BY_BUILDING);

        $run = $this->driveAlpine($html, 'housingPropertyForm', $this->xData($html, 'housingPropertyForm'), '', [], true,
            ['String(data.selectedProcurementId)', 'data.computedLandCost']);
        $this->assertNotSame((string) $taken->id, $run['evaluated'][0], '取られた案件が選ばれたまま戻った');
        $this->assertNotSame(7850000, $run['evaluated'][1], '取られた案件から土地原価を計算した');
    }

    /** Review Focus 1: 今の案件のまま別の欄の入力エラーで戻った編集画面は、今の案件を選んだままにする（食い違ったデータ） */
    public function test_the_current_procurement_is_kept_on_return(): void
    {
        $land = $this->procurement();
        $order = $this->orderForContractEdit($land, ['status' => 'estimation']);
        $this->buildingOn($land);
        $url = route('housing.contracts.edit-custom-order', $order);
        $form = $this->contractEditForm($order, $this->htmlOf($url));
        $form['fields']['contract_date'] = 'abc';

        $html = $this->landed($this->submit($form, $url));
        $this->assertStringNotContainsString(self::TAKEN_BY_BUILDING, $html);

        $returned = $this->contractEditForm($order, $html);
        $this->assertSame((string) $land->id, (string) $returned['fields']['re_procurement_id']);
    }

    // ============================================================
    // 土地を変えられない画面（変異 G1〜G3）: 土地の紐付けの断りだけを出し、案件の断りを重ねない
    // ============================================================

    public function test_a_contracted_building_shows_only_the_land_lock(): void
    {
        $land = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '今の案件']);
        $building = $this->buildingOn($land, 'HS-005', '今の建売');
        $this->contract($building, $this->buyer());
        $url = route('housing.properties.edit', $building);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $building) . '"', 'housingPropertyForm');
        $taken = $this->procurement();
        $this->buildingOn($taken);
        $form['fields']['re_procurement_id'] = (string) $taken->id;   // 手で組んだ送信

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, HsProperty::LAND_LOCKED_BY_CONTRACT);
        $this->assertStringNotContainsString('この仕入れ案件は', $html, '土地の紐付けの断りに、案件の断りが重なった');
        $this->assertSame($land->id, $building->fresh()->re_procurement_id);
    }

    public function test_a_contracted_order_shows_only_the_land_lock(): void
    {
        $land = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '今の案件']);
        $order = $this->orderOn($land, ['status' => 'contracted']);
        $edit = route('housing.custom-orders.edit', $order);
        $form = $this->customOrderEditForm($order);
        $taken = $this->procurement();
        $this->buildingOn($taken);
        $form['fields']['re_procurement_id'] = (string) $taken->id;   // 手で組んだ送信

        $html = $this->landed($this->submit($form, $edit));

        $this->assertErrorItem($html, HsCustomOrder::LAND_LOCKED_BY_CONTRACT);
        $this->assertStringNotContainsString('この仕入れ案件は', $html, '土地の紐付けの断りに、案件の断りが重なった');
        $this->assertSame($land->id, $order->fresh()->re_procurement_id);
    }

    public function test_a_contracted_order_on_the_contract_list_shows_only_the_land_lock(): void
    {
        $land = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '今の案件']);
        $order = $this->orderForContractEdit($land, ['status' => 'contracted']);
        $url = route('housing.contracts.edit-custom-order', $order);
        $form = $this->contractEditForm($order, $this->htmlOf($url));
        $taken = $this->procurement();
        $this->buildingOn($taken);
        $form['fields']['re_procurement_id'] = (string) $taken->id;   // 手で組んだ送信

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, HsCustomOrder::LAND_LOCKED_BY_CONTRACT);
        $this->assertStringNotContainsString('この仕入れ案件は', $html, '土地の紐付けの断りに、案件の断りが重なった');
        $this->assertSame($land->id, $order->fresh()->re_procurement_id);
    }

    /** 変異 G4: 断りは仕入れ案件の選択欄の下に出る（区画の選択欄の下ではない） */
    private function assertErrorUnderProcurement(string $html, string $tag): void
    {
        $start = strpos($html, '<select name="re_procurement_id"');
        $end = strpos($html, '<select name="re_procurement_lot_id"');
        $this->assertNotFalse($start, '仕入れ案件の選択欄が無い');
        $this->assertNotFalse($end, '区画の選択欄が無い');
        $this->assertStringContainsString($tag . e(self::TAKEN_BY_BUILDING) . '</p>', substr($html, $start, $end - $start), '案件の断りが仕入れ案件の選択欄の下に出ていない');
    }

    /** 保存が通った（着いた画面に入力エラーの箱が無い） */
    private function assertErrorFree(string $html): void
    {
        $this->assertStringNotContainsString('この仕入れ案件は', $html);
        $this->assertStringNotContainsString('入力内容にエラーがあります', $html);
    }
}
