<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Enums\UserRole;
use App\Http\Controllers\RealEstate\ProcurementLotController;
use App\Models\ReProcurement;
use App\Models\ReProcurementCost;
use App\Services\RealEstate\ProcurementToProjectConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksVisibleTargets;

/** 土地の区画管理の画面（分譲地の区画管理と同じ見た目。設計書 2026-12-09-land-lot-management-design §6） */
class ProcurementLotsScreenTest extends RealEstateScreenTestCase
{
    use ChecksVisibleTargets;

    private function withCost(ReProcurement $land, int $cost): ReProcurement
    {
        ReProcurementCost::create(['procurement_id' => $land->id, 'cost_item_id' => $this->surveyItem->id, 'estimated_amount' => $cost]);

        return $land->fresh();
    }

    private function open(ReProcurement $land, ?\App\Models\User $user = null): string
    {
        return $this->actingAs($user ?? $this->user)->get(route('realestate.procurements.lots', $land))->assertOk()->getContent();
    }

    public function test_the_screen_shows_the_heading_and_back_link(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land);
        $html = $this->open($land);

        $this->assertStringContainsString('RE-PRC-001 区画管理', $html);
        $this->assertStringContainsString('勝山の土地', $html);
        $this->assertStringContainsString('愛媛県松山市勝山町1-1', $html);
        $this->assertStringContainsString('← 仕入れ案件の詳細に戻る', $html);
        $this->assertStringContainsString('href="' . route('realestate.procurements.show', $land) . '"', $html);
    }

    public function test_the_sections_are_in_order(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);
        $html = $this->open($land);

        $note = strpos($html, 'id="lot-unselectable-note"');
        $lot = strpos($html, 'id="lot"');
        $convert = strpos($html, 'id="convert-form"');
        $this->assertNotFalse($note);
        $this->assertNotFalse($lot);
        $this->assertNotFalse($convert);
        $this->assertTrue($note < $lot && $lot < $convert, '選べない理由 → 区画一覧 → 分譲地に変える の順になっていない');
    }

    public function test_the_table_shows_ten_columns(): void
    {
        $land = $this->withCost($this->landProcurement(), 30000000);
        $this->procurementLot($land, ['lot_number' => 1, 'selling_price' => 20000000]);
        $this->procurementLot($land, ['lot_number' => 2, 'selling_price' => 40000000]);
        $html = $this->open($land);

        preg_match('/<thead>(.*?)<\/thead>/s', $html, $head);
        preg_match_all('/<th\b/', $head[1], $ths);
        $this->assertCount(10, $ths[0]);
        foreach (['号地', '面積', '坪数', '販売坪単価', '販売価格', '原価額', '粗利額', 'ステータス', '紐づいているもの', '操作'] as $label) {
            $this->assertStringContainsString($label, $head[1]);
        }
        $this->assertStringContainsString('132.69 ㎡', $html);
        $this->assertStringContainsString('10,000,000円', $html);
        $this->assertStringContainsString('20,000,000円', $html);
        $this->assertStringContainsString('#059669', $html);
        $this->assertStringContainsString('60,000,000円', $html);
    }

    public function test_a_missing_price_shows_dashes(): void
    {
        $land = $this->withCost($this->landProcurement(), 30000000);
        $this->procurementLot($land, ['lot_number' => 1, 'selling_price' => 20000000]);
        $this->procurementLot($land, ['lot_number' => 2, 'selling_price' => null]);
        $html = $this->open($land);

        $this->assertStringContainsString('20,000,000円', $html);
        // 原価合計・粗利合計・粗利率の 3 枚が「—」
        foreach (['原価合計', '粗利合計', '粗利率'] as $label) {
            $this->assertMatchesRegularExpression('/' . $label . '<\/div>\s*<div[^>]*>—<\/div>/u', $html, $label . ' が「—」でない');
        }
        // 原価額のセル 2 つ
        $this->assertSame(2, preg_match_all('/data-cell="cost"[^>]*>—<\/td>/u', $html));
    }

    public function test_the_cost_note_is_shown(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land);

        $this->assertStringContainsString(
            '※ 原価按分: 区画が 1 つなら原価の全額、2 つ以上なら全区画の販売価格が入力済みのときに販売価格比率で按分します。',
            $this->open($land),
        );
    }

    #[DataProvider('roles')]
    public function test_buttons_follow_the_role(UserRole $role, bool $manage, bool $delete): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land);
        $user = $this->userWith($role, 'realestate');
        $html = $this->open($land, $user);

        $this->assertEveryTargetOpensFor($html, $user);
        $this->assertSame($manage, str_contains($html, '操作ボタン表示'));
        $this->assertSame($manage, str_contains($html, '＋ 区画追加'));
        $this->assertSame($manage, str_contains($html, 'id="lot-create-form"'));
        $this->assertSame($manage, str_contains($html, 'id="lot-edit-form-' . $lot->id . '"'));
        $this->assertSame($manage, str_contains($html, 'id="convert-form"') || str_contains($html, 'id="convert-refusal"'));
        $this->assertSame($delete, str_contains($html, 'id="lot-delete-form-' . $lot->id . '"'));
        $delete
            ? $this->assertTargetShown($html, 'DELETE', route('realestate.procurements.lots.destroy', [$land, $lot]))
            : $this->assertTargetNotShown($html, 'DELETE', route('realestate.procurements.lots.destroy', [$land, $lot]));
        $this->assertStringContainsString('132.69 ㎡', $html);
    }

    /** @return array<string, array{UserRole, bool, bool}> */
    public static function roles(): array
    {
        return [
            '経営層' => [UserRole::Executive, true, true],
            '管理者' => [UserRole::Manager, true, false],
            '一般担当' => [UserRole::Staff, false, false],
        ];
    }

    public function test_actions_are_hidden_at_first(): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land);
        $html = $this->open($land);

        $this->assertStringContainsString('showActions: false', $html);
        $this->assertMatchesRegularExpression('/<th\b[^>]*x-show="showActions"[^>]*style="display: none;"[^>]*>操作/u', $html);
        $this->assertMatchesRegularExpression('/<td\b[^>]*id="lot-actions-' . $lot->id . '"[^>]*style="display: none;"/u', $html);
    }

    public function test_a_non_land_procurement_goes_back_to_the_detail(): void
    {
        $house = $this->procurement();

        $this->actingAs($this->user)->get(route('realestate.procurements.lots', $house))
            ->assertRedirect(route('realestate.procurements.show', $house));
        $this->assertStringContainsString(ProcurementLotController::LAND_ONLY, $this->actingAs($this->user)
            ->followingRedirects()->get(route('realestate.procurements.lots', $house))->getContent());
    }

    public function test_a_missing_procurement_goes_to_the_list(): void
    {
        $this->actingAs($this->user)->get('/realestate/procurements/99999/lots')
            ->assertRedirect(route('realestate.procurements.index'));
        $this->assertStringContainsString(ProcurementToProjectConverter::GONE, $this->actingAs($this->user)
            ->followingRedirects()->get('/realestate/procurements/99999/lots')->getContent());
    }

    /** 区画の保存を不正な値で送り、戻り先を lots 画面にして描き直す（本物の入力エラーと old input） */
    private function openWithErrors(ReProcurement $land, string $action, array $input, string $method = 'post'): string
    {
        $lots = route('realestate.procurements.lots', $land);
        $r = $this->actingAs($this->user)->from($lots)->{$method}($action, $input);
        $this->assertTrue(session()->has('errors'));
        $r->assertRedirect(); // 戻り先は Task 3 まで詳細。入力エラーと old input は次の GET に残るので lots 画面を開く

        return $this->actingAs($this->user)->get($lots)->assertOk()->getContent();
    }

    public function test_an_add_form_error_reopens_the_form_with_typed_values(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land);
        $html = $this->openWithErrors($land, route('realestate.procurements.lots.store', $land), ['lot_form' => 'new', 'lot_number' => '1', 'area_sqm' => '55.55', 'selling_price' => '1234567', 'notes' => '入力メモXYZ', 'status' => 'on_sale']);

        $this->assertStringContainsString('showActions: true, showAdd: true', $html);
        $this->assertMatchesRegularExpression('/id="lot-new-lot-number"[^>]*value="1"/', $html);
        $this->assertMatchesRegularExpression('/id="lot-new-area-sqm"[^>]*value="55.55"/', $html);
        $this->assertMatchesRegularExpression('/id="lot-new-selling-price"[^>]*value="1234567"/', $html);
        $this->assertMatchesRegularExpression('/id="lot-new-notes"[^>]*value="入力メモXYZ"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<th[^>]*x-show="showActions"[^>]*style="display: none;"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<td id="lot-actions-\d+"[^>]*style="display: none;"/', $html);
    }

    public function test_an_edit_form_error_opens_that_row_with_typed_values(): void
    {
        $land = $this->landProcurement();
        $a = $this->procurementLot($land, ['lot_number' => 1]);
        $b = $this->procurementLot($land, ['lot_number' => 2]);
        $html = $this->openWithErrors($land, route('realestate.procurements.lots.update', [$land, $b]), ['lot_form' => (string) $b->id, 'lot_number' => '1', 'area_sqm' => '77.77', 'notes' => '編集メモABC'], 'put');

        $this->assertStringContainsString('showActions: true', $html);
        $this->assertStringContainsString('id="lot-body-' . $b->id . '" x-data="{ editing: true }"', $html);
        $this->assertStringContainsString('id="lot-body-' . $a->id . '" x-data="{ editing: false }"', $html);
        $this->assertMatchesRegularExpression('/id="lot-' . $b->id . '-lot-number"[^>]*value="1"/', $html);
        $this->assertMatchesRegularExpression('/id="lot-edit-form-' . $b->id . '"/', $html);
        $this->assertStringContainsString('編集メモABC', $html);
        $this->assertDoesNotMatchRegularExpression('/id="lot-edit-row-' . $b->id . '"[^>]*x-cloak/', $html);
    }
}
