<?php

namespace App\Support;

use App\Enums\CustomOrderStatus;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProject;
use App\Models\ReProjectLot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 分譲地の区画が「取られている」かの判定。土地の区画は ProcurementLotClaims が見る（こちらは分譲地の区画だけ）。
 * 契約・建売・注文住宅のどの経路もこの 1 か所を使う（選択肢・入力チェックで判定を分けない。Bug #41）。
 *
 * 1 つの区画を取れるのは、不動産の契約・建売（契約の前から）・契約以降の注文住宅のうち 1 件だけ。
 * 見積り以前の注文住宅は同じ区画に何件付いてもよい（「契約」へ進むときに断る＝refusal() の $selfTakes）。
 *
 * ⚠ 取られているかは**紐付け**で決め、区画のステータスでは決めない（区画のステータスは区画の表で手で変えられ、
 *   紐付けと食い違うことがあるため）。
 * ⚠ 今の区画のままの保存は断らない（あとでほかに取られていても。Bug #130）。
 * ⚠ 持ち主（$current・$except）は ReContract・HsProperty・HsCustomOrder。列名の違い
 *   （契約は lot_id、住宅事業は re_project_lot_id）はこのクラスの中で吸収する。
 * ⚠ 持ち主の「今」は保存済みの値（getRawOriginal()）で読む。fill() しただけの値で「変えていない」とみなさない。
 */
final class ProjectLotClaims
{
    /** 区画がほかに取られているときの断り（土地の区画と同じ文） */
    public const TAKEN = ProcurementLotClaims::TAKEN;

