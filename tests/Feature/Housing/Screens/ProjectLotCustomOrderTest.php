<?php

namespace Tests\Feature\Housing\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProject;
use App\Models\ReProjectCost;
use App\Models\ReProjectLot;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 注文住宅の登録・編集・一覧のステータスの小窓で、ほかに取られた分譲地の区画を選ばせない・「契約」へ進めない（1 区画 1 件）。
 * 区画の一覧（登録画面・編集画面の API）・保存の断り・小窓の 422・断られて戻った画面を、描いた画面から送る往復で見る。
 *
 * ⚠ 見積り以前の注文住宅は区画を取らない（同じ区画に何件でも付く）。「契約」へ進むとき・取られた区画を新しく選ぶときだけ断る。
 */
class ProjectLotCustomOrderTest extends HousingScreenTestCase
{
    private ReProject $project;

    /** @var array<int, ReProjectLot> 号地番号 => 区画 */
    private array $lots = [];

    private HsProperty $property;

    private HsCustomOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->project();
        ReProjectCost::create(['project_id' => $this->project->id, 'cost_item_id' => $this->costItem()->id, 'estimated_amount' => 24000000]);
        foreach ([2, 3, 4, 5] as $number) {
            $this->lots[$number] = $this->lot($this->project, $number, 10000000 + $number * 1000000);
        }

