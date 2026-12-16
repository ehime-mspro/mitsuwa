<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Enums\UserRole;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Support\ContractProcurementLots;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 土地の詳細の区画の欄に出す「不動産の契約の登録画面で選べない理由」の 1 行
 * （設計書 2026-12-07-land-lot-unselectable-note §5.2・§5.3）。
 *
 * 判定は ContractProcurementLots（契約の登録画面の選択肢と同じ決まり。Bug #41）。
 * ここでは画面に出る位置・役割・形ごとに、契約の登録画面の選択肢と詳細の 1 行が食い違わないことを見る。
 *
 * ⚠ 紐付けはモデルを直接作る（コントローラを通さないので、仕入れ案件のステータスは販売中のまま＝② ③ の形を作れる）。
 */
class ProcurementLotUnselectableNoteTest extends RealEstateScreenTestCase
{
    private const NOTE_ID = 'id="lot-unselectable-note"';

    /** その区画に付いた不動産の契約 */
    private function contractOn(ReProcurement $land, ReProcurementLot $lot, string $status = 'contracted'): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => $status, 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'procurement_lot_id' => $lot->id, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 20000000, 'created_by' => $this->user->id,
        ]);
    }

    /** その区画に建つ建売（契約の前＝区画を取る） */
    private function buildingOn(ReProcurement $land, ReProcurementLot $lot): HsProperty
    {
        return HsProperty::create([
            'property_code' => 'HS-LOT-001', 'property_name' => '区画の建売', 'status' => 'construction', 'address' => '松山市石井町1-2-3',
            'land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id,
            'created_by' => $this->user->id,
        ]);
    }

    /** その区画に付いた注文住宅 */
    private function orderOn(ReProcurement $land, ReProcurementLot $lot, string $status): HsCustomOrder
    {
        return HsCustomOrder::create([
            'order_code' => 'CO-001', 'order_name' => '勝山の注文住宅', 'status' => $status, 'customer_name' => '大西 花子',
            'land_source_type' => 'procurement', 're_procurement_id' => $land->id, 're_procurement_lot_id' => $lot->id,
            'address' => '愛媛県松山市勝山町3-3', 'created_by' => $this->user->id,
        ]);
    }

    /** @return array<string, array{0: string, 1: string}> 画面の名前・見出し */
    public static function screens(): array
    {
        return [
            '詳細（区画管理のカード）' => ['realestate.procurements.show', '区画管理'],
            '区画管理の画面'          => ['realestate.procurements.lots', '区画一覧'],
        ];
    }

    #[DataProvider('screens')]
    public function test_the_note_is_shown_once_right_below_the_lot_heading(string $route, string $heading): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);
        $html = $this->actingAs($this->user)->withSession(['lot_notice' => '区画を登録しました。'])
            ->get(route($route, $land))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, self::NOTE_ID));
        $noteHtml = '<p id="lot-unselectable-note" class="[^"]*bg-amber-50[^"]*">'
            . preg_quote(str_replace(':numbers', '1号地', ContractProcurementLots::NOT_ON_SALE), '/') . '<\/p>';
        if ($route === 'realestate.procurements.lots') {
            // 区画管理の画面は、ページの先頭（戻るリンクの下・区画の欄より前）に出す
            $this->assertMatchesRegularExpression('/' . $noteHtml . '/u', $html);
            // 並び: 結果の帯 → 黄色の 1 行 → 区画一覧のカード
            $this->assertGreaterThan(strpos($html, 'id="lot-notice"'), strpos($html, self::NOTE_ID), '結果の帯より後ろに出ていない');
            $this->assertLessThan(strpos($html, '>区画一覧</h2>'), strpos($html, self::NOTE_ID), '区画一覧より前に出ていない');
        } else {
            $this->assertMatchesRegularExpression(
                '/>' . $heading . '<\/h2>\s*<\/div>\s*(?:<a [^>]*>[\s\S]*?<\/a>\s*)?<\/div>\s*' . $noteHtml . '/u',
                $html,
            );
            $this->assertLessThan(strpos($html, '>区画数</div>'), strpos($html, self::NOTE_ID), '6 枚より前に出ていない');
        }
    }

    public function test_staff_sees_the_note(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);

        $staff = $this->userWithRole(UserRole::Staff);
        foreach (['realestate.procurements.show', 'realestate.procurements.lots'] as $route) {
            $this->actingAs($staff)->get(route($route, $land))->assertOk()->assertSee(self::NOTE_ID, false);
        }
    }

    /** 区画 1 に契約の前の建売（区画は販売中のまま・取られている） */
    public function test_the_all_taken_note_is_shown(): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land, ['status' => 'on_sale']);
        $this->buildingOn($land, $lot);

        foreach (['realestate.procurements.show', 'realestate.procurements.lots'] as $route) {
            $this->assertStringContainsString('>' . ContractProcurementLots::ALL_TAKEN . '</p>', $this->htmlOf(route($route, $land)));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function quietShapes(): array
    {
        return [
            '販売中の空いた区画'           => ['offered'],
            '土地が決済完了・区画が未販売'   => ['not_selling'],
            '区画が無い土地'               => ['no_lots'],
        ];
    }

    #[DataProvider('quietShapes')]
    public function test_no_note_is_shown(string $shape): void
    {
        $land = match ($shape) {
            'offered'     => $this->landProcurement(),
            'not_selling' => $this->landProcurement(['status' => 'settled']),
            'no_lots'     => $this->landProcurement(),
        };
        if ($shape === 'offered') {
            $this->procurementLot($land, ['status' => 'on_sale']);
        } elseif ($shape === 'not_selling') {
            $this->procurementLot($land, ['status' => 'unsold']);
        }

        foreach (['realestate.procurements.show', 'realestate.procurements.lots'] as $route) {
            $this->assertStringNotContainsString(self::NOTE_ID, $this->htmlOf(route($route, $land)));
        }
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function landShapes(): array
    {
        return [
            '販売中の空いた区画'              => ['on_sale_free', true],
            '商談中の空いた区画'              => ['negotiating_free', true],
            '未販売の区画だけ'                => ['unsold_only', false],
            '紐付けの無い成約の区画（#21）'    => ['sold_without_link', false],
            '一部が紐づき残りが未販売'         => ['partly_linked_rest_unsold', false],
            '一部が紐づき残りが販売中'         => ['partly_linked_rest_on_sale', true],
            '全区画が紐づいている'             => ['all_linked', false],
            '未販売の区画に見積りの注文住宅'    => ['estimation_on_unsold', false],
            '販売中の区画に見積りの注文住宅'    => ['estimation_on_on_sale', true],
            '唯一の区画に不成約の契約'          => ['lost_contract_on_only_lot', false],
        ];
    }

    /** 契約の登録画面の選択肢に出ること と、詳細に 1 行が出ないことが一致する（判定の食い違いを止める） */
    #[DataProvider('landShapes')]
    public function test_the_note_and_the_contract_screen_agree(string $shape, bool $offered): void
    {
        $land = $this->shape($shape);

        $listed = str_contains($this->htmlOf(route('realestate.contracts.create')), '<option value="' . $land->id . '">RE-PRC-001 ');
        $noted = str_contains($this->htmlOf(route('realestate.procurements.show', $land)), self::NOTE_ID);

        $this->assertSame($offered, $listed, '契約の登録画面の選択肢がこの形の期待と違う（テストの前提）');
        $this->assertSame(! $listed, $noted, '契約の登録画面と詳細の 1 行が食い違う');
    }

    /** 販売中の土地（RE-PRC-001）に、形どおりの区画と紐付けを作る */
    private function shape(string $shape): ReProcurement
    {
        $land = $this->landProcurement();
        $lot = fn (int $n, string $status) => $this->procurementLot($land, ['lot_number' => $n, 'status' => $status]);

        match ($shape) {
            'on_sale_free'               => $lot(1, 'on_sale'),
            'negotiating_free'           => $lot(1, 'negotiating'),
            'unsold_only'                => $lot(1, 'unsold'),
            'sold_without_link'          => $lot(1, 'sold'),
            'partly_linked_rest_unsold'  => [$this->contractOn($land, $lot(1, 'sold')), $lot(2, 'unsold')],
            'partly_linked_rest_on_sale' => [$this->contractOn($land, $lot(1, 'sold')), $lot(2, 'on_sale')],
            'all_linked'                 => [$this->buildingOn($land, $lot(1, 'on_sale')), $this->contractOn($land, $lot(2, 'sold'))],
            'estimation_on_unsold'       => $this->orderOn($land, $lot(1, 'unsold'), 'estimation'),
            'estimation_on_on_sale'      => $this->orderOn($land, $lot(1, 'on_sale'), 'estimation'),
            'lost_contract_on_only_lot'  => $this->contractOn($land, $lot(1, 'on_sale'), 'lost'),
        };

        return $land;
    }
}
