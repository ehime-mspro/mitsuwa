<?php

namespace Tests\Feature\Housing\Screens;

use App\Enums\HousingPropertyStatus;
use App\Enums\UserRole;
use App\Models\HsContract;
use App\Models\HsProperty;
use App\Models\HsPropertyFile;
use App\Models\ReProject;
use App\Models\ReProjectLot;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SignsOutElsewhere;

/**
 * 建売物件の登録（土地の紐づけ先は画面の JS が API から取る）・編集・一覧のステータスの小窓・ファイルの削除・
 * 契約の登録画面を、描いた画面から送る往復で見る。
 *
 * ⚠ 登録画面の分譲地・区画・仕入れ案件の選択欄は `<template x-for>` の選択肢（Top trap #3）。browserForm() は
 *   x-model の値が選択肢に無ければ落とす（ブラウザでは何も選ばれず、送られない）。
 */
class PropertyScreensTest extends HousingScreenTestCase
{
    use SignsOutElsewhere;

    /** 部品 _ajax_save_failure の script の目印（断られた応答を画面に戻すときに一緒に読む） */
    private const SAVE_FAILURE_SCRIPT = 'function ajaxSaveFailureMessage(';

    private function storeNeedle(): string
    {
        return 'action="' . route('housing.properties.store') . '"';
    }

    /** 登録画面で分譲地区画を選ぶ（区画の一覧は JS が API から取る。その応答をそのまま返す） */
    private function projectLotForm(string $html, ReProject $project, ReProjectLot $lot): array
    {
        $responses = [$this->apiResponse(route('api.housing.project-lots', ['project_id' => $project->id]))];

        return $this->browserForm($html, $this->storeNeedle(), 'housingPropertyForm',
            'data.landSourceType = "project_lot"; data.onSourceTypeChange(); data.selectedProjectId = "' . $project->id . '"; data.onProjectChange();
             setImmediate(function () { data.selectedLotId = "' . $lot->id . '"; data.onLotChange(); });', $responses);
    }

    public function test_a_property_on_a_project_lot_is_registered_from_the_screen(): void
    {
        $project = $this->project();
        $lot = $this->lot($project, 3);
        $used = $this->lot($project, 4);
        $this->property(['land_source_type' => 'project_lot', 're_project_lot_id' => $used->id]);
        $url = route('housing.properties.create');

        $form = $this->projectLotForm($this->htmlOf($url), $project, $lot);
        $run = $form['run'];
        $this->assertSame(route('api.housing.project-lots', ['project_id' => $project->id]), $run['requests'][0]['url']);
        $this->assertSame([$lot->id], array_column($run['state']['lots'], 'id'), '建売に使った区画が選択肢に残っている');
        $this->assertSame(['project_lot', (string) $lot->id, '愛媛県松山市平井町1', '200'],
            [$form['fields']['land_source_type'], $form['fields']['re_project_lot_id'], $form['fields']['address'], $form['fields']['land_area_sqm']],
            '区画を選んでも紐づけ・所在地・面積が入らない');
        $form = $this->fill($form, ['property_name' => '平井 建売 2', 'building_cost' => '18000000']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '建売物件「HS-002」を登録しました。');
        $property = HsProperty::where('property_code', 'HS-002')->firstOrFail();
        $this->assertSame([$lot->id, null, '愛媛県松山市平井町1', 18000000, $this->user->id],
            [$property->re_project_lot_id, $property->re_procurement_id, $property->address, $property->building_cost, $property->created_by]);
    }

    public function test_a_property_on_a_procurement_is_registered_from_the_screen(): void
    {
        $procurement = $this->procurement();
        $url = route('housing.properties.create');
        $responses = [$this->apiResponse(route('api.housing.procurement-info', $procurement))];

        $form = $this->browserForm($this->htmlOf($url), $this->storeNeedle(), 'housingPropertyForm',
            'data.landSourceType = "procurement"; data.onSourceTypeChange(); data.selectedProcurementId = "' . $procurement->id . '"; data.onProcurementChange();', $responses);
        $this->assertSame([(string) $procurement->id, '愛媛県松山市勝山町1-1', '150'],
            [$form['fields']['re_procurement_id'], $form['fields']['address'], $form['fields']['land_area_sqm']], '仕入れ案件を選んでも所在地・面積が入らない');
        $form = $this->fill($form, ['property_name' => '勝山 建売']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '建売物件「HS-001」を登録しました。');
        $property = HsProperty::firstOrFail();
        $this->assertSame([null, $procurement->id], [$property->re_project_lot_id, $property->re_procurement_id]);
    }

    public function test_the_selected_lot_survives_an_input_error_on_the_registration_screen(): void
    {
        $project = $this->project();
        $lot = $this->lot($project, 3);
        $this->lot($project, 5);
        $url = route('housing.properties.create');
        $form = $this->projectLotForm($this->htmlOf($url), $project, $lot);

        // 物件名を書き忘れて送る
        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, trans('validation.required', ['attribute' => '物件名']));
        // 戻った画面をそのまま送り直す（区画は選び直さない）
        $again = $this->browserForm($html, $this->storeNeedle(), 'housingPropertyForm');
        $this->assertSame((string) $lot->id, $again['fields']['re_project_lot_id'] ?? null, '入力エラーで戻ると選んでいた区画が消える');
        $this->assertSame([], $again['run']['requests'], '戻った画面が区画の一覧を API から取り直している（サーバが描いた一覧を使う）');
        $again = $this->fill($again, ['property_name' => '平井 建売 2']);

        $html = $this->landed($this->submit($again, $url));

        $this->assertFlash($html, 'success', '建売物件「HS-001」を登録しました。');
        $this->assertSame($lot->id, HsProperty::firstOrFail()->re_project_lot_id);
    }

