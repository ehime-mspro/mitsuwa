<?php

namespace App\Models;

use App\Enums\HousingLandSourceType;
use App\Enums\LotStatus;
use App\Enums\ProcurementStatus;
use App\Enums\RealEstatePropertyType;
use App\Enums\RealEstateTransactionType;
use App\Models\Concerns\HasScheduleSteps;
use App\Models\ReCostItem;
use App\Models\ReProcurementCost;
use App\Support\AreaConverter;
use App\Support\ConsumptionTax;
use App\Support\DeletionBlockers;
use App\Support\LandCostAllocation;
use App\Support\ProcurementLotClaims;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class ReProcurement extends Model
{
    use HasFactory;
    use HasScheduleSteps;

    protected $table = 're_procurements';

    protected $fillable = [
        'procurement_code',
        'property_type',
        'transaction_type',
        'status',
        'property_name',
        'postal_code',
        'address',
        'latitude',
        'longitude',
        'land_area_sqm',
        'building_area_sqm',
        'structure',
        'built_year_month',
        'zoning',
        'building_coverage',
        'floor_area_ratio',
        'supplier_id',
        'info_obtained_date',
        'assessment_price_land',
        'assessment_price_building',
        'purchase_price_land',
        'purchase_price_building',
        'target_selling_price_land',
        'target_selling_price_building',
        'tax_rate',
        'contract_date',
        'settlement_date',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'property_type'       => RealEstatePropertyType::class,
            'transaction_type'    => RealEstateTransactionType::class,
            'status'              => ProcurementStatus::class,
            'latitude'            => 'decimal:7',
            'longitude'           => 'decimal:7',
            'land_area_sqm'       => 'decimal:2',
            'building_area_sqm'   => 'decimal:2',
            'building_coverage'   => 'integer',
            'floor_area_ratio'    => 'integer',
            'assessment_price_land'         => 'integer',
            'assessment_price_building'     => 'integer',
            'purchase_price_land'           => 'integer',
            'purchase_price_building'       => 'integer',
            'target_selling_price_land'     => 'integer',
            'target_selling_price_building' => 'integer',
            'tax_rate'                      => 'decimal:2',
            'info_obtained_date'  => 'date',
            'contract_date'       => 'date',
            'settlement_date'     => 'date',
        ];
    }

    // ============================================================
    // リレーション
    // ============================================================

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(ReSupplier::class, 'supplier_id')->withTrashed();
    }

    public function costs(): HasMany
    {
        return $this->hasMany(ReProcurementCost::class, 'procurement_id');
    }

    /**
     * この仕入れ案件を対象にした販売契約。
     * 運用上 1 案件 = 1 契約だが、データ構造としては複数を許す。
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(ReContract::class, 'procurement_id');
    }

    /** 土地の区画（1 案件に何区画でも。号地番号の昇順） */
    public function lots(): HasMany
    {
        return $this->hasMany(ReProcurementLot::class, 'procurement_id')->orderBy('lot_number');
    }

    /**
     * この仕入れ案件を土地元にしている建売物件（id の順）。
     * 土地元の種別も見る（ProcurementLotClaims の取り手の数え方と同じ。種別を替えたのに番号が残った古い行を数えない）。
     */
    public function landSourceProperties(): HasMany
    {
        return $this->hasMany(HsProperty::class, 're_procurement_id')
            ->where('land_source_type', HousingLandSourceType::Procurement->value)
            ->orderBy('id');
    }

    /** この仕入れ案件を土地元にしている注文住宅（全部のステータス・id の順）。条件は landSourceProperties() と同じ */
    public function landSourceCustomOrders(): HasMany
    {
        return $this->hasMany(HsCustomOrder::class, 're_procurement_id')
            ->where('land_source_type', HousingLandSourceType::Procurement->value)
            ->orderBy('id');
    }

    /** 全区画の販売価格の合計（ReProject と同じ名前） */
    public function getLotSellingPriceTotal(): int
    {
        return (int) $this->lots->sum('selling_price');
    }

    /** 成約の区画の数（ReProject::getSoldLotCount() と同じ形） */
    public function getSoldLotCount(): int
    {
        return $this->lots->where('status', 'sold')->count();
    }

    /** 全区画に販売価格が入っているか（区画が無ければ false。ReProject と同じ名前） */
    public function allLotsHaveSellingPrice(): bool
    {
        if ($this->lots->isEmpty()) {
            return false;
        }

        return $this->lots->every(fn (ReProcurementLot $lot) => $lot->selling_price !== null && $lot->selling_price > 0);
    }

    /**
     * 区画を選んだ契約・建売・注文住宅の土地原価（設計書 §5.5）。もとの額は原価の合計（getEffectiveCostTotal()）。
     *
     * - 区画が 0〜1 つ: 区画を選んでいない（null）か、この案件の区画なら全額（区画が 1 つなら販売価格が空でも全額）
     * - 区画が 2 つ以上: この案件の区画なら販売価格の比率で按分（LandCostAllocation。分譲地と同じ式）。
     *   全区画に販売価格が無い・合計が 0 なら null。区画を選んでいない（null）なら null（どの区画の分か分からない）
     * - ほかの案件の区画は null
     */
    public function landCostForLot(?int $lotId): ?int
    {
        $lot = $lotId === null ? null : $this->lots->firstWhere('id', $lotId);
        if ($lotId !== null && $lot === null) {
            return null;
        }

        if ($this->lots->count() <= 1) {
            return $this->getEffectiveCostTotal();
        }

        if ($lot === null) {
            return null;
        }

        return LandCostAllocation::share(
            $this->getEffectiveCostTotal(),
            $lot->selling_price,
            $this->getLotSellingPriceTotal(),
            $this->allLotsHaveSellingPrice(),
        );
    }

    /**
     * 住宅事業の画面（建売・注文住宅）の土地の区画の選択肢。ReProject::housingLotOptions() と同じ形 ＋ label。
     * land_cost は HousingLandCost::forLink('procurement', null, 案件, 区画) と同じ値（原価の行が無ければ null）。
     *
     * @param  array<int, int>  $excludeLotIds  選択肢から外す区画（ほかに取られた区画。ProcurementLotClaims::takenLotIds()）
     * @return array<int, array{id: int, lot_number: int, label: string, area_sqm: float, selling_price: ?int, land_cost: ?int, status: string, status_label: string}>
     */
    public function housingLotOptions(array $excludeLotIds = []): array
    {
        $hasCosts = $this->costs()->exists();

        $results = [];
        foreach ($this->lots()->get() as $lot) {
            if (in_array((int) $lot->id, $excludeLotIds, true)) {
                continue;
            }

            $results[] = [
                'id'            => $lot->id,
                'lot_number'    => $lot->lot_number,
                'label'         => $lot->optionLabel(),
                'area_sqm'      => (float) $lot->area_sqm,
                'selling_price' => $lot->selling_price,
                'land_cost'     => $hasCosts ? $this->landCostForLot((int) $lot->id) : null,
                'status'        => $lot->status->value,
                'status_label'  => $lot->status->label(),
            ];
        }

        return $results;
    }

    /**
     * 区画の成約状況から仕入れ案件のステータスを集約する（設計書 §5.4。ReProject::syncStatusFromLots() と同じ決まり）。
     *
     * - 全区画が成約（区画 1 つ以上）→ 販売済（今が販売済・不成約なら触らない）
     * - 成約でない区画があるのに販売済 → 販売中
     * - 区画 0 の案件・上のどれにも当たらない案件は触らない（区画の無い土地は今どおり。every() が空で true を返す事故も防ぐ）
     *
     * 更新はクエリビルダで行う（モデルイベントを通さない＝建物欄の正規化・物件購入費の同期は動かない。updated_by は据え置き）。
     * 手元の status もそろえる。
     * ⚠ 区画のステータスが動く経路（区画の登録・更新・削除、ReProcurementLot::markSold() / markReleased()）から呼ぶ。
     */
    public function syncStatusFromLots(): void
    {
        $lots = ReProcurementLot::where('procurement_id', $this->id)->get(['status']);
        if ($lots->isEmpty()) {
            return;
        }

        $allSold = $lots->every(fn (ReProcurementLot $lot) => $lot->status === LotStatus::Sold);
        $current = $this->status;

        if ($allSold && ! in_array($current, [ProcurementStatus::Sold, ProcurementStatus::Lost], true)) {
            self::where('id', $this->id)->update(['status' => ProcurementStatus::Sold->value]);
            $this->status = ProcurementStatus::Sold;
        } elseif (! $allSold && $current === ProcurementStatus::Sold) {
            self::where('id', $this->id)->update(['status' => ProcurementStatus::Selling->value]);
            $this->status = ProcurementStatus::Selling;
        }
    }

    /**
     * 売れたことにするものの有無から、仕入れ案件のステータスを決める（設計書 2026-12-04-landless-procurement-claims §4）。
     *
     * - 区画のある案件: syncStatusFromLots()（今の決まり）
     * - 区画の無い案件: 売れたことにするもの（不動産の契約・契約のある建売・契約以降の注文住宅）があれば販売済、無ければ販売中。
     *   更新はクエリビルダ（モデルイベントを通さない）。戻る先は覚えない（決済完了 → 売れた → 戻したら販売中）
     *
     * @param  ReContract|HsProperty|HsCustomOrder|null  $leaving  これから離れるもの（DB にまだ残っているが数えない）。
     *                                                             契約の行が残る建売の削除・契約の削除のように、変更の前に呼ぶときだけ渡す
     */
    public static function settleFromTakers(int $procurementId, ReContract|HsProperty|HsCustomOrder|null $leaving = null): void
    {
        if (ReProcurementLot::where('procurement_id', $procurementId)->exists()) {
            self::find($procurementId)?->syncStatusFromLots();

            return;
        }

        $status = ProcurementLotClaims::hasSoldTaker($procurementId, $leaving) ? ProcurementStatus::Sold : ProcurementStatus::Selling;
        self::where('id', $procurementId)->update(['status' => $status->value]);
    }

    /**
     * 建売・注文住宅の土地元が「区画の無い仕入れ案件」のとき、その案件のステータスを決め直す。
     * 保存済みの土地元（getRawOriginal）で見る。種別が仕入れ案件でない・案件が無い・区画を選んでいるときは何もしない
     * （区画を選んでいるものは ReProcurementLot::markSold() / markReleased() が動かす）。
     *
     * @param  bool  $leaving  この建売・注文住宅がこれから売れたことにならなくなる（削除・契約の削除・契約より前へ戻す）。
     *                          自分を数えないで決める
     */
    public static function settleForHousing(HsProperty|HsCustomOrder $owner, bool $leaving): void
    {
        $procurementId = $owner->getRawOriginal('re_procurement_id');
        if ($owner->getRawOriginal('land_source_type') !== HousingLandSourceType::Procurement->value || ! $procurementId || $owner->getRawOriginal('re_procurement_lot_id')) {
            return;
        }

        self::settleFromTakers((int) $procurementId, $leaving ? $owner : null);
    }

    /** 区画のある土地の物件種別を土地以外へ変えようとしたときの断り（編集画面） */
    public const TYPE_LOCKED_BY_LOT = '区画が登録されているため、物件種別を変えられません。先に区画を削除してください。';

    /** 契約のある案件のステータスを「販売済」から変えようとしたときの断り（一覧の小窓と編集画面。Bug #139） */
    public const STATUS_LOCKED_BY_CONTRACT = 'この仕入れ案件には契約があるため、ステータスは「販売済」から変えられません。契約を削除すると「販売中」に戻ります。';

    /** 区画の無い案件が建売の契約・契約以降の注文住宅に使われているときに、「販売済」から変えようとしたときの断り（設計書 2026-12-04-landless-procurement-claims §5） */
    public const STATUS_LOCKED_BY_HOUSING = 'この仕入れ案件は建売・注文住宅の契約に使われているため、ステータスは「販売済」から変えられません。建売の契約を削除するか、注文住宅を「見積り」以前に戻すと「販売中」に戻ります。';

    /** 区画のある土地で、成約でない区画があるのに「販売済」へ変えようとしたときの断り（%d は成約でない区画の数。Bug #145） */
    public const STATUS_SOLD_NEEDS_ALL_LOTS = '区画のある土地は、すべての区画が成約になると自動で「販売済」になります（成約でない区画が %d 件あります）。';

    /** 区画のある土地で、全区画が成約なのに「販売済」以外へ変えようとしたときの断り（Bug #145） */
    public const STATUS_STAYS_SOLD_WHILE_ALL_LOTS_SOLD = 'すべての区画が成約のため、ステータスは「販売済」にしかできません。区画を成約から戻すと、自動で「販売中」に戻ります。';

    /**
     * 手でそのステータスへ変えるのを断る文（断らないなら null）。一覧の小窓と編集画面の入力チェックが使う。
     *
     * - 区画の無い案件（Bug #139）: 売れたことにするもの（不動産の契約・契約のある建売・契約以降の注文住宅）がある案件は
     *   「販売済」か今のステータスにしかできない。戻すと契約の登録画面にまた出て、同じ案件に 2 件目を付けられてしまうため。
     *   不動産の契約があれば STATUS_LOCKED_BY_CONTRACT、建売・注文住宅だけなら STATUS_LOCKED_BY_HOUSING。
     * - 区画のある土地（Bug #145）: 「販売済」かどうかは区画で決める（syncStatusFromLots() と同じ数え方）。
     *   全区画が成約なら「販売済」にしかできず、成約でない区画があれば「販売済」にはできない。
     *   Bug #139 の歯止めは使わない — 使うと、1 区画にだけ契約がある土地を手で販売済にしたとき販売中に戻せなかった。
     *   2 件目の契約は区画ごとの決まり（ProcurementLotClaims・re_contracts.procurement_lot_id の一意の索引）が防ぎ、
     *   全区画が成約のあいだは上の決まりが販売済に留める（紐付けの無い「成約」の区画が残っていても、ステータスを手で販売中に戻させない。
     *   #21 の形＝区画を選んでいない契約がある土地に区画を足すと紐付けの無い「成約」の区画ができた件は、
     *   区画を足すときにつなぐようにして塞いだ＝Bug #146・ProcurementLotLinks。残るのはほぼ同時の 2 つの区画の追加だけ）。
     *
     * ⚠ 今と同じなら通す — 区画や契約と食い違った古いデータでも、編集画面をそのまま保存できる
     *   （保存済みの値で断ると、ほかの欄だけ直したいときも保存できない。Bug #130 の形）。
     */
    public function statusRefusal(string $status): ?string
    {
        if ($status === $this->status?->value) {
            return null;
        }

        $lots = ReProcurementLot::where('procurement_id', $this->id)->get(['status']);
        if ($lots->isEmpty()) {
            if ($status === ProcurementStatus::Sold->value) {
                return null;
            }
            if ($this->contracts()->exists()) {
                return self::STATUS_LOCKED_BY_CONTRACT;
            }

            return ProcurementLotClaims::hasSoldTaker((int) $this->id) ? self::STATUS_LOCKED_BY_HOUSING : null;
        }

        $unsold = $lots->reject(fn (ReProcurementLot $lot) => $lot->status === LotStatus::Sold)->count();
        if ($unsold === 0) {
            return $status === ProcurementStatus::Sold->value ? null : self::STATUS_STAYS_SOLD_WHILE_ALL_LOTS_SOLD;
        }

        return $status === ProcurementStatus::Sold->value ? sprintf(self::STATUS_SOLD_NEEDS_ALL_LOTS, $unsold) : null;
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * 添付ファイル（ポリモーフィック）
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    // ============================================================
    // ヘルパー
    // ============================================================

    // ============================================================
    // 金額（土地 / 建物 / 消費税）
    //
    // 合計カラムは持たない。都度算出する（派生カラムの stale 化を作らないため）。
    // 消費税は建物価格にのみ掛かる（土地の譲渡は非課税）。
    // ============================================================

    /** 査定価格合計（税抜: 土地 + 建物） */
    public function getAssessmentPriceTotal(): ?int
    {
        return $this->sumExcl($this->assessment_price_land, $this->assessment_price_building);
    }

    /** 購入価格合計（税抜: 土地 + 建物） */
    public function getPurchasePriceTotal(): ?int
    {
        return $this->sumExcl($this->purchase_price_land, $this->purchase_price_building);
    }

    /** 想定販売価格合計（税抜: 土地 + 建物） */
    public function getTargetSellingPriceTotal(): ?int
    {
        return $this->sumExcl($this->target_selling_price_land, $this->target_selling_price_building);
    }

    /** 査定の建物消費税額（表示専用。原価にも粗利にも算入しない） */
    public function getAssessmentBuildingTax(): ?int
    {
        return ConsumptionTax::tax($this->assessment_price_building, $this->tax_rate);
    }

    /** 購入の建物消費税額（表示専用。仕入税額控除の対象なので粗利に影響しない） */
    public function getPurchaseBuildingTax(): ?int
    {
        return ConsumptionTax::tax($this->purchase_price_building, $this->tax_rate);
    }

    /** 想定販売の建物消費税額 */
    public function getTargetSellingBuildingTax(): ?int
    {
        return ConsumptionTax::tax($this->target_selling_price_building, $this->tax_rate);
    }

    public function getAssessmentPriceTotalWithTax(): ?int
    {
        return $this->addTax($this->getAssessmentPriceTotal(), $this->getAssessmentBuildingTax());
    }

    public function getPurchasePriceTotalWithTax(): ?int
    {
        return $this->addTax($this->getPurchasePriceTotal(), $this->getPurchaseBuildingTax());
    }

    public function getTargetSellingPriceTotalWithTax(): ?int
    {
        return $this->addTax($this->getTargetSellingPriceTotal(), $this->getTargetSellingBuildingTax());
    }

    /** 建物価格欄を持つ物件種別か（土地は建物なし） */
    public function hasBuilding(): bool
    {
        return ! $this->property_type->isLandOnly();
    }

    /**
     * 土地・建物の税抜合計。
     * **両方 null のときだけ null** を返す（画面の「—」表示を維持するため）。
     * 片方だけ入っていれば 0 とみなして合算する。
     */
    private function sumExcl(?int $land, ?int $building): ?int
    {
        if ($land === null && $building === null) {
            return null;
        }
        return (int) $land + (int) $building;
    }

    private function addTax(?int $total, ?int $tax): ?int
    {
        if ($total === null) {
            return null;
        }
        return $total + (int) $tax;
    }

    /**
     * 原価合計（採用額: 確定額優先、なければ見込み額）
     */
    public function getEffectiveCostTotal(): int
    {
        $total = 0;
        foreach ($this->costs as $cost) {
            $total += $cost->actual_amount ?? $cost->estimated_amount;
        }
        return $total;
    }

    /**
     * 見込み額合計
     */
    public function getEstimatedCostTotal(): int
    {
        return (int) $this->costs->sum('estimated_amount');
    }

    /**
     * 確定額合計
     */
    public function getActualCostTotal(): int
    {
        return (int) $this->costs->whereNotNull('actual_amount')->sum('actual_amount');
    }

    /**
     * 粗利見込み（想定販売価格の**税抜**合計 − 原価合計採用額）
     *
     * ⚠ 消費税は算入しない。査定・購入とも税抜合計が原価「物件購入費」に同期されるため、
     *    税抜同士の引き算になる（設計書 §2）。
     */
    public function getExpectedProfit(): ?int
    {
        $target = $this->getTargetSellingPriceTotal();
        if ($target === null) {
            return null;
        }
        $costTotal = $this->getEffectiveCostTotal();
        if ($costTotal === 0 && $this->costs->isEmpty()) {
            return null;
        }
        return $target - $costTotal;
    }

    /**
     * 土地面積を坪数に変換（㎡ × 0.3025 の切り捨て。AreaConverter の docblock 参照）
     */
    public function getLandAreaTsubo(): ?float
    {
        if ($this->land_area_sqm === null) {
            return null;
        }
        return AreaConverter::sqmToTsubo($this->land_area_sqm);
    }

    /**
     * 築年月を表示用にフォーマット（例: 1998年3月）
     */
    public function getBuiltYearMonthFormatted(): ?string
    {
        if (empty($this->built_year_month)) {
            return null;
        }
        $parts = explode('-', $this->built_year_month);
        if (count($parts) !== 2) {
            return $this->built_year_month;
        }
        return (int) $parts[0] . '年' . (int) $parts[1] . '月';
    }

    // ============================================================
    // ライフサイクルフック
    // ============================================================

    protected static function booted(): void
    {
        // 物件種別「土地」に変更されたとき、建物側の列を明示的に null へ正規化する。
        // ⚠ 画面は建物 input を :disabled にして送信しないが、Laravel の validated() は
        //    未送信キーを結果に含めないため、update() では**旧値が DB に残る**。
        //    合計メソッドは hasBuilding() を見ない単純加算なので、残った建物額が
        //    合計・粗利・原価同期・ダッシュボードに混ざる。
        static::saving(function (ReProcurement $procurement): void {
            if ($procurement->property_type !== null && $procurement->property_type->isLandOnly()) {
                $procurement->assessment_price_building     = null;
                $procurement->purchase_price_building       = null;
                $procurement->target_selling_price_building = null;
            }
        });

        static::saved(function (ReProcurement $procurement): void {
            // 査定価格・購入価格（土地・建物とも）が変更されたとき、または新規作成時のみ同期
            // ⚠ _building を書き忘れると、建物金額を変えても原価が同期されない（例外は出ない）
            if ($procurement->wasChanged([
                    'assessment_price_land', 'assessment_price_building',
                    'purchase_price_land',   'purchase_price_building',
                ])
                || $procurement->wasRecentlyCreated) {
                $procurement->syncPropertyPurchaseCost();
            }
        });
    }

    /**
     * 査定価格→見込み額、購入価格→確定額 を「物件購入費」原価行に自動反映
     * - 物件購入費 マスタが無ければ自動作成
     * - 既存の物件購入費 行があれば update、なければ create（重複は発生しない）
     * - 査定・購入の両方が空の場合は何もしない
     */
    public function syncPropertyPurchaseCost(): void
    {
        // 税抜の土地＋建物合計を原価に同期する（消費税は原価に算入しない）
        $assessment = $this->getAssessmentPriceTotal();
        $purchase   = $this->getPurchasePriceTotal();

        if ($assessment === null && $purchase === null) {
            return;
        }

        $costItem = ReCostItem::firstOrCreate(
            ['name' => '物件購入費'],
            ['sort_order' => 0, 'is_active' => true],
        );

        ReProcurementCost::updateOrCreate(
            [
                'procurement_id' => $this->id,
                'cost_item_id'   => $costItem->id,
            ],
            [
                'estimated_amount' => $assessment ?? 0,
                'actual_amount'    => $purchase,
            ],
        );
    }

    /**
     * 案件番号の自動採番: RE-PRC-NNN（3 桁にそろえる）。
     * 仕入れ案件のいちばん大きい番号と、分譲地に変えた案件に残した元の番号（re_projects.source_procurement_code）の
     * いちばん大きい番号の、大きい方 + 1（設計書 §5.5）。
     * ⚠ 分譲地の側を見ないと、いちばん新しい仕入れ案件を分譲地に変えて消したとき、次の仕入れ案件が同じ番号になり、
     *   分譲地に残した元の番号が別の案件を指してしまう。ふつうの削除で番号が空くのは今のまま。
     * ⚠ 採番は呼び出し側のトランザクションの中で行う（同時 INSERT の衝突を防ぐ）。
     */
    public static function nextProcurementCode(): string
    {
        $prefix = 'RE-PRC-';

        $lastProcurement = self::where('procurement_code', 'like', "{$prefix}%")
            ->orderByDesc('procurement_code')
            ->value('procurement_code');
        $lastConverted = ReProject::where('source_procurement_code', 'like', "{$prefix}%")
            ->orderByDesc('source_procurement_code')
            ->value('source_procurement_code');

        $seq = max(
            $lastProcurement ? (int) substr($lastProcurement, strlen($prefix)) : 0,
            $lastConverted ? (int) substr($lastConverted, strlen($prefix)) : 0,
        ) + 1;

        return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
    }

    /**
     * この仕入れ案件を参照していて、消えると壊れるデータ（契約・建売物件・注文住宅）。
     * 空配列なら削除可能。判定の実体は DeletionBlockers（画面とサーバで共有する）。
     */
    public function deletionBlockers(): array
    {
        return DeletionBlockers::forProcurementId($this->id);
    }

    // ============================================================
    // 工程表（設計書 §3.3）
    // ============================================================

    public function scheduleCode(): string
    {
        return $this->procurement_code;
    }

    public function scheduleName(): string
    {
        return $this->property_name;
    }

    public function scheduleRoutePrefix(): string
    {
        return 'realestate.procurements';
    }

    /** ⚠ 不動産は予定と実績を分けて持つ（設計書 §4.3）。住宅事業と対称に保つこと。 */
    public function scheduleTracksActuals(): bool
    {
        return true;
    }

    public function autoMilestones(): array
    {
        return array_values(array_filter([
            $this->contract_date   ? ['label' => '契約', 'date' => $this->contract_date] : null,
            $this->settlement_date ? ['label' => '決済', 'date' => $this->settlement_date] : null,
        ]));
    }
}
