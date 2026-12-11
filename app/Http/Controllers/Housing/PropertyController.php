<?php

namespace App\Http\Controllers\Housing;

use App\Enums\HousingFileCategory;
use App\Enums\HousingLandSourceType;
use App\Enums\HousingPropertyStatus;
use App\Http\Controllers\Controller;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\HsPropertyFile;
use App\Support\AttachmentDelivery;
use App\Support\HousingLandCost;
use App\Support\HousingProcurementLots;
use App\Support\IntegerRuleId;
use App\Support\JapanTime;
use App\Support\ProcurementLotClaims;
use App\Support\ProjectLotClaims;
use App\Support\Settings;
use App\Models\ReProcurement;
use App\Models\ReProject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PropertyController extends Controller
{
    // ================================================================
    // 建売物件 CRUD（7ルート）
    // ================================================================

    /**
     * 一覧
     * GET /housing/properties
     */
    public function index(Request $request)
    {
        $query = HsProperty::with(['contract', 'projectLot.project', 'procurement', 'procurementLot']);

        // フィルター: ステータス（デフォルトは「成約以外」= 契約レコードが無い物件）
        $statusFilter = $request->input('status', 'non_sold');

        if ($statusFilter === 'non_sold') {
            // 成約以外（契約レコードが存在しない物件 = 進捗が成約でないもの）
            $query->whereDoesntHave('contract');
        } elseif ($statusFilter === 'all') {
            // 全て（フィルターなし = 成約含む全件表示）
        } elseif ($statusFilter === 'sold') {
            // 成約 = 契約レコードが存在する物件
            $query->whereHas('contract');
        } elseif ($statusFilter) {
            // 指定ステータスでフィルター
            $query->where('status', $statusFilter);
        }

        // フィルター: キーワード
        if ($request->filled('keyword')) {
            $keyword = $request->keyword;
            $query->where(function ($q) use ($keyword) {
                $q->where('property_code', 'like', "%{$keyword}%")
                  ->orWhere('property_name', 'like', "%{$keyword}%")
                  ->orWhere('address', 'like', "%{$keyword}%");
            });
        }

        $properties = $query->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('housing.properties.index', compact('properties'));
    }

    /**
     * 登録フォーム
     * GET /housing/properties/create
     */
    public function create()
    {
        // 分譲地一覧（セレクト用）
        $projects = ReProject::orderByDesc('id')->get(['id', 'project_code', 'project_name']);
        $projectsForJs = [];
        foreach ($projects as $pj) {
            $projectsForJs[] = [
                'id'   => $pj->id,
                'code' => $pj->project_code,
                'name' => $pj->project_name,
            ];
        }

        // 仕入れ案件一覧（決済完了以降、セレクト用。全区画がほかに取られた土地は出さない）
        $procurementsForJs = HousingProcurementLots::formOptions(null);

        // 入力エラーで戻った画面は、選んでいた区画の分譲地と区画の一覧をサーバで描く（H2）
        $lotSelection = ProjectLotClaims::housingSelection(old('re_project_lot_id'), null);
        // 土地の区画も同じ（入力エラーで戻った画面は選んでいた仕入れ案件の区画の一覧。決めたこと 8）。
        // 一覧に無くなった区画（取られた区画で断られた）は選ばず、その区画の按分も出さない（Ruling 11）
        // 選んでいた仕入れ案件が選択肢に無ければ（取られて外れた）選ばず、その土地原価も出さない
        $procurementLotSelection = HousingProcurementLots::initialSelection(
            HousingProcurementLots::listedId(old('re_procurement_id'), array_column($procurementsForJs, 'id')), old('re_procurement_lot_id'), null);
        $computedLandCost = $this->computedLandCost(null, $lotSelection['lotId'], $procurementLotSelection['procurementId'], $procurementLotSelection['lotId']);

        return view('housing.properties.create', compact('projectsForJs', 'procurementsForJs', 'lotSelection', 'procurementLotSelection', 'computedLandCost'));
    }

    /**
     * 保存
     * POST /housing/properties
     */
    public function store(Request $request)
    {
        $validated = $this->validateProperty($request);
        $validated['property_code'] = $this->generatePropertyCode();
        $validated['created_by'] = auth()->id();

        // 紐づけ先に応じたFK設定
        $this->setLandSourceForeignKeys($validated);
        $this->applyAutomaticLandCost($validated, $request, null);

        $property = HsProperty::create($validated);

        return redirect()
            ->route('housing.properties.show', $property)
            ->with('success', "建売物件「{$property->property_code}」を登録しました。");
    }

    /**
     * 詳細
     * GET /housing/properties/{property}
     */
    public function show(Request $request, HsProperty $property)
    {
        $property->load([
            'contract.createdBy',
            'projectLot.project',
            'procurement',
            'procurementLot',
            'files.uploadedByUser',
            'createdBy',
            'updatedBy',
        ]);

        // ファイルを種別ごとに分類（@json用に事前整形）
        $filesByCategory = [];
        foreach (HousingFileCategory::cases() as $cat) {
            $filesByCategory[$cat->value] = [];
        }
        foreach ($property->files as $file) {
            $filesByCategory[$file->category->value][] = [
                'id'          => $file->id,
                'file_name'   => $file->file_name,
                // 本番ではシンボリックリンクが効かないため、Laravel ルート経由で配信
                'file_path'   => route('housing.properties.files.show', ['property' => $property->id, 'file' => $file->id]),
                'file_size'   => $file->getFileSizeFormatted(),
                'mime_type'   => $file->mime_type,
                'is_image'    => $file->isImage(),
                'uploaded_by' => $file->uploadedByUser->name ?? '',
                'created_at'  => JapanTime::format($file->created_at, 'Y/m/d'),
            ];
        }

        // 金額内訳カードで使う消費税率（成約時は契約の税率優先、未成約時は設定値）
        $taxRate = $property->contract?->tax_rate ?? Settings::taxRate();

                // 工程表（設計書 §4.1）
        $schedule        = app(\App\Services\ScheduleCardService::class)->build($property);
        $scheduleCanEdit = $request->user()->role->isManagerOrAbove();

        // 工程表の取込は建売物件だけ（設計書 §5.1）。共有 partial に親の種別を持ち込まないため、
        // 出すかどうかはここで決めて URL を渡す。渡さない画面にはボタンが出ない。
        $scheduleImportUrl = $scheduleCanEdit
            ? route('housing.properties.schedule-import.form', $property)
            : null;

        return view('housing.properties.show', compact('property', 'filesByCategory', 'taxRate',
            'schedule', 'scheduleCanEdit', 'scheduleImportUrl'));
    }

    /**
     * 編集フォーム
     * GET /housing/properties/{property}/edit
     */
    public function edit(HsProperty $property)
    {
        $property->load(['projectLot.project', 'procurement', 'procurementLot']);

        // 分譲地一覧
        $projects = ReProject::orderByDesc('id')->get(['id', 'project_code', 'project_name']);
        $projectsForJs = [];
        foreach ($projects as $pj) {
            $projectsForJs[] = [
                'id'   => $pj->id,
                'code' => $pj->project_code,
                'name' => $pj->project_name,
            ];
        }

        // 仕入れ案件一覧
        $procurementsForJs = HousingProcurementLots::formOptions($property);

        $lotSelection = ProjectLotClaims::housingSelection(old('re_project_lot_id', $property->re_project_lot_id), $property);
        // 編集画面の土地は読み取り専用（決めたこと 2）。区画の一覧は保存済みの仕入れ案件のもの
        $procurementLotSelection = HousingProcurementLots::initialSelection(
            HousingProcurementLots::listedId(old('re_procurement_id', $property->re_procurement_id), array_column($procurementsForJs, 'id')),
            old('re_procurement_lot_id', $property->re_procurement_lot_id), $property);
        $computedLandCost = $this->computedLandCost($property, $lotSelection['lotId'], $procurementLotSelection['procurementId'], $procurementLotSelection['lotId']);

        return view('housing.properties.edit', compact('property', 'projectsForJs', 'procurementsForJs', 'lotSelection', 'procurementLotSelection', 'computedLandCost'));
    }

    /**
     * 更新
     * PUT /housing/properties/{property}
     */
    public function update(Request $request, HsProperty $property)
    {
        // 建売の編集は土地を変えられない画面。区画を足してつないだ前に開いた画面から区画が空で届いたら、紐づいた区画を残す（B3）
        if (($kept = $property->lotKeptFor($request->all())) !== null) {
            $request->merge(['re_procurement_lot_id' => $kept]);
        }

        $validated = $this->validateProperty($request, $property);
        $validated['updated_by'] = auth()->id();

        // 紐づけ先に応じたFK設定
        $this->setLandSourceForeignKeys($validated);
        $this->applyAutomaticLandCost($validated, $request, $property);

        $property->update($validated);

        return redirect()
            ->route('housing.properties.show', $property)
            ->with('success', "建売物件「{$property->property_code}」を更新しました。");
    }

    /**
     * 建売物件の進捗ステータスのみ Ajax 更新
     * （一覧バッジクリック → ポップオーバー選択用）
     * Route: PATCH /housing/properties/{property}/status
     *
     * 表示用ラベル/スタイルは成約済みの場合 "成約" 緑バッジになるため、
     * 内部ステータスを変更してもバッジ表示は変わらないことがある。
     * フロントは返却された label/badge_style をそのまま反映する。
     */
    public function updateStatus(Request $request, HsProperty $property)
    {
        $statuses = implode(',', array_column(HousingPropertyStatus::cases(), 'value'));

        $validated = $request->validate([
            'status' => "required|in:{$statuses}",
        ]);

        // 変えた人を更新者に残す（注文住宅のステータスの変更と同じ。H10）
        $property->update(['status' => $validated['status'], 'updated_by' => auth()->id()]);
        $property->refresh()->loadMissing('contract');

        return response()->json([
            'success' => true,
            'status'  => [
                // 成約済み（契約あり）の場合は仮想ステータス 'sold' を返してフロントのハイライトを「成約」に固定
                'value'       => $property->isSold() ? 'sold' : $property->status->value,
                'label'       => $property->getDisplayStatusLabel(),
                'badge_style' => $property->getDisplayBadgeStyle(),
            ],
        ]);
    }

    /**
     * 削除
     * DELETE /housing/properties/{property}
     */
    public function destroy(HsProperty $property)
    {
        $code = $property->property_code;

        // 消すファイルの保存先は先に集める（行は下の削除の連鎖で消える）
        $paths = $property->files->pluck('file_path')->all();

        // 工程は親に完全従属するので一緒に消す（設計書 §3.5）。
        // ⚠ DeletionBlockers には足さない（足すと工程を書いた案件が二度と消せなくなる）。
        // ⚠ morphMany 経由で消すこと。schedulable_id だけで消すと、別テーブルの
        //   同じ id の工程まで巻き添えになる。
        // ⚠ 削除ブロックの判定より**後**に置くこと（ブロックされたのに工程だけ消える事故を防ぐ）。
        // 区画を戻すことと削除は 1 つのトランザクション（途中で落ちたら区画も戻らない）
        DB::transaction(function () use ($property) {
            // 契約のある建売なら、その区画を案件のステータスに合わせて未販売か販売中に戻す（設計書 2026-11-23-lot-link-followups の A）。
            // ⚠ 削除の前に契約の有無を見る（契約は下の削除の連鎖で消え、契約の削除の処理は動かない）
            if ($property->contract()->exists()) {
                $property->releaseLots();
            }

            $property->scheduleSteps()->delete();

            // 契約・ファイルはcascadeOnDeleteで自動削除
            $property->delete();
        });

        // ファイルの中身は確定したあとで消す（先に消すと、削除が落ちたとき行だけ残って中身の無いファイルになる。
        // docs/RULES.md Bug #147 の追記）
        foreach ($paths as $path) {
            Storage::disk('public')->delete($path);
        }

        return redirect()->route('housing.properties.index')
            ->with('success', "建売物件「{$code}」を削除しました。");
    }

    // ================================================================
    // ファイル管理 Ajax（2ルート）
    // ================================================================

    /**
     * ファイルアップロード
     * POST /housing/properties/{property}/files
     */
    public function storeFile(Request $request, HsProperty $property)
    {
        $categories = implode(',', array_column(HousingFileCategory::cases(), 'value'));

        $request->validate([
            'category' => "required|in:{$categories}",
            'file'     => 'required|file|max:7168|mimes:jpg,jpeg,png,gif,pdf,doc,docx,xls,xlsx',
        ]);

        $file = $request->file('file');
        $path = $file->store('housing-files/' . $property->id, 'public');

        $record = HsPropertyFile::create([
            'property_id' => $property->id,
            'category'    => $request->category,
            'file_name'   => $file->getClientOriginalName(),
            'file_path'   => $path,
            'file_size'   => $file->getSize(),
            'mime_type'   => $file->getClientMimeType(),
            'uploaded_by' => auth()->id(),
        ]);

        $record->load('uploadedByUser');

        return response()->json([
            'success' => true,
            'file'    => [
                'id'          => $record->id,
                'file_name'   => $record->file_name,
                // 本番ではシンボリックリンクが効かないため、Laravel ルート経由で配信
                'file_path'   => route('housing.properties.files.show', ['property' => $property->id, 'file' => $record->id]),
                'file_size'   => $record->getFileSizeFormatted(),
                'mime_type'   => $record->mime_type,
                'is_image'    => $record->isImage(),
                'uploaded_by' => $record->uploadedByUser->name ?? '',
                'created_at'  => JapanTime::format($record->created_at, 'Y/m/d'),
            ],
        ]);
    }

    /**
     * ファイル削除
     * DELETE /housing/properties/{property}/files/{file}
     */
    public function destroyFile(HsProperty $property, HsPropertyFile $file)
    {
        // 多重防御: ルートは role:executive 限定だが、コントローラ側でも経営層のみに限定する
        abort_unless(auth()->user()->role->isExecutive(), 403);

        if ($file->property_id !== $property->id) {
            return response()->json(['message' => '不正なリクエストです。'], 403);
        }

        Storage::disk('public')->delete($file->file_path);
        $file->delete();

        return response()->json(['success' => true]);
    }

    /**
     * ファイル閲覧（Laravel 経由でストリーム配信・?download=1 で強制ダウンロード）
     * 本番サーバーでは public/storage シンボリックリンクが効かないため、
     * /storage/... 直リンクは 403 になる。当メソッド経由で配信する。
     * GET /housing/properties/{property}/documents/{file}
     *
     * 配信方法（inline / 強制DL）の判断は AttachmentDelivery に集約している。
     */
    public function showFile(Request $request, HsProperty $property, HsPropertyFile $file)
    {
        if ($file->property_id !== $property->id) {
            abort(403);
        }
        if (! Storage::disk('public')->exists($file->file_path)) {
            abort(404);
        }

        return AttachmentDelivery::make(
            $file->file_path,
            $file->file_name,
            $file->mime_type,
            $request->boolean('download'),
        );
    }

    // ================================================================
    // Ajax API（2ルート）
    // ================================================================

    /**
     * 分譲地の区画一覧取得
     * GET /api/housing/project-lots?project_id=X（編集中の建売・注文住宅の今の区画は current_property_id / current_custom_order_id で残す）
     */
    public function projectLots(Request $request)
    {
        // ⚠ 数字でない値（`?project_id[]=1` など。手で組んだ URL）は find() が配列で引いて 500 になっていた（H8）
        $projectId = $request->input('project_id');
        if (! is_string($projectId) || ! ctype_digit($projectId)) {
            return response()->json([]);
        }

        $project = ReProject::with('lots', 'costs')->find($projectId);
        if (!$project) {
            return response()->json([]);
        }

        // 取られている区画（建売・契約・契約以降の注文住宅）は外す。編集中の建売・注文住宅の今の区画は残す
        $usedLotIds = ProjectLotClaims::excludedLotIds([$project->id], $this->ownerFromQuery($request));

        return response()->json([
            'project' => [
                'postal_code' => $project->postal_code,
                'address'     => $project->address,
            ],
            'lots' => $project->housingLotOptions($usedLotIds),
        ]);
    }

    /**
     * 編集中の建売・注文住宅（?current_property_id= / ?current_custom_order_id=）。
     * ⚠ 数字の文字だけを読む（配列・数字でない値・無い番号は「今の持ち主なし」。Bug #97）
     */
    private function ownerFromQuery(Request $request): HsProperty|HsCustomOrder|null
    {
        $propertyId = $request->query('current_property_id');
        if (is_string($propertyId) && ctype_digit($propertyId)) {
            return HsProperty::find((int) $propertyId);
        }

        $orderId = $request->query('current_custom_order_id');

        return is_string($orderId) && ctype_digit($orderId) ? HsCustomOrder::find((int) $orderId) : null;
    }

    /**
     * 仕入れ案件情報取得
     * GET /api/housing/procurement-info/{procurement}
     */
    public function procurementInfo(Request $request, ReProcurement $procurement)
    {
        $procurement->load('costs');

        // 区画の選択肢: ほかに取られた区画を外す。編集中の建売・注文住宅（?property_id= / ?custom_order_id=）の今の区画は残す
        // （見積りの注文住宅の区画が、あとでほかに取られていても。決めたこと 4）。
        // ⚠ 数字の文字だけを受け付ける（配列・数字でない値は無視。Bug #97）
        $propertyId = $request->query('property_id');
        $orderId = $request->query('custom_order_id');
        $current = is_string($propertyId) && ctype_digit($propertyId)
            ? HsProperty::find((int) $propertyId)
            : (is_string($orderId) && ctype_digit($orderId) ? HsCustomOrder::find((int) $orderId) : null);

        return response()->json([
            'postal_code'          => $procurement->postal_code,
            'address'              => $procurement->address,
            'land_area_sqm'        => $procurement->land_area_sqm ? (float) $procurement->land_area_sqm : null,
            'effective_cost_total' => $procurement->getEffectiveCostTotal(),
            // 土地原価の自動の値（原価の行が無ければ null。画面はこちらを使う。App\Support\HousingLandCost）
            'land_cost'            => HousingLandCost::forLink(HousingLandSourceType::Procurement->value, null, $procurement->id),
            'target_selling_price' => $procurement->target_selling_price_land,
            'lots'                 => HousingProcurementLots::lotOptions($procurement, $current),
        ]);
    }

    // ================================================================
    // プライベートメソッド
    // ================================================================

    /**
     * バリデーション
     *
     * $current は編集する建売（登録は null）。契約のある建売の土地の紐付けは変えさせない（判断待ち ④・案 B。
     * 画面は土地をいつも読み取り専用で出すが、手で組んだ送信・古い画面の送信も止める）。
     * ⚠ after のフックで見る（ほかの誤りと一度に出す。Bug #112）。土地の欄が丸ごと無い送信も「違う紐付け」として断る
     *   （通すと setLandSourceForeignKeys() が区画・仕入れ案件を空にする）。
     */
    private function validateProperty(Request $request, ?HsProperty $current = null): array
    {
        $statuses = implode(',', array_column(HousingPropertyStatus::cases(), 'value'));
        $sourceTypes = implode(',', array_column(HousingLandSourceType::cases(), 'value'));

        // 土地の区画（設計書 §5.3）。土地元が仕入れ案件のときだけ見る（ほかの種別では保存しない＝setLandSourceForeignKeys() が空にする）。
        // ⚠ 入力チェックの前に読むので、整数として読める値のときだけ使う（入力チェックの 'integer' と同じ読み方。配列などは 0＝区画の無い案件として扱い、
        //   入力チェックが断る。Bug #121・#154）
        $isProcurement = $request->input('land_source_type') === HousingLandSourceType::Procurement->value;
        $chosen = $request->input('re_procurement_id');
        $chosenId = IntegerRuleId::read($chosen) ?? 0;
        // 区画のある土地では必須（区画の無い保存済みの建売＝#21 の形は、同じ仕入れ案件のままなら選ばずに保存できる。requiresLot()）
        $lotRequired = $isProcurement && ProcurementLotClaims::requiresLot($chosen, $current);

        return Validator::make($request->all(), [
            'property_name'                 => 'required|string|max:100',
            'status'                        => "required|in:{$statuses}",
            'land_source_type'              => "nullable|in:{$sourceTypes}",
            // 土地の種別を選んだのに紐付け先が空の保存は断る（D1。画面の選択が壊れても空で保存されないように）
            're_project_lot_id'             => 'nullable|required_if:land_source_type,project_lot|integer|exists:re_project_lots,id',
            're_procurement_id'             => 'nullable|required_if:land_source_type,procurement|integer|exists:re_procurements,id',
            // 区画は選んだ仕入れ案件の区画だけ（別の土地の区画・無い区画は断る。Review Focus 1）
            're_procurement_lot_id'         => $isProcurement
                ? ['nullable', 'integer', Rule::requiredIf($lotRequired), Rule::exists('re_procurement_lots', 'id')->where('procurement_id', $chosenId)]
                : 'exclude',
            'postal_code'                   => 'nullable|string|max:10',
            'address'                       => 'required|string|max:200',
            'land_area_sqm'                 => 'nullable|numeric|min:0|max:99999999.99',
            'building_area_sqm'             => 'nullable|numeric|min:0|max:99999999.99',
            'structure'                     => 'nullable|string|max:50',
            'floors'                        => 'nullable|integer|min:1|max:99',
            'construction_start_date'       => 'nullable|date',
            'scheduled_completion_date'     => 'nullable|date',
            // 金額の列は符号付き INT（本番の MySQL は範囲外で 500。H4 / Bug #73）
            'building_cost'                 => 'nullable|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'land_cost'                     => 'nullable|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'is_land_cost_manual'           => 'required|in:0,1',
            // 「今の計算値にする」（保存しない欄。applyAutomaticLandCost() が読んで外す）
            'refresh_land_cost'             => 'nullable|boolean',
            'target_selling_price_building' => 'nullable|integer|min:0|max:' . self::MAX_INT_COLUMN,
            'notes'                         => 'nullable|string|max:5000',
        ], [
            're_project_lot_id.required_if' => '土地紐づけ種別が分譲地区画のときは、区画を選んでください。',
            're_procurement_id.required_if' => '土地紐づけ種別が仕入れ案件のときは、仕入れ案件を選んでください。',
            're_procurement_lot_id.required' => '区画を選んでください。',
        ], [
            // 画面ラベルに合わせる（lang/ja/validation.php の既定は「住所」「建築原価」）
            'address'       => '所在地',
            'building_cost' => '建築費',
        ])->after(function ($validator) use ($current, $request, $isProcurement) {
            if ($current?->refusesLandChange($request->all())) {
                $validator->errors()->add('land_source_type', HsProperty::LAND_LOCKED_BY_CONTRACT);
            }

            // 分譲地の区画も 1 区画 1 件（取られた区画を新しく選ぶ・変えるのを断る。今の区画のままの保存は断らない。Bug #130）。
            // ⚠ 土地の確かめの早い return より前に置く
            if ($request->input('land_source_type') === HousingLandSourceType::ProjectLot->value
                && ! $validator->errors()->has('re_project_lot_id')
                && ! $validator->errors()->has('land_source_type')) {
                $projectRefusal = ProjectLotClaims::refusal($request->input('re_project_lot_id'), $current, false);
                if ($projectRefusal !== null) {
                    $validator->errors()->add('re_project_lot_id', $projectRefusal);
                }
            }

            // 1 つの区画に付けられる建売・契約・契約以降の注文住宅は 1 件だけ（設計書 §5.3）。区画や仕入れ案件にほかの誤りがあれば見ない。
            // 建売は契約の前から区画を取るが、取るのは登録と付け替えのとき（refusal() が「変えた」で見る）なので $selfTakes は false。
            // 今の区画のままの保存は、ほかにも付いている食い違ったデータでも断らない（Bug #130・Ruling 15）
            if (! $isProcurement
                || $validator->errors()->has('re_procurement_lot_id')
                || $validator->errors()->has('re_procurement_id')) {
                return;
            }
            $refusal = ProcurementLotClaims::refusal($request->input('re_procurement_lot_id'), $current, false);
            if ($refusal !== null) {
                $validator->errors()->add('re_procurement_lot_id', $refusal);
            }

            // 区画の無い仕入れ案件は、ほかの契約・建売・契約以降の注文住宅に使われていれば断る（今の案件のままの保存は断らない。
            // 設計書 2026-12-04-landless-procurement-claims §3）
            if (! $validator->errors()->has('land_source_type')) {
                $procurementRefusal = ProcurementLotClaims::procurementRefusal($request->input('re_procurement_id'), $current, false);
                if ($procurementRefusal !== null) {
                    $validator->errors()->add('re_procurement_id', $procurementRefusal);
                }
            }
        })->validate();
    }

    /**
     * 手動 OFF なら、土地原価をサーバーが決める（送られた値は使わない。判断待ち ⑤。App\Support\HousingLandCost::whenAutomatic()）。
     * setLandSourceForeignKeys() のあとに呼ぶ（保存する紐付けで計算する）。$current は登録では null。
     */
    private function applyAutomaticLandCost(array &$validated, Request $request, ?HsProperty $current): void
    {
        unset($validated['refresh_land_cost']);
        if ((bool) $validated['is_land_cost_manual']) {
            return;
        }

        $validated['land_cost'] = HousingLandCost::whenAutomatic($current, $validated, $request->boolean('refresh_land_cost'));
    }

    /**
     * 画面に出す「今の紐付け先から計算した土地原価」（入力エラーで戻った画面は選んでいた紐付け先。判断待ち ⑤）。
     * $projectLotId は分譲地の区画の選択の初めの値（ProjectLotClaims::housingSelection() の lotId。一覧に無い区画からは計算しない）。
     * $procurementId は仕入れ案件の選択の初めの値（HousingProcurementLots::listedId() を通したもの。選択肢に無い案件からは計算しない）。
     * $procurementLotId は区画の選択の初めの値（HousingProcurementLots::initialSelection() の lotId。区画の選択肢に無くなった区画は
     * 渡さない＝その区画の按分を出さない。Ruling 11）
     */
    private function computedLandCost(?HsProperty $property, ?int $projectLotId, ?int $procurementId, ?int $procurementLotId): ?int
    {
        $type = old('land_source_type', $property?->land_source_type?->value);

        return HousingLandCost::forLink(is_string($type) ? $type : null,
            $projectLotId, $procurementId, $procurementLotId);
    }

    /**
     * 紐づけ種別に応じてFKを設定/クリア。
     * ⚠ 土地の区画は、種別が仕入れ案件でも送られないことがある（区画の無い土地では選択欄が隠れて送られない）。
     *   そのときも前の区画を残さない（validated() は送られないキーを含めない。Bug #38）
     */
    private function setLandSourceForeignKeys(array &$validated): void
    {
        $sourceType = $validated['land_source_type'] ?? null;

        if ($sourceType === HousingLandSourceType::ProjectLot->value) {
            // 手で組んだ送信の true などで緩い比べが狂わないよう、整数にそろえる
            $validated['re_project_lot_id'] = isset($validated['re_project_lot_id']) ? (int) filter_var($validated['re_project_lot_id'], FILTER_VALIDATE_INT) : null;
            $validated['re_procurement_id'] = null;
            $validated['re_procurement_lot_id'] = null;
        } elseif ($sourceType === HousingLandSourceType::Procurement->value) {
            $validated['re_project_lot_id'] = null;
            $validated['re_procurement_lot_id'] = isset($validated['re_procurement_lot_id']) ? (int) $validated['re_procurement_lot_id'] : null;
        } else {
            $validated['re_project_lot_id'] = null;
            $validated['re_procurement_id'] = null;
            $validated['re_procurement_lot_id'] = null;
        }
    }

    /**
     * 物件番号の自動採番: HS-NNN
     */
    private function generatePropertyCode(): string
    {
        $prefix = 'HS-';

        $lastCode = HsProperty::where('property_code', 'like', "{$prefix}%")
            ->orderByDesc('property_code')
            ->value('property_code');

        if ($lastCode) {
            $seq = (int) substr($lastCode, strlen($prefix)) + 1;
        } else {
            $seq = 1;
        }

        return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
    }
}
