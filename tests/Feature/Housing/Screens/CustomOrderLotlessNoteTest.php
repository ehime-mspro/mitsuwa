<?php

namespace Tests\Feature\Housing\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 注文住宅の 2 画面（注文住宅の編集・契約一覧から開く注文住宅の契約の編集）で、区画を選んでいない注文住宅の土地の区画が
 * どれもほかに取られているときに、区画を選べない理由と保存の案内を出す（Bug #159 の追記）。
 *
 * 直す前は、区画の欄（選べる区画があるときだけ出る）と一緒に「区画を選ばずに保存すると…」の案内も隠れ、
 * なぜ選べないか・保存してよいかが画面から分からなかった。
 *
 * 見ること:
 *  - 箱（`<div id="lotless-note">`）は仕入れ案件の選択欄のすぐ下・区画の欄より前に 1 つだけ描かれ、理由と、その画面の保存の案内を持つ
 *  - 箱は「今の仕入れ案件のまま」で「選べる区画が無い」ときだけ見える（画面の JS を動かして x-show の式を評価する）
 *  - 入力エラーで戻った画面にも出る・区画なしのまま保存できる・「契約」へ進めるのは今どおり断る
 *  - 選べる区画がある・区画を選んでいる・土地元がほかの種別・土地が固定（契約以降）・登録画面では描かない
 *  - 「区画の選択肢が空」と「箱が描かれる」が同じデータの形で食い違わない（Bug #41）
 *
 * ⚠ 保存の案内の文は区画の欄の中にも描かれる（隠れていても HTML にはある）ので、ページ全体で文を探さず、箱の要素を切り出して見る（Bug #43）。
 * ⚠ 期待の文は定数を引かずに直書きする（定数を引くと、文を変える変異が緑のまま通る）。
 */
class CustomOrderLotlessNoteTest extends HousingScreenTestCase
{
    private const NOTE_START = '<div id="lotless-note"';

    private const NOTE = '区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画を選ぶときは、仕入れ案件の区画管理の画面で区画を足してから、この画面を開き直して選んでください。';

    private const SAVE_NOTE = [
        'order' => '区画を選ばずに保存すると、今のまま（区画なし）で保存します（「契約」へ進めるときは区画を選んでください）。',
        'contract' => '区画を選ばずに保存すると、今のまま（区画なし）で保存します。',
    ];

    private const BOX_OPEN = [
        'order' => '<div id="lotless-note" x-show="showsLegacyNotice() && procurementLots.length === 0" style="display: none;" class="mt-3">',
        'contract' => '<div id="lotless-note" x-show="showsLegacyNotice() && procurementLots.length === 0" style="display: none;" class="hc-field">',
    ];

    private const REQUIRED_FIELD = ['order' => 'order_name', 'contract' => 'contract_date'];

    private const REQUIRED_MESSAGE = ['order' => '案件名は必須です。', 'contract' => '契約日は必須です。'];

    private const SAVED = ['order' => '注文住宅案件「CO-001」を更新しました。', 'contract' => '契約を更新しました。'];

    /** @return array<string, array{0: string}> */
    public static function screens(): array
    {
        return [
            '注文住宅の編集' => ['order'],
            '契約の編集' => ['contract'],
        ];
    }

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
     * 区画が 3 つあり、どれもほかに取られている土地（1 号地＝不動産の契約・2 号地＝建売・3 号地＝契約以降の注文住宅）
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

    /**
     * その土地を土地元にしていて、区画を選んでいない注文住宅（既定は見積り。契約の編集画面からも保存できる値を入れておく）。
     * ⚠ 土台の customOrder() は呼ぶたびに買主を作るので、1 つのテストで 1 回だけ呼ぶ
     */
    private function lotlessOrder(ReProcurement $land, array $overrides = []): HsCustomOrder
    {
        return $this->customOrder(array_merge([
            'status' => 'estimation',
            'land_source_type' => 'procurement',
            're_procurement_id' => $land->id,
            're_procurement_lot_id' => null,
            'contract_date' => '2026-09-10',
            'building_contract_price' => 25000000,
            'building_cost' => 20000000,
            'land_cost' => 5000000,
            'is_land_cost_manual' => false,
        ], $overrides))->fresh();
    }

