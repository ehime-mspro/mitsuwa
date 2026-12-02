<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Enums\UserRole;
use App\Models\ReSupplier;
use App\Services\RealEstate\ProcurementToProjectConverter;
use Tests\Concerns\SignsOutElsewhere;

/**
 * 仕入れ先の一覧・登録・詳細・編集・削除と、仕入れ案件の画面の「仕入先として登録」（簡易登録の API）を、
 * 描いた画面から送る往復で見る。
 */
class SupplierScreensTest extends RealEstateScreenTestCase
{
    use SignsOutElsewhere;

    private function supplier(string $name = '松山不動産'): ReSupplier
    {
        return ReSupplier::create(['supplier_code' => 'SUP-001', 'type' => 'corporation', 'name' => $name]);
    }

    public function test_the_list_shows_suppliers(): void
    {
        $this->supplier();

        $supplier = ReSupplier::firstOrFail();
        $html = $this->htmlOf(route('realestate.suppliers.index'));

        // 行の名前が詳細へのリンクになっている（失敗しても画面の HTML を丸ごと出さない）
        $pattern = '/<a href="' . preg_quote(route('realestate.suppliers.show', $supplier), '/') . '"[^>]*>松山不動産<\/a>/u';
        $this->assertSame(1, preg_match($pattern, $html), '一覧に仕入れ先の行が出ていない');
    }

    public function test_a_supplier_is_registered_from_the_screen(): void
    {
        $url = route('realestate.suppliers.create');
        $form = $this->parseForm($this->htmlOf($url), 'action="' . route('realestate.suppliers.store') . '"');
        $form = $this->fill($form, ['type' => 'realtor', 'name' => '道後ホーム', 'phone' => '089-000-0000']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '仕入れ先「道後ホーム」を登録しました。');
        $supplier = ReSupplier::where('name', '道後ホーム')->firstOrFail();
        $this->assertSame('SUP-001', $supplier->supplier_code);
        $this->assertSame('realtor', $supplier->type->value);
        $this->assertSame('089-000-0000', $supplier->phone);
    }

    public function test_a_supplier_without_a_name_is_refused(): void
    {
        $url = route('realestate.suppliers.create');
        $form = $this->fill($this->parseForm($this->htmlOf($url), 'action="' . route('realestate.suppliers.store') . '"'), ['type' => 'corporation', 'name' => '']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, trans('validation.required', ['attribute' => '名前']));
        $this->assertSame(0, ReSupplier::count());
    }

    public function test_the_detail_screen_shows_the_supplier(): void
    {
        $supplier = $this->supplier();

        $html = $this->htmlOf(route('realestate.suppliers.show', $supplier));

        $this->assertSame(1, preg_match('/<h1[^>]*>\s*松山不動産\s*<\/h1>/u', $html), '詳細の見出しに仕入れ先の名前が出ていない');
    }

    public function test_a_supplier_is_edited_from_the_screen(): void
    {
        $supplier = $this->supplier();
        $url = route('realestate.suppliers.edit', $supplier);
        $form = $this->parseForm($this->htmlOf($url), 'action="' . route('realestate.suppliers.update', $supplier) . '"');
        $this->assertSame('PUT', $form['fields']['_method']);
        $this->assertSame('松山不動産', $form['fields']['name'], '編集画面に今の名前が入っていない');
        $form = $this->fill($form, ['contact_person' => '佐伯']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '仕入れ先「松山不動産」を更新しました。');
        $this->assertSame('佐伯', $supplier->fresh()->contact_person);
    }

    public function test_a_supplier_is_deleted_from_the_detail_screen(): void
    {
        $supplier = $this->supplier();
        $url = route('realestate.suppliers.show', $supplier);
        $form = $this->parseForm($this->htmlOf($url), 'action="' . route('realestate.suppliers.destroy', $supplier) . '"');
        $this->assertSame('DELETE', $form['fields']['_method']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '仕入れ先「松山不動産」を削除しました。');
        $this->assertTrue($supplier->fresh()->trashed());
    }

