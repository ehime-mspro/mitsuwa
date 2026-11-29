<?php

namespace App\Support;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProject;
use Illuminate\Support\Collection;

/**
 * 削除ブロッカー — 仕入れ案件 / 分譲地PJ / 区画（分譲地の区画・土地の仕入れ案件の区画）を参照していて、
 * 消すと他モジュールのレコードが壊れるデータを集める。
 *
 * ブロック対象は 契約(re_contracts) / 建売物件(hs_properties) / 注文住宅(hs_custom_orders) の 3 種のみ。
 * 判定基準は「**SET NULL で他モジュールのレコードが壊れるか**」:
 * 本番の FK は ON DELETE SET NULL だが、参照が NULL になっても hs_* の land_source_type は
 * 'project_lot' のまま残るため、「土地元が分譲地区画」と名乗りながら参照先が無い矛盾状態になる。
 * その状態では HsProperty::getReferenceLandSellingPrice() / getLandSourceDisplay() が
 * どちらも null を返し、土地価格・土地原価の参照が黙って消える。
 *
 * 対象外:
 *   - buyer_surveys        … project_id は任意の紐づけ。NULL でも「分譲地未指定」で成立し矛盾しない
 *   - re_*_costs / lots / drawings … CASCADE の自前の子データ。既存の confirm() で予告済み
 *   - attachments          … ポリモーフィックで FK 無し（孤児行は別件）
 *
 * ⚠ 画面のパネルとサーバのガードが別々に判定すると、片方だけ直したときに
 *    「パネルは削除可と言うのにサーバが拒否する」食い違いが生まれる（Bug #41）。
 *    3 経路（ProcurementController::destroy / ProjectController::destroy / destroyLot）と
 *    詳細画面・区画一覧が**すべてこのクラスを通る**こと。
 *
 * 戻り値は「空配列 = 削除可能」。件数は count($items) で数え、件数と名称を別々に持たない。
 */
class DeletionBlockers
{
    /**
     * 指定した区画群を参照しているデータ。
     * 区画 1 件でも複数でも同じ whereIn のバルククエリで引く（N+1 を避ける）。
     * PJ 配下の全区画をまとめて見るときは forProject() を使う（forProject() は本メソッドを呼ばない）。
     *
     * @param  array<int>  $lotIds
     * @return array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>
     */
    public static function forLotIds(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        [$properties, $orders] = self::lotScopedHousing($lotIds);

        return self::assemble(self::lotScopedContracts($lotIds), $properties, $orders);
    }

    /**
     * 区画ごとのブロッカー（区画一覧の delete_blocked 用）。
     * 区画数によらずバルククエリ 3 本だけで全区画分を組む（ループ内で forLotIds() を呼ぶと N+1）。
     *
     * @param  array<int>  $lotIds
     * @return array<int, array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>> 区画 id => ブロッカー配列（空配列 = 削除可能）
     */
    public static function forEachLotId(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        // groupBy のキーは (int) に揃える（ドライバによって属性が string で返ることがあるため）
        [$propertiesAll, $ordersAll] = self::lotScopedHousing($lotIds);
        $contracts  = self::lotScopedContracts($lotIds)->groupBy(fn (ReContract $c) => (int) $c->lot_id);
        $properties = $propertiesAll->groupBy(fn (HsProperty $p) => (int) $p->re_project_lot_id);
        $orders     = $ordersAll->groupBy(fn (HsCustomOrder $o) => (int) $o->re_project_lot_id);

        $result = [];
        foreach ($lotIds as $lotId) {
            $result[(int) $lotId] = self::assemble(
                $contracts->get((int) $lotId, collect()),
                $properties->get((int) $lotId, collect()),
                $orders->get((int) $lotId, collect()),
            );
        }

        return $result;
    }

    /**
     * 指定した土地の仕入れ案件の区画（re_procurement_lots）を参照しているデータ（設計書 §5.2）。
     * 契約は procurement_lot_id、建売・注文住宅は re_procurement_lot_id。注文住宅は**全部のステータス**を数える
     * （見積りの注文住宅も区画を指しているので、消すと指している側が壊れる。外部キーは ON DELETE RESTRICT）。
     *
     * @param  array<int>  $lotIds
     * @return array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>
     */
    public static function forProcurementLotIds(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        [$properties, $orders] = self::procurementLotScopedHousing($lotIds);

        return self::assemble(self::procurementLotScopedContracts($lotIds), $properties, $orders);
    }