    /**
     * データの形 → [土地, 注文住宅に足す値]
     *
     * @return array{0: ReProcurement, 1: array<string, mixed>}
     */
    private function shape(string $shape): array
    {
        if ($shape === 'all_taken') {
            return [$this->allTakenLand()[0], []];
        }
        if ($shape === 'holds_a_lot') {
            // 契約以降の注文住宅が取っている 3 号地の持ち主を、この注文住宅に替える形にはしない: 自分の区画を持つ見積りの形にする
            $land = $this->landProcurement();
            $own = $this->procurementLot($land, ['lot_number' => 1]);
            $taken = $this->procurementLot($land, ['lot_number' => 2]);
            $this->takeByContract($land, $taken);

            return [$land, ['re_procurement_lot_id' => $own->id]];
        }
        if ($shape === 'project_lot' || $shape === 'customer_land') {
            // 使わない欄に同じ仕入れ案件の id が残っている形
            return [$this->allTakenLand()[0], ['land_source_type' => $shape]];
        }
        if ($shape === 'no_lots') {
            return [$this->landProcurement(), []];
        }

        $land = $this->landProcurement();
        if (str_starts_with($shape, 'free_')) {
            $taken = $this->procurementLot($land, ['lot_number' => 1]);
            $this->procurementLot($land, ['lot_number' => 2, 'status' => substr($shape, 5)]);
            $this->takeByContract($land, $taken);

            return [$land, []];
        }

        $lot = $this->procurementLot($land);
        match ($shape) {
            'only_lot_by_contract' => $this->takeByContract($land, $lot),
            'only_lot_by_property' => $this->takeByProperty($land, $lot),
            'only_lot_by_contracted_order' => $this->otherOrderOn($land, $lot, 'contracted'),
            'estimation_only' => $this->otherOrderOn($land, $lot, 'estimation'),
        };

        return [$land, []];
    }

    private function screenUrl(string $screen, HsCustomOrder $order): string
    {
        return $screen === 'order'
            ? route('housing.custom-orders.edit', $order)
            : route('housing.contracts.edit-custom-order', $order);
    }

    /** 画面の JS を動かす（2 画面でコンポーネントの名前と作り方が違う） */
    private function drive(string $screen, string $html, string $steps = '', array $responses = [], array $evaluate = []): array
    {
        return $screen === 'order'
            ? $this->driveAlpine($html, 'customOrderForm', 'customOrderForm()', $steps, $responses, true, $evaluate)
            : $this->driveAlpine($html, 'customOrderEditForm', $this->xData($html, 'customOrderEditForm'), $steps, $responses, true, $evaluate);
    }

    /** 理由の箱の要素（無ければ null） */
    private function noteOf(string $html): ?string
    {
        $at = strpos($html, self::NOTE_START);

        return $at === false ? null : $this->balancedElement($html, $at, 'div');
    }

    /** 箱の x-show の式を、画面の JS の状態で評価する（箱が見えるか） */
    private function noteShown(string $screen, string $html, string $steps = '', array $responses = []): bool
    {
        if (! preg_match('/<div id="lotless-note" x-show="([^"]*)"/', $html, $m)) {
            $this->fail('理由の箱の x-show の式が見つからない');
        }
        $expr = str_replace(['showsLegacyNotice(', 'procurementLots'], ['data.showsLegacyNotice(', 'data.procurementLots'], html_entity_decode($m[1], ENT_QUOTES));

        return (bool) $this->drive($screen, $html, $steps, $responses, [$expr])['evaluated'][0];
    }

    /** 仕入れ案件を選び直す手順 */
    private function choose(string $screen, ReProcurement $land): string
    {
        return 'data.' . ($screen === 'order' ? 'selectedProcurementId' : 'reProcurementId') . ' = "' . $land->id . '"; data.onProcurementChange();';
    }

    /** 編集の 2 画面が区画の一覧を取る API の URL（今の注文住宅を指定する） */
    private function api(ReProcurement $land, HsCustomOrder $order): string
    {
        return route('api.housing.procurement-info', $land) . '?custom_order_id=' . $order->id;
    }