    public function test_a_supplier_used_by_a_procurement_is_not_deleted(): void
    {
        $supplier = $this->supplier();
        $this->procurement(['supplier_id' => $supplier->id]);
        $url = route('realestate.suppliers.show', $supplier);
        $form = $this->parseForm($this->htmlOf($url), 'action="' . route('realestate.suppliers.destroy', $supplier) . '"');

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'error', ReSupplier::IN_USE);
        $this->assertFalse($supplier->fresh()->trashed());
    }

    public function test_the_detail_screen_lists_the_suppliers_projects(): void
    {
        $supplier = $this->supplier();
        $none = $this->htmlOf(route('realestate.suppliers.show', $supplier));
        $this->assertStringNotContainsString('関連する分譲地', $none);

        $project = $this->project(['supplier_id' => $supplier->id, 'project_name' => '平井分譲地']);
        $html = $this->htmlOf(route('realestate.suppliers.show', $supplier));

        $this->assertStringContainsString('関連する分譲地', $html);
        $this->assertStringContainsString('href="' . route('realestate.projects.show', $project) . '"', $html);
        $this->assertStringContainsString('RE-PRJ-001', $html);
        $this->assertStringContainsString('平井分譲地', $html);
        $this->assertStringContainsString('badge-prj-selling', $html);
    }

    public function test_a_supplier_used_only_by_a_project_is_not_deleted(): void
    {
        $supplier = $this->supplier();
        $this->project(['supplier_id' => $supplier->id]);
        $url = route('realestate.suppliers.show', $supplier);
        $form = $this->parseForm($this->htmlOf($url), 'action="' . route('realestate.suppliers.destroy', $supplier) . '"');

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'error', ReSupplier::IN_USE);
        $this->assertFalse($supplier->fresh()->trashed());
    }

    public function test_a_converted_land_keeps_its_supplier_in_use(): void
    {
        $supplier = $this->supplier();
        $land = $this->landProcurement(['supplier_id' => $supplier->id]);
        $project = app(ProcurementToProjectConverter::class)->convert($land, $this->userWithRole(UserRole::Manager));
        $url = route('realestate.suppliers.show', $supplier);
        $detail = $this->htmlOf($url);

        $this->assertStringContainsString('関連する分譲地', $detail);
        $this->assertStringContainsString('href="' . route('realestate.projects.show', $project) . '"', $detail);

        $form = $this->parseForm($detail, 'action="' . route('realestate.suppliers.destroy', $supplier) . '"');
        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'error', ReSupplier::IN_USE);
        $this->assertFalse($supplier->fresh()->trashed());
    }

    // ============================================================
    // 仕入れ案件の画面の「仕入先として登録」（POST /api/realestate/suppliers/quick）
    // ============================================================

    private const QUICK = 'data.supplierQuery = "  新居浜土地  "; data.openQuickRegister(); data.quickType = "individual"; data.submitQuickRegister();';

    public function test_a_supplier_is_registered_from_the_procurement_screen_and_selected(): void
    {
        $html = $this->htmlOf(route('realestate.procurements.create'));
        $withPicker = ['function supplierPicker('];

        $run = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [], true, [], $withPicker);
        $this->assertCount(1, $run['requests']);
        $response = $this->sendCaptured($run['requests'][0]);
        $response->assertStatus(201);

        $supplier = ReSupplier::where('name', '新居浜土地')->firstOrFail();
        $this->assertSame('individual', $supplier->type->value);
        $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->asFetchResponse($response)], true, ['supplierId', 'supplierDisplay', 'quickModalOpen'], $withPicker);
        $this->assertSame([$supplier->id, '新居浜土地', false], $after['evaluated'], '登録した仕入れ先が選ばれていない');
    }

    public function test_a_supplier_with_the_same_name_is_offered_instead_of_registered_again(): void
    {
        $this->supplier('新居浜土地');
        $html = $this->htmlOf(route('realestate.procurements.create'));
        $withPicker = ['function supplierPicker('];

        $run = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [], true, [], $withPicker);
        $response = $this->sendCaptured($run['requests'][0]);
        $response->assertOk();

        $this->assertSame(1, ReSupplier::count(), '同じ名前の仕入れ先がもう一度登録された');
        $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->asFetchResponse($response)], true, ['quickDuplicates.map(function (d) { return d.code; })', 'supplierId'], $withPicker);
        $this->assertSame([['SUP-001'], null], $after['evaluated'], '同じ名前の候補が出ていない');
    }

    /** ほかの画面でパスワードを変えたあとに登録すると、ログインが切れて 401 になる。理由が小窓に出る（直す前は「登録に失敗しました（401）」） */
    public function test_the_quick_registration_after_the_password_changed_elsewhere_says_why(): void
    {
        $html = $this->htmlOf(route('realestate.procurements.create'));
        $withPicker = ['function supplierPicker(', 'function ajaxSaveFailureMessage('];

        $request = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [], true, [], $withPicker)['requests'][0];
        $this->changePasswordElsewhere();
        $response = $this->sendCaptured($request)->assertUnauthorized();
        $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->asFetchResponse($response)], true, ['quickError', 'quickModalOpen'], $withPicker);

        $this->assertSame([self::SIGNED_OUT_JSON_MESSAGE, true], $after['evaluated'], '理由が小窓に出ないか、小窓が閉じた');
        $this->assertSame(0, ReSupplier::count());
    }

    /** 画面を開いたあとで役割が一般担当に変わってから登録すると、403 の理由が小窓に出る（直す前は「登録に失敗しました（403）」） */
    public function test_the_quick_registration_says_why_when_the_permission_was_lost(): void
    {
        $html = $this->htmlOf(route('realestate.procurements.create'));
        $withPicker = ['function supplierPicker(', 'function ajaxSaveFailureMessage('];

        $request = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [], true, [], $withPicker)['requests'][0];
        $this->user->role = UserRole::Staff;
        $this->user->save();
        $response = $this->sendCaptured($request)->assertForbidden();
        $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->asFetchResponse($response)], true, ['quickError', 'quickModalOpen'], $withPicker);

        $this->assertSame(['登録できませんでした。このページへのアクセス権限がありません。', true], $after['evaluated']);
        $this->assertSame(0, ReSupplier::count());
    }

    /**
     * 419 はほかの画面と同じく、サーバーの日本語の文だけを小窓に出す（部品 _ajax_save_failure の決まり 1。Bug #137）。
     * 本文が JSON でない 419 は、ほかの番号と同じ番号つきの文。直す前は独自の文「セッションが切れました。ページを再読込してください。」
     */
    public function test_the_quick_registration_says_the_shared_message_for_419(): void
    {
        $html = $this->htmlOf(route('realestate.procurements.create'));
        $withPicker = ['function supplierPicker(', 'function ajaxSaveFailureMessage('];

        $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->htmlResponse(419)], true, ['quickError', 'quickModalOpen'], $withPicker);
        $this->assertSame(['登録に失敗しました（419）', true], $after['evaluated'], '本文が HTML の 419');

        $request = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [], true, [], $withPicker)['requests'][0];
        $this->enforceCsrfToken();
        $response = $this->sendCaptured($this->withExpiredToken($request))->assertStatus(419);
        $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->asFetchResponse($response)], true, ['quickError', 'quickModalOpen'], $withPicker);
        $this->assertSame([self::EXPIRED_JSON_MESSAGE, true], $after['evaluated'], '本物の 419');
        $this->assertSame(0, ReSupplier::count());
    }

    /** 401・403 でも本文が JSON でない（HTML で返った）ときは、番号つきの今の文（読めない本文を理由として出さない） */
    public function test_the_quick_registration_keeps_the_numbered_message_when_the_body_is_not_json(): void
    {
        $html = $this->htmlOf(route('realestate.procurements.create'));
        $withPicker = ['function supplierPicker(', 'function ajaxSaveFailureMessage('];

        foreach ([401, 403] as $status) {
            $after = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', self::QUICK, [$this->htmlResponse($status)], true, ['quickError', 'quickModalOpen'], $withPicker);

            $this->assertSame(["登録に失敗しました（{$status}）", true], $after['evaluated'], "{$status}: 番号つきの今の文でないか、小窓が閉じた");
        }
    }

    // ============================================================
    // 仕入れ案件・分譲地の編集画面の「選んでいる仕入れ先」（JS に名前を渡す）
    // ============================================================

    public static function names(): array
    {
        return [
            'アポストロフィ' => ["O'Neil 不動産"],
            '末尾の円記号（バックスラッシュ）' => ['松山土地\\'],
            '引用符' => ['"大街道" 商事'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function test_the_selected_supplier_name_reaches_the_screen_as_it_is(string $name): void
    {
        $supplier = $this->supplier($name);
        $procurement = $this->procurement(['supplier_id' => $supplier->id]);
        $html = $this->htmlOf(route('realestate.procurements.edit', $procurement));

        $run = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', '', [], true, ['supplierId', 'supplierDisplay'], ['function supplierPicker(']);

        $this->assertSame([$supplier->id, $name], $run['evaluated'], '選んでいる仕入れ先の名前が画面の JS にそのまま届いていない');
    }

    public function test_a_supplier_id_sent_back_after_an_input_error_is_not_run_as_code(): void
    {
        $procurement = $this->procurement();
        $url = route('realestate.procurements.edit', $procurement);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.procurements.update', $procurement) . '"', 'procurementForm', '', [], null, ['function supplierPicker(']);
        // 存在しない仕入れ先の id として JS の式を送る（入力エラーで戻った画面が old('supplier_id') を JS に書く）
        $form['fields']['supplier_id'] = "1, supplierDisplay: 'injected'";

        $html = $this->landed($this->submit($form, $url));

        $run = $this->driveAlpine($html, 'procurementForm', 'procurementForm()', '', [], true, ['supplierDisplay'], ['function supplierPicker(']);
        $this->assertSame([''], $run['evaluated'], '戻した値が JS のコードとして動いた');
    }
}
