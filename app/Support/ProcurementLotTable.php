<?php

namespace App\Support;

use App\Models\ReProcurement;

/**
 * 土地の区画管理の表と合計の値。原価額は ReProcurement::landCostForLot()（区画 1 つなら全額・2 つ以上は価格比で按分）。
 * 粗利率の丸めは分譲地の区画管理（ProjectController）と同じ。
 */
class ProcurementLotTable
{
    public static function build(ReProcurement $procurement): array
    {
        $lots = $procurement->lots;
        $rows = [];
        foreach ($lots as $lot) {
            $cost = $procurement->landCostForLot($lot->id);
            $rows[] = [
                'lot' => $lot,
                'tsubo' => $lot->getAreaTsubo(),
                'perTsuboLabel' => $lot->getSellingPricePerTsuboFormatted(),
                'cost' => $cost,
                'profit' => ($lot->selling_price && $cost !== null) ? (int) $lot->selling_price - $cost : null,
            ];
        }

        $allCost = $rows !== [] && collect($rows)->every(fn (array $r) => $r['cost'] !== null);
        $allProfit = $rows !== [] && collect($rows)->every(fn (array $r) => $r['profit'] !== null);
        $selling = $lots->contains(fn ($lot) => $lot->selling_price) ? $procurement->getLotSellingPriceTotal() : null;
        $profit = $allProfit ? (int) collect($rows)->sum('profit') : null;

        return [
            'rows' => $rows,
            'totals' => [
                'count' => $lots->count(),
                'areaSqm' => (float) $lots->sum('area_sqm'),
                'sellingPrice' => $selling,
                'cost' => $allCost ? (int) collect($rows)->sum('cost') : null,
                'profit' => $profit,
                'profitRate' => ($profit !== null && $selling > 0) ? round($profit / $selling * 100, 1) : null,
            ],
        ];
    }
}