    /**
     * 指定した分譲地の区画のうち、取られている区画の id（昇順）。$except 自身は数えない。
     *
     * @param  array<int, mixed>  $projectIds
     * @return array<int, int>
     */
    public static function takenLotIds(array $projectIds, ReContract|HsProperty|HsCustomOrder|null $except = null): array
    {
        $ids = array_values(array_filter(array_map(self::digits(...), $projectIds), fn (?int $id) => $id !== null));
        if ($ids === []) {
            return [];
        }

        $lotIds = ReProjectLot::whereIn('project_id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($lotIds === []) {
            return [];
        }

        [$contracts, $properties, $orders] = self::takers($lotIds, $except);

        return $contracts->pluck('lot_id')
            ->merge($properties->pluck('re_project_lot_id'))
            ->merge($orders->pluck('re_project_lot_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * その区画を取っているものの名前（例: 契約「平井の区画（山田 太郎 様）」）。名前の形は削除の歯止めと同じ。
     * 取っているものが無ければ null。$except 自身は数えない。
     */
    public static function takerLabel(int $lotId, ReContract|HsProperty|HsCustomOrder|null $except = null): ?string
    {
        [$contracts, $properties, $orders] = self::takers([$lotId], $except);

        $blockers = DeletionBlockers::assemble(
            $contracts->with('buyer')->orderBy('id')->limit(1)->get(),
            $properties->orderBy('id')->limit(1)->get(),
            $orders->orderBy('id')->limit(1)->get(),
        );

        if ($blockers === []) {
            return null;
        }

        return $blockers[0]['label'] . '「' . $blockers[0]['items'][0]['name'] . '」';
    }

    /**
     * 選択肢から外す区画: 取られている区画のうち、$current が保存済みで持っていないもの。
     *
     * @param  array<int, mixed>  $projectIds
     * @return array<int, int>
     */
    public static function excludedLotIds(array $projectIds, ReContract|HsProperty|HsCustomOrder|null $current): array
    {
        $held = $current === null ? null : self::savedLotId($current);

        return array_values(array_filter(self::takenLotIds($projectIds, $current), fn (int $id) => $id !== $held));
    }

    /**
     * 区画を選んで保存するときの断り（TAKEN の文）。断らなければ null。
     * 区画がほかに取られていて、かつ「新しく選んだ・変えた」か $selfTakes（今の区画のまま、この保存で区画を取る＝
     * 見積りの注文住宅が「契約」へ進む など）のとき断る。今持っている区画をそのまま保存するだけなら断らない（Bug #130）。
     * 数字でない・無い区画は断らない（入力チェックが断る）。
     */
    public static function refusal(mixed $lotId, ReContract|HsProperty|HsCustomOrder|null $current, bool $selfTakes): ?string
    {
        $id = self::idAsIntegerRuleReads($lotId);
        $lot = $id === null ? null : ReProjectLot::find($id);
        if ($lot === null) {
            return null;
        }

        $changed = $current === null || ! $current->exists || self::savedLotId($current) !== (int) $lot->id;
        if (! $changed && ! $selfTakes) {
            return null;
        }

        $taker = self::takerLabel((int) $lot->id, $current);
        if ($taker === null) {
            return null;
        }

        return strtr(self::TAKEN, [':number' => (string) $lot->lot_number, ':taker' => $taker]);
    }

    /**
     * 住宅事業の登録・編集画面の初めの値（分譲地・区画の一覧・選んでいる区画）。
     * 区画が無い・数字でない・無い区画なら空の値。選んでいる区画が一覧に無い（取られている）ときは lotId を null にする。
     *
     * @return array{projectId: ?int, lots: array<int, array<string, mixed>>, lotId: ?int}
     */
    public static function housingSelection(mixed $lotId, HsProperty|HsCustomOrder|null $current): array
    {
        $empty = ['projectId' => null, 'lots' => [], 'lotId' => null];

        $id = self::digits($lotId);
        $lot = $id === null ? null : ReProjectLot::find($id);
        if ($lot === null) {
            return $empty;
        }

        $project = ReProject::with('lots', 'costs')->find($lot->project_id);
        if ($project === null) {
            return $empty;
        }

        $lots = $project->housingLotOptions(self::excludedLotIds([$project->id], $current));
        $listed = in_array((int) $lot->id, array_map(fn (array $row) => (int) $row['id'], $lots), true);

        return [
            'projectId' => (int) $project->id,
            'lots' => $lots,
            'lotId' => $listed ? (int) $lot->id : null,
        ];
    }

    /**
     * 区画を取っているものを引く問い合わせ [契約, 建売, 契約以降の注文住宅]（$except 自身は除く）。
     *
     * @param  array<int, int>  $lotIds
     * @return array{0: Builder, 1: Builder, 2: Builder}
     */
    private static function takers(array $lotIds, ReContract|HsProperty|HsCustomOrder|null $except): array
    {
        $contracts = ReContract::query()->whereIn('lot_id', $lotIds);
        $properties = HsProperty::query()->whereIn('re_project_lot_id', $lotIds);
        $orders = HsCustomOrder::query()
            ->whereIn('re_project_lot_id', $lotIds)
            ->whereIn('status', self::contractedOrderStatuses());

        if ($except !== null && $except->exists) {
            match (true) {
                $except instanceof ReContract => $contracts->whereKeyNot($except->getKey()),
                $except instanceof HsProperty => $properties->whereKeyNot($except->getKey()),
                $except instanceof HsCustomOrder => $orders->whereKeyNot($except->getKey()),
            };
        }

        return [$contracts, $properties, $orders];
    }

    /** @return array<int, string> 契約以降の注文住宅のステータスの値 */
    private static function contractedOrderStatuses(): array
    {
        return array_values(array_map(
            fn (CustomOrderStatus $status) => $status->value,
            array_filter(CustomOrderStatus::cases(), fn (CustomOrderStatus $status) => $status->isContractedOrLater()),
        ));
    }

    /** 持ち主が保存済みで持っている分譲地の区画の id */
    private static function savedLotId(Model $owner): ?int
    {
        return self::digits($owner->getRawOriginal($owner instanceof ReContract ? 'lot_id' : 're_project_lot_id'));
    }

    /**
     * 保存の入力チェックの 'integer' の規則（あらゆる値に filter_var の FILTER_VALIDATE_INT を当てる）が整数として通す値を id に読む。
     * digits() と違い「+3」・前後の空白つき・JSON の本文が送る 3.0（float）や true も読む
     * （検証を通った値が、この確認をすり抜けないように。'exists' も DB が数として比べて通す）。
     * 配列・オブジェクトと、整数として読めない値（「3.0」の文字・3.5・空・数字でない文字・null）は null（integer の規則が断る）。
     */
    private static function idAsIntegerRuleReads(mixed $value): ?int
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false ? null : $id;
    }

    /** int と数字だけの文字を id に（「05」も 5。それ以外・空は null） */
    private static function digits(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }
}