    public function test_a_project_lot_property_without_a_lot_is_refused(): void
    {
        $project = $this->project();
        $this->lot($project, 3);
        $url = route('housing.properties.create');
        $form = $this->browserForm($this->htmlOf($url), $this->storeNeedle(), 'housingPropertyForm', 'data.landSourceType = "project_lot"; data.onSourceTypeChange();');
        $form = $this->fill($form, ['property_name' => '区画なし', 'address' => '松山市']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, '土地紐づけ種別が分譲地区画のときは、区画を選んでください。');
        $this->assertSame(0, HsProperty::count());
    }

    public function test_the_edit_screen_saves_what_it_shows(): void
    {
        $project = $this->project();
        $lot = $this->lot($project, 3);
        $property = $this->property(['land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id, 'building_cost' => 15000000, 'land_area_sqm' => 200]);
        $url = route('housing.properties.edit', $property);

        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $property) . '"', 'housingPropertyForm');
        $this->assertSame(['PUT', 'project_lot', (string) $lot->id, '愛媛県松山市平井町1-3', '15000000'],
            [$form['fields']['_method'], $form['fields']['land_source_type'], $form['fields']['re_project_lot_id'], $form['fields']['address'], $form['fields']['building_cost']],
            '編集画面に今の値が入っていない');
        $form = $this->fill($form, ['building_cost' => '16000000']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '建売物件「HS-001」を更新しました。');
        $property->refresh();
        $this->assertSame([16000000, $lot->id, $this->user->id], [$property->building_cost, $property->re_project_lot_id, $property->updated_by]);
    }

    // ============================================================
    // 一覧のステータスの小窓・詳細のファイルの削除（Ajax）
    // ============================================================

    public function test_the_status_is_changed_from_the_list(): void
    {
        $property = $this->property();
        $editor = $this->member(UserRole::Manager, '変更 花子');
        $this->user = $editor;
        $html = $this->htmlOf(route('housing.properties.index'));
        $factory = $this->xData($html, 'housingPropertyStatusCell');
        $steps = 'data.select(data.options.find(function (o) { return o.value === "construction"; }));';

        $run = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps);
        $this->assertSame(['PATCH', route('housing.properties.update-status', $property)], [$run['requests'][0]['method'], $run['requests'][0]['url']]);
        $response = $this->actingAs($editor)->sendCaptured($run['requests'][0]);
        $response->assertOk();