    /** 描いた画面のフォーム（ブラウザが送る欄） */
    private function formOf(string $screen, HsCustomOrder $order, string $html, string $steps = '', array $responses = []): array
    {
        return $screen === 'order'
            ? $this->customOrderEditForm($order, $steps, $html, '', $responses)
            : $this->composedForm($html, route('housing.contracts.update-custom-order', $order), 'customOrderEditForm', null,
                ['datePicker' => '', 'buyerSelect' => ''], $steps, $responses);
    }

    #[DataProvider('screens')]
    public function test_the_note_stands_in_for_the_hidden_lot_field(string $screen): void
    {
        [$land] = $this->allTakenLand();
        $order = $this->lotlessOrder($land);

        $html = $this->htmlOf($this->screenUrl($screen, $order));
        $box = $this->noteOf($html);

        $this->assertNotNull($box, '理由の箱が描かれていない');
        $this->assertSame(1, substr_count($html, self::NOTE_START), '理由の箱が 1 つではない');
        $this->assertStringStartsWith(self::BOX_OPEN[$screen], $box, '箱の開きタグ（x-show・最初は隠す・class）が期待と違う');
        $this->assertStringContainsString(
            '<p class="px-4 py-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-900">' . self::NOTE . '</p>',
            $box, '箱の中に理由の文が無い');
        $this->assertStringContainsString(
            '<p class="text-xs text-gray-500 mt-1">' . self::SAVE_NOTE[$screen] . '</p>',
            $box, '箱の中に保存の案内が無い');

        $boxAt = strpos($html, self::NOTE_START);
        $procurementAt = strpos($html, '<select name="re_procurement_id"');
        $lotAt = strpos($html, '<select name="re_procurement_lot_id"');
        $this->assertNotFalse($procurementAt, '仕入れ案件の選択欄が見つからない（テストの前提）');
        $this->assertNotFalse($lotAt, '区画の選択欄が見つからない（テストの前提）');
        $this->assertGreaterThan($procurementAt, $boxAt, '箱が仕入れ案件の選択欄より前にある');
        $this->assertLessThan($lotAt, $boxAt, '箱が区画の欄より後ろにある');

        $this->assertSame(0, $this->drive($screen, $html, '', [], ['data.procurementLots.length'])['evaluated'][0],
            '選べる区画がある（テストの前提）');
        $this->assertTrue($this->noteShown($screen, $html), '開いた画面で箱が見えない');
    }

    #[DataProvider('screens')]
    public function test_the_note_follows_the_chosen_procurement(string $screen): void
    {
        [$land] = $this->allTakenLand();
        // 替える先の土地は画面を描く前に作る（契約の編集の仕入れ案件の選択肢はサーバーが描く）
        $bare = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $offered = $this->landProcurement(['procurement_code' => 'RE-PRC-003', 'property_name' => '道後の土地']);
        $this->procurementLot($offered);
        $order = $this->lotlessOrder($land);

        $html = $this->htmlOf($this->screenUrl($screen, $order));
        $this->assertNotNull($this->noteOf($html), '理由の箱が描かれていない');
        $this->assertTrue($this->noteShown($screen, $html), '開いた画面で箱が見えない');

        // 区画の無い土地に替える: 選べる区画は無いが、今の仕入れ案件ではないので隠れる
        $run = $this->drive($screen, $html, $this->choose($screen, $bare), [$this->apiResponse($this->api($bare, $order))]);
        $this->assertSame($this->api($bare, $order), $run['requests'][0]['url'] ?? null, '仕入れ案件を替えても区画の一覧を取りに行かない（テストの前提）');
        $this->assertFalse(
            $this->noteShown($screen, $html, $this->choose($screen, $bare), [$this->apiResponse($this->api($bare, $order))]),
            '区画の無いほかの土地に替えても箱が見えたまま');

        // 選べる区画のある土地に替える
        $this->assertFalse(
            $this->noteShown($screen, $html, $this->choose($screen, $offered), [$this->apiResponse($this->api($offered, $order))]),
            '選べる区画のある土地に替えても箱が見えたまま');

        // 替えてから元の土地に戻す: また見える
        $back = $this->choose($screen, $bare) . ' setImmediate(function () { ' . $this->choose($screen, $land) . ' });';
        $this->assertTrue(
            $this->noteShown($screen, $html, $back, [$this->apiResponse($this->api($bare, $order)), $this->apiResponse($this->api($land, $order))]),
            '元の土地に戻しても箱が見えない');

        // 画面を開いたあとで元の土地に空いた区画が足された: 戻したとき、選べる区画があるので隠れる（区画の欄が出る）
        $this->procurementLot($land, ['lot_number' => 4]);
        $this->assertFalse(
            $this->noteShown($screen, $html, $back, [$this->apiResponse($this->api($bare, $order)), $this->apiResponse($this->api($land, $order))]),
            '選べる区画が届いても箱が見えたまま');
    }

