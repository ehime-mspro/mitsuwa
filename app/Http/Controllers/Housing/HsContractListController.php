<?php

namespace App\Http\Controllers\Housing;

use App\Enums\CustomOrderStatus;
use App\Enums\HousingLandSourceType;
use App\Http\Controllers\Controller;
use App\Models\Buyer;
use App\Models\HsContract;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReProcurement;
use App\Models\ReProjectLot;
use App\Models\User;
use App\Support\HousingLandCost;
use App\Support\HousingProcurementLots;
use App\Support\IntegerRuleId;
use App\Support\JapanTime;
use App\Support\ProcurementLotClaims;
use App\Support\ProjectLotClaims;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * 住宅事業 契約管理（統合一覧 + 建売契約 + 注文住宅契約）
 *
 * Phase 2 時点: index / showBuilding は既存ロジックを移行
 * Phase 4 以降: showCustomOrder / editBuilding / editCustomOrder /
 *   updateBuilding / updateCustomOrder / selectBuildingProperty を本実装
 */
class HsContractListController extends Controller
{
    /**
     * 契約一覧（建売 + 注文住宅 統合）
     * GET /housing/contracts
     */
    public function index(Request $request)
    {
        // 年度計算（5月始まり）
        $currentFiscalYear = $this->getCurrentFiscalYear();
        $fiscalYear = $request->input('fiscal_year', (string) $currentFiscalYear);

        // 建売契約クエリ
        $tateuriQuery = HsContract::with(['property', 'createdBy']);

        // 注文住宅クエリ（契約以降のステータス + contract_date あり）
        $contractedStatuses = [
            CustomOrderStatus::Contracted->value,
            CustomOrderStatus::Construction->value,
            CustomOrderStatus::Completed->value,
            CustomOrderStatus::Delivered->value,
        ];
        $customQuery = HsCustomOrder::with('createdBy')
            ->whereIn('status', $contractedStatuses)
            ->whereNotNull('contract_date');

        // 年度フィルター
        if ($fiscalYear !== '' && $fiscalYear !== 'all') {
            $fy = (int) $fiscalYear;
            $start = "{$fy}-05-01";
            $end = ($fy + 1) . "-04-30";
            $tateuriQuery->whereBetween('contract_date', [$start, $end]);
            $customQuery->whereBetween('contract_date', [$start, $end]);
        }

        // 種別フィルター
        $contractType = $request->input('contract_type', '');

        // 担当者フィルター
        if ($request->filled('staff_user_id')) {
            $tateuriQuery->where('created_by', $request->staff_user_id);
            $customQuery->where('created_by', $request->staff_user_id);
        }

        // 建売データ取得（種別フィルターでcustomのみの場合はスキップ）
        $tateuriItems = collect();
        if ($contractType !== 'custom') {
            $tateuriItems = $tateuriQuery->get()->map(function ($c) {
                return $this->mapTateuriToDto($c);
            });
        }

        // 注文住宅データ取得（種別フィルターでtateuriのみの場合はスキップ）
        $customItems = collect();
        if ($contractType !== 'tateuri') {
            $customItems = $customQuery->get()->map(function ($c) {
                return $this->mapCustomOrderToDto($c);
            });
        }

        // 統合・ソート
        // ⚠ 建売0件のとき $tateuriItems は空マップの EloquentCollection のままで、
        //   配列 DTO を merge すると EloquentCollection::merge() が getKey() を呼び 500 になる
        //   （建売0件＋注文住宅ありの契約一覧で発生する既存バグ）。base collection に正規化してから統合する。
        $allItems = $tateuriItems->toBase()->merge($customItems)->sortByDesc('contract_date')->values();

        // 集計（全体）
        $tateuriCount = $tateuriItems->count();
        $customCount = $customItems->count();
        $totalCount = $allItems->count();
        $sellingTotal = (int) $allItems->sum('selling_total');
        $costTotal = (int) $allItems->sum('cost_total');
        $profitTotal = (int) $allItems->sum('profit');
        $profitRate = $sellingTotal > 0 ? round(($profitTotal / $sellingTotal) * 100, 1) : 0;

        // 集計（土地・建物別 — Phase 3 のサマリーカード5分割向け）
        $landProfitTotal = (int) $allItems->sum('land_profit');
        $buildingProfitTotal = (int) $allItems->sum('building_profit');
        $landSellingTotal = (int) $allItems->sum('land_selling');
        $buildingSellingTotal = (int) $allItems->sum('building_selling');
        $landProfitRate = $landSellingTotal > 0
            ? round(($landProfitTotal / $landSellingTotal) * 100, 1)
            : 0;
        $buildingProfitRate = $buildingSellingTotal > 0
            ? round(($buildingProfitTotal / $buildingSellingTotal) * 100, 1)
            : 0;

        // 手動ページネーション
        $perPage = 20;
        // ページ番号は最後のページまで（Bug #100。手で打った ?page=abc・大きな番号で 500・行の無いページは件数と食い違う）
        $currentPage = min(LengthAwarePaginator::resolveCurrentPage(), max(1, (int) ceil($allItems->count() / $perPage)));
        $pagedItems = $allItems->slice(($currentPage - 1) * $perPage, $perPage)->values();
        $contracts = new LengthAwarePaginator(
            $pagedItems,
            $allItems->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        // 年度リスト
        $fiscalYears = $this->getFiscalYearList();

        // 担当者リスト
        $staffUsers = User::assignable()->orderBy('name')->get();

        // 担当者苗字重複チェック用
        $lastNameCounts = [];
        foreach ($staffUsers as $u) {
            $lastName = mb_substr($u->name, 0, mb_strpos($u->name, ' ') ?: mb_strlen($u->name));
            $lastNameCounts[$lastName] = ($lastNameCounts[$lastName] ?? 0) + 1;
        }

        return view('housing.contracts.index', compact(
            'contracts', 'currentFiscalYear', 'fiscalYear', 'fiscalYears',
            'totalCount', 'sellingTotal', 'costTotal', 'profitTotal', 'profitRate',
            'landProfitTotal', 'buildingProfitTotal',
            'landSellingTotal', 'buildingSellingTotal',
            'landProfitRate', 'buildingProfitRate',
            'tateuriCount', 'customCount',
            'staffUsers', 'lastNameCounts'
        ));
    }

    /**
     * 建売契約詳細
     * GET /housing/contracts/building/{hsContract}
     */
    public function showBuilding(HsContract $hsContract)
    {
        $hsContract->load([
            'property.projectLot.project',
            'property.procurement',
            'createdBy',
            'updatedBy',
        ]);

        $contract = $hsContract;
        $property = $contract->property;

        return view('housing.contracts.show-building', compact('contract', 'property'));
    }

    /**
     * 注文住宅契約詳細
     * GET /housing/contracts/custom-order/{hsCustomOrder}
     */
    public function showCustomOrder(HsCustomOrder $hsCustomOrder)
    {
        $hsCustomOrder->load([
            'projectLot.project',
            'procurement',
            'procurementLot',
            'createdBy',
            'updatedBy',
        ]);

        return view('housing.contracts.show-custom-order', compact('hsCustomOrder'));
    }

    /**
     * 建売契約編集フォーム
     * GET /housing/contracts/building/{hsContract}/edit
     *
     * 契約情報（HsContract）と物件側の原価項目（HsProperty.land_cost / building_cost / is_land_cost_manual）
     * を同一フォームで編集する。
     */
    public function editBuilding(HsContract $hsContract)
    {
        $property = $hsContract->property;
        if (!$property) {
            abort(404, '建売物件が見つかりません');
        }

        $hsContract->load(['createdBy']);
        $property->load(['projectLot.project', 'procurement', 'procurementLot']);

        // 担当者リスト
        $staffUsers = User::assignableWith($hsContract->created_by);

        // 買主の選択肢（住宅事業の買主＋今の買主〈削除済み・住宅事業にいなくても〉。保存の入力チェックも同じ集合）
        $buyers = Buyer::selectableForHousing($hsContract->customer_id);

        // 手動 OFF の表示に使う「今の紐付け先から計算した土地原価」（判断待ち ⑤。土地の区画を選んだ建売は区画の按分）
        $computedLandCost = HousingLandCost::forLink($property->land_source_type?->value, $property->re_project_lot_id, $property->re_procurement_id, $property->re_procurement_lot_id);

        return view('housing.contracts.edit-building', compact(
            'hsContract', 'property', 'staffUsers', 'buyers', 'computedLandCost'
        ));
    }

    /**
     * 建売契約更新
     * PUT /housing/contracts/building/{hsContract}
     *
     * HsContract（売価・契約日・顧客等）と HsProperty（土地原価・建築費）を
     * DB::transaction で同時更新する。
     */
    public function updateBuilding(Request $request, HsContract $hsContract)
    {
        $property = $hsContract->property;
        if (!$property) {
            abort(404, '建売物件が見つかりません');
        }

        $validated = $request->validate([
            'customer_name'          => 'required|string|max:100',
            // 画面の選択肢（住宅事業の買主＋今の買主）だけを受け付ける（手で番号を書き換えた送信で、ほかの部署・削除済みの買主を
            // 紐付けさせない。判断待ち D・案 A。docs/RULES.md Bug #149）
            'customer_id'            => ['required', 'integer', Rule::in(Buyer::selectableForHousing($hsContract->customer_id)->pluck('id')->all())],
            'created_by'             => 'nullable|integer|exists:users,id',
            'contract_date'          => 'required|date',
            'notes'                  => 'nullable|string|max:5000',
            // 金額の列は符号付き INT・消費税率は DECIMAL(4,2)（本番の MySQL は範囲外で 500。H4 / Bug #73）
            'selling_price_land'     => 'required|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'selling_price_building' => 'required|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'tax_rate'               => 'required|numeric|min:0|max:99.99',
            'is_land_cost_manual'    => 'sometimes|boolean',
            // 「今の計算値にする」（保存しない欄。手動 OFF のときだけ読む）
            'refresh_land_cost'      => 'nullable|boolean',
            'land_cost'              => [
                Rule::requiredIf(fn() => $request->boolean('is_land_cost_manual')),
                'nullable', 'integer', 'min:0', 'max:' . self::MAX_INT_COLUMN,
            ],
            'building_cost'          => 'required|integer|min:0|max:' . self::MAX_INT_COLUMN,
        ]);

        DB::transaction(function () use ($validated, $request, $hsContract, $property) {
            // 契約レコードを更新（売価・顧客・契約日・備考・担当者）
            // フェーズ2: 買主マスタを必須化し customer_name を買主名で上書き（整合性確保）
            $buyer = Buyer::withTrashed()->findOrFail($validated['customer_id']);
            $contractData = [
                'customer_name'          => $buyer->full_name,
                'customer_id'            => $buyer->id,
                'contract_date'          => $validated['contract_date'],
                'selling_price_land'     => $validated['selling_price_land'],
                'selling_price_building' => $validated['selling_price_building'],
                'tax_rate'               => $validated['tax_rate'],
                'notes'                  => $validated['notes'] ?? null,
                'updated_by'             => auth()->id(),
            ];
            // 担当者（created_by）は明示指定された場合のみ上書き
            if (!empty($validated['created_by'])) {
                $contractData['created_by'] = $validated['created_by'];
            }
            $hsContract->update($contractData);

            // 物件側の原価項目を更新
            $isManual = $request->boolean('is_land_cost_manual');
            $propertyData = [
                'building_cost'       => $validated['building_cost'],
                'is_land_cost_manual' => $isManual,
                'updated_by'          => auth()->id(),
            ];
            // 手動 ON は送られた値。OFF はサーバーが決める（手入力をやめた・「今の計算値にする」なら紐付け先から計算し、
            // それ以外は保存済みのまま。判断待ち ⑤。App\Support\HousingLandCost::whenAutomatic()）。
            // ⚠ 紐付けは保存済みのまま渡す（土地の区画も。渡さないと区画のある建売が「紐付けが変わった」と見え、計算し直す）
            $propertyData['land_cost'] = $isManual
                ? ($validated['land_cost'] ?? null)
                : HousingLandCost::whenAutomatic($property, [
                    'land_source_type'      => $property->land_source_type?->value,
                    're_project_lot_id'     => $property->re_project_lot_id,
                    're_procurement_id'     => $property->re_procurement_id,
                    're_procurement_lot_id' => $property->re_procurement_lot_id,
                ], $request->boolean('refresh_land_cost'));
            $property->update($propertyData);
        });

        return redirect()
            ->route('housing.contracts.show-building', $hsContract)
            ->with('success', '契約を更新しました。');
    }

    /**
     * 注文住宅契約編集フォーム
     * GET /housing/contracts/custom-order/{hsCustomOrder}/edit
     *
     * 土地種別（仕入れ/分譲地/顧客所有地）に応じて入力項目を切り替える。
     */
    public function editCustomOrder(HsCustomOrder $hsCustomOrder)
    {
        $hsCustomOrder->load(['projectLot.project', 'procurement', 'procurementLot', 'createdBy']);

        // 担当者リスト
        $staffUsers = User::assignableWith($hsCustomOrder->created_by);

        // 買主の選択肢（住宅事業の買主＋今の買主〈削除済み・住宅事業にいなくても〉。保存の入力チェックも同じ集合）
        $buyers = Buyer::selectableForHousing($hsCustomOrder->customer_id);

        // 仕入れ案件 / 分譲地区画リスト（プルダウン選択用）。仕入れ案件は、全区画がほかに取られた土地を出さない（今の仕入れ案件は残す。Ruling 8）
        $procurements = HousingProcurementLots::offered(ReProcurement::orderBy('procurement_code')->get(), $hsCustomOrder);
        // 分譲地の区画は、ほかに取られた区画を出さない（今の区画は残す。1 区画 1 件）
        $allProjectLots = ReProjectLot::with('project')->orderBy('id')->get();
        $excluded = ProjectLotClaims::excludedLotIds($allProjectLots->pluck('project_id')->unique()->values()->all(), $hsCustomOrder);
        $projectLots = $allProjectLots->reject(fn (ReProjectLot $lot) => in_array((int) $lot->id, $excluded, true))->values();
        // 選んでいる区画（入力エラーで戻ったら選んでいた区画）。一覧に無い区画は選ばない
        $selectedLot = old('re_project_lot_id', $hsCustomOrder->re_project_lot_id);
        $selectedLot = is_scalar($selectedLot) ? (string) $selectedLot : '';
        $projectLotId = $projectLots->contains(fn (ReProjectLot $lot) => (string) $lot->id === $selectedLot) ? $selectedLot : '';

        // 土地の区画の選択の初めの値（入力エラーで戻ったら選んでいた区画。一覧に無い区画は選ばない。決めたこと 4・8・Ruling 11）
        // 選んでいた仕入れ案件が選択肢に無ければ（取られて外れた）選ばない
        $procurementLotSelection = HousingProcurementLots::initialSelection(
            HousingProcurementLots::listedId(old('re_procurement_id', $hsCustomOrder->re_procurement_id), $procurements->pluck('id')->all()),
            old('re_procurement_lot_id', $hsCustomOrder->re_procurement_lot_id), $hsCustomOrder);

        // 手動 OFF の表示に使う「保存済みの紐付け先から計算した土地原価」（判断待ち ⑤。紐付け先を変えたら画面は金額を出さない）
        $computedLandCost = HousingLandCost::forLink($hsCustomOrder->land_source_type?->value, $hsCustomOrder->re_project_lot_id,
            $hsCustomOrder->re_procurement_id, $hsCustomOrder->re_procurement_lot_id);

        // 区画を選んでいない注文住宅の土地で、区画がどれもほかに取られているときの理由（区画の欄が隠れる代わりに出す。
        // 注文住宅の編集画面と同じ判定）。土地が読み取り専用（契約以降）の画面には区画の欄も選択欄も無いので出さない。
        // ⚠ procurement は上で読み込んだリレーション（列を絞っていない）。列を絞ったモデルを渡さない（Bug #58 の形）
        $lotlessNote = ! $hsCustomOrder->isLandLockedByContract() && $hsCustomOrder->procurement !== null
            ? HousingProcurementLots::lotlessNote($hsCustomOrder->procurement, $hsCustomOrder)
            : null;

        return view('housing.contracts.edit-custom-order', compact(
            'hsCustomOrder', 'staffUsers', 'buyers', 'procurements', 'projectLots', 'projectLotId', 'procurementLotSelection', 'computedLandCost', 'lotlessNote'
        ));
    }

    /**
     * 注文住宅契約更新
     * PUT /housing/contracts/custom-order/{hsCustomOrder}
     *
     * HsCustomOrder 単一テーブル更新。土地種別により土地関連カラムをクリアする。
     */
    public function updateCustomOrder(Request $request, HsCustomOrder $hsCustomOrder)
    {
        // 契約済み（保存済みのステータスが「契約」以降）の土地の紐付けは変えさせない（判断待ち ④・案 B。この画面は区画の販売済を
        // まったく動かさないので、変えると前の区画が販売済のまま・新しい区画が販売中のまま残る）。画面は読み取り専用で出す。
        // ⚠ 固定のときは種別を必須にしない — 種別が空の契約済みの注文住宅も、画面のまま保存できるように（固定の判定が「今と同じ」を見る）。
        // ⚠ after のフックで見る（ほかの誤りと一度に出す。Bug #112）。
        $landLocked = $hsCustomOrder->isLandLockedByContract();
        // 区画を足してつないだ前に開いた画面から区画が空で届いたら、紐づいた区画を残す（B3。固定のときだけ）
        if ($landLocked && ($kept = $hsCustomOrder->lotKeptFor($request->all())) !== null) {
            $request->merge(['re_procurement_lot_id' => $kept]);
        }
        // 土地の区画（設計書 §5.3）。土地元が仕入れ案件のときだけ見る。⚠ 入力チェックの前に読むので、整数として読める値のときだけ使う（入力チェックの 'integer' と同じ読み方。Bug #121・#154）
        $isProcurement = $request->input('land_source_type') === HousingLandSourceType::Procurement->value;
        $chosen = $request->input('re_procurement_id');
        $chosenId = IntegerRuleId::read($chosen) ?? 0;
        $lotRequired = $isProcurement && ProcurementLotClaims::requiresLot($chosen, $hsCustomOrder);
        $validated = Validator::make($request->all(), [
            'customer_name'           => 'required|string|max:100',
            // 画面の選択肢（住宅事業の買主＋今の買主）だけを受け付ける（注文住宅の編集画面と同じ。手で書き換えた番号でほかの部署・
            // 削除済みの買主を紐付けさせない。判断待ち ⑥ の最後の点検 I-1・Bug #144）
            'customer_id'             => ['required', 'integer', Rule::in(Buyer::selectableForHousing($hsCustomOrder->customer_id)->pluck('id')->all())],
            'created_by'              => 'nullable|integer|exists:users,id',
            'contract_date'           => 'required|date',
            'notes'                   => 'nullable|string|max:5000',
            'land_source_type'        => ['nullable', Rule::requiredIf(! $landLocked), Rule::in([
                HousingLandSourceType::ProjectLot->value,
                HousingLandSourceType::Procurement->value,
                HousingLandSourceType::CustomerLand->value,
            ])],
            // 土地の種別を選んだのに紐付け先が空の保存は断る（D1）
            're_project_lot_id'       => 'nullable|required_if:land_source_type,project_lot|integer|exists:re_project_lots,id',
            're_procurement_id'       => 'nullable|required_if:land_source_type,procurement|integer|exists:re_procurements,id',
            // 区画は選んだ仕入れ案件の区画だけ（区画のある土地では必須。区画の無い保存済みの注文住宅は同じ仕入れ案件のままなら要らない）
            're_procurement_lot_id'   => $isProcurement
                ? ['nullable', 'integer', Rule::requiredIf($lotRequired), Rule::exists('re_procurement_lots', 'id')->where('procurement_id', $chosenId)]
                : 'exclude',
            // 金額の列は符号付き INT・消費税率は DECIMAL(4,2)（本番の MySQL は範囲外で 500。H4 / Bug #73）
            'land_selling_price'      => 'nullable|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'building_contract_price' => 'required|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'tax_rate'                => 'required|numeric|min:0|max:99.99',
            'is_land_cost_manual'     => 'sometimes|boolean',
            // 「今の計算値にする」（保存しない欄。自社の土地で手動 OFF のときだけ読む）
            'refresh_land_cost'       => 'nullable|boolean',
            // 顧客所有地以外 かつ 手動入力ON の場合のみ土地原価必須
            'land_cost'               => [
                Rule::requiredIf(fn() =>
                    $request->input('land_source_type') !== HousingLandSourceType::CustomerLand->value
                    && $request->boolean('is_land_cost_manual')
                ),
                'nullable', 'integer', 'min:0', 'max:' . self::MAX_INT_COLUMN,
            ],
            'building_cost'           => 'required|integer|min:0|max:' . self::MAX_INT_COLUMN,
        ], [
            're_project_lot_id.required_if' => '土地種別が分譲地のときは、分譲地区画を選んでください。',
            're_procurement_id.required_if' => '土地種別が仕入れ土地のときは、仕入れ案件を選んでください。',
            're_procurement_lot_id.required' => '区画を選んでください。',
        ])->after(function ($validator) use ($hsCustomOrder, $request, $isProcurement) {
            if ($hsCustomOrder->refusesLandChange($request->all())) {
                $validator->errors()->add('land_source_type', HsCustomOrder::LAND_LOCKED_BY_CONTRACT);
            }

            // 分譲地の区画も 1 区画 1 件。この画面はステータスを変えないので、今の区画のままの保存は断らない（Bug #130）。
            // ⚠ 土地の確かめの早い return より前に置く
            if ($request->input('land_source_type') === HousingLandSourceType::ProjectLot->value
                && ! $validator->errors()->has('re_project_lot_id')
                && ! $validator->errors()->has('land_source_type')) {
                $projectRefusal = ProjectLotClaims::refusal($request->input('re_project_lot_id'), $hsCustomOrder, false);
                if ($projectRefusal !== null) {
                    $validator->errors()->add('re_project_lot_id', $projectRefusal);
                }
            }

            // 区画を取れるのは 1 件だけ（設計書 §5.3）。この画面はステータスを変えないので、この保存で区画を取ることは無い
            // （保存済みが「契約」以降なら今の区画はもう持っていて、土地は読み取り専用。そのまま保存するだけなら断らない。Bug #130）。
            // 見積り以前の注文住宅が、ほかに取られた区画を新しく選ぶ・変えるときだけ断る（決めたこと 4）
            if (! $isProcurement
                || $validator->errors()->has('re_procurement_lot_id')
                || $validator->errors()->has('re_procurement_id')) {
                return;
            }
            $refusal = ProcurementLotClaims::refusal($request->input('re_procurement_lot_id'), $hsCustomOrder, false);
            if ($refusal !== null) {
                $validator->errors()->add('re_procurement_lot_id', $refusal);
            }

            // 区画の無い仕入れ案件は、ほかの契約・建売・契約以降の注文住宅に使われていれば断る（別の案件へ替えるときだけ。
            // この画面はステータスを変えないので、今の案件のままの保存は断らない。設計書 2026-12-04-landless-procurement-claims §3）
            if (! $validator->errors()->has('land_source_type')) {
                $procurementRefusal = ProcurementLotClaims::procurementRefusal($request->input('re_procurement_id'), $hsCustomOrder, false);
                if ($procurementRefusal !== null) {
                    $validator->errors()->add('re_procurement_id', $procurementRefusal);
                }
            }
        })->validate();

        DB::transaction(function () use ($validated, $request, $hsCustomOrder) {
            $isManual = $request->boolean('is_land_cost_manual');
            // ⚠ 固定のときは種別が空（欄が無い送信も、保存済みが空なら固定の判定を通る）でありうる（Bug #92 の形）
            $sourceType = $validated['land_source_type'] ?? null;

            // フェーズ2: 買主マスタを必須化し customer_name を買主名で上書き
            $buyer = Buyer::withTrashed()->findOrFail($validated['customer_id']);
            $data = [
                'customer_name'           => $buyer->full_name,
                'customer_id'             => $buyer->id,
                'contract_date'           => $validated['contract_date'],
                'notes'                   => $validated['notes'] ?? null,
                'land_source_type'        => $sourceType,
                'building_contract_price' => $validated['building_contract_price'],
                'tax_rate'                => $validated['tax_rate'],
                'building_cost'           => $validated['building_cost'],
                'is_land_cost_manual'     => $isManual,
                'updated_by'              => auth()->id(),
            ];
            if (!empty($validated['created_by'])) {
                $data['created_by'] = $validated['created_by'];
            }

            // 土地種別に応じて関連カラムを整理
            if ($sourceType === HousingLandSourceType::CustomerLand->value) {
                // 顧客所有地: 土地関連カラムをすべてクリア
                $data['re_project_lot_id']   = null;
                $data['re_procurement_id']   = null;
                $data['re_procurement_lot_id'] = null;
                $data['land_selling_price']  = null;
                $data['land_cost']           = null;
                $data['is_land_cost_manual'] = false;
            } else {
                // 自社土地（分譲地区画 or 仕入れ案件）
                if ($sourceType === HousingLandSourceType::ProjectLot->value) {
                    $data['re_project_lot_id'] = isset($validated['re_project_lot_id']) ? (int) filter_var($validated['re_project_lot_id'], FILTER_VALIDATE_INT) : null;
                    $data['re_procurement_id'] = null;
                    $data['re_procurement_lot_id'] = null;
                } elseif ($sourceType === HousingLandSourceType::Procurement->value) {
                    $data['re_procurement_id'] = $validated['re_procurement_id'] ?? null;
                    $data['re_project_lot_id'] = null;
                    // 区画の無い土地では区画の欄が送られない。そのときも前の区画を残さない（Bug #38）
                    $data['re_procurement_lot_id'] = isset($validated['re_procurement_lot_id']) ? (int) $validated['re_procurement_lot_id'] : null;
                } else {
                    // 種別が空（契約済みで固定の注文住宅だけが通る）: 紐付けを書かない（CustomOrderController::setLandSourceForeignKeys と同じ）。
                    // ⚠ 仕入れ案件の枝へ落とすと、手で組んだ送信の re_procurement_id が種別の無いまま書かれる
                    $data['re_project_lot_id'] = null;
                    $data['re_procurement_id'] = null;
                    $data['re_procurement_lot_id'] = null;
                }
                $data['land_selling_price'] = $validated['land_selling_price'] ?? null;
                // 手動 ON は送られた値。OFF はサーバーが決める（手入力をやめた・紐付け先を変えた・「今の計算値にする」なら
                // 紐付け先から計算し、それ以外は保存済みのまま。判断待ち ⑤。App\Support\HousingLandCost::whenAutomatic()）
                $data['land_cost'] = $isManual
                    ? ($validated['land_cost'] ?? null)
                    : HousingLandCost::whenAutomatic($hsCustomOrder, [
                        'land_source_type'      => $sourceType,
                        're_project_lot_id'     => $data['re_project_lot_id'],
                        're_procurement_id'     => $data['re_procurement_id'],
                        're_procurement_lot_id' => $data['re_procurement_lot_id'],
                    ], $request->boolean('refresh_land_cost'));
            }

            $hsCustomOrder->update($data);
        });

        return redirect()
            ->route('housing.contracts.show-custom-order', $hsCustomOrder)
            ->with('success', '契約を更新しました。');
    }

    /**
     * 建売物件選択画面（建売契約新規登録の第一段階）
     * GET /housing/contracts/create/building/select-property
     *
     * 未契約の建売物件一覧から、契約を登録する物件を選択させる。
     * 選択された物件は housing.contracts.create へサブリソースとして渡される。
     */
    public function selectBuildingProperty(Request $request)
    {
        // 未契約物件のみ取得（紐づけ先の参考販売価格を計算するため projectLot / procurement を eager load）
        $query = HsProperty::whereDoesntHave('contract')
            ->with(['projectLot', 'procurement', 'procurementLot']);

        // 物件名の LIKE 検索（部分一致）
        $keyword = trim((string) $request->input('keyword', ''));
        if ($keyword !== '') {
            $query->where('property_name', 'LIKE', '%' . $keyword . '%');
        }

        $properties = $query->orderBy('property_code')->paginate(20)->withQueryString();

        return view('housing.contracts.select-building-property', [
            'properties' => $properties,
            'keyword'    => $keyword,
        ]);
    }

    // ================================================================
    // プライベートメソッド
    // ================================================================

    /**
     * 建売契約を統一DTOに変換
     *
     * @return array<string, mixed>
     */
    private function mapTateuriToDto(HsContract $c): array
    {
        $property = $c->property;
        $sellingTotal = $c->getSellingPriceTotal();
        $costTotal = $property ? ($property->getTotalCost() ?? 0) : 0;
        $profit = $sellingTotal - $costTotal;
        $profitRate = $sellingTotal > 0 ? round(($profit / $sellingTotal) * 100, 1) : null;

        // 土地・建物別の売価
        // HsContract のカラムは selling_price_land / selling_price_building
        // land_selling は null 許容化（建売は常に自社土地なので実値。設計書 §4.2）
        $landSelling = $c->selling_price_land;
        $buildingSelling = (int) ($c->selling_price_building ?? 0);

        // 土地・建物別の粗利
        $landProfit = $c->getLandProfit();
        $buildingProfit = $c->getBuildingProfit();
        $landProfitRate = $c->getLandProfitRate();
        $buildingProfitRate = $c->getBuildingProfitRate();
        $totalProfitRate = $c->getTotalProfitRate();

        return [
            'id'                  => $c->id,
            'type'                => 'tateuri',
            'type_label'          => '建売',
            'property_name'       => $property ? $property->property_name : '—',
            'customer_name'       => $c->customer_name ?? '—',
            'contract_date'       => $c->contract_date,
            'selling_total'       => $sellingTotal,
            'land_selling'        => $landSelling,
            'building_selling'    => $buildingSelling,
            // 建売一覧様式（3 ゾーン）用の内訳（設計書 §4.1）。建売は必ず自社土地
            'is_company_land'     => true,
            'building_tax'        => $c->getBuildingTax(),
            'building_cost'       => $property?->building_cost,
            'land_cost'           => $property?->land_cost,
            'cost_total'          => $costTotal,
            'profit'              => $profit,
            'profit_rate'         => $profitRate,
            // ⚠ null を通す（顧客所有地/原価未入力→セル「—」。§3.3）。サマリー sum() は null を 0 とみなすので集計不変
            'land_profit'         => $landProfit,
            'building_profit'     => $buildingProfit,
            'land_profit_rate'    => $landProfitRate,
            'building_profit_rate'=> $buildingProfitRate,
            'total_profit_rate'   => $totalProfitRate,
            'status_label'        => '契約済',
            'status_color'        => '#047857', // emerald-700 (建売は契約成立後のみ一覧に現れる想定)
            'staff_name'          => $this->getStaffLastName($c->createdBy),
            'detail_url'          => route('housing.contracts.show-building', $c),
            'edit_url'            => route('housing.contracts.edit-building', $c),
            'original_url'        => $property ? route('housing.properties.show', $property) : null,
            'source_model'        => $c,
        ];
    }

    /**
     * 注文住宅を統一DTOに変換
     *
     * @return array<string, mixed>
     */
    private function mapCustomOrderToDto(HsCustomOrder $c): array
    {
        $sellingTotal = $c->getTotalSellingPrice() ?? 0;
        $costTotal = $c->getTotalCost() ?? 0;
        $profit = $c->getTotalProfit() ?? 0;
        $profitRate = $c->getTotalProfitRate();

        // 土地・建物別の売価
        // HsCustomOrder のカラムは land_selling_price / building_contract_price
        // 顧客所有地(customer_land)は土地売価を null にして土地セルを「—」表示にする（設計書 §4.2）
        $isCompanyLand = $c->isCompanyLand();
        $landSelling = $isCompanyLand ? $c->land_selling_price : null;
        $buildingSelling = (int) ($c->building_contract_price ?? 0);

        // 土地・建物別の粗利
        $landProfit = $c->getLandProfit();         // 自社土地時のみ値あり
        $buildingProfit = $c->getBuildingProfit();
        $landProfitRate = $c->getLandProfitRate();
        $buildingProfitRate = $c->getBuildingProfitRate();

        // ステータスラベル・バッジ色（status は CustomOrderStatus にキャスト済みのため直接利用）
        $statusEnum = $c->status;
        $statusLabel = $statusEnum ? $statusEnum->label() : '—';
        $statusColor = $statusEnum ? $statusEnum->badgeStyle() : '';

        return [
            'id'                  => $c->id,
            'type'                => 'custom',
            'type_label'          => '注文住宅',
            'property_name'       => $c->order_name ?? '—',
            'customer_name'       => $c->customer_name ?? '—',
            'contract_date'       => $c->contract_date,
            'selling_total'       => $sellingTotal,
            'land_selling'        => $landSelling,
            'building_selling'    => $buildingSelling,
            // 建売一覧様式（3 ゾーン）用の内訳（設計書 §4.1）
            'is_company_land'     => $isCompanyLand,
            'building_tax'        => $c->getBuildingTax(),
            'building_cost'       => $c->building_cost,
            'land_cost'           => $isCompanyLand ? $c->land_cost : null,
            'cost_total'          => $costTotal,
            'profit'              => $profit,
            'profit_rate'         => $profitRate,
            // ⚠ null を通す（顧客所有地/原価未入力→セル「—」。§3.3）。サマリー sum() は null を 0 とみなすので集計不変
            'land_profit'         => $landProfit,
            'building_profit'     => $buildingProfit,
            'land_profit_rate'    => $landProfitRate,
            'building_profit_rate'=> $buildingProfitRate,
            'total_profit_rate'   => $profitRate, // 合計粗利率は getTotalProfitRate と同値
            'status_label'        => $statusLabel,
            'status_color'        => $statusColor,
            'staff_name'          => $this->getStaffLastName($c->createdBy),
            'detail_url'          => route('housing.contracts.show-custom-order', $c),
            'edit_url'            => route('housing.contracts.edit-custom-order', $c),
            'original_url'        => route('housing.custom-orders.show', $c),
            'source_model'        => $c,
        ];
    }

    /**
     * ユーザーの苗字を取得
     */
    private function getStaffLastName(?User $user): string
    {
        if (!$user) {
            return '—';
        }
        $parts = explode(' ', $user->name);
        return $parts[0] ?? $user->name;
    }

    /**
     * 現在の決算年度を取得（5月始まり）
     */
    private function getCurrentFiscalYear(): int
    {
        $today = JapanTime::today();
        return $today->month >= 5 ? $today->year : $today->year - 1;
    }

    /**
     * 年度リストを取得
     *
     * @return array<int>
     */
    private function getFiscalYearList(): array
    {
        $current = $this->getCurrentFiscalYear();

        // 建売契約の最古日
        $oldestTateuri = HsContract::whereNotNull('contract_date')->min('contract_date');
        // 注文住宅の最古日
        $oldestCustom = HsCustomOrder::whereNotNull('contract_date')
            ->whereIn('status', [
                CustomOrderStatus::Contracted->value,
                CustomOrderStatus::Construction->value,
                CustomOrderStatus::Completed->value,
                CustomOrderStatus::Delivered->value,
            ])
            ->min('contract_date');

        // 最古の日付から開始年度を計算
        $oldest = $oldestTateuri;
        if ($oldestCustom && (!$oldest || $oldestCustom < $oldest)) {
            $oldest = $oldestCustom;
        }

        $years = [$current];
        if ($oldest) {
            $oldestYear = (int) date('Y', strtotime($oldest));
            $oldestMonth = (int) date('m', strtotime($oldest));
            $startYear = $oldestMonth >= 5 ? $oldestYear : $oldestYear - 1;
            for ($y = $current - 1; $y >= $startYear; $y--) {
                $years[] = $y;
            }
        }

        return $years;
    }
}