    /**
     * 土地の区画ごとのブロッカー（区画の表の各行に紐づいているものを出す・削除を断る）。forEachLotId() と同じ形。
     * 区画数によらずバルククエリ 3 本だけで全区画分を組む。
     *
     * @param  array<int>  $lotIds
     * @return array<int, array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>> 区画 id => ブロッカー配列（空配列 = 削除可能）
     */
    public static function forEachProcurementLotId(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        [$propertiesAll, $ordersAll] = self::procurementLotScopedHousing($lotIds);
        $contracts  = self::procurementLotScopedContracts($lotIds)->groupBy(fn (ReContract $c) => (int) $c->procurement_lot_id);
        $properties = $propertiesAll->groupBy(fn (HsProperty $p) => (int) $p->re_procurement_lot_id);
        $orders     = $ordersAll->groupBy(fn (HsCustomOrder $o) => (int) $o->re_procurement_lot_id);

        $result = [];
        foreach ($lotIds as $lotId) {
            $result[(int) $lotId] = self::assemble(
                $contracts->get((int) $lotId, collect()),
                $properties->get((int) $lotId, collect()),
                $orders->get((int) $lotId, collect()),
            );
        }

        return $result;
    }

    /**
     * 指定した仕入れ案件を参照しているデータ。
     *
     * @return array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>
     */
    public static function forProcurementId(int $procurementId): array
    {
        return self::assemble(
            ReContract::with('buyer')->where('procurement_id', $procurementId)->get(),
            HsProperty::where('re_procurement_id', $procurementId)->get(),
            HsCustomOrder::where('re_procurement_id', $procurementId)->get(),
        );
    }

    /**
     * 分譲地PJ を参照しているデータ（PJ 直参照 ＋ 配下区画経由）。
     *
     * ⚠ 契約は project_id（PJ 直参照）と lot_id（区画参照）を**両方持ちうる**。
     *    2 本のクエリに分けて足すと、両方に該当する契約が「2 件」と二重に出る（設計書 §3.4）。
     *    グループ化した OR の 1 クエリにして、1 行が 1 回しか返らないようにしてある
     *    （後から unique('id') を書き忘れる余地を作らないため）。
     *    この OR クエリは lotScopedContracts() では表せない形なので、契約だけはここで自前に組む。
     *
     * @return array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>
     */
    public static function forProject(ReProject $project): array
    {
        $lotIds = $project->lots()->pluck('id')->all();

        $contracts = ReContract::with('buyer')
            ->where(function ($q) use ($project, $lotIds) {
                $q->where('project_id', $project->id);
                if ($lotIds !== []) {
                    $q->orWhereIn('lot_id', $lotIds);
                }
            })
            ->get();

        [$properties, $orders] = self::lotScopedHousing($lotIds);

        return self::assemble($contracts, $properties, $orders);
    }

    /**
     * 赤バナー・削除ボタンの title・区画の delete_blocked_reason が共有する 1 文を組む。
     *   例: 契約 1 件・建売物件 7 件が参照しているため削除できません。
     *
     * 名称は入れない（レイアウトの赤バナーは 1 行の <span> なので名称を並べると収まらない）。
     * 名称は詳細画面のパネルで見せる。
     *
     * 空配列なら空文字（呼び出し側は空配列のときは呼ばない前提だが、
     * 区画一覧の delete_blocked_reason は全区画分を組むので空文字が要る）。
     */
    public static function summarize(array $blockers): string
    {
        if ($blockers === []) {
            return '';
        }

        return self::countsLabel($blockers) . 'が参照しているため削除できません。';
    }

    /**
     * 件数の部分だけ（例: 契約 1 件・建売物件 7 件）。文末は呼び出し側が付ける
     * （削除の歯止めは summarize()、土地を分譲地に変える断りは ProcurementToProjectConverter）。
     * 空配列なら空文字。
     */
    public static function countsLabel(array $blockers): string
    {
        $parts = array_map(
            fn (array $b) => $b['label'] . ' ' . count($b['items']) . ' 件',
            $blockers
        );

        return implode('・', $parts);
    }

