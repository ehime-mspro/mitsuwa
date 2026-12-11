<?php

namespace App\Support;

use App\Enums\LotStatus;
use App\Enums\ProcurementStatus;
use App\Enums\ProjectStatus;
use App\Models\ReProcurement;
use App\Models\ReProject;

/**
 * 案件（仕入れ案件・分譲地）のステータスの動きに合わせて区画のステータスを自動で動かすときの部品（static のみ）。
 *
 * 書く順: 案件のステータスの保存は「案件の行 → 区画の行」、区画の保存は「区画の行 → 案件の集約」で、互いに逆の順になる。
 * ロックは足さない（docs/RULES.md Bug #148 と同じ判断）。ほぼ同時に重なったときは MySQL がデッドロック（1213）で
 * 片方を巻き戻すだけで、半端な書き込みは残らない。
 */
class LotStatusAutomation
{
    /**
     * 売れていない区画の戻し先。案件が販売中以降なら販売中、それ以外（販売前・不成約・案件なし）は未販売。
     */
    public static function unsoldLotStatus(ProcurementStatus|ProjectStatus|null $status): LotStatus
    {
        return $status?->isSellingOrSold() ? LotStatus::OnSale : LotStatus::Unsold;
    }

    /**
     * 案件のステータスを保存したあとに呼ぶ。$case->status は保存後の値、$before は保存前の値（null 可）。
     *
     * - 販売中でなかった → 販売中: その案件の未販売の区画を全部販売中にする（紐付けは見ない）
     * - 売っている（販売中・販売済）→ 販売中より前: 販売中の区画のうち、取られていないものを未販売に戻す
     * - ほか: 何もしない。区画の書き換えはモデルのイベントを通さない
     */
    public static function afterCaseStatusChange(ReProcurement|ReProject $case, ProcurementStatus|ProjectStatus|null $before): void
    {
        $after = $case->status;
        if ($after === null) {
            return;
        }

        if ($after->value === 'selling' && $before?->value !== 'selling') {
            $case->lots()->where('status', LotStatus::Unsold->value)->update(['status' => LotStatus::OnSale->value]);

            return;
        }

        if ($before?->isSellingOrSold() && $after->isBeforeSelling()) {
            $taken = $case instanceof ReProject
                ? ProjectLotClaims::takenLotIds([$case->id])
                : ProcurementLotClaims::takenLotIds([$case->id]);
            $case->lots()->where('status', LotStatus::OnSale->value)->whereNotIn('id', $taken)
                ->update(['status' => LotStatus::Unsold->value]);
        }
    }
}