        // 区画 2: 建売（契約の前から取る）／ 4: 見積りの注文住宅 CO-001（取らない）／ 3・5: 空き
        $this->property = $this->property(['land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[2]->id]);
        $this->order = $this->customOrder([
            'order_code' => 'CO-001', 'status' => 'estimation',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[4]->id,
        ]);
    }

    /** @return array<int, int> */
    private function ids(int ...$numbers): array
    {
        return array_map(fn (int $n) => $this->lots[$n]->id, $numbers);
    }

    private function takeByContract(int $number): void
    {
        ReContract::create([
            'department' => 'realestate', 'contract_type' => 'subdivision_lot', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '平井の区画', 'project_id' => $this->project->id, 'lot_id' => $this->lots[$number]->id, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 10000000, 'cost_amount' => 8000000, 'created_by' => $this->user->id,
        ]);
    }

    private function takeByProperty(int $number): HsProperty
    {
        return $this->property(['property_code' => 'HS-002', 'property_name' => '平井 建売 2', 'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[$number]->id]);
    }

    private function taken(int $number, string $taker): string
    {
        return "この区画（{$number}号地）は{$taker}に紐づいています。ほかの区画を選んでください。";
    }

    private const BY_CONTRACT = '契約「平井の区画（山田 太郎 様）」';

    /** 登録画面で買主と分譲地区画を選ぶ（区画の一覧は JS が API から取る。その応答をそのまま返す） */
    private function registrationForm(ReProjectLot $lot): array
    {
        $buyer = $this->buyer('佐藤', '花子');
        $responses = [$this->apiResponse(route('api.housing.project-lots', ['project_id' => $this->project->id]))];

        return $this->composedForm($this->htmlOf(route('housing.custom-orders.create')), route('housing.custom-orders.store'), 'customOrderForm', null,
            ['buyerSelect' => $this->chooseBuyer($buyer)],
            'data.landSourceType = "project_lot"; data.onSourceTypeChange(); data.selectedProjectId = "' . $this->project->id . '"; data.onProjectChange();
             setImmediate(function () { data.selectedLotId = "' . $lot->id . '"; data.onLotChange(); });', $responses);
    }

    /**
     * 一覧の小窓のステップバーでステータスを変える（画面の JS が組んだ PATCH をそのまま送り、応答を JS に戻す）。
     *
     * @return array{0: \Illuminate\Testing\TestResponse, 1: array}
     */
    private function changeStatusFromList(HsCustomOrder $order, string $value, string $label): array
    {
        $html = $this->htmlOf(route('housing.custom-orders.index'));
        $steps = 'changeStatus(' . $order->id . ', ' . json_encode($order->order_code) . ', ' . json_encode($value) . ', ' . json_encode($label) . ');';

        $run = $this->driveAlpine($html, 'changeStatus', '({})', $steps);
        $this->assertSame(['PATCH', route('housing.custom-orders.update-status', $order)], [$run['requests'][0]['method'], $run['requests'][0]['url']]);
        $response = $this->actingAs($this->user)->sendCaptured($run['requests'][0]);

        return [$response, $this->driveAlpine($html, 'changeStatus', '({})', $steps, [$this->asFetchResponse($response)])];
    }

    public function test_the_registration_screen_offers_only_free_lots(): void
    {
        $form = $this->registrationForm($this->lots[5]);

        $this->assertSame($this->ids(3, 4, 5), array_map(fn ($row) => $row['id'], $form['run']['state']['lots']));
    }

    public function test_two_estimates_can_share_a_free_lot(): void
    {
        $url = route('housing.custom-orders.create');
        $form = $this->registrationForm($this->lots[4]);
        $this->assertSame((string) $this->lots[4]->id, $form['fields']['re_project_lot_id']);
        $form = $this->fill($form, ['order_name' => '佐藤邸 新築工事', 'status' => 'estimation']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '注文住宅案件「CO-002」を登録しました。');
        $this->assertSame($this->lots[4]->id, HsCustomOrder::where('order_code', 'CO-002')->firstOrFail()->re_project_lot_id);
    }

    public function test_an_estimate_cannot_newly_pick_a_lot_held_by_a_property(): void
    {
        $url = route('housing.custom-orders.edit', $this->order);
        $form = $this->fill($this->customOrderEditForm($this->order), ['re_project_lot_id' => (string) $this->lots[2]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $this->taken(2, '建売物件「HS-001 平井 建売 1」'));
        $this->assertSame($this->lots[4]->id, $this->order->fresh()->re_project_lot_id);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function spellings(): array
    {
        return [
            'a plus sign' => ['+%d', 'taken'],
            'a decimal' => ['%d.0', 'integer'],
        ];
    }

    #[DataProvider('spellings')]
    public function test_a_hand_made_edit_with_a_spelling_trick_does_not_slip_through(string $format, string $expected): void
    {
        $url = route('housing.custom-orders.edit', $this->order);
        $form = $this->fill($this->customOrderEditForm($this->order), ['re_project_lot_id' => sprintf($format, $this->lots[2]->id)]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $expected === 'taken'
            ? $this->taken(2, '建売物件「HS-001 平井 建売 1」')
            : trans('validation.integer', ['attribute' => '区画']));
        $this->assertSame($this->lots[4]->id, $this->order->fresh()->re_project_lot_id);
    }

    public function test_the_edit_screen_api_keeps_the_orders_own_lot(): void
    {
        // 区画 4 を建売が取っている（見積りの注文住宅 CO-001 は取らないので、今の区画として残す指定が無ければ一覧から消える）
        $this->takeByProperty(4);
        $apiUrl = route('api.housing.project-lots', ['project_id' => $this->project->id, 'current_custom_order_id' => $this->order->id]);
        $form = $this->customOrderEditForm($this->order, 'data.selectedProjectId = "' . $this->project->id . '"; data.onProjectChange();', null, '', [$this->apiResponse($apiUrl)]);

        $this->assertSame([$apiUrl], array_column($form['run']['requests'], 'url'));
        $this->assertContains($this->lots[4]->id, array_map(fn ($row) => $row['id'], $form['run']['state']['lots']));
    }

    public function test_the_edit_screen_keeps_a_held_lot_that_a_property_took_later(): void
    {
        // 見積りの注文住宅 CO-001 が区画 4 を持ち、あとで建売が同じ区画に付いた。編集画面は今の区画を残し、そのまま保存できる
        $this->takeByProperty(4);
        $url = route('housing.custom-orders.edit', $this->order);

        $form = $this->customOrderEditForm($this->order);
        $this->assertSame((string) $this->lots[4]->id, $form['fields']['re_project_lot_id'] ?? null, '今の区画が選ばれていない');
        $this->assertContains($this->lots[4]->id, array_map(fn ($row) => $row['id'], $form['run']['state']['lots']), '今の区画が選択肢から消えた');

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '注文住宅案件「CO-001」を更新しました。');
        $this->assertSame($this->lots[4]->id, $this->order->fresh()->re_project_lot_id);
    }

    public function test_moving_to_contracted_on_the_edit_screen_is_refused_if_the_lot_is_taken(): void
    {
        $this->takeByContract(4);
        $url = route('housing.custom-orders.edit', $this->order);

        $html = $this->landed($this->submit($this->fill($this->customOrderEditForm($this->order), ['status' => 'contracted']), $url));

        $this->assertErrorItem($html, $this->taken(4, self::BY_CONTRACT));
        $this->assertSame('estimation', $this->order->fresh()->status->value);

        // ステータスを変えずに送れば、食い違ったデータでも保存できる
        $html = $this->landed($this->submit($this->customOrderEditForm($this->order), $url));
        $this->assertFlash($html, 'success', '注文住宅案件「CO-001」を更新しました。');
    }

    public function test_the_list_popup_refuses_contracting_on_a_taken_lot(): void
    {
        $this->takeByContract(4);

        [$response, $after] = $this->changeStatusFromList($this->order, 'contracted', '契約');

        $response->assertStatus(422);
        $this->assertSame(['success' => false, 'message' => $this->taken(4, self::BY_CONTRACT)], $response->json());
        $this->assertSame([$this->taken(4, self::BY_CONTRACT)], $after['alerts']);
        $this->assertSame('estimation', $this->order->fresh()->status->value);
    }

    public function test_the_list_popup_contracts_on_a_free_lot(): void
    {
        $this->changeStatusFromList($this->order, 'contracted', '契約')[0]->assertOk();

        $this->assertSame('contracted', $this->order->fresh()->status->value);
    }

    public function test_a_contracted_order_moves_on_even_if_its_lot_is_taken_elsewhere(): void
    {
        $this->order->update(['status' => 'contracted']);
        $this->takeByProperty(4);

        $this->changeStatusFromList($this->order->fresh(), 'construction', '着工')[0]->assertOk();
        $this->assertSame('construction', $this->order->fresh()->status->value);

        // 編集画面をそのまま送る（土地は読み取り専用）
        $url = route('housing.custom-orders.edit', $this->order);
        $html = $this->landed($this->submit($this->customOrderEditForm($this->order->fresh()), $url));
        $this->assertFlash($html, 'success', '注文住宅案件「CO-001」を更新しました。');
    }

    public function test_the_returned_screen_does_not_select_the_taken_lot(): void
    {
        $url = route('housing.custom-orders.create');
        $form = $this->fill($this->registrationForm($this->lots[5]), ['order_name' => '佐藤邸 新築工事']);
        $this->assertSame((string) $this->lots[5]->id, $form['fields']['re_project_lot_id']);

        // 送る前に区画 5 がほかに取られる
        $this->takeByProperty(5);
        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $this->taken(5, '建売物件「HS-002 平井 建売 2」'));
        $again = $this->composedForm($html, route('housing.custom-orders.store'), 'customOrderForm', null, ['buyerSelect' => '']);
        $this->assertArrayHasKey('re_project_lot_id', $again['fields']);
        $this->assertSame('', $again['fields']['re_project_lot_id'], '取られた区画が選ばれたまま戻っている');
        $this->assertNull($again['run']['state']['computedLandCost'], '取られた区画から土地原価を計算している');
        $this->assertSame((string) $this->project->id, (string) $again['run']['state']['selectedProjectId'], '分譲地の選択が戻っていない');
        $this->assertNotContains($this->lots[5]->id, array_map(fn ($row) => $row['id'], $again['run']['state']['lots']));
    }

    // ============================================================
    // 契約一覧から開く注文住宅の契約の編集
    // ============================================================

    /** 契約の編集の画面が保存に要る項目（契約日・金額）を持たせる */
    private function readyForContractEdit(HsCustomOrder $order): HsCustomOrder
    {
        $order->update(['contract_date' => '2026-09-10', 'building_contract_price' => 25000000, 'building_cost' => 20000000, 'land_cost' => 5000000, 'is_land_cost_manual' => false]);

        return $order->fresh();
    }

    private function contractEditFormOf(HsCustomOrder $order, ?string $html = null): array
    {
        return $this->composedForm($html ?? $this->htmlOf(route('housing.contracts.edit-custom-order', $order)),
            route('housing.contracts.update-custom-order', $order), 'customOrderEditForm', null, ['datePicker' => '', 'buyerSelect' => '']);
    }

    /** 契約の編集の分譲地区画の選択欄の選択肢の値（先頭の空欄を含む） */
    private function contractLotOptionValues(string $html): array
    {
        $this->assertSame(1, preg_match('/<select name="re_project_lot_id"[^>]*>(.*?)<\/select>/su', $html, $m), '契約の編集に分譲地区画の選択欄が無い');
        preg_match_all('/<option value="(\d*)"/u', $m[1], $values);

        return $values[1];
    }

    public function test_the_contract_edit_offers_only_free_lots_and_the_current_one(): void
    {
        $order = $this->readyForContractEdit($this->order);

        $values = $this->contractLotOptionValues($this->htmlOf(route('housing.contracts.edit-custom-order', $order)));

        $this->assertSame(array_map('strval', array_merge([''], $this->ids(3, 4, 5))), $values);
    }

    public function test_the_contract_edit_refuses_a_taken_lot(): void
    {
        $order = $this->readyForContractEdit($this->order);
        $url = route('housing.contracts.edit-custom-order', $order);
        $form = $this->fill($this->contractEditFormOf($order), ['re_project_lot_id' => (string) $this->lots[2]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $this->taken(2, '建売物件「HS-001 平井 建売 1」'));
        $this->assertSame($this->lots[4]->id, $order->fresh()->re_project_lot_id);
        $again = $this->contractEditFormOf($order, $html);
        $this->assertArrayHasKey('re_project_lot_id', $again['fields']);
        $this->assertSame('', $again['fields']['re_project_lot_id'], '取られた区画が選ばれたまま戻っている');
    }

    #[DataProvider('spellings')]
    public function test_a_hand_made_contract_edit_with_a_spelling_trick_does_not_slip_through(string $format, string $expected): void
    {
        $order = $this->readyForContractEdit($this->order);
        $url = route('housing.contracts.edit-custom-order', $order);
        $form = $this->fill($this->contractEditFormOf($order), ['re_project_lot_id' => sprintf($format, $this->lots[2]->id)]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $expected === 'taken'
            ? $this->taken(2, '建売物件「HS-001 平井 建売 1」')
            : trans('validation.integer', ['attribute' => '区画']));
        $this->assertSame($this->lots[4]->id, $order->fresh()->re_project_lot_id);
    }

    public function test_the_contract_edit_keeps_a_held_lot_even_if_taken_elsewhere(): void
    {
        $held = $this->readyForContractEdit($this->customOrder([
            'order_code' => 'CO-002', 'status' => 'contracted',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[3]->id,
        ]));
        $this->takeByProperty(3);
        $url = route('housing.contracts.edit-custom-order', $held);

        $html = $this->landed($this->submit($this->contractEditFormOf($held), $url));

        $this->assertFlash($html, 'success', '契約を更新しました。');
        $this->assertSame($this->lots[3]->id, $held->fresh()->re_project_lot_id);
        // 契約済みの土地は読み取り専用（選択欄は無く、保存済みの区画を hidden で送る）
        $this->assertSame((string) $this->lots[3]->id, $this->contractEditFormOf($held->fresh())['fields']['re_project_lot_id'] ?? null);
    }

    public function test_a_locked_contract_edit_shows_only_the_lock_error_not_the_taken_sentence(): void
    {
        $held = $this->readyForContractEdit($this->customOrder([
            'order_code' => 'CO-002', 'status' => 'contracted',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[3]->id,
        ]));
        $url = route('housing.contracts.edit-custom-order', $held);
        $form = $this->fill($this->contractEditFormOf($held), ['re_project_lot_id' => (string) $this->lots[2]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, HsCustomOrder::LAND_LOCKED_BY_CONTRACT);
        $this->assertStringNotContainsString(e($this->taken(2, '建売物件「HS-001 平井 建売 1」')), $html, '契約済みで土地を変えられない保存に、取られた区画の断りも並んでいる');
        $this->assertSame($this->lots[3]->id, $held->fresh()->re_project_lot_id);
    }

    public function test_the_contract_edit_keeps_an_estimates_lot_even_if_a_property_takes_it_later(): void
    {
        $order = $this->readyForContractEdit($this->order);
        $this->takeByProperty(4);
        $url = route('housing.contracts.edit-custom-order', $order);

        $html = $this->htmlOf($url);
        $this->assertContains((string) $this->lots[4]->id, $this->contractLotOptionValues($html), '今の区画が選択肢から消えた');
        $form = $this->contractEditFormOf($order, $html);
        $this->assertSame((string) $this->lots[4]->id, $form['fields']['re_project_lot_id'] ?? null, '今の区画が選ばれていない');

        $this->assertFlash($this->landed($this->submit($form, $url)), 'success', '契約を更新しました。');
        $this->assertSame($this->lots[4]->id, $order->fresh()->re_project_lot_id);
    }
}