    #[DataProvider('screens')]
    public function test_the_note_survives_an_input_error(string $screen): void
    {
        [$land] = $this->allTakenLand();
        $order = $this->lotlessOrder($land);
        $url = $this->screenUrl($screen, $order);

        $form = $this->fill($this->formOf($screen, $order, $this->htmlOf($url)), [self::REQUIRED_FIELD[$screen] => '']);
        $back = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($back, self::REQUIRED_MESSAGE[$screen]);
        $this->assertNotNull($this->noteOf($back), '入力エラーで戻った画面に理由の箱が無い');
        $this->assertTrue($this->noteShown($screen, $back), '入力エラーで戻った画面で箱が見えない');
    }

    #[DataProvider('screens')]
    public function test_the_note_stays_hidden_after_an_input_error_with_another_procurement(string $screen): void
    {
        [$land] = $this->allTakenLand();
        $bare = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $order = $this->lotlessOrder($land);
        $url = $this->screenUrl($screen, $order);

        $form = $this->formOf($screen, $order, $this->htmlOf($url), $this->choose($screen, $bare), [$this->apiResponse($this->api($bare, $order))]);
        $this->assertSame((string) $bare->id, (string) ($form['fields']['re_procurement_id'] ?? ''), 'ほかの土地を選んだフォームになっていない（テストの前提）');
        $back = $this->landed($this->submit($this->fill($form, [self::REQUIRED_FIELD[$screen] => '']), $url));

        $this->assertErrorItem($back, self::REQUIRED_MESSAGE[$screen]);
        $this->assertNotNull($this->noteOf($back), '入力エラーで戻った画面に理由の箱が無い（保存済みは区画の無い土地のまま）');
        $this->assertFalse($this->noteShown($screen, $back), 'ほかの土地を選んで戻った画面で箱が見えている');
    }

    #[DataProvider('screens')]
    public function test_the_order_still_saves_without_a_lot(string $screen): void
    {
        [$land] = $this->allTakenLand();
        $order = $this->lotlessOrder($land);
        $url = $this->screenUrl($screen, $order);

        $html = $this->htmlOf($url);
        $this->assertNotNull($this->noteOf($html), '理由の箱が描かれていない');
        $form = $this->fill($this->formOf($screen, $order, $html), ['notes' => '外構は別途']);
        $this->assertSame('', (string) ($form['fields']['re_procurement_lot_id'] ?? ''), '区画を選んだフォームになっている（テストの前提）');

        $this->assertFlash($this->landed($this->submit($form, $url)), 'success', self::SAVED[$screen]);
        $order = $order->fresh();
        $this->assertNull($order->re_procurement_lot_id, '区画が付いた');
        $this->assertSame($land->id, (int) $order->re_procurement_id, '仕入れ案件が変わった');
        $this->assertSame('外構は別途', $order->notes);
    }

