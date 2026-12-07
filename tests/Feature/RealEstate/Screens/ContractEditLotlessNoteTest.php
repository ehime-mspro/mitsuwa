<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Support\ContractProcurementLots;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 不動産の契約の編集画面で、区画を選んでいない古い契約（#21 の形）の土地に選べる区画が無いとき、
 * 隠れる区画の欄の代わりに出す「区画を選べない理由」と保存の案内（設計書 2026-12-07-contract-edit-lot-note §5.2・§5.3）。
 *
 * 判定は ContractProcurementLots::lotlessContractNote()（区画の選択肢 procurementChoices() と同じ決まり。Bug #41）。
 * 箱が見えるかは画面の JS（showsLegacyNotice() && !hasLotOptions()）を動かして見る。
 *
 * ⚠ 紐付けはモデルを直接作る（コントローラを通さないので、仕入れ案件のステータスは販売中のまま＝② ③ の形を作れる）。
 */
class ContractEditLotlessNoteTest extends RealEstateScreenTestCase
{
    private const NOTE_START = '<div id="lotless-note"';

    private const LEGACY = '区画を選ばずに保存すると、今のまま（区画なし）で保存します。';

    /** その区画に付いた不動産の契約 */
    private function contractOn(ReProcurement $land, ReProcurementLot $lot, string $status = 'contracted'): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => $status, 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'procurement_lot_id' => $lot->id, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 20000000, 'created_by' => $this->user->id,
        ]);
    }

    /** 区画を選んでいない契約（#21 の形）。値は contractOn() と同じで procurement_lot_id だけ null */
    private function lotlessContractOn(ReProcurement $land): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_land', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '勝山の土地', 'procurement_id' => $land->id, 'procurement_lot_id' => null, 'buyer_id' => $this->buyer()->id,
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

    /** 理由の箱の要素（無ければ null） */
    private function noteOf(string $html): ?string
    {
        $at = strpos($html, self::NOTE_START);

        return $at === false ? null : $this->balancedElement($html, $at, 'div');
    }

    /** 編集画面の HTML */
    private function editOf(ReContract $contract): string
    {
        return $this->htmlOf(route('realestate.contracts.edit', $contract));
    }

    /** 箱が見えるか（描いた #lotless-note の x-show の式を、画面の JS の状態で評価する） */
    private function noteShown(string $html, string $steps = ''): bool
    {
        if (! preg_match('/<div id="lotless-note" x-show="([^"]*)"/', $html, $m)) {
            $this->fail('理由の箱の x-show の式が見つからない');
        }
        $expr = str_replace(['showsLegacyNotice(', 'hasLotOptions('], ['data.showsLegacyNotice(', 'data.hasLotOptions('], html_entity_decode($m[1], ENT_QUOTES));

        return $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', $steps, evaluate: [$expr])['evaluated'][0];
    }

    public function test_the_not_on_sale_reason_is_shown_in_place_of_the_lot_field(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);
        $html = $this->editOf($this->lotlessContractOn($land));
        $box = $this->noteOf($html);

        $this->assertNotNull($box, '理由の箱が描かれていない');
        $this->assertStringStartsWith('<div id="lotless-note" x-show="showsLegacyNotice() && !hasLotOptions()" style="display: none;">', $box);
        $this->assertMatchesRegularExpression('/<p class="[^"]*bg-amber-50[^"]*">'
            . preg_quote(str_replace(':numbers', '1号地', ContractProcurementLots::LOTLESS_NOT_ON_SALE), '/') . '<\/p>/u', $box);
        $this->assertStringContainsString('<div class="fg-note">' . self::LEGACY . '</div>', $box);
        $at = strpos($html, self::NOTE_START);
        $this->assertGreaterThan(strpos($html, 'name="procurement_id"'), $at, '仕入れ案件の選択欄より前に出ている');
        $this->assertLessThan(strpos($html, 'x-show="hasLotOptions()"'), $at, '区画の欄より後ろに出ている');
        $this->assertTrue($this->noteShown($html));
    }

    /**
     * 保存の案内（.fg-note）は小さな灰色の注記で出る。.fg-note の決まりは登録画面の <style> にしか無く、
     * 編集画面では本文と同じ黒い文字で出ていた（2026-12-07 の実ブラウザ確認で見つけた）。
     */
    public function test_the_save_notice_is_styled_as_a_note(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);
        $html = $this->editOf($this->lotlessContractOn($land));

        $this->assertSame(1, preg_match('/<style>.*?\.fg-note\s*\{[^}]*color:\s*#6b7280;[^}]*\}.*?<\/style>/s', $html),
            '編集画面の <style> に .fg-note（灰色）の決まりが無い');
    }

    public function test_the_all_taken_reason_is_shown_and_the_contract_saves_as_is(): void
    {
        $land = $this->landProcurement();
        $this->buildingOn($land, $this->procurementLot($land, ['lot_number' => 1, 'status' => 'on_sale']));
        $this->contractOn($land, $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']));
        $contract = $this->lotlessContractOn($land);
        $url = route('realestate.contracts.edit', $contract);
        $html = $this->htmlOf($url);

        $this->assertStringContainsString('>' . ContractProcurementLots::LOTLESS_ALL_TAKEN . '</p>', (string) $this->noteOf($html));
        $this->assertStringContainsString(self::LEGACY, (string) $this->noteOf($html));
        $this->assertTrue($this->noteShown($html));

        $form = $this->browserForm($html, 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');
        $this->assertSame('', (string) ($form['fields']['procurement_lot_id'] ?? ''), '区画を送っている');
        $this->assertFlash($this->landed($this->submit($form, $url)), 'success', '契約情報を更新しました。');
        $this->assertNull($contract->fresh()->procurement_lot_id);
    }

    public function test_switching_the_land_hides_the_note(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);
        $bare = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);       // 区画の無い販売中の土地
        $offered = $this->landProcurement(['procurement_code' => 'RE-PRC-003', 'property_name' => '久米の土地']);    // 選べる区画のある土地
        $this->procurementLot($offered, ['status' => 'on_sale']);
        $html = $this->editOf($this->lotlessContractOn($land));

        $this->assertTrue($this->noteShown($html));
        $this->assertFalse($this->noteShown($html, 'data.procurementId = "' . $bare->id . '";'), '区画の無い土地に替えても出ている');
        $this->assertFalse($this->noteShown($html, 'data.procurementId = "' . $offered->id . '";'), '選べる区画のある土地に替えても出ている');
        $this->assertTrue($this->noteShown($html, 'data.procurementId = "' . $bare->id . '"; data.procurementId = "' . $land->id . '";'), '戻しても出ない');
    }

    public function test_the_note_stays_after_an_input_error(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['status' => 'unsold']);
        $contract = $this->lotlessContractOn($land);
        $url = route('realestate.contracts.edit', $contract);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');

        $back = $this->landed($this->submit($this->fill($form, ['contract_date' => '']), $url));

        $this->assertNotNull($this->noteOf($back), '入力エラーで戻った画面に理由の箱が無い');
        $this->assertTrue($this->noteShown($back));
    }

    public function test_no_note_when_a_lot_can_be_chosen_or_the_contract_has_a_lot(): void
    {
        $free = $this->landProcurement();
        $this->procurementLot($free, ['status' => 'on_sale']);
        $this->assertNull($this->noteOf($this->editOf($this->lotlessContractOn($free))), '選べる区画があるのに出ている');

        $held = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
        $lot = $this->procurementLot($held, ['lot_number' => 1, 'status' => 'sold']);
        $this->procurementLot($held, ['lot_number' => 2, 'status' => 'unsold']);
        $this->assertNull($this->noteOf($this->editOf($this->contractOn($held, $lot))), '区画を選んでいる契約に出ている');
    }

    /** @return array<string, array{0: string, 1: bool}> 形, 編集画面に選べる区画があるか */
    public static function lotlessShapes(): array
    {
        return [
            '販売中の空いた区画'             => ['on_sale_free', true],
            '商談中の空いた区画'             => ['negotiating_free', true],
            '未販売の区画だけ'               => ['unsold_only', false],
            '紐付けの無い成約の区画（#21）'   => ['sold_without_link', false],
            '一部が紐づき残りが未販売'        => ['partly_taken_rest_unsold', false],
            '一部が紐づき残りが販売中'        => ['partly_taken_rest_on_sale', true],
            '全区画が紐づいている'            => ['all_taken', false],
            '未販売の区画に見積りの注文住宅'   => ['estimation_on_unsold', false],
            '唯一の区画に不成約の契約'         => ['lost_contract_on_only_lot', false],
            '土地が販売済・区画が未販売'       => ['land_sold_status', false],
        ];
    }

    /** 同じ形で「編集画面の区画の選択肢が空」と「箱が描かれる」が一致する（procurementChoices と理由の判定が食い違わない。Bug #41） */
    #[DataProvider('lotlessShapes')]
    public function test_the_note_and_the_lot_options_agree(string $shape, bool $offered): void
    {
        $html = $this->editOf($this->lotlessContractOn($this->shape($shape)));
        $count = $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', '', evaluate: ['data.lotOptions().length'])['evaluated'][0];

        $this->assertSame($offered, $count > 0, 'この形の期待と違う（テストの前提）');
        $this->assertSame(! $offered, $this->noteOf($html) !== null, '区画の選択肢と理由の箱が食い違う');
    }

    /** 土地（RE-PRC-001）に、形どおりの区画と紐付けを作る */
    private function shape(string $shape): ReProcurement
    {
        $land = $shape === 'land_sold_status' ? $this->landProcurement(['status' => 'sold']) : $this->landProcurement();
        $lot = fn (int $n, string $status) => $this->procurementLot($land, ['lot_number' => $n, 'status' => $status]);

        match ($shape) {
            'on_sale_free'              => $lot(1, 'on_sale'),
            'negotiating_free'          => $lot(1, 'negotiating'),
            'unsold_only'               => $lot(1, 'unsold'),
            'sold_without_link'         => $lot(1, 'sold'),
            'partly_taken_rest_unsold'  => [$this->contractOn($land, $lot(1, 'sold')), $lot(2, 'unsold')],
            'partly_taken_rest_on_sale' => [$this->contractOn($land, $lot(1, 'sold')), $lot(2, 'on_sale')],
            'all_taken'                 => [$this->buildingOn($land, $lot(1, 'on_sale')), $this->contractOn($land, $lot(2, 'sold'))],
            'estimation_on_unsold'      => $this->orderOn($land, $lot(1, 'unsold'), 'estimation'),
            'lost_contract_on_only_lot' => $this->contractOn($land, $lot(1, 'on_sale'), 'lost'),
            'land_sold_status'          => $lot(1, 'unsold'),
        };

        return $land;
    }
}
