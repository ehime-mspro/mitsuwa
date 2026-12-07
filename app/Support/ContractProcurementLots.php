<?php

namespace App\Support;

use App\Enums\LotStatus;
use App\Enums\ProcurementStatus;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use Illuminate\Support\Collection;

/**
 * 不動産の契約（仕入れ土地販売）で新しく選べる土地の区画の決まりと、土地の詳細に出す「選べない理由」の 1 行
 * （設計書 2026-12-07-land-lot-unselectable-note §5.1）。
 * 契約の登録・編集画面の選択肢（ReContractController::procurementChoices()）と仕入れ案件の詳細が同じ決まりを使う
 * （2 か所に書くと黙って食い違う。Bug #41）。
 *
 * - 新しく選べるのは、取られていない（契約・建売・契約以降の注文住宅に紐づいていない）販売中・商談中の区画（Bug #159）
 * - 今の区画（保存済み）はステータス・取られているかを問わず残す（Bug #130）
 *
 * ⚠ ProcurementLotClaims（建売・注文住宅と共用）には置かない。住宅事業は区画をステータスで絞らない（Bug #159 の決め）。
 * ⚠ 取られているかの判定は ProcurementLotClaims::takenLotIds()（紐付けで決める。区画のステータスでは決めない）。
 */
final class ContractProcurementLots
{
    /** 不動産の契約で新しく選べる区画のステータス（分譲地の区画の選択肢と保存の確かめも ReContractController がこれを使う） */
    public const SELECTABLE_STATUSES = [LotStatus::OnSale, LotStatus::Negotiating];

    /** ② 空いている区画がどれも販売中・商談中でない（:numbers は「1号地・3号地」の形） */
    public const NOT_ON_SALE = '空いている区画（:numbers）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画の表で区画を「販売中」にしてください。';

    /** ③ 区画がどれも契約・建売・注文住宅に紐づいている */
    public const ALL_TAKEN = '区画がどれも契約・建売・注文住宅に紐づいているため、不動産の契約の登録画面では選べません。';

    /**
     * $lots のうち、不動産の契約で選べる区画（今の区画 $heldLotId と、取られていない販売中・商談中の区画）。並びは $lots のまま。
     *
     * @param  Collection<int, ReProcurementLot>  $lots
     * @param  array<int, int>  $takenLotIds
     * @return Collection<int, ReProcurementLot>
     */
    public static function selectable(Collection $lots, array $takenLotIds, ?int $heldLotId = null): Collection
    {
        return $lots->filter(fn (ReProcurementLot $lot) => (int) $lot->id === $heldLotId
            || (! in_array((int) $lot->id, $takenLotIds, true) && in_array($lot->status, self::SELECTABLE_STATUSES, true)))
            ->values();
    }

    /**
     * 仕入れ案件の詳細の区画の欄に出す 1 行（不動産の契約の登録画面の選択肢に出ない理由）。出さないときは null。
     * 販売中の仕入れ案件で、区画があり、選べる区画が 1 つも無いときだけ出す（販売中でない・① は出さない。設計書 §3）。
     * 今の契約は無い＝新しく契約を登録するときの登録画面と同じ判定。
     */
    public static function unselectableNote(ReProcurement $procurement): ?string
    {
        $lots = $procurement->lots;
        if ($procurement->status !== ProcurementStatus::Selling || $lots->isEmpty()) {
            return null;
        }

        $taken = ProcurementLotClaims::takenLotIds([$procurement->id]);
        if (self::selectable($lots, $taken)->isNotEmpty()) {
            return null;
        }

        $free = $lots->filter(fn (ReProcurementLot $lot) => ! in_array((int) $lot->id, $taken, true));
        if ($free->isEmpty()) {
            return self::ALL_TAKEN;
        }

        return str_replace(':numbers', $free->map(fn (ReProcurementLot $lot) => $lot->lot_number . '号地')->implode('・'), self::NOT_ON_SALE);
    }
}
