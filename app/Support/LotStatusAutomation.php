<?php

namespace App\Support;

use App\Enums\LotStatus;
use App\Enums\ProcurementStatus;
use App\Enums\ProjectStatus;

/**
 * 案件（仕入れ案件・分譲地）のステータスの動きに合わせて区画のステータスを自動で動かすときの部品（static のみ）。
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
}
