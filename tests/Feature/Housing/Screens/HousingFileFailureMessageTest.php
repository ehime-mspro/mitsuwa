<?php

namespace Tests\Feature\Housing\Screens;

use App\Enums\UserRole;
use App\Models\HsCustomOrderFile;
use App\Models\HsPropertyFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SignsOutElsewhere;

/**
 * 建売・注文住宅の詳細のファイルのアップロード・削除が断られたときの文（2026-12-03・Bug #157）。
 *
 * 直す前（使い捨てのテストで本物の応答を画面の JS に戻して測った）:
 *   - 注文住宅のアップロードは、断られた応答の message をそのまま alert に出していた。422 は「… (and 1 more error)」と
 *     同じ文が 2 回、404 は「No query results for model [App\Models\HsCustomOrder] 1」、500 は「Server Error」。
 *     文の欄は緑の「アップロード中...」のまま残った
 *   - 削除（2 画面）は 404（ほかのタブで先に消した）で「No query results for model [App\Models\HsPropertyFile] 1」、
 *     500 で「Server Error」、403 で理由だけ（何ができなかったかが無い）
 *   - 建売のアップロードは 404・500 の JSON で「アップロード失敗: 」＋英語の文、通信の失敗で「通信エラー: Failed to fetch」
 *
 * 直したあとの決まり（2 画面で同じ）:
 *   アップロード（文の欄・赤）… 419・401 はサーバーの文／403 は「アップロードできませんでした。」＋理由（部品
 *     _ajax_save_failure）／422 は最初の入力エラーの文 1 つ／ほかは「アップロードに失敗しました（N）」
 *   削除（alert）… 419・401 はサーバーの文／403 は「削除できませんでした。」＋理由／404 は FILE_GONE／ほかは「削除に失敗しました（N）」
 *   通信の失敗（文の欄）… アップロード・削除それぞれ「通信エラーが発生しました。画面を開き直して、…されたか確かめてください。」
 *
 * 応答はどれも画面の JS が組んだ要求を本当に送って得たもの（419 は enforceCsrfToken()・401 は changePasswordElsewhere()・
 * 403 は役割を変える・404 はレコードを消す・422 は道具の FormData がファイルを名前の文字で送る）。500 は作れないので
 * 本番と同じ形の JSON（{"message":"Server Error"}）と HTML を手で渡す。
 */
class HousingFileFailureMessageTest extends HousingScreenTestCase
{
    use SignsOutElsewhere;

    /** 部品 _ajax_save_failure の script の目印 */
    private const SAVE_FAILURE_SCRIPT = 'function ajaxSaveFailureMessage(';

    private const FILE_GONE = 'このファイルは見つかりませんでした（ほかの画面で削除された可能性があります）。画面を開き直してください。';

    private const UPLOAD_NETWORK = '通信エラーが発生しました。画面を開き直して、アップロードされたか確かめてください。';

    private const DELETE_NETWORK = '通信エラーが発生しました。画面を開き直して、削除されたか確かめてください。';

    public static function screens(): array
    {
        return [
            '建売' => ['property'],
            '注文住宅' => ['customOrder'],
        ];
    }

    /** @return array{route: string, manager: string, category: string, store: string, destroy: string} */
    private function screen(string $kind): array
    {
        return $kind === 'property'
            ? ['route' => 'housing.properties.show', 'manager' => 'housingFileManager', 'category' => 'other',
                'store' => 'housing.properties.files.store', 'destroy' => 'housing.properties.files.destroy']
            : ['route' => 'housing.custom-orders.show', 'manager' => 'customOrderFileManager', 'category' => 'estimate',
                'store' => 'housing.custom-orders.files.store', 'destroy' => 'housing.custom-orders.files.destroy'];
    }

    private function parent(string $kind): Model
    {
        return $kind === 'property' ? $this->property() : $this->customOrder();
    }

    private function fileOf(string $kind, Model $parent): Model
    {
        $common = ['file_name' => '図面.pdf', 'file_path' => 'x/a.pdf', 'file_size' => 8, 'mime_type' => 'application/pdf', 'uploaded_by' => $this->user->id];

        return $kind === 'property'
            ? HsPropertyFile::create($common + ['property_id' => $parent->id, 'category' => 'other'])
            : HsCustomOrderFile::create($common + ['custom_order_id' => $parent->id, 'category' => 'estimate']);
    }

    private function fileCount(string $kind): int
    {
        return $kind === 'property' ? HsPropertyFile::count() : HsCustomOrderFile::count();
    }

