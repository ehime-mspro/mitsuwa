<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProject;
use App\Models\ReProjectCost;
use App\Models\ReProjectLot;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 不動産の契約（分譲地）の画面で、ほかに取られた分譲地の区画を選ばせない（1 区画 1 件）。
 * 区画の一覧（API・登録画面・編集画面）・保存の断り・断られて戻った画面を、描いた画面から送る往復で見る。
 */
class ContractProjectLotTest extends RealEstateScreenTestCase
{
    private const TAKEN_BY_PROPERTY = 'この区画（3号地）は建売物件「HS-002 田中の建売」に紐づいています。ほかの区画を選んでください。';

    private ReProject $project;

    /** @var array<int, ReProjectLot> 号地番号 => 区画 */
    private array $lots = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->project();
        $this->lots[1] = $this->lot($this->project, 1, 10000000);
        $this->lots[2] = $this->lot($this->project, 2, 11000000);
        $this->lots[3] = $this->lot($this->project, 3, 12000000);
        $this->lots[4] = $this->lot($this->project, 4, 13000000, 'negotiating');
        $this->lots[5] = $this->lot($this->project, 5, 14000000, 'unsold');

        // 区画 1: 契約あり（区画のステータスは販売中のまま＝紐付けで取られているかを決める）
        $this->contractOn($this->lots[1]);
        // 区画 2: 建売（契約なし）
        $this->propertyOn($this->lots[2], 'HS-001', '平井の建売');
    }

    private function contractOn(ReProjectLot $lot): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'subdivision_lot', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '平井分譲地', 'project_id' => $this->project->id, 'lot_id' => $lot->id, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 10000000, 'cost_amount' => 8000000, 'created_by' => $this->user->id,
        ]);
    }

    private function propertyOn(ReProjectLot $lot, string $code, string $name): HsProperty
    {
        return HsProperty::create([
            'property_code' => $code, 'property_name' => $name, 'status' => 'design',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id,
            'address' => '愛媛県松山市平井町1', 'created_by' => $this->user->id,
        ]);
    }

    /** @return array<int, int> */
    private function ids(int ...$numbers): array
    {
        return array_map(fn (int $n) => $this->lots[$n]->id, $numbers);
    }

    /** @return array<int, array{status: int, body: mixed}> 分譲地を選んだときに JS が叩く API 2 本の応答（順） */
    private function projectResponses(): array
    {
        return [
            $this->apiResponse(route('api.realestate.project-lots', $this->project)),
            $this->apiResponse(route('api.realestate.project-lot-cost', $this->project)),
        ];
    }

    /** 登録画面で分譲地の契約を選び、分譲地と区画を選ぶ（区画の一覧と原価は JS が API から取る） */
    private function subdivisionForm(string $html, ReProjectLot $lot): array
    {
        return $this->browserForm($html, 'action="' . route('realestate.contracts.store') . '"', 'contractForm',
            'data.contractType = "subdivision_lot"; data.onTypeChange(); data.projectId = "' . $this->project->id . '"; data.onProjectChange();
             setImmediate(function () { data.lotId = "' . $lot->id . '"; data.onLotChange(); });', $this->projectResponses());
    }

    /**
     * 区画 3 を選んで金額が自動で入った登録画面のフォームを組み、送る前に建売 HS-002 を区画 3 に付け、
     * 買主と契約日を入れて送って、戻った画面を返す。
     *
     * @return array{0: string, 1: array} 戻った画面の HTML と、送ったフォーム
     */
    private function refusedRegistration(array $override = []): array
    {
        $url = route('realestate.contracts.create');
        $form = $this->takenLotForm($override);

        return [$this->landed($this->submit($form, $url)), $form];
    }

    /** 区画 3 を選んで金額が自動で入った登録画面のフォームを組み、送る前に建売 HS-002 を区画 3 に付け、買主と契約日を入れたもの */
    private function takenLotForm(array $override = []): array
    {
        $form = $this->subdivisionForm($this->htmlOf(route('realestate.contracts.create')), $this->lots[3]);
        $this->assertSame([(string) $this->lots[3]->id, '12000000'], [$form['fields']['lot_id'], $form['fields']['contract_amount_land']]);

        $this->propertyOn($this->lots[3], 'HS-002', '田中の建売');

        return $this->fill($form, array_merge(['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01'], $override));
    }

    public function test_the_project_lots_api_hides_taken_lots(): void
    {
        $response = $this->apiResponse(route('api.realestate.project-lots', $this->project));

        $this->assertSame($this->ids(3, 4), array_map(fn ($row) => $row['id'], $response['body']));
    }

    public function test_the_registration_screen_offers_only_lots_nobody_holds(): void
    {
        $html = $this->htmlOf(route('realestate.contracts.create'));

        $run = $this->driveAlpine($html, 'contractForm', 'contractForm()',
            'data.contractType = "subdivision_lot"; data.onTypeChange(); data.projectId = "' . $this->project->id . '"; data.onProjectChange();',
            $this->projectResponses(), evaluate: ['data.lots.map(function (l) { return l.id; })']);

        $this->assertSame([$this->ids(3, 4)], $run['evaluated']);
    }

    public function test_registering_on_a_lot_taken_after_the_screen_opened_is_refused(): void
    {
        $before = ReContract::count();

        [$html] = $this->refusedRegistration();

        $this->assertErrorItem($html, self::TAKEN_BY_PROPERTY);
        $this->assertSame($before, ReContract::count());
    }

    public function test_the_returned_screen_drops_the_taken_lot_and_its_auto_amount(): void
    {
        [$html, $sent] = $this->refusedRegistration();

        $again = $this->browserForm($html, 'action="' . route('realestate.contracts.store') . '"', 'contractForm');

        $this->assertSame('', $again['fields']['lot_id'] ?? '', '取られた区画が選ばれたまま戻っている');
        $this->assertSame('', $again['fields']['contract_amount_land'] ?? '', '取られた区画が自動で入れた金額が残っている');
        $this->assertSame($sent['fields']['cost_amount'], $again['fields']['cost_amount'] ?? null, '原価は送った値のままのはず');
    }

    public function test_a_typed_land_amount_survives_the_refusal(): void
    {
        // 区画あたりの原価が 0 でないように原価の行を足す（0 のままだと、原価を 0 にする退行を見分けられない）
        \App\Models\ReProjectCost::create(['project_id' => $this->project->id, 'cost_item_id' => $this->surveyItem->id, 'estimated_amount' => 9000000]);

        [$html, $sent] = $this->refusedRegistration(['contract_amount_land' => '9990000']);
        $this->assertSame('1800000', $sent['fields']['cost_amount'], '原価が区画あたりの額になっていない');

        $this->assertErrorItem($html, self::TAKEN_BY_PROPERTY);
        $again = $this->browserForm($html, 'action="' . route('realestate.contracts.store') . '"', 'contractForm');

        $this->assertSame('9990000', $again['fields']['contract_amount_land']);
        $this->assertSame('1800000', $again['fields']['cost_amount'] ?? null, '戻った画面で原価が変わっている');
    }

    public function test_a_json_float_lot_id_cannot_bypass_the_claim_check(): void
    {
        $before = ReContract::count();
        $form = $this->takenLotForm();

        // PHP の json_encode は 3.0 を 3 と書くので、本文は文字で組む（手で組んだ JSON が送る「3.0」の型は float）
        $body = str_replace('"lot_id":"' . $this->lots[3]->id . '"', '"lot_id":' . $this->lots[3]->id . '.0', json_encode($form['fields']));
        $this->assertStringContainsString('"lot_id":' . $this->lots[3]->id . '.0', $body);
        $response = $this->actingAs($this->user)->call('POST', $form['action'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);

        $response->assertStatus(422);
        $this->assertSame(self::TAKEN_BY_PROPERTY, $response->json('errors.lot_id.0'));
        $this->assertSame($before, ReContract::count(), '取られた区画に 2 件目の契約が保存された');
    }

    public function test_a_plus_signed_lot_id_cannot_bypass_the_claim_check(): void
    {
        $before = ReContract::count();

        [$html] = $this->refusedRegistration(['lot_id' => '+' . $this->lots[3]->id]);

        $this->assertErrorItem($html, self::TAKEN_BY_PROPERTY);
        $this->assertSame($before, ReContract::count(), '取られた区画に 2 件目の契約が保存された');
    }

    public function test_a_non_integer_lot_id_cannot_bypass_the_claim_check(): void
    {
        $before = ReContract::count();
        $id = $this->lots[3]->id;

        [$html] = $this->refusedRegistration(['lot_id' => $id . '.0']);

        $this->assertErrorItem($html, '区画は整数で入力してください。');
        $this->assertSame($before, ReContract::count(), '取られた区画に 2 件目の契約が保存された');
    }

    public function test_the_edit_screen_keeps_its_own_lot_even_if_taken_elsewhere(): void
    {
        $contract = ReContract::where('lot_id', $this->lots[1]->id)->firstOrFail();
        $this->propertyOn($this->lots[1], 'HS-003', 'ほかの建売');
        $url = route('realestate.contracts.edit', $contract);
        $needle = 'action="' . route('realestate.contracts.update', $contract) . '"';
        $html = $this->htmlOf($url);

        $run = $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', '', evaluate: ['data.lotsData.map(function (l) { return l.id; })']);
        $this->assertSame([$this->ids(1, 3, 4)], $run['evaluated']);

        $form = $this->browserForm($html, $needle, 'contractEditForm');
        $this->assertSame((string) $this->lots[1]->id, $form['fields']['lot_id']);
        $form = $this->fill($form, ['memo' => '更新します']);

        $after = $this->landed($this->submit($form, $url));

        $this->assertFlash($after, 'success', '契約情報を更新しました。');
        $this->assertSame($this->lots[1]->id, $contract->fresh()->lot_id);
    }

    public function test_the_edit_refuses_switching_to_a_taken_lot(): void
    {
        $contract = ReContract::where('lot_id', $this->lots[1]->id)->firstOrFail();
        $url = route('realestate.contracts.edit', $contract);
        $needle = 'action="' . route('realestate.contracts.update', $contract) . '"';

        $form = $this->browserForm($this->htmlOf($url), $needle, 'contractEditForm');
        $form = $this->fill($form, ['lot_id' => (string) $this->lots[2]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, 'この区画（2号地）は建売物件「HS-001 平井の建売」に紐づいています。ほかの区画を選んでください。');
        $this->assertSame($this->lots[1]->id, $contract->fresh()->lot_id);

        $again = $this->browserForm($html, $needle, 'contractEditForm');
        $this->assertSame('', $again['fields']['lot_id'] ?? '', '取られた区画が選ばれたまま戻っている');
    }

    public function test_a_json_true_lot_id_still_moves_the_lot_statuses(): void
    {
        // 区画 1（id 1）を空け、契約を区画 3 に付け替える。手で組んだ JSON の true は 1 として通る（integer・exists）
        ReContract::where('lot_id', $this->lots[1]->id)->delete();
        $this->assertSame(1, (int) $this->lots[1]->id, '前提: true が指す区画は id 1');
        $contract = $this->contractOn($this->lots[3]);
        $this->lots[3]->update(['status' => 'sold']);
        $url = route('realestate.contracts.edit', $contract);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');

        $body = str_replace('"lot_id":"' . $this->lots[3]->id . '"', '"lot_id":true', json_encode($form['fields']));
        $this->assertStringContainsString('"lot_id":true', $body);
        $response = $this->actingAs($this->user)->call('PUT', $form['action'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);

        $response->assertRedirect(route('realestate.contracts.show', $contract));
        $this->assertSame(1, (int) $contract->fresh()->lot_id);
        $this->assertSame('on_sale', $this->lots[3]->fresh()->status->value, '旧の区画が販売中に戻っていない');
        $this->assertSame('sold', $this->lots[1]->fresh()->status->value, '新しい区画が成約になっていない');
    }

    // ============================================================
    // 区画は選んだ分譲地のものだけ（Bug #155）
    // ============================================================

    private const LOT_OF_ANOTHER_PROJECT = '選択された区画は存在しません。';

    /** ほかの分譲地（北条分譲地）と、その区画 1（販売中） */
    private function anotherProjectLot(): ReProjectLot
    {
        $other = $this->project(['project_code' => 'RE-PRJ-002', 'project_name' => '北条分譲地']);

        return $this->lot($other, 1, 20000000);
    }

    public function test_a_lot_of_another_project_is_refused(): void
    {
        $foreign = $this->anotherProjectLot();
        $statuses = [$foreign->project->status->value, $this->project->status->value];
        $before = ReContract::count();
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[3]);
        // 手で組んだ送信: 分譲地は平井分譲地のまま、区画の番号だけを北条分譲地の区画にする
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01', 'lot_id' => (string) $foreign->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, self::LOT_OF_ANOTHER_PROJECT);
        $this->assertSame($before, ReContract::count(), 'ほかの分譲地の区画で契約が保存された');
        $this->assertSame('on_sale', $foreign->fresh()->status->value, 'ほかの分譲地の区画が成約になった');
        $this->assertSame($statuses, [$foreign->project->fresh()->status->value, $this->project->fresh()->status->value]);
    }

    public function test_the_edit_refuses_a_lot_of_another_project(): void
    {
        $foreign = $this->anotherProjectLot();
        $contract = ReContract::where('lot_id', $this->lots[1]->id)->firstOrFail();
        $url = route('realestate.contracts.edit', $contract);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');
        $form = $this->fill($form, ['lot_id' => (string) $foreign->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, self::LOT_OF_ANOTHER_PROJECT);
        $contract->refresh();
        $this->assertSame([$this->project->id, $this->lots[1]->id], [$contract->project_id, $contract->lot_id]);
        $this->assertSame('on_sale', $foreign->fresh()->status->value, 'ほかの分譲地の区画が成約になった');
    }

    /** 分譲地の番号は integer の規則と同じに読む（「+N」でも自分の分譲地の区画なら通す。数字だけで読むと区画がどれも断られる） */
    public function test_a_plus_signed_project_id_with_its_own_lot_saves(): void
    {
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[3]);
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01', 'project_id' => '+' . $this->project->id]);

        $this->landed($this->submit($form, $url));

        $contract = ReContract::where('lot_id', $this->lots[3]->id)->first();
        $this->assertNotNull($contract, '「+N」の分譲地で自分の区画の契約が保存されなかった');
        $this->assertSame($this->project->id, $contract->project_id);
    }

    /**
     * 整数でない分譲地の番号（手で組んだフォームの「9.0」）は、分譲地の誤りとして断る（2026-12-02）。
     * 直す前は exists が DB で数として比べて通し、区画の欄に「選択された区画は存在しません。」だけが出ていた（区画は正しいのに）。
     * 分譲地の番号が読めないときは、区画の欄にその文を重ねない。
     * ⚠ JSON の本文の数の 9.0 は integer の規則も 9 と読む（filter_var）ので、分譲地 9 として通る（土地の区画の Ruling 6 と同じ）
     */
    public function test_a_non_integer_project_id_is_refused_as_the_project(): void
    {
        $before = ReContract::count();
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[3]);
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01', 'project_id' => $this->project->id . '.0']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, '分譲地は整数で入力してください。');
        $this->assertStringNotContainsString(e(self::LOT_OF_ANOTHER_PROJECT), $html, '区画は正しいのに「区画は存在しません」が重なった');
        $this->assertSame($before, ReContract::count(), '整数でない分譲地の番号で契約が保存された');
        $this->assertSame('on_sale', $this->lots[3]->fresh()->status->value);
    }

    /**
     * 分譲地の番号が読めないときに区画の分譲地を見ないのは、読めない番号を integer の規則が必ず断るから。
     * 「+N」は integer の規則が通すので、ここで読めないとほかの分譲地の区画がすり抜ける（読み方を integer の規則とそろえる守り）
     */
    public function test_a_plus_signed_project_id_with_a_lot_of_another_project_is_refused(): void
    {
        $foreign = $this->anotherProjectLot();
        $before = ReContract::count();
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[3]);
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01',
            'project_id' => '+' . $this->project->id, 'lot_id' => (string) $foreign->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, self::LOT_OF_ANOTHER_PROJECT);
        $this->assertSame($before, ReContract::count(), '「+N」の分譲地でほかの分譲地の区画の契約が保存された');
        $this->assertSame('on_sale', $foreign->fresh()->status->value);
    }

    // ============================================================
    // 編集画面で分譲地を選び直して戻しても、今の区画を選べる（Bug #153 の範囲外）
    // ============================================================

    /**
     * 区画 1 の契約（区画 1 は実際の形に合わせて「成約」にする＝ステータスでも「取られている」でも外れる形）。
     * 契約の番号を分譲地・区画の番号と違う値にする（setUp の契約は 1 で、分譲地も区画 1 も 1。同じだと、
     * 画面が今の契約の代わりに分譲地や区画の番号を渡しても見分けられない）。区画 5（未販売）の契約は番号を進めるだけ。
     */
    private function soldContractOnLot1(): ReContract
    {
        ReContract::where('lot_id', $this->lots[1]->id)->delete();
        $this->contractOn($this->lots[5]);
        $this->lots[1]->update(['status' => 'sold']);
        $contract = $this->contractOn($this->lots[1]);
        $this->assertNotContains($contract->id, [$this->project->id, $this->lots[1]->id], '前提: 契約の番号が分譲地・区画の番号と同じ');

        return $contract;
    }

    /** @return array<int, int> */
    private function lotIdsOf(array $response): array
    {
        return array_map(fn ($row) => $row['id'], $response['body']);
    }

    public function test_the_project_lots_api_keeps_the_lot_of_the_contract_being_edited(): void
    {
        $contract = $this->soldContractOnLot1();

        $response = $this->apiResponse(route('api.realestate.project-lots', [$this->project, 'current_contract_id' => $contract->id]));

        $this->assertSame($this->ids(1, 3, 4), $this->lotIdsOf($response), '編集中の契約の今の区画が区画の一覧に無い');
    }

    /** 今の契約が読めない値（無い・数字でない・配列・無い番号）は「今の契約なし」で今と同じ一覧（Bug #97 の形・500 にしない） */
    public function test_the_project_lots_api_ignores_an_unreadable_current_contract(): void
    {
        $this->soldContractOnLot1();
        $base = route('api.realestate.project-lots', $this->project);

        foreach (['', '?current_contract_id=abc', '?current_contract_id%5B%5D=1', '?current_contract_id=999999', '?current_contract_id=1.0'] as $query) {
            $this->assertSame($this->ids(3, 4), $this->lotIdsOf($this->apiResponse($base . $query)), "{$query} で一覧が変わった");
        }
    }

    public function test_switching_the_project_away_and_back_still_offers_the_current_lot(): void
    {
        $contract = $this->soldContractOnLot1();
        $other = $this->anotherProjectLot()->project;
        $url = route('realestate.contracts.edit', $contract);
        $needle = 'action="' . route('realestate.contracts.update', $contract) . '"';
        $html = $this->htmlOf($url);
        // 分譲地を北条分譲地に替え、平井分譲地に戻してから区画 1 を選ぶ（前の応答が返ってから次へ進む）
        $steps = 'data.projectId = "' . $other->id . '"; data.onProjectChange();
            setImmediate(function () { data.projectId = "' . $this->project->id . '"; data.onProjectChange();
                setImmediate(function () { data.lotId = "' . $this->lots[1]->id . '"; }); });';

        // 1 回目: JS が組んだ要求を取り出す（区画と原価を 2 回ずつ）。2 回目: その要求をそのまま送った応答を JS に返す
        // （応答を手で組むと、画面の URL から今の契約が消えても緑になる＝Bug #35 / #47）
        $requests = $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', $steps)['requests'];
        $this->assertCount(4, $requests);
        $this->assertStringContainsString('current_contract_id=' . $contract->id, $requests[2]['url'], '区画の取り直しに今の契約が渡っていない');
        $responses = array_map(fn (array $request) => $this->asFetchResponse($this->sendCaptured($request)), $requests);

        $form = $this->browserForm($html, $needle, 'contractEditForm', $steps, $responses);
        $this->assertSame([(string) $this->project->id, (string) $this->lots[1]->id], [$form['fields']['project_id'], $form['fields']['lot_id']]);
        $form = $this->fill($form, ['memo' => '分譲地を選び直して戻した']);

        $after = $this->landed($this->submit($form, $url));

        $this->assertFlash($after, 'success', '契約情報を更新しました。');
        $contract->refresh();
        $this->assertSame([$this->project->id, $this->lots[1]->id], [$contract->project_id, $contract->lot_id]);
        $this->assertSame('sold', $this->lots[1]->fresh()->status->value, '今の区画が成約でなくなった');
    }

    // ============================================================
    // 分譲地を選び直して元の分譲地・元の区画に戻したら、保存済みの原価と土地の契約金額に戻す（利用者の決定 G-ア）
    // ============================================================

    /** 区画の選択欄の @change の式（画面が区画を選んだときに呼ぶもの。テストはこの式をそのまま呼ぶ＝配線を外すと落ちる） */
    private function lotSelectChange(string $html): string
    {
        $this->assertSame(1, preg_match('/<select name="lot_id"[^>]*>/', $html, $tag), '区画の選択欄が無い');
        $this->assertSame(1, preg_match('/@change="([^"]+)"/', $tag[0], $change), '区画の選択欄に @change が無い（区画を選んでも保存済みの金額に戻せない）');

        return $change[1];
    }

    /**
     * 区画 1 の契約の編集画面で、$switches の分譲地（'' は「選択してください」）へ順に替えてから平井分譲地に戻し、区画 $lot を選んだフォーム。
     * 平井分譲地には原価 25,000,000 円（5 区画で 1 区画あたり 5,000,000 円）を入れておく（保存済みの原価 8,000,000 円と違う値にする）。
     * $lotBeforeResponses なら、平井分譲地に戻した直後（区画と原価の応答が返る前）に区画を選ぶ。
     *
     * @param  array<int, string>  $switches
     * @return array{0: ReContract, 1: array, 2: string}  契約・フォーム・画面の URL
     */
    private function switchedAndBackForm(array $switches, ReProjectLot $lot, bool $lotBeforeResponses = false): array
    {
        $contract = $this->soldContractOnLot1();
        ReProjectCost::create(['project_id' => $this->project->id, 'cost_item_id' => $this->surveyItem->id, 'estimated_amount' => 25000000]);
        $url = route('realestate.contracts.edit', $contract);
        $html = $this->htmlOf($url);
        $change = $this->lotSelectChange($html);

        // 前の応答が返ってから次へ進む（setImmediate で入れ子にする）
        $chooseLot = 'data.lotId = "' . $lot->id . '"; data.' . $change . ';';
        $steps = 'data.projectId = "' . $this->project->id . '"; data.onProjectChange(); '
            . ($lotBeforeResponses ? $chooseLot : 'setImmediate(function () { ' . $chooseLot . ' });');
        foreach (array_reverse($switches) as $projectId) {
            $steps = 'data.projectId = "' . $projectId . '"; data.onProjectChange(); setImmediate(function () { ' . $steps . ' });';
        }

        $requests = $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', $steps)['requests'];
        $responses = array_map(fn (array $request) => $this->asFetchResponse($this->sendCaptured($request)), $requests);
        $form = $this->browserForm($html, 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm', $steps, $responses);

        return [$contract, $form, $url];
    }

    public function test_switching_the_project_away_and_back_restores_the_saved_amounts(): void
    {
        $other = $this->anotherProjectLot()->project;
        [$contract, $form, $url] = $this->switchedAndBackForm(['', (string) $other->id], $this->lots[1]);

        $this->assertSame(
            [(string) $this->lots[1]->id, '8000000', '10000000'],
            [$form['fields']['lot_id'], $form['fields']['cost_amount'], $form['fields']['contract_amount_land']],
            '元の分譲地・元の区画に戻したのに、保存済みの原価・土地の契約金額に戻っていない'
        );

        $after = $this->landed($this->submit($this->fill($form, ['memo' => '分譲地を選び直して戻した']), $url));

        $this->assertFlash($after, 'success', '契約情報を更新しました。');
        $contract->refresh();
        $this->assertSame([8000000, 10000000], [$contract->cost_amount, $contract->contract_amount_land]);
    }

    /** 原価の応答が区画を選んだあとで返っても、保存済みの原価のまま（応答で 1 区画あたりの原価に上書きしない） */
    public function test_the_cost_response_after_choosing_the_saved_lot_keeps_the_saved_amounts(): void
    {
        $other = $this->anotherProjectLot()->project;
        [, $form] = $this->switchedAndBackForm([(string) $other->id], $this->lots[1], lotBeforeResponses: true);

        $this->assertSame(
            [(string) $this->lots[1]->id, '8000000', '10000000'],
            [$form['fields']['lot_id'], $form['fields']['cost_amount'], $form['fields']['contract_amount_land']],
            '区画を選んだあとで返った原価の応答が、保存済みの原価を上書きした'
        );
    }

    /**
     * 区画の無い保存済みの契約（古いデータ）でも、ほかの分譲地を選んでいるあいだは保存済みの金額に戻さない
     * （区画は空どうしで「同じ」になるので、分譲地も保存済みと同じときだけ戻す）
     */
    public function test_another_project_is_not_mistaken_for_the_saved_one_without_a_lot(): void
    {
        $otherLot = $this->anotherProjectLot();
        ReProjectCost::create(['project_id' => $otherLot->project_id, 'cost_item_id' => $this->surveyItem->id, 'estimated_amount' => 3000000]);
        $contract = ReContract::create([
            'department' => 'realestate', 'contract_type' => 'subdivision_lot', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '平井分譲地', 'project_id' => $this->project->id, 'lot_id' => null, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 10000000, 'cost_amount' => 8000000, 'created_by' => $this->user->id,
        ]);
        $html = $this->htmlOf(route('realestate.contracts.edit', $contract));
        $steps = 'data.projectId = "' . $otherLot->project_id . '"; data.onProjectChange();';

        $requests = $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', $steps)['requests'];
        $responses = array_map(fn (array $request) => $this->asFetchResponse($this->sendCaptured($request)), $requests);
        $form = $this->browserForm($html, 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm', $steps, $responses);

        $this->assertSame(['', '3000000'], [$form['fields']['lot_id'], $form['fields']['cost_amount']], 'ほかの分譲地なのに保存済みの原価に戻した');
    }

    /** 戻った分譲地でほかの区画を選んでいるあいだは今どおり（1 区画あたりの原価のまま。土地の契約金額は空にしたまま） */
    public function test_another_lot_of_the_saved_project_keeps_the_per_lot_cost(): void
    {
        $other = $this->anotherProjectLot()->project;
        [, $form] = $this->switchedAndBackForm(['', (string) $other->id], $this->lots[3]);

        $this->assertSame(
            [(string) $this->lots[3]->id, '5000000', ''],
            [$form['fields']['lot_id'], $form['fields']['cost_amount'], $form['fields']['contract_amount_land']]
        );
    }

    // ============================================================
    // 新しく選ぶ区画は販売中・商談中だけ（画面の選択肢と同じ）。今の区画（保存済み）はステータスを問わない（利用者の決定 B-①）
    // ============================================================

    private const NOT_SELECTABLE = 'この区画（:number号地）はステータスが「:status」のため選べません。販売中・商談中の区画を選んでください。';

    private function notSelectable(int $number, string $status): string
    {
        return strtr(self::NOT_SELECTABLE, [':number' => (string) $number, ':status' => $status]);
    }

    /** @return array<string, array{0: string, 1: string}> 区画のステータス・画面に出す名前 */
    public static function offSaleStatuses(): array
    {
        return ['未販売' => ['unsold', '未販売'], '成約' => ['sold', '成約']];
    }

    /** 画面を開いたあとで区画 3 が販売中でなくなった（古い画面から送る） */
    #[DataProvider('offSaleStatuses')]
    public function test_registering_on_a_lot_that_went_off_sale_after_the_screen_opened_is_refused(string $status, string $label): void
    {
        $before = ReContract::count();
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[3]);
        $this->assertSame([(string) $this->lots[3]->id, '12000000'], [$form['fields']['lot_id'], $form['fields']['contract_amount_land']]);
        $this->lots[3]->update(['status' => $status]);
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $this->notSelectable(3, $label));
        $this->assertSame($before, ReContract::count(), '販売中でない区画で契約が保存された');
        $this->assertSame($status, $this->lots[3]->fresh()->status->value);

        $again = $this->browserForm($html, 'action="' . route('realestate.contracts.store') . '"', 'contractForm');
        $this->assertSame('', $again['fields']['lot_id'] ?? '', '選べない区画が選ばれたまま戻っている');
        $this->assertSame('', $again['fields']['contract_amount_land'] ?? '', '選べない区画が自動で入れた金額が残っている');
    }

    /** 手で組んだ送信: 画面の選択肢に無い未販売の区画 5 の番号を送る（「+N」でも同じ） */
    #[DataProvider('lotIdPrefixes')]
    public function test_a_hand_crafted_unsold_lot_is_refused(string $prefix): void
    {
        $before = ReContract::count();
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[3]);
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01', 'lot_id' => $prefix . $this->lots[5]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $this->notSelectable(5, '未販売'));
        $this->assertSame($before, ReContract::count(), '未販売の区画で契約が保存された');
        $this->assertSame('unsold', $this->lots[5]->fresh()->status->value);
    }

    /** @return array<string, array{0: string}> */
    public static function lotIdPrefixes(): array
    {
        return ['数字だけ' => [''], '「+」付き' => ['+']];
    }

    /** 商談中の区画は画面の選択肢にあるので、選んで保存できる（直しすぎの守り） */
    public function test_a_negotiating_lot_can_be_registered(): void
    {
        $url = route('realestate.contracts.create');
        $form = $this->subdivisionForm($this->htmlOf($url), $this->lots[4]);
        $form = $this->fill($form, ['buyer_id' => (string) $this->buyer('佐藤', '花子')->id, 'contract_date' => '2026-10-01']);

        $this->landed($this->submit($form, $url));

        $this->assertNotNull(ReContract::where('lot_id', $this->lots[4]->id)->first(), '商談中の区画で契約が保存されなかった');
        $this->assertSame('sold', $this->lots[4]->fresh()->status->value);
    }

    /** 今の区画（保存済み）は、ステータスが何でも（食い違ったデータでも）そのまま保存できる（Bug #130）。「+N」でも同じ */
    #[DataProvider('currentLotCases')]
    public function test_the_edit_keeps_its_current_lot_whatever_its_status(string $status, string $prefix): void
    {
        $contract = ReContract::where('lot_id', $this->lots[1]->id)->firstOrFail();
        $this->lots[1]->update(['status' => $status]);
        $url = route('realestate.contracts.edit', $contract);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');
        $this->assertSame((string) $this->lots[1]->id, $form['fields']['lot_id']);
        $form = $this->fill($form, ['memo' => '更新します', 'lot_id' => $prefix . $this->lots[1]->id]);

        $after = $this->landed($this->submit($form, $url));

        $this->assertFlash($after, 'success', '契約情報を更新しました。');
        $contract->refresh();
        $this->assertSame([$this->lots[1]->id, '更新します'], [$contract->lot_id, $contract->memo]);
    }

    /** @return array<string, array{0: string, 1: string}> 今の区画のステータス・区画の番号の前に付ける文字 */
    public static function currentLotCases(): array
    {
        return [
            '成約' => ['sold', ''],
            '未販売（食い違ったデータ）' => ['unsold', ''],
            '未販売で「+N」' => ['unsold', '+'],
        ];
    }

    public function test_the_edit_refuses_switching_to_an_unsold_lot(): void
    {
        $contract = ReContract::where('lot_id', $this->lots[1]->id)->firstOrFail();
        $url = route('realestate.contracts.edit', $contract);
        $needle = 'action="' . route('realestate.contracts.update', $contract) . '"';
        $form = $this->fill($this->browserForm($this->htmlOf($url), $needle, 'contractEditForm'), ['lot_id' => (string) $this->lots[5]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $this->notSelectable(5, '未販売'));
        $this->assertSame($this->lots[1]->id, $contract->fresh()->lot_id);
        $this->assertSame(['on_sale', 'unsold'], [$this->lots[1]->fresh()->status->value, $this->lots[5]->fresh()->status->value]);

        $again = $this->browserForm($html, $needle, 'contractEditForm');
        $this->assertSame('', $again['fields']['lot_id'] ?? '', '選べない区画が選ばれたまま戻っている');
    }

    /** 取られた区画は、ステータスより先に「誰に取られているか」を出す（どちらの断りでも保存はしない） */
    public function test_a_taken_lot_reports_the_taker_rather_than_its_status(): void
    {
        $before = ReContract::count();
        $form = $this->takenLotForm();
        $this->lots[3]->update(['status' => 'sold']);

        $html = $this->landed($this->submit($form, route('realestate.contracts.create')));

        $this->assertErrorItem($html, self::TAKEN_BY_PROPERTY);
        $this->assertStringNotContainsString(e($this->notSelectable(3, '成約')), $html, 'ステータスの断りも並んでいる');
        $this->assertSame($before, ReContract::count());
    }
}