        $property->refresh();
        $this->assertSame([HousingPropertyStatus::Construction, $editor->id], [$property->status, $property->updated_by], 'ステータスを変えた人が更新者に残っていない');
        $after = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps, [$this->asFetchResponse($response)], true, ['value', 'label', 'open']);
        $this->assertSame(['construction', HousingPropertyStatus::Construction->label(), false], $after['evaluated']);
    }

    /** 画面を開いたまま時間がたったか、ほかの画面でログアウトしたあとにステータスを変えると、理由が日本語で出る（Bug #137） */
    public function test_a_status_change_after_the_session_expired_says_why(): void
    {
        $property = $this->property();
        $before = $property->status;
        $html = $this->htmlOf(route('housing.properties.index'));
        $factory = $this->xData($html, 'housingPropertyStatusCell');
        $steps = 'data.select(data.options.find(function (o) { return o.value === "construction"; }));';

        $request = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps)['requests'][0];
        $this->enforceCsrfToken();
        $response = $this->sendCaptured($this->withExpiredToken($request))->assertStatus(419);
        $after = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps, [$this->asFetchResponse($response)], true, ['value'], withScripts: [self::SAVE_FAILURE_SCRIPT]);

        $this->assertSame([self::EXPIRED_JSON_MESSAGE], $after['alerts']);
        $this->assertSame([$before->value], $after['evaluated'], '断られたのに画面のステータスが変わった');
        $this->assertSame($before, $property->fresh()->status);
    }

    /** ほかの画面でパスワードを変えたあとにステータスを変えると、ログインが切れて 401 になる。理由が日本語で出る（直す前は「…（401）」） */
    public function test_a_status_change_after_the_password_changed_elsewhere_says_why(): void
    {
        $property = $this->property();
        $before = $property->status;
        $html = $this->htmlOf(route('housing.properties.index'));
        $factory = $this->xData($html, 'housingPropertyStatusCell');
        $steps = 'data.select(data.options.find(function (o) { return o.value === "construction"; }));';

        $request = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps)['requests'][0];
        $this->changePasswordElsewhere();
        $response = $this->sendCaptured($request)->assertUnauthorized();
        $after = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps, [$this->asFetchResponse($response)], true, ['value'], withScripts: [self::SAVE_FAILURE_SCRIPT]);

        $this->assertSame([self::SIGNED_OUT_JSON_MESSAGE], $after['alerts']);
        $this->assertSame([$before->value], $after['evaluated'], '断られたのに画面のステータスが変わった');
        $this->assertSame($before, $property->fresh()->status);
    }

    /** ログインと関係の無い断り（開いたあとで物件が消えた 404）は、番号つきの今の文のまま（サーバーの英語の文は出さない） */
    public function test_a_status_change_that_fails_otherwise_keeps_the_numbered_message(): void
    {
        $property = $this->property();
        $html = $this->htmlOf(route('housing.properties.index'));
        $factory = $this->xData($html, 'housingPropertyStatusCell');
        $steps = 'data.select(data.options.find(function (o) { return o.value === "construction"; }));';

        $request = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps)['requests'][0];
        $property->delete();
        $response = $this->sendCaptured($request)->assertNotFound();
        $after = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps, [$this->asFetchResponse($response)], withScripts: [self::SAVE_FAILURE_SCRIPT]);

        $this->assertSame(['進捗ステータスの更新に失敗しました（404）'], $after['alerts']);
    }

    /**
     * 画面を開いたあとで役割が一般担当に変わってからステータスを変えると、403 の理由が出る（直す前は「…（403）」）。
     * 利用者は住宅事業に属する経営層なので、部署の確かめは通り、役割の確かめ（role:executive,manager）が断る
     */
    public function test_a_status_change_by_a_user_who_lost_the_permission_says_why(): void
    {
        $property = $this->property();
        $before = $property->status;
        $html = $this->htmlOf(route('housing.properties.index'));
        $factory = $this->xData($html, 'housingPropertyStatusCell');
        $steps = 'data.select(data.options.find(function (o) { return o.value === "construction"; }));';

        $request = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps)['requests'][0];
        $this->user->role = UserRole::Staff;
        $this->user->save();
        $response = $this->sendCaptured($request)->assertForbidden();
        $after = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps, [$this->asFetchResponse($response)], true, ['value'], withScripts: [self::SAVE_FAILURE_SCRIPT]);

        $this->assertSame(['進捗ステータスを更新できませんでした。このページへのアクセス権限がありません。'], $after['alerts']);
        $this->assertSame([$before->value], $after['evaluated'], '断られたのに画面のステータスが変わった');
        $this->assertSame($before, $property->fresh()->status);
    }

    /** 419・401・403 でも本文が JSON でない（HTML で返った）ときは、番号つきの今の文（読めない本文を理由として出さない） */
    public function test_a_status_change_answered_with_html_keeps_the_numbered_message(): void
    {
        $before = $this->property()->status;
        $html = $this->htmlOf(route('housing.properties.index'));
        $factory = $this->xData($html, 'housingPropertyStatusCell');
        $steps = 'data.select(data.options.find(function (o) { return o.value === "construction"; }));';

        foreach ([419, 401, 403] as $status) {
            $after = $this->driveAlpine($html, 'housingPropertyStatusCell', $factory, $steps, [$this->htmlResponse($status)], true, ['value'], withScripts: [self::SAVE_FAILURE_SCRIPT]);

            $this->assertSame(["進捗ステータスの更新に失敗しました（{$status}）"], $after['alerts'], "{$status}: 番号つきの今の文でない");
            $this->assertSame([$before->value], $after['evaluated'], "{$status}: 断られたのに画面のステータスが変わった");
        }
    }

    public function test_a_file_is_deleted_from_the_detail_screen(): void
    {
        Storage::fake('public');
        $property = $this->property();
        Storage::disk('public')->put('housing-files/' . $property->id . '/a.pdf', '%PDF-1.4');
        $file = HsPropertyFile::create([
            'property_id' => $property->id, 'category' => 'other', 'file_name' => '図面.pdf', 'file_path' => 'housing-files/' . $property->id . '/a.pdf',
            'file_size' => 8, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id,
        ]);
        $html = $this->htmlOf(route('housing.properties.show', $property));
        $steps = 'data.deleteFile(data.files.other[0].id, "other");';

        $run = $this->driveAlpine($html, 'housingFileManager', 'housingFileManager()', $steps);
        $this->assertSame(['このファイルを削除しますか？'], $run['confirms']);
        $this->assertSame(['DELETE', route('housing.properties.files.destroy', [$property, $file])], [$run['requests'][0]['method'], $run['requests'][0]['url']]);
        $response = $this->sendCaptured($run['requests'][0]);
        $response->assertOk();

        $this->assertNull($file->fresh());
        Storage::disk('public')->assertMissing('housing-files/' . $property->id . '/a.pdf');
        $after = $this->driveAlpine($html, 'housingFileManager', 'housingFileManager()', $steps, [$this->asFetchResponse($response)], true, ['files.other.length', 'uploadMessage']);
        $this->assertSame([0, '削除しました。'], $after['evaluated']);
    }

    // ============================================================
    // 詳細のファイルのアップロードが断られたときの文（2026-12-02。ほかの画面と同じ部品 _ajax_save_failure の言い方）
    // ============================================================

    /** 詳細の「アップロード」でファイルを選んだときの手順（画面の JS は FormData で送り、本文を text() で読む） */
    private const UPLOAD_STEPS = 'data.uploadFile({ target: { files: [{ name: "図面.pdf", size: 8 }], value: "x" } }, "other");';

    /** @return array{0: string, 1: array} [詳細の HTML, 画面の JS が組んだアップロードの要求] */
    private function uploadRequest(HsProperty $property): array
    {
        $html = $this->htmlOf(route('housing.properties.show', $property));
        $request = $this->driveAlpine($html, 'housingFileManager', 'housingFileManager()', self::UPLOAD_STEPS)['requests'][0];
        $this->assertSame(['POST', route('housing.properties.files.store', $property)], [$request['method'], $request['url']]);

        return [$html, $request];
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed} [uploadMessage, uploadSuccess, その種類のファイルの数] */
    private function uploadAnswered(string $html, array $response): array
    {
        return $this->driveAlpine($html, 'housingFileManager', 'housingFileManager()', self::UPLOAD_STEPS, [$response], true,
            ['uploadMessage', 'uploadSuccess', 'files.other.length'], withScripts: [self::SAVE_FAILURE_SCRIPT])['evaluated'];
    }

    /**
     * 画面を開いたまま時間がたったか、ほかの画面でログアウトしたあとにアップロードすると、ほかの画面と同じサーバーの文だけを出す
     * （Bug #137。直す前は独自の文「セッションが切れました。ページを再読込してください。」）。本文が JSON でない 419 は番号つきの文
     * （2026-12-03 に「アップロード失敗（HTTP N）」から「アップロードに失敗しました（N）」へ。Bug #157）
     */
    public function test_a_file_upload_after_the_session_expired_says_the_shared_message(): void
    {
        Storage::fake('public');
        $property = $this->property();
        [$html, $request] = $this->uploadRequest($property);

        $this->enforceCsrfToken();
        $response = $this->sendCaptured($this->withExpiredToken($request))->assertStatus(419);

        $this->assertSame([self::EXPIRED_JSON_MESSAGE, false, 0], $this->uploadAnswered($html, $this->asFetchResponse($response)));
        $this->assertSame(['アップロードに失敗しました（419）', false, 0], $this->uploadAnswered($html, $this->htmlResponse(419)), '本文が HTML の 419');
        $this->assertSame(0, HsPropertyFile::count());
    }

    /** ほかの画面でパスワードを変えたあとにアップロードすると 401。サーバーの文だけを出す（直す前は「アップロード失敗: 」を前に付けていた） */
    public function test_a_file_upload_after_the_password_changed_elsewhere_says_why(): void
    {
        Storage::fake('public');
        $property = $this->property();
        [$html, $request] = $this->uploadRequest($property);

        $this->changePasswordElsewhere();
        $response = $this->sendCaptured($request)->assertUnauthorized();

        $this->assertSame([self::SIGNED_OUT_JSON_MESSAGE, false, 0], $this->uploadAnswered($html, $this->asFetchResponse($response)));
        $this->assertSame(0, HsPropertyFile::count());
    }

    /** 画面を開いたあとで役割が一般担当に変わってからアップロードすると 403。「アップロードできませんでした。」＋理由 */
    public function test_a_file_upload_by_a_user_who_lost_the_permission_says_why(): void
    {
        Storage::fake('public');
        $property = $this->property();
        [$html, $request] = $this->uploadRequest($property);

        $this->user->role = UserRole::Staff;
        $this->user->save();
        $response = $this->sendCaptured($request)->assertForbidden();

        $this->assertSame(['アップロードできませんでした。このページへのアクセス権限がありません。', false, 0],
            $this->uploadAnswered($html, $this->asFetchResponse($response)));
        $this->assertSame(0, HsPropertyFile::count());
    }

    /**
     * ログインや権限と関係の無い断り（入力チェックの 422）は、今までどおりサーバーの入力エラーの文を出す（直しすぎを止める）。
     * 道具の FormData はファイルを名前の文字で送るので、file の欄が「ファイルでない」で断られる
     */
    public function test_a_file_upload_refused_by_the_input_check_keeps_the_reason(): void
    {
        Storage::fake('public');
        $property = $this->property();
        [$html, $request] = $this->uploadRequest($property);

        $response = $this->sendCaptured($request)->assertUnprocessable();
        $reason = $response->json('errors.file.0');
        $this->assertIsString($reason);

        $this->assertSame([$reason, false, 0], $this->uploadAnswered($html, $this->asFetchResponse($response)));
        $this->assertSame(0, HsPropertyFile::count());
    }

    // ============================================================
    // 権限の無い操作のボタンを出さない（H7）
    // ============================================================

    private function soldPropertyWithFile(): HsProperty
    {
        $property = $this->property();
        $this->contract($property, $this->buyer());
        HsPropertyFile::create([
            'property_id' => $property->id, 'category' => 'other', 'file_name' => '図面.pdf', 'file_path' => 'housing-files/x.pdf',
            'file_size' => 8, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id,
        ]);

        return $property;
    }

    /** 詳細画面の操作のボタン（あるかどうか） */
    private function detailButtons(string $html, HsProperty $property): array
    {
        return [
            'edit'            => str_contains($html, 'href="' . route('housing.properties.edit', $property) . '"'),
            'destroy'         => str_contains($html, 'action="' . route('housing.properties.destroy', $property) . '"'),
            'contract_edit'   => str_contains($html, 'href="' . route('housing.contracts.edit', $property) . '"'),
            'contract_delete' => str_contains($html, 'action="' . route('housing.contracts.destroy', $property) . '"'),
            'upload'          => str_contains($html, '@change="uploadFile($event'),
            'file_delete'     => str_contains($html, '@click="deleteFile('),
        ];
    }

    public function test_the_detail_screen_shows_only_the_buttons_the_role_can_use(): void
    {
        $property = $this->soldPropertyWithFile();
        $url = route('housing.properties.show', $property);

        $this->assertSame(array_fill_keys(['edit', 'destroy', 'contract_edit', 'contract_delete', 'upload', 'file_delete'], true),
            $this->detailButtons($this->htmlOf($url), $property), '経営層');

        $this->user = $this->member(UserRole::Manager, '管理 次郎');
        $this->assertSame(['edit' => true, 'destroy' => false, 'contract_edit' => true, 'contract_delete' => false, 'upload' => true, 'file_delete' => false],
            $this->detailButtons($this->htmlOf($url), $property), '管理者');

        $this->user = $this->member(UserRole::Staff, '一般 三郎');
        $this->assertSame(array_fill_keys(['edit', 'destroy', 'contract_edit', 'contract_delete', 'upload', 'file_delete'], false),
            $this->detailButtons($this->htmlOf($url), $property), '一般担当');
    }

    // ============================================================
    // 建売の契約の登録（物件を選ぶ画面から）
    // ============================================================

    public function test_a_contract_is_registered_from_the_property_selection_screen(): void
    {
        $project = $this->project();
        $lot = $this->lot($project, 3, 9000000);
        $property = $this->property(['land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id, 'target_selling_price_building' => 21000000]);
        $buyer = $this->buyer();

        $select = $this->htmlOf(route('housing.contracts.select-building-property'));
        $this->assertTrue(str_contains($select, 'href="' . route('housing.contracts.create', $property) . '"'), '物件を選ぶ画面に契約の登録への入口が無い');
        $url = route('housing.contracts.create', $property);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.contracts.store', $property) . '"', 'buyerSelect',
            'data.$refs.sel.value = "' . $buyer->id . '"; data.onSelect();');
        $this->assertSame(['9000000', '21000000', (string) $buyer->id, '山田 太郎'],
            [$form['fields']['selling_price_land'], $form['fields']['selling_price_building'], $form['fields']['customer_id'], $form['fields']['customer_name']],
            '契約の登録画面に既定の販売価格・選んだ買主が入っていない');
        $form = $this->fill($form, ['contract_date' => '2026-10-01']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '契約を登録しました。物件のステータスが「成約」に更新されました。');
        $contract = HsContract::where('property_id', $property->id)->firstOrFail();
        $this->assertSame([$buyer->id, 9000000, 21000000], [$contract->customer_id, $contract->selling_price_land, $contract->selling_price_building]);
        $this->assertSame('sold', $lot->fresh()->status->value);
    }

    // ============================================================
    // 手で組んだ URL（H8）
    // ============================================================

    public function test_the_lot_api_returns_nothing_for_a_project_id_that_is_not_a_number(): void
    {
        $project = $this->project();
        $this->lot($project, 1);

        $this->actingAs($this->user)->getJson(route('api.housing.project-lots') . '?project_id[]=' . $project->id)
            ->assertOk()->assertExactJson([]);
    }
}