    // ============================================================
    // アップロード
    // ============================================================

    private function uploadSteps(string $kind): string
    {
        return 'data.uploadFile({ target: { files: [{ name: "図面.pdf", size: 8 }], value: "x" } }, "' . $this->screen($kind)['category'] . '");';
    }

    /** @return array{0: Model, 1: string, 2: array} [親, 詳細の HTML, 画面の JS が組んだアップロードの要求] */
    private function uploadRequest(string $kind): array
    {
        Storage::fake('public');
        $screen = $this->screen($kind);
        $parent = $this->parent($kind);
        $html = $this->htmlOf(route($screen['route'], $parent));
        $request = $this->driveAlpine($html, $screen['manager'], $screen['manager'] . '()', $this->uploadSteps($kind))['requests'][0];
        $this->assertSame(['POST', route($screen['store'], $parent)], [$request['method'], $request['url']]);

        return [$parent, $html, $request];
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed, 3: array} [文の欄, 成功の印, その種類のファイルの数, alert] */
    private function uploadAnswered(string $kind, string $html, array $response): array
    {
        $screen = $this->screen($kind);
        $run = $this->driveAlpine($html, $screen['manager'], $screen['manager'] . '()', $this->uploadSteps($kind), [$response], true,
            ['uploadMessage', 'uploadSuccess', 'files.' . $screen['category'] . '.length'], withScripts: [self::SAVE_FAILURE_SCRIPT]);

        return [...$run['evaluated'], $run['alerts']];
    }

