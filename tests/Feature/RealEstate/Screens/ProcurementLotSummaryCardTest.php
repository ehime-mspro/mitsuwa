<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Models\ReProcurementCost;

/**
 * 土地の詳細の「区画管理」のカード（要約だけ。区画の追加・編集・削除・分譲地に変えるは区画管理の画面。設計書 2026-12-09-land-lot-management-design §6）。
 * 分譲地の詳細のカードと同じ作り: 区画数・成約・販売価格合計はサーバー、原価合計・粗利合計・粗利率は原価のカードの effectiveTotal から。
 */
class ProcurementLotSummaryCardTest extends RealEstateScreenTestCase
{
    public function test_sold_lot_count(): void
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
        $this->procurementLot($land, ['lot_number' => 2, 'status' => 'on_sale']);
        $this->procurementLot($land, ['lot_number' => 3, 'status' => 'unsold']);

        $this->assertSame(1, $land->fresh()->getSoldLotCount());
    }

    private function twoLots(): \App\Models\ReProcurement
    {
        $land = $this->landProcurement();
        $this->procurementLot($land, ['lot_number' => 1, 'selling_price' => 20000000, 'status' => 'sold']);
        $this->procurementLot($land, ['lot_number' => 2, 'selling_price' => 40000000, 'status' => 'on_sale']);

        return $land;
    }

    public function test_a_land_detail_shows_the_lot_card(): void
    {
        $land = $this->twoLots();
        $html = $this->htmlOf(route('realestate.procurements.show', $land));

        $this->assertMatchesRegularExpression('/<h2[^>]*>区画管理<\/h2>/u', $html);
        $this->assertStringContainsString('区画管理を開く', $html);
        $this->assertStringContainsString('href="' . route('realestate.procurements.lots', $land) . '"', $html);
        $this->assertMatchesRegularExpression('/区画数<\/div>\s*<div[^>]*>2<\/div>/u', $html);
        $this->assertMatchesRegularExpression('/成約<\/div>\s*<div[^>]*>1<\/div>/u', $html);
        $this->assertStringContainsString('60,000,000円', $html);
        foreach (['号地', '面積', '坪数', '販売価格', 'ステータス'] as $heading) {
            $this->assertStringContainsString('>' . $heading . '</th>', $html);
        }
        $this->assertSame(2, preg_match_all('/<td[^>]*text-center">(1|2)<\/td>/u', $html));
        $this->assertStringContainsString('132.69 ㎡', $html);
    }

    public function test_cost_and_profit_come_from_the_cost_card(): void
    {
        $land = $this->twoLots();
        ReProcurementCost::create(['procurement_id' => $land->id, 'cost_item_id' => $this->surveyItem->id, 'estimated_amount' => 30000000]);
        $html = $this->htmlOf(route('realestate.procurements.show', $land->fresh()));

        $run = $this->driveAlpine(
            $html, 'procurementDetail', 'procurementDetail()', '', [], true,
            ['effectiveTotal', 'lotProfitDisplay', 'lotProfitRateDisplay'], ['function costExcelImporterFactory(', 'function costGridFactory('],
        );

        $this->assertSame([30000000, '30,000,000円', '50.0%'], $run['evaluated']);
        $this->assertStringContainsString('x-text="formatMoney(effectiveTotal) + \'円\'"', $html);
        $this->assertStringContainsString('x-text="lotProfitDisplay"', $html);
        $this->assertStringContainsString('x-text="lotProfitRateDisplay"', $html);
    }

    public function test_a_land_without_lots_shows_no_table(): void
    {
        $land = $this->landProcurement();
        $html = $this->htmlOf(route('realestate.procurements.show', $land));

        $this->assertStringContainsString('区画管理を開く', $html);
        $this->assertMatchesRegularExpression('/区画数<\/div>\s*<div[^>]*>0<\/div>/u', $html);
        $this->assertStringNotContainsString('>坪数</th>', $html);
    }

    public function test_the_card_is_only_for_land(): void
    {
        $house = $this->procurement();

        $this->assertStringNotContainsString('区画管理を開く', $this->htmlOf(route('realestate.procurements.show', $house)));
    }

    public function test_the_detail_no_longer_edits_lots(): void
    {
        $land = $this->landProcurement();
        $lot = $this->procurementLot($land);
        $html = $this->htmlOf(route('realestate.procurements.show', $land));

        foreach (['id="lot-create-form"', 'id="convert-form"', 'id="lot-notice"', 'id="lot-edit-form-' . $lot->id . '"', route('realestate.procurements.lots.update', [$land, $lot])] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
    }
}
