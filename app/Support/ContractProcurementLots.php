<?php

namespace App\Support;

use App\Enums\LotStatus;
use App\Enums\ProcurementStatus;
use App\Models\ReContract;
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
    public const NOT_ON_SALE = '空いている区画（:numbers）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画管理の画面で区画を「販売中」にしてください。';

    /** ③ 区画がどれも契約・建売・注文住宅に紐づいている */
    public const ALL_TAKEN = '区画がどれも契約・建売・注文住宅に紐づいているため、不動産の契約の登録画面では選べません。';

    /** 区画を選んでいない契約の編集画面の ②（:numbers は「1号地・3号地」の形。設計書 2026-12-07-contract-edit-lot-note §3） */
    public const LOTLESS_NOT_ON_SALE = '区画を選べません。空いている区画（:numbers）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の区画管理の画面で区画を「販売中」にしてから、この画面を開き直して選んでください。';

    /** 区画を選んでいない契約の編集画面の ③（足した区画は Bug #146 で区画を選んでいないもののどれかにつながる） */
    public const LOTLESS_ALL_TAKEN = '区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画につなぐときは、仕入れ案件の区画管理の画面で区画を足してください（足した区画は、区画を選んでいない契約・建売・注文住宅のどれかに紐づきます）。';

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
     * 仕入れ案件の詳細の区画管理のカードと区画管理の画面に出す 1 行（不動産の契約の登録画面の選択肢に出ない理由）。出さないときは null。
     * 販売中の仕入れ案件で、区画があり、選べる区画が 1 つも無いときだけ出す（販売中でない・① は出さない。設計書 §3）。
     * 今の契約は無い＝新しく契約を登録するときの登録画面と同じ判定。
     */
    public static function unselectableNote(ReProcurement $procurement): ?string
    {
        $lots = $procurement->lots;
        if ($procurement->status !== ProcurementStatus::Selling || $lots->isEmpty()) {
            return null;
        }

        return self::reasonWhenNoneSelectable($lots, ProcurementLotClaims::takenLotIds([$procurement->id]), self::NOT_ON_SALE, self::ALL_TAKEN);
    }

    /**
     * 不動産の契約の編集画面で、区画を選んでいない古い契約（#21 の形）に出す理由。出さないときは null。
     * 区画の選択肢（ReContractController::procurementChoices($contract)）が空になり、区画の欄が隠れるときだけ返す
     * （同じ決まりで判定する。Bug #41）。
     *
     * 仕入れ案件のステータスは見ない（設計書 2026-12-07-contract-edit-lot-note §5.1）。
     * 古い契約の土地は契約があるので販売済などのことがあり、それでも理由と保存の案内は要る。
     *
     * ⚠ 編集画面が渡す $procurement は procurementChoices() が列を絞って読んだもので、status を持たない
     * （読むと黙って null になる。Bug #58 の形）。ステータスを読まないこの判定だから、そのまま使える。
     * ステータスで分ける判定（unselectableNote() など）をこのモデルに使うときは、列に status を足すか読み直す。
     */
    public static function lotlessContractNote(ReProcurement $procurement, ReContract $contract): ?string
    {
        $lots = $procurement->lots;
        if ($contract->getRawOriginal('procurement_lot_id') !== null
            || (int) $contract->getRawOriginal('procurement_id') !== (int) $procurement->id
            || $lots->isEmpty()) {
            return null;
        }

        return self::reasonWhenNoneSelectable(
            $lots,
            ProcurementLotClaims::takenLotIds([$procurement->id], $contract),
            self::LOTLESS_NOT_ON_SALE,
            self::LOTLESS_ALL_TAKEN,
        );
    }

    /**
     * 選べる区画が 1 つも無いときの理由（土地の詳細の 1 行と契約の編集画面で共用）。選べる区画があれば null。
     * 取られていない区画が無ければ $allTaken、あれば $notOnSale に空いている区画の号地（区画の並びで「・」でつなぐ）。
     *
     * @param  Collection<int, ReProcurementLot>  $lots
     * @param  array<int, int>  $takenLotIds
     */
    private static function reasonWhenNoneSelectable(Collection $lots, array $takenLotIds, string $notOnSale, string $allTaken): ?string
    {
        if (self::selectable($lots, $takenLotIds)->isNotEmpty()) {
            return null;
        }

        $free = $lots->filter(fn (ReProcurementLot $lot) => ! in_array((int) $lot->id, $takenLotIds, true));
        if ($free->isEmpty()) {
            return $allTaken;
        }

        return str_replace(':numbers', $free->map(fn (ReProcurementLot $lot) => $lot->lot_number . '号地')->implode('・'), $notOnSale);
    }
}