    /** 時間がたってからのアップロード（419）はサーバーの文だけ。本文が HTML の 419 は番号つきの文 */
    #[DataProvider('screens')]
    public function test_an_upload_after_the_session_expired_says_the_shared_message(string $kind): void
    {
        [, $html, $request] = $this->uploadRequest($kind);

        $this->enforceCsrfToken();
        $response = $this->sendCaptured($this->withExpiredToken($request))->assertStatus(419);

        $this->assertSame([self::EXPIRED_JSON_MESSAGE, false, 0, []], $this->uploadAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame(['アップロードに失敗しました（419）', false, 0, []], $this->uploadAnswered($kind, $html, $this->htmlResponse(419)), '本文が HTML の 419');
    }

    /** ほかの画面でパスワードを変えたあとのアップロード（401）はサーバーの文だけ */
    #[DataProvider('screens')]
    public function test_an_upload_after_the_password_changed_elsewhere_says_why(string $kind): void
    {
        [, $html, $request] = $this->uploadRequest($kind);

        $this->changePasswordElsewhere();
        $response = $this->sendCaptured($request)->assertUnauthorized();

        $this->assertSame([self::SIGNED_OUT_JSON_MESSAGE, false, 0, []], $this->uploadAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame(0, $this->fileCount($kind));
    }

    /** 画面を開いたあとで一般担当になってからのアップロード（403）は「アップロードできませんでした。」＋理由 */
    #[DataProvider('screens')]
    public function test_an_upload_by_a_user_who_lost_the_permission_says_why(string $kind): void
    {
        [, $html, $request] = $this->uploadRequest($kind);

        $this->user->role = UserRole::Staff;
        $this->user->save();
        $response = $this->sendCaptured($request)->assertForbidden();

        $this->assertSame(['アップロードできませんでした。このページへのアクセス権限がありません。', false, 0, []],
            $this->uploadAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame(0, $this->fileCount($kind));
    }

    /**
     * 入力チェックの 422 は、最初の入力エラーの文を 1 つだけ出す（直す前の注文住宅は「… (and 1 more error)」と同じ文 2 回の alert）。
     * 道具の FormData はファイルを名前の文字で送るので、file の欄が 2 つの規則で断られる＝ 2 つ目の文を出さないことも見られる
     */
    #[DataProvider('screens')]
    public function test_an_upload_refused_by_the_input_check_shows_the_first_reason_only(string $kind): void
    {
        [, $html, $request] = $this->uploadRequest($kind);

        $response = $this->sendCaptured($request)->assertUnprocessable();
        $reasons = $response->json('errors.file');
        $this->assertCount(2, $reasons, '前提: file の欄が 2 つの規則で断られる');

        $this->assertSame([$reasons[0], false, 0, []], $this->uploadAnswered($kind, $html, $this->asFetchResponse($response)));
    }

    /** 開いたあとで物件・案件が消えたときのアップロード（404）は番号つきの文（英語の文・クラス名を出さない） */
    #[DataProvider('screens')]
    public function test_an_upload_to_a_record_deleted_elsewhere_keeps_english_off_the_screen(string $kind): void
    {
        [$parent, $html, $request] = $this->uploadRequest($kind);

        $parent->delete();
        $response = $this->sendCaptured($request)->assertNotFound();
        $this->assertStringContainsString('No query results', (string) $response->json('message'), '前提: サーバーの文は英語');

        $this->assertSame(['アップロードに失敗しました（404）', false, 0, []], $this->uploadAnswered($kind, $html, $this->asFetchResponse($response)));
    }

    /** サーバーのエラー（500）は、本文が JSON でも HTML でも番号つきの文（「Server Error」を出さない） */
    #[DataProvider('screens')]
    public function test_an_upload_answered_with_a_server_error_says_the_numbered_message(string $kind): void
    {
        [, $html] = $this->uploadRequest($kind);

        $this->assertSame(['アップロードに失敗しました（500）', false, 0, []],
            $this->uploadAnswered($kind, $html, ['status' => 500, 'body' => ['message' => 'Server Error']]), '本文が JSON の 500');
        $this->assertSame(['アップロードに失敗しました（500）', false, 0, []], $this->uploadAnswered($kind, $html, $this->htmlResponse(500)), '本文が HTML の 500');
    }

    /** 通信そのものが失敗したら、アップロードされたかを確かめる案内（届いた可能性があるので「されていない」とは言わない） */
    #[DataProvider('screens')]
    public function test_an_upload_that_failed_to_reach_the_server_says_to_check(string $kind): void
    {
        [, $html] = $this->uploadRequest($kind);

        $this->assertSame([self::UPLOAD_NETWORK, false, 0, []], $this->uploadAnswered($kind, $html, $this->networkFailure()));
    }

    // ============================================================
    // 削除
    // ============================================================

    private function deleteSteps(string $kind): string
    {
        $category = $this->screen($kind)['category'];

        return 'data.deleteFile(data.files.' . $category . '[0].id, "' . $category . '");';
    }

    /** @return array{0: Model, 1: string, 2: array} [ファイル, 詳細の HTML, 画面の JS が組んだ削除の要求] */
    private function deleteRequest(string $kind): array
    {
        Storage::fake('public');
        $screen = $this->screen($kind);
        $parent = $this->parent($kind);
        $file = $this->fileOf($kind, $parent);
        $html = $this->htmlOf(route($screen['route'], $parent));
        $run = $this->driveAlpine($html, $screen['manager'], $screen['manager'] . '()', $this->deleteSteps($kind));
        $this->assertSame(['このファイルを削除しますか？'], $run['confirms']);
        $request = $run['requests'][0];
        $this->assertSame(['DELETE', route($screen['destroy'], [$parent, $file])], [$request['method'], $request['url']]);

        return [$file, $html, $request];
    }

    /** @return array{0: array, 1: mixed, 2: mixed} [alert, 文の欄, その種類のファイルの数（画面の一覧）] */
    private function deleteAnswered(string $kind, string $html, array $response): array
    {
        $screen = $this->screen($kind);
        $run = $this->driveAlpine($html, $screen['manager'], $screen['manager'] . '()', $this->deleteSteps($kind), [$response], true,
            ['uploadMessage', 'files.' . $screen['category'] . '.length'], withScripts: [self::SAVE_FAILURE_SCRIPT]);

        return [$run['alerts'], ...$run['evaluated']];
    }

    /** 時間がたってからの削除（419）はサーバーの文だけ。本文が HTML の 419 は番号つきの文 */
    #[DataProvider('screens')]
    public function test_a_delete_after_the_session_expired_says_the_shared_message(string $kind): void
    {
        [, $html, $request] = $this->deleteRequest($kind);

        $this->enforceCsrfToken();
        $response = $this->sendCaptured($this->withExpiredToken($request))->assertStatus(419);

        $this->assertSame([[self::EXPIRED_JSON_MESSAGE], '', 1], $this->deleteAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame([['削除に失敗しました（419）'], '', 1], $this->deleteAnswered($kind, $html, $this->htmlResponse(419)), '本文が HTML の 419');
        $this->assertSame(1, $this->fileCount($kind));
    }

    /** ほかの画面でパスワードを変えたあとの削除（401）はサーバーの文だけ */
    #[DataProvider('screens')]
    public function test_a_delete_after_the_password_changed_elsewhere_says_why(string $kind): void
    {
        [, $html, $request] = $this->deleteRequest($kind);

        $this->changePasswordElsewhere();
        $response = $this->sendCaptured($request)->assertUnauthorized();

        $this->assertSame([[self::SIGNED_OUT_JSON_MESSAGE], '', 1], $this->deleteAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame(1, $this->fileCount($kind));
    }

    /** 画面を開いたあとで管理者になってからの削除（403。削除は経営層だけ）は「削除できませんでした。」＋理由 */
    #[DataProvider('screens')]
    public function test_a_delete_by_a_user_who_lost_the_permission_says_why(string $kind): void
    {
        [, $html, $request] = $this->deleteRequest($kind);

        $this->user->role = UserRole::Manager;
        $this->user->save();
        $response = $this->sendCaptured($request)->assertForbidden();

        $this->assertSame([['削除できませんでした。このページへのアクセス権限がありません。'], '', 1],
            $this->deleteAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame(1, $this->fileCount($kind));
    }

    /** ほかの画面で先に消したファイルの削除（404）は、見つからなかったことと次にすることを出す（英語の文・クラス名を出さない） */
    #[DataProvider('screens')]
    public function test_a_delete_of_a_file_deleted_elsewhere_says_it_was_not_found(string $kind): void
    {
        [$file, $html, $request] = $this->deleteRequest($kind);

        $file->delete();
        $response = $this->sendCaptured($request)->assertNotFound();
        $this->assertStringContainsString('No query results', (string) $response->json('message'), '前提: サーバーの文は英語');

        $this->assertSame([[self::FILE_GONE], '', 1], $this->deleteAnswered($kind, $html, $this->asFetchResponse($response)));
        $this->assertSame([[self::FILE_GONE], '', 1], $this->deleteAnswered($kind, $html, $this->htmlResponse(404)), '本文が HTML の 404');
    }

    /** サーバーのエラー（500）は、本文が JSON でも HTML でも番号つきの文（「Server Error」を出さない） */
    #[DataProvider('screens')]
    public function test_a_delete_answered_with_a_server_error_says_the_numbered_message(string $kind): void
    {
        [, $html] = $this->deleteRequest($kind);

        $this->assertSame([['削除に失敗しました（500）'], '', 1],
            $this->deleteAnswered($kind, $html, ['status' => 500, 'body' => ['message' => 'Server Error']]), '本文が JSON の 500');
        $this->assertSame([['削除に失敗しました（500）'], '', 1], $this->deleteAnswered($kind, $html, $this->htmlResponse(500)), '本文が HTML の 500');
    }

    /**
     * 「戻る」で出した画面（Bug #137 の追記）: 部品がメタの鍵を新しい鍵に差し替えたあとの削除は、新しい鍵を送って通る。
     * 直す前は鍵を Blade で直に書いていたので、描いたときの古い鍵を送り、もう一度 419 になった。
     */
    #[DataProvider('screens')]
    public function test_a_delete_after_the_meta_token_was_renewed_sends_the_new_token(string $kind): void
    {
        Storage::fake('public');
        $screen = $this->screen($kind);
        $parent = $this->parent($kind);
        $this->fileOf($kind, $parent);
        $html = $this->htmlOf(route($screen['route'], $parent));

        // 419 の応答を出した時点で、サーバーにはもう新しい鍵がある（ほかの画面でログインし直した など）
        $this->app['session']->regenerateToken();
        $fresh = $this->app['session']->token();
        $this->assertStringNotContainsString($fresh, $html, '前提: 描いたときの鍵と新しい鍵が違う');

        $request = $this->driveAlpine($html, $screen['manager'], $screen['manager'] . '()', $this->renewCsrfTokenStep($fresh) . $this->deleteSteps($kind))['requests'][0];
        $this->assertSentCsrfToken($fresh, $request, $kind);

        $this->enforceCsrfToken();
        $this->sendCaptured($request)->assertOk();
        $this->assertSame(0, $this->fileCount($kind));
    }

    /** 通信そのものが失敗したら、文の欄に削除されたかを確かめる案内を出す */
    #[DataProvider('screens')]
    public function test_a_delete_that_failed_to_reach_the_server_says_to_check(string $kind): void
    {
        [, $html] = $this->deleteRequest($kind);

        $this->assertSame([[], self::DELETE_NETWORK, 1], $this->deleteAnswered($kind, $html, $this->networkFailure()));
    }
}