    public function test_moving_to_contracted_is_still_refused(): void
    {
        [$land] = $this->allTakenLand();
        $order = $this->lotlessOrder($land);
        $url = $this->screenUrl('order', $order);

        $form = $this->fill($this->customOrderEditForm($order), ['status' => 'contracted']);
        $back = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($back, '区画のある土地で区画を選んでいないため、「契約」へ進められません。区画を選んでください。');
        $this->assertSame('estimation', $order->fresh()->getRawOriginal('status'), '「契約」へ進んだ');
        $this->assertNotNull($this->noteOf($back), '断られて戻った画面に理由の箱が無い');
        $this->assertTrue($this->noteShown('order', $back), '断られて戻った画面で箱が見えない');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function shapesWithoutNote(): array
    {
        $cases = [];
        foreach (self::screens() as $screenName => [$screen]) {
            foreach ([
                '空いた販売中の区画がある' => 'free_on_sale',
                '空いた未販売の区画がある（住宅事業はステータスで絞らない）' => 'free_unsold',
                '空いた成約の区画がある（住宅事業はステータスで絞らない）' => 'free_sold',
                '区画に付いているのが見積りの注文住宅だけ' => 'estimation_only',
                'この注文住宅が区画を選んでいる' => 'holds_a_lot',
                '土地に区画が無い' => 'no_lots',
                '土地元が分譲地区画' => 'project_lot',
                '土地元がお客様の土地' => 'customer_land',
            ] as $shapeName => $shape) {
                $cases["{$screenName}・{$shapeName}"] = [$screen, $shape];
            }
        }

        return $cases;
    }

    #[DataProvider('shapesWithoutNote')]
    public function test_no_note_in_other_shapes(string $screen, string $shape): void
    {
        [$land, $overrides] = $this->shape($shape);
        $order = $this->lotlessOrder($land, $overrides);

        $this->assertNull($this->noteOf($this->htmlOf($this->screenUrl($screen, $order))), '理由の箱が描かれている');
    }

    #[DataProvider('screens')]
    public function test_no_note_once_the_land_is_locked(string $screen): void
    {
        [$land] = $this->allTakenLand();
        // 契約以降の注文住宅は土地を変えられない（読み取り専用の表示）。区画を選ぶ欄が無いので、選べない理由も出さない
        $order = $this->lotlessOrder($land, ['status' => 'contracted']);

        $response = $this->actingAs($this->user)->get($this->screenUrl($screen, $order))->assertOk();

        $this->assertNull($this->noteOf((string) $response->getContent()), '土地を変えられない画面に理由の箱が描かれている');
        $data = $response->original->gatherData();
        $this->assertArrayHasKey('lotlessNote', $data, '画面に lotlessNote が渡っていない');
        $this->assertNull($data['lotlessNote'], '土地を変えられない画面に理由が渡っている');
    }

    public function test_no_note_on_the_registration_screen(): void
    {
        $this->allTakenLand();

        $this->assertNull($this->noteOf($this->htmlOf(route('housing.custom-orders.create'))), '登録画面に理由の箱が描かれている');
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function shapesAndOffers(): array
    {
        $cases = [];
        foreach (self::screens() as $screenName => [$screen]) {
            foreach ([
                'どの区画もほかに取られている（契約・建売・契約以降の注文住宅）' => ['all_taken', false],
                '1 つだけの区画を不動産の契約が取っている' => ['only_lot_by_contract', false],
                '1 つだけの区画を建売が取っている' => ['only_lot_by_property', false],
                '1 つだけの区画を契約以降の注文住宅が取っている' => ['only_lot_by_contracted_order', false],
                '空いた販売中の区画がある' => ['free_on_sale', true],
                '空いた未販売の区画がある' => ['free_unsold', true],
                '空いた成約の区画がある' => ['free_sold', true],
                '区画に付いているのが見積りの注文住宅だけ' => ['estimation_only', true],
            ] as $shapeName => [$shape, $offered]) {
                $cases["{$screenName}・{$shapeName}"] = [$screen, $shape, $offered];
            }
        }

        return $cases;
    }

    #[DataProvider('shapesAndOffers')]
    public function test_the_note_and_the_lot_options_agree(string $screen, string $shape, bool $offered): void
    {
        [$land, $overrides] = $this->shape($shape);
        $order = $this->lotlessOrder($land, $overrides);

        $html = $this->htmlOf($this->screenUrl($screen, $order));
        $count = $this->drive($screen, $html, '', [], ['data.procurementLots.length'])['evaluated'][0];

        $this->assertSame($offered, $count > 0, 'この形の期待と違う（テストの前提）');
        $this->assertSame(! $offered, $this->noteOf($html) !== null, '区画の選択肢と理由の箱が食い違う');
    }
}