    /**
     * 区画群を参照している住宅事業のレコード。
     * 「どのテーブルのどの列が区画を指しているか」の定義は**ここ 1 箇所だけ**にする
     *（3 つの入口が同じ whereIn を各自書くと、列名変更で 1 つ直し忘れたときに
     *  パネルとサーバの判定が割れる。Bug #41 / #42）。
     *
     * @param  array<int>  $lotIds
     * @return array{0: Collection, 1: Collection} [建売物件, 注文住宅]
     */
    private static function lotScopedHousing(array $lotIds): array
    {
        if ($lotIds === []) {
            return [collect(), collect()];
        }

        return [
            HsProperty::whereIn('re_project_lot_id', $lotIds)->get(),
            HsCustomOrder::whereIn('re_project_lot_id', $lotIds)->get(),
        ];
    }

    /**
     * 区画群を参照している契約。
     *
     * ⚠ forProject() はこれを使わない。PJ 直参照と区画参照を「グループ化した OR の 1 クエリ」に
     *    まとめる必要があり（両方に紐づく契約の二重計上を防ぐ。設計書 §3.4）、
     *    ここの lot_id 単独クエリとは形が違う。
     */
    private static function lotScopedContracts(array $lotIds): Collection
    {
        if ($lotIds === []) {
            return collect();
        }

        return ReContract::with('buyer')->whereIn('lot_id', $lotIds)->get();
    }

    /**
     * 土地の区画群を参照している住宅事業のレコード（建売・注文住宅。注文住宅は全部のステータス）。
     * 列の定義はここ 1 箇所（lotScopedHousing() の分譲地の区画と取り違えない。Bug #41 / #42）。
     *
     * @param  array<int>  $lotIds
     * @return array{0: Collection, 1: Collection} [建売物件, 注文住宅]
     */
    private static function procurementLotScopedHousing(array $lotIds): array
    {
        return [
            HsProperty::whereIn('re_procurement_lot_id', $lotIds)->get(),
            HsCustomOrder::whereIn('re_procurement_lot_id', $lotIds)->get(),
        ];
    }

    /** 土地の区画群を参照している契約（procurement_lot_id。分譲地の区画の lot_id とは別の列） */
    private static function procurementLotScopedContracts(array $lotIds): Collection
    {
        return ReContract::with('buyer')->whereIn('procurement_lot_id', $lotIds)->get();
    }

    /**
     * 種別ごとにまとめる。items が空の種別はエントリごと含めない。
     * 項目の名前の形（契約「物件名（買主 様）」・建売物件「番号 名前」・注文住宅「番号 名前」）はここ 1 か所。
     * ProcurementLotClaims::takerLabel()（区画が取られているときの文）も同じ形を使うため public。
     *
     * @return array<int, array{label: string, items: array<int, array{name: string, url: string, department: string}>}>
     */
    public static function assemble(Collection $contracts, Collection $properties, Collection $orders): array
    {
        // 呼び出し元の with('buyer') 忘れを静かな N+1 にしない（読み込み済みなら no-op）。
        // ⚠ 空の $contracts は forEachLotId() の get($key, collect()) フォールバックで
        //    base Collection（Eloquent Collection ではない）になることがあり、
        //    loadMissing() は Eloquent Collection にしか存在しないため、空なら呼ばない
        //    （空である以上ロード対象も無いので、意味的にも no-op で正しい）。
        if ($contracts->isNotEmpty()) {
            $contracts->loadMissing('buyer');
        }

        $blockers = [];

        if ($contracts->isNotEmpty()) {
            $blockers[] = [
                'label' => '契約',
                'items' => $contracts->map(fn (ReContract $c) => [
                    'name' => $c->buyer_display_name
                        ? $c->property_name . '（' . $c->buyer_display_name . ' 様）'
                        : $c->property_name,
                    'url'  => route('realestate.contracts.show', $c),
                    'department' => 'realestate',
                ])->values()->all(),
            ];
        }

        if ($properties->isNotEmpty()) {
            $blockers[] = [
                'label' => '建売物件',
                'items' => $properties->map(fn (HsProperty $p) => [
                    'name' => $p->property_code . ' ' . $p->property_name,
                    'url'  => route('housing.properties.show', $p),
                    'department' => 'housing',
                ])->values()->all(),
            ];
        }

        if ($orders->isNotEmpty()) {
            $blockers[] = [
                'label' => '注文住宅',
                'items' => $orders->map(fn (HsCustomOrder $o) => [
                    'name' => $o->order_code . ' ' . $o->order_name,
                    'url'  => route('housing.custom-orders.show', $o),
                    'department' => 'housing',
                ])->values()->all(),
            ];
        }

        return $blockers;
    }
}
