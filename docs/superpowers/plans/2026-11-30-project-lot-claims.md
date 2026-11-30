# 分譲地の区画にも「1 区画 1 件」を入れる（実装計画）

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 1 つの分譲地の区画（`re_project_lots`）に付けられる「区画を取るもの」（不動産の契約・建売・契約以降の注文住宅）を 1 件だけにし、取られている区画をどの画面の選択肢にも出さない（今の区画は残す）。

**Architecture:** 判定は新しいクラス `App\Support\ProjectLotClaims` の 1 か所（土地の `ProcurementLotClaims` と同じ形・列名だけ違う）。4 つの画面の選択肢・住宅事業の区画の API・5 つの保存の経路が、すべてこのクラスを通す。断りは入力チェックの `after()` で出し、ほかの誤りと一度に出す（一覧の小窓は 422 の `message`）。土地の `ProcurementLotClaims` と `HousingProcurementLots` は 1 行も変えない。

**Tech Stack:** Laravel 12 / PHP 8.3（テスト）・Blade + Alpine.js 3・SQLite のテスト用スキーマ

**Spec:** `docs/superpowers/specs/2026-11-30-project-lot-claims-design.md`（利用者が承認・案 A）

## Global Constraints

- 断りの文は土地の区画と同じ: 「この区画（:number号地）は:takerに紐づいています。ほかの区画を選んでください。」（`ProjectLotClaims::TAKEN = ProcurementLotClaims::TAKEN`。分譲地名は入れない）
- 取るものの名前は `DeletionBlockers::assemble()` と同じ形: 契約「{物件名}（{買主} 様）」・建売物件「{HS-…} {物件名}」・注文住宅「{CO-…} {案件名}」
- 取られているかは**紐付けで決める**（区画のステータスでは決めない）。取るもの: `re_contracts.lot_id` が入った契約（種別を問わない）・`hs_properties.re_project_lot_id` が入った建売（契約の前から）・`hs_custom_orders.re_project_lot_id` が入っていてステータスが `CustomOrderStatus::isContractedOrLater()` の注文住宅。自分自身は数えない
- 持ち主の「今」は保存済みの値（`getRawOriginal()`）で読む
- 今持っている区画を何も変えずに保存するのは、ほかにも取られていても断らない（Bug #130）。見積り以前の注文住宅は区画を取らない（付けたままにできる。ただし取られた区画を新しく選ぶ・変えるのは断る）
- `app/Support/ProcurementLotClaims.php`・`app/Support/HousingProcurementLots.php` は変えない（T6 で `git diff 13.x --` が空であることを確かめる）
- DB 変更・ロック・一意の索引は足さない。区画のステータスの連動・削除の歯止め（`DeletionBlockers`）・建売の契約の画面は変えない
- 決裁の画面（`resources/views/approvals/`）は触らない
- テストは `/Users/masanori/site/manage/.claude/worktrees/project-lot-claims/.claude/plc/t.sh <ファイルか --filter>` で流す（CLAUDE.md の流し方と同じ。`--display-phpunit-deprecations` 付き）
- データプロバイダは `#[DataProvider]`（doc-comment の `@dataProvider` は警告になる）。`git stash` は使わない
- 送る値は描いた画面のフォームを分解して作る（Bug #47。`browserForm()`・`composedForm()`・`fill()`・`submit()`・`landed()`）。小窓は画面の JS が組んだ要求を送る（`driveAlpine()` → `sendCaptured()`）
- JS に値を書くときは `Js::from()`・`@json()`・`(int)` のどれか（Bug #76。`JsEchoClassificationTest` が見る）
- コミットは Conventional Commits・件名は日本語 72 文字以内・末尾に `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`

## Review Focus

1. 住宅事業の区画の API に壊れた持ち主の番号（`current_property_id=abc`・`current_custom_order_id[]=1`・無い番号）→ 200 で「今の持ち主なし」とみなす（取られた区画は外す。Bug #97 の形）— T3
2. 食い違ったデータ（今の区画がほかにも取られている）でも、何も変えずに保存できる（不動産の契約の編集・建売の編集・注文住宅の編集〈見積り・契約〉・契約一覧から開く注文住宅の契約の編集）。選択肢にも今の区画が残る — T2・T3・T4・T5
3. 見積りの注文住宅どうしは同じ空いた区画を付けられる。ただし見積りの注文住宅が、建売に取られた区画を新しく選ぶのは断る — T4
4. 不動産の契約の登録で、断られて戻った画面では、その区画が自動で入れた土地の契約金額だけ消し、手で打った金額は残す（原価は触らない）— T2
5. 一覧の小窓で、すでに契約の注文住宅を「着工」へ進めるのは、区画がほかにも取られていても断らない（「契約」をまたぐときだけ見る）— T4

---

### Task 1: 判定のクラス `ProjectLotClaims`

**Files:**
- Create: `app/Support/ProjectLotClaims.php`
- Test: `tests/Feature/RealEstate/ProjectLotClaimsTest.php`（`Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase` を継承。土地の `ProcurementLotClaimsTest` と同じ置き方）

**Interfaces:**
- Produces（`final class ProjectLotClaims`・すべて `public static`）:
  - `const TAKEN = ProcurementLotClaims::TAKEN;`
  - `takenLotIds(array $projectIds, ReContract|HsProperty|HsCustomOrder|null $except = null): array` — 指定した分譲地の区画のうち取られている区画の id（int・昇順・重なり無し）
  - `takerLabel(int $lotId, ReContract|HsProperty|HsCustomOrder|null $except = null): ?string` — 取っているもの 1 件の名前（契約 → 建売 → 注文住宅の順に、それぞれ id の小さい 1 件。`DeletionBlockers::assemble()` で組む）
  - `excludedLotIds(array $projectIds, ReContract|HsProperty|HsCustomOrder|null $current): array` — 選択肢から外す区画（取られている区画から、`$current` が保存済みで持つ区画を除く）
  - `refusal(mixed $lotId, ReContract|HsProperty|HsCustomOrder|null $current, bool $selfTakes): ?string` — 数字でない・無い区画は null。「変えた」（`$current` が null・未保存・保存済みの区画と違う）でも `$selfTakes` でもなければ null。取られていれば `TAKEN` の文（`:number` は号地・`:taker` は `takerLabel()`）
  - `housingSelection(mixed $lotId, HsProperty|HsCustomOrder|null $current): array{projectId: ?int, lots: array<int, array<string, mixed>>, lotId: ?int}` — 住宅事業の登録・編集画面の初めの値。区画が無ければ `['projectId' => null, 'lots' => [], 'lotId' => null]`。あれば `ReProject::with('lots', 'costs')` で引いた分譲地の `housingLotOptions(excludedLotIds([その分譲地], $current))`、`lotId` は一覧にあればその id・無ければ null
- 列名の違い（契約は `lot_id`、住宅事業は `re_project_lot_id`）はクラスの中で吸収する。数字の読み方・契約以降のステータスの一覧は土地のクラスから写してよい（土地のクラスは変えない）

- [ ] **Step 1: 落ちるテストを書く**

setUp（`RealEstateScreenTestCase` の `project()`・`lot()`・`buyer()` を使う）: 分譲地 P（RE-PRJ-001 平井分譲地）の区画 1〜6。
区画 1: 不動産の契約（`contract_type` subdivision_lot・`property_name` 平井の区画・買主 山田 太郎・`project_id` P・`lot_id` 区画 1）／ 2: 建売 HS-001 平井の建売（status design・`land_source_type` project_lot）／ 3: 見積りの注文住宅 CO-001 平井の見積り（estimation）／ 4: 契約の注文住宅 CO-002 平井の注文住宅（contracted）／ 5: ステータス sold だけ（紐付けなし）／ 6: 空き。
ほかに分譲地 Q（RE-PRJ-002 別の分譲地）の区画 1 に契約。

テスト（名前と要のアサート）:

```php
public function test_taken_lots_follow_links_not_status(): void
// assertSame($this->ids(1, 2, 4), ProjectLotClaims::takenLotIds([$this->p->id]));   // Q の区画・区画 5（sold だけ）・区画 3（見積り）は入らない
// 土地の列は読まない: 契約の注文住宅（land_source_type procurement）の re_procurement_lot_id に区画 6 の id を入れても結果は同じ
//   （テスト用スキーマがその外部キーで断るなら、この 1 行は外して報告に書く）

public function test_the_record_itself_is_not_counted(): void
// takenLotIds([P], $this->property) === ids(1, 4) ／ $this->contract → ids(2, 4) ／ $this->contracted → ids(1, 2)

public function test_the_taker_is_named_like_the_deletion_blockers(): void
// takerLabel(区画1) === '契約「平井の区画（山田 太郎 様）」'
// takerLabel(区画2) === '建売物件「HS-001 平井の建売」'
// takerLabel(区画4) === '注文住宅「CO-002 平井の注文住宅」'
// 区画 3・5・6 は null ／ takerLabel(区画2, $this->property) は null

public function test_excluded_lots_keep_the_lot_the_record_holds(): void
// excludedLotIds([P], null) === ids(1, 2, 4) ／ excludedLotIds([P], $this->estimate) === ids(1, 2, 4)
// 建売 HS-002 を区画 2 にも付けた食い違い → excludedLotIds([P], $this->property) === ids(1, 4)（今の区画 2 は残す）

public function test_a_new_pick_of_a_taken_lot_is_refused(): void
// refusal(区画2, null, false) === 'この区画（2号地）は建売物件「HS-001 平井の建売」に紐づいています。ほかの区画を選んでください。'
// refusal(区画6, null, false) === null ／ refusal(区画3, null, false) === null（見積りは取らない）
// 未保存の建売（new HsProperty）を $current に渡しても「新しく選ぶ」と同じに断る

public function test_keeping_the_held_lot_is_not_refused_even_if_taken_elsewhere(): void
// 建売 HS-002 を区画 1 にも付ける → refusal(区画1, HS-002, false) === null

public function test_changing_to_a_taken_lot_is_refused(): void
// refusal(区画4, $this->property, false) === '…（4号地）は注文住宅「CO-002 平井の注文住宅」…'

public function test_taking_the_held_lot_in_this_save_is_refused_if_taken_elsewhere(): void
// 建売 HS-003 を区画 3 に付ける → refusal(区画3, $this->estimate, true) === '…（3号地）は建売物件「HS-003 …」…'
// refusal(区画3, $this->estimate, false) === null

public function test_the_held_lot_is_read_from_the_saved_value(): void
// $this->property->re_project_lot_id = 区画4（保存しない）
// refusal(区画2, $this->property, false) === null ／ refusal(区画4, $this->property, false) は断る

#[DataProvider('unreadableLotIds')]
public function test_unreadable_or_missing_lots_are_left_to_validation(mixed $lotId): void
// refusal($lotId, null, false) === null ／ 'abc'・''・null・['2']・999999

public function test_the_housing_selection(): void
// housingSelection(区画6, null) === ['projectId' => P->id, 'lots' => 区画 3・5・6 の行, 'lotId' => 区画6]（lots は array_column(…, 'id') で ids(3, 5, 6)）
// housingSelection(区画2, null)['lotId'] === null かつ lots に区画 2 が無い
// housingSelection(区画2, $this->property)['lotId'] === 区画2
// housingSelection('abc', null) と housingSelection(999999, null) は ['projectId' => null, 'lots' => [], 'lotId' => null]
```

- [ ] **Step 2: 落ちることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/RealEstate/ProjectLotClaimsTest.php`
Expected: FAIL（`Class "App\Support\ProjectLotClaims" not found`）

- [ ] **Step 3: `app/Support/ProjectLotClaims.php` を書く**

土地の `ProcurementLotClaims` の `takers()`・`savedLotId()`・`digits()`・`contractedOrderStatuses()` と同じ組み立て（契約は `lot_id`、住宅事業は `re_project_lot_id`。分譲地の区画は `ReProjectLot::whereIn('project_id', $projectIds)->select('id')` で絞る）。docblock に「土地の区画は ProcurementLotClaims」「取られているかは紐付けで決める」「今の区画のままの保存は断らない（Bug #130）」を書く。

- [ ] **Step 4: 通ることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/RealEstate/ProjectLotClaimsTest.php tests/Feature/RealEstate/ProcurementLotClaimsTest.php`
Expected: PASS（土地の判定のテストも緑のまま）

- [ ] **Step 5: コミット**

```bash
git add app/Support/ProjectLotClaims.php tests/Feature/RealEstate/ProjectLotClaimsTest.php
git commit -m "$(cat <<'EOF'
feat: 分譲地の区画が取られているかを判定するクラスを足す

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 2: 不動産の契約（分譲地）の選択肢・保存・戻った画面

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ReContractController.php`（`create()`・`edit()`・`getProjectLots()`・`lotOptions()`・`validateContract()` の `after()`・新しい private `projectLotPrice()`）
- Modify: `resources/views/realestate/contracts/create.blade.php`（`contractForm()` の初期値と `init()`・注記）
- Modify: `resources/views/realestate/contracts/edit.blade.php`（`contractEditForm()` の `init()`）
- Test: `tests/Feature/RealEstate/Screens/ContractProjectLotTest.php`（`RealEstateScreenTestCase` を継承）

**Interfaces:**
- Consumes: `ProjectLotClaims::excludedLotIds()`・`refusal()`（Task 1）
- Produces:
  - `lotOptions(mixed $projectId, ?ReContract $current = null)` — 今の「販売中・商談中（＋`$current` の保存済みの区画）」に、`whereNotIn('id', ProjectLotClaims::excludedLotIds([$id], $current))` を足す。`$projectId` は `idOf()` で読み、数字でなければ空。`edit()` は `$contract` を渡し、`create()` と `getProjectLots()` は渡さない
  - `projectLotPrice(mixed $projectId, mixed $lotId): ?string` — その分譲地の区画の販売価格（文字）。区画がその分譲地のものでない・数字でない・販売価格が空なら null。`create()` が `$projectLotPrice = $this->projectLotPrice(old('project_id'), old('lot_id'))` を画面へ渡す
  - 画面 `contractForm()` に `autoProjectLotLand: @json($projectLotPrice)`。`init()` の先頭で、`lotId` が `lots` に無ければ `lotId = ''`、さらに `autoProjectLotLand !== null && String(this.amountLand) === autoProjectLotLand` なら `amountLand = ''`（原価は触らない）
  - 画面 `contractEditForm()` の `init()`: `lotId` が `lotsData` に無ければ `lotId = ''`（編集画面は区画を選んでも金額を入れないので金額は触らない）
  - `validateContract()` の `after()`: 種別が分譲地で `lot_id` に誤りが無いとき、`ProjectLotClaims::refusal($request->input('lot_id'), $current, false)` を `lot_id` に足す（土地の確かめより前に置き、分譲地なら土地の確かめに進まず return）
  - 登録画面の区画の注記（あれば）に「ほかの契約・建売・注文住宅に紐づいた区画は出ません」の 1 文を足す

- [ ] **Step 1: 落ちるテストを書く**

fixture: 分譲地 P の区画 1（契約あり・on_sale のまま＝食い違いでなく「成約にしていない」形でよい）・2（建売 HS-001 平井の建売・契約なし）・3（空き on_sale・12,000,000）・4（空き negotiating）・5（空き unsold）。`ContractScreensTest::subdivisionForm()` と同じ形の private helper を写して使う（API 2 本の応答を順に返す）。

```php
public function test_the_project_lots_api_hides_taken_lots(): void
// GET api.realestate.project-lots(P) の id の並び === ids(3, 4)

public function test_the_registration_screen_offers_only_lots_nobody_holds(): void
// 登録画面で分譲地 P を選んだあとの JS の状態 lots の id === ids(3, 4)

public function test_registering_on_a_lot_taken_after_the_screen_opened_is_refused(): void
// 区画 3 を選んで金額が自動で入った形を作る → 送る前に建売 HS-002 を区画 3 に付ける → 送る
// assertErrorItem($html, 'この区画（3号地）は建売物件「HS-002 …」に紐づいています。ほかの区画を選んでください。')
// ReContract::count() は 1 のまま

public function test_the_returned_screen_drops_the_taken_lot_and_its_auto_amount(): void   // Review Focus 4
// 上の戻った画面を browserForm で組み直す（x-model の値が選択肢に無いと道具が落ちる＝直す前の赤）
// $again['fields']['lot_id'] ?? '' === '' ／ contract_amount_land === '' ／ cost_amount は送った値のまま

public function test_a_typed_land_amount_survives_the_refusal(): void                       // Review Focus 4
// 同じ流れで contract_amount_land を '9990000' にして送る → 戻った画面でも '9990000'

public function test_the_edit_screen_keeps_its_own_lot_even_if_taken_elsewhere(): void     // Review Focus 2
// 契約は区画 1。建売 HS-003 も区画 1 に付けた食い違い → 編集画面の lotsData の id === ids(1, 3, 4)
// 何も変えずに（memo だけ変えて）送る → flash '契約情報を更新しました。'・lot_id は区画 1 のまま

public function test_the_edit_refuses_switching_to_a_taken_lot(): void
// 編集画面のフォームの lot_id を区画 2 に書き換えて送る → '…（2号地）は建売物件「HS-001 平井の建売」…' ・lot_id は区画 1 のまま
// 戻った画面を browserForm で組み直す → lot_id は ''（編集画面の init() が一覧に無い区画を外す）
```

- [ ] **Step 2: 落ちることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/RealEstate/Screens/ContractProjectLotTest.php`
Expected: FAIL（取られた区画が API と JS の一覧に残る・登録が通る・戻った画面で x-model の値が選択肢に無い）。守りの `test_the_edit_screen_keeps_its_own_lot_even_if_taken_elsewhere` は直す前から緑でよい

- [ ] **Step 3: 上の Interfaces どおりに直す**

- [ ] **Step 4: 通ることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/RealEstate/Screens/ContractProjectLotTest.php tests/Feature/RealEstate/Screens/ContractScreensTest.php tests/Feature/RealEstate/Screens/ContractBuyerChoiceTest.php tests/Feature/RealEstate/Screens/ContractFormJsTest.php tests/Feature/RealEstate/ContractProcurementLotTest.php tests/Feature/JsEchoClassificationTest.php tests/Feature/JsStringEchoScanTest.php`
Expected: PASS

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/RealEstate/ReContractController.php resources/views/realestate/contracts/create.blade.php resources/views/realestate/contracts/edit.blade.php tests/Feature/RealEstate/Screens/ContractProjectLotTest.php
git commit -m "$(cat <<'EOF'
fix: 不動産の契約で取られた分譲地の区画を出さず保存も断る

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 3: 建売の登録・編集と住宅事業の区画の API

**Files:**
- Modify: `app/Http/Controllers/Housing/PropertyController.php`（`create()`・`edit()`・`projectLots()`・`validateProperty()` の `after()`・`computedLandCost()`・`lotIdsUsedByProperties()` と `initialLotSelection()` を消す・新しい private `ownerFromQuery()`）
- Modify: `resources/views/housing/properties/_form.blade.php`（`selectedLotId` の初期値・`fetchLots` の URL）
- Modify: `tests/Feature/Housing/Screens/PropertyScreensTest.php`（API の URL から `exclude_hs` を外す 2 か所）
- Test: `tests/Feature/Housing/Screens/ProjectLotPropertyTest.php`（`HousingScreenTestCase` を継承）

**Interfaces:**
- Consumes: `ProjectLotClaims::housingSelection()`・`excludedLotIds()`・`refusal()`（Task 1）
- Produces（Task 4 が使う）:
  - API `GET /api/housing/project-lots?project_id=…[&current_property_id=…|&current_custom_order_id=…]` — いつも取られた区画を外す（`exclude_hs` は読まない）。今の持ち主は `ownerFromQuery(Request $request): HsProperty|HsCustomOrder|null`（`current_property_id` を先に、無ければ `current_custom_order_id`。文字の数字だけ読み、無い番号は null）を `excludedLotIds([$project->id], $owner)` に渡す
  - `create()` と `edit()` は `$lotSelection = ProjectLotClaims::housingSelection(old('re_project_lot_id', 保存済み), 建売か null)`（形 `projectId`・`lots`・`lotId`）
  - `computedLandCost(?HsProperty $property, ?int $projectLotId, ?int $procurementLotId)` — 分譲地の区画は `$lotSelection['lotId']` を使う（一覧に無い区画からは計算しない）
  - `_form`: `selectedLotId: {{ Js::from($lotSelection['lotId']) }}`。`fetchLots` の URL から `&exclude_hs=1` を消す（編集の `&current_property_id={{ $p->id }}` は残す）
  - `validateProperty()` の `after()`: 種別が分譲地区画で、`re_project_lot_id`・`land_source_type` に誤りが無いとき、`ProjectLotClaims::refusal($request->input('re_project_lot_id'), $current, false)` を `re_project_lot_id` に足す（土地の確かめの早い return より前に置く）

- [ ] **Step 1: 落ちるテストを書く**

fixture: 分譲地 P の区画 2・3・4・5（分譲地に原価 `ReProjectCost` を持たせ、区画から土地原価を計算できる形にする）。区画 2 に建売 HS-001、区画 3 に契約の注文住宅、区画 4 に見積りの注文住宅、区画 5 は空き。

```php
public function test_the_api_hides_lots_held_by_any_taker(): void
// GET api.housing.project-lots?project_id=P の lots の id === ids(4, 5)（建売・契約の注文住宅の区画は出ない）

public function test_the_api_keeps_the_current_owners_lot(): void
// ?current_property_id={HS-001} → ids(2, 4, 5) ／ ?current_custom_order_id={契約の注文住宅} → ids(3, 4, 5)

#[DataProvider('malformedOwners')]
public function test_a_malformed_owner_is_treated_as_none(string $query): void                // Review Focus 1
// '&current_property_id=abc'・'&current_custom_order_id[]=1'・'&current_property_id=999999' → 200・ids(4, 5)

public function test_the_registration_screen_offers_only_free_lots(): void
// 登録画面で分譲地 P を選んだあとの JS の lots の id === ids(4, 5)。送った要求の URL は ?project_id=P だけ（exclude_hs が無い）

public function test_registering_on_a_lot_taken_after_the_screen_opened_is_refused(): void
// 区画 5 を選ぶ → 送る前に契約 '平井の区画' を区画 5 に付ける → 送る
// assertErrorItem($html, 'この区画（5号地）は契約「平井の区画（山田 太郎 様）」に紐づいています。ほかの区画を選んでください。')
// 戻った画面を browserForm で組み直す → re_project_lot_id は ''（x-model の値が選択肢に無い形を残さない）・JS の computedLandCost は null（直す前は old の区画 5 から計算した値が出る）

public function test_saving_the_edit_screen_keeps_the_lot_even_if_taken_elsewhere(): void   // Review Focus 2
// 建売 HS-002 も区画 2 に付けた食い違い → HS-001 の編集画面をそのまま送る → flash '建売物件「HS-001」を更新しました。'・区画 2 のまま

public function test_a_hand_made_update_to_a_taken_lot_is_refused(): void
// HS-001 の編集画面のフォームの re_project_lot_id を区画 3 に書き換えて送る（付け替えは画面からはできない）
// → '…（3号地）は注文住宅「…」…'・区画 2 のまま
```

`PropertyScreensTest` の 2 か所（37・54 行の `'exclude_hs' => 1`）は外す。54 行の URL のアサートは `['project_id' => $project->id]` で見る。

- [ ] **Step 2: 落ちることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/Housing/Screens/ProjectLotPropertyTest.php`
Expected: FAIL（注文住宅・契約の区画が API に残る・登録が通る）。`test_saving_the_edit_screen_keeps_the_lot_even_if_taken_elsewhere` は直す前から緑でよい

- [ ] **Step 3: 上の Interfaces どおりに直す**

- [ ] **Step 4: 通ることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/Housing/Screens/ProjectLotPropertyTest.php tests/Feature/Housing/Screens/PropertyScreensTest.php tests/Feature/Housing/Screens/LandCostAutoTest.php tests/Feature/Housing/Screens/CustomOrderScreensTest.php tests/Feature/Housing/Screens/ProcurementLotPropertyTest.php tests/Feature/JsEchoClassificationTest.php`
Expected: PASS（`LandCostAutoTest` は `exclude_hs` を付けたまま API を叩くが、読まれないだけで結果は同じ）

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/Housing/PropertyController.php resources/views/housing/properties/_form.blade.php tests/Feature/Housing/Screens/PropertyScreensTest.php tests/Feature/Housing/Screens/ProjectLotPropertyTest.php
git commit -m "$(cat <<'EOF'
fix: 建売と住宅事業の区画の API で取られた分譲地の区画を出さない

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 4: 注文住宅の登録・編集・一覧の小窓

**Files:**
- Modify: `app/Http/Controllers/Housing/CustomOrderController.php`（`create()`・`edit()`・`validateOrder()` の `after()`・`updateStatus()`・`computedLandCost()`・`initialLotSelection()` を消す）
- Modify: `resources/views/housing/custom-orders/_form.blade.php`（`selectedLotId` の初期値・`fetchLots` の URL）
- Test: `tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php`（`HousingScreenTestCase` を継承）

**Interfaces:**
- Consumes: `ProjectLotClaims::housingSelection()`・`refusal()`（Task 1）、API の `current_custom_order_id`（Task 3）
- Produces:
  - `create()`・`edit()` は `$lotSelection = ProjectLotClaims::housingSelection(old('re_project_lot_id', 保存済み), 注文住宅か null)`
  - `computedLandCost(?HsCustomOrder $order, ?int $projectLotId, ?int $procurementLotId)` — 分譲地の区画は `$lotSelection['lotId']`
  - `_form`: `selectedLotId: {{ Js::from($lotSelection['lotId']) }}`。`fetchLots` の URL を組み立てる形にし、編集のときだけ `url += '&current_custom_order_id={{ (int) $o->id }}';`
  - `validateOrder()` の `after()`: 種別が分譲地区画で、`re_project_lot_id`・`land_source_type` に誤りが無いとき、`ProjectLotClaims::refusal($request->input('re_project_lot_id'), $current, $selfTakes)`（`$selfTakes` は今の土地の区画と同じ式。土地の確かめの早い return より前に置く）
  - `updateStatus()`: 「契約」をまたいで進めるとき、土地の区画の確かめのあとに `ProjectLotClaims::refusal($customOrder->re_project_lot_id, $customOrder, true)` → 断れば `response()->json(['success' => false, 'message' => $refusal], 422)`（errors は付けない）

- [ ] **Step 1: 落ちるテストを書く**

fixture: 分譲地 P の区画 2・3・4・5。区画 2 に建売 HS-001、区画 4 に見積りの注文住宅 CO-001（estimation）、区画 5 は空き。小窓は `ProcurementLotCustomOrderTest::changeStatusFromList()` と同じ形の helper を写す（`driveAlpine($html, 'changeStatus', …)` → `sendCaptured()` → 応答を JS に戻して alert を読む）。

```php
public function test_the_registration_screen_offers_only_free_lots(): void
// 登録画面で分譲地 P を選んだ JS の lots の id === ids(3, 4, 5)（建売の区画 2 は出ない・見積りの区画 4 は出る）

public function test_two_estimates_can_share_a_free_lot(): void                              // Review Focus 3
// 登録画面で区画 4 を選び、ステータス見積りのまま登録 → flash '注文住宅案件「CO-002」を登録しました。'・区画 4

public function test_an_estimate_cannot_newly_pick_a_lot_held_by_a_property(): void          // Review Focus 3
// CO-001 の編集画面のフォームの re_project_lot_id を区画 2 に書き換えて送る
// → 'この区画（2号地）は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの区画を選んでください。'・区画 4 のまま

public function test_the_edit_screen_api_keeps_the_orders_own_lot(): void
// CO-001 の編集画面で分譲地を選び直す JS の要求の URL に &current_custom_order_id={CO-001} が付く・応答の lots に区画 4 がある

public function test_moving_to_contracted_on_the_edit_screen_is_refused_if_the_lot_is_taken(): void
// 契約 '平井の区画' を区画 4 に付ける（見積りは区画を取らないので食い違いではない）→ CO-001 の編集画面でステータスを contracted にして送る
// → '…（4号地）は契約「平井の区画（山田 太郎 様）」…'・ステータスは estimation のまま
// 同じ画面をステータスを変えずに送る → flash '注文住宅案件「CO-001」を更新しました。'                              // Review Focus 2

public function test_the_list_popup_refuses_contracting_on_a_taken_lot(): void
// 契約 '平井の区画' を区画 4 に付ける → 一覧の小窓で contracted へ → 422・alert の文 === '…（4号地）は契約「平井の区画（山田 太郎 様）」…'・estimation のまま

public function test_the_list_popup_contracts_on_a_free_lot(): void
// 区画 4 にほかの取るものが無い → 一覧の小窓で contracted へ → 成功・ステータス contracted

public function test_a_contracted_order_moves_on_even_if_its_lot_is_taken_elsewhere(): void   // Review Focus 5
// CO-001 を contracted にしてから、建売 HS-002 を区画 4 にも付ける → 小窓で construction へ → 成功
// 編集画面をそのまま送る（土地は読み取り専用）→ 更新できる

public function test_the_returned_screen_does_not_select_the_taken_lot(): void
// 登録画面で区画 5 を選ぶ → 送る前に建売 HS-002 を区画 5 に付ける → 断られて戻った画面を composedForm で組み直す
// → re_project_lot_id は ''・JS の computedLandCost は null
```

- [ ] **Step 2: 落ちることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php`
Expected: FAIL（建売の区画が一覧に残る・取られた区画への保存と「契約」への進行が通る）。`test_two_estimates_can_share_a_free_lot`・`test_the_list_popup_contracts_on_a_free_lot`・`test_a_contracted_order_moves_on_even_if_its_lot_is_taken_elsewhere` は直す前から緑でよい

- [ ] **Step 3: 上の Interfaces どおりに直す**

- [ ] **Step 4: 通ることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php tests/Feature/Housing/Screens/CustomOrderScreensTest.php tests/Feature/Housing/Screens/ProcurementLotCustomOrderTest.php tests/Feature/Housing/Screens/LandCostAutoTest.php tests/Feature/Housing/Screens/CustomOrderEditBuyerTest.php tests/Feature/JsEchoClassificationTest.php`
Expected: PASS

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/Housing/CustomOrderController.php resources/views/housing/custom-orders/_form.blade.php tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php
git commit -m "$(cat <<'EOF'
fix: 注文住宅で取られた分譲地の区画を選ばせず契約へも進めない

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 5: 契約一覧から開く注文住宅の契約の編集

**Files:**
- Modify: `app/Http/Controllers/Housing/HsContractListController.php`（`editCustomOrder()`・`updateCustomOrder()` の `after()`）
- Modify: `resources/views/housing/contracts/edit-custom-order.blade.php`（`$reProjectLotIdValue`）
- Test: `tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php`（Task 4 のファイルに足す）

**Interfaces:**
- Consumes: `ProjectLotClaims::excludedLotIds()`・`refusal()`（Task 1）
- Produces:
  - `editCustomOrder()`: `$projectLots` = すべての区画（今どおり `with('project')->orderBy('id')`）から `ProjectLotClaims::excludedLotIds(その区画の分譲地の id 一覧, $hsCustomOrder)` を外したもの。`$projectLotId`（`old('re_project_lot_id', 保存済み)` が `$projectLots` にあればその id の文字・無ければ `''`）を画面へ渡し、画面の `$reProjectLotIdValue` はそれを使う（土地を読み取り専用で出す hidden は保存済みの値のまま）
  - `updateCustomOrder()` の `after()`: 種別が分譲地区画で、`re_project_lot_id`・`land_source_type` に誤りが無いとき、`ProjectLotClaims::refusal($request->input('re_project_lot_id'), $hsCustomOrder, false)`（土地の確かめの早い return より前）

- [ ] **Step 1: 落ちるテストを書く**

```php
public function test_the_contract_edit_offers_only_free_lots_and_the_current_one(): void
// 見積りの CO-001（区画 4）の契約の編集画面の re_project_lot_id の選択肢 === 空欄 + ids(3, 4, 5)（建売の区画 2 は出ない）

public function test_the_contract_edit_refuses_a_taken_lot(): void
// フォームの re_project_lot_id を区画 2 に書き換えて送る → '…（2号地）は建売物件「HS-001 平井 建売 1」…'・区画 4 のまま
// 戻った画面の re_project_lot_id は ''（x-model の値が選択肢に無い形を残さない）

public function test_the_contract_edit_keeps_a_held_lot_even_if_taken_elsewhere(): void      // Review Focus 2
// 契約の CO-002（区画 3）に、建売 HS-002 も区画 3 に付けた食い違い → 契約の編集画面をそのまま送る → flash '契約を更新しました。'
```

フォームは `ProcurementLotCustomOrderTest` の契約の編集と同じ形（`composedForm(…, 'customOrderEditForm', null, ['datePicker' => '', 'buyerSelect' => ''], $js)`）。

- [ ] **Step 2: 落ちることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php --filter contract_edit`
Expected: FAIL（区画 2 が選択肢に出る・保存が通る）。守りの 1 本は直す前から緑でよい

- [ ] **Step 3: 上の Interfaces どおりに直す**

- [ ] **Step 4: 通ることを確かめる**

Run: `.claude/plc/t.sh tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php tests/Feature/Housing/Screens/ProcurementLotCustomOrderTest.php tests/Feature/Housing/Screens/ContractScreensTest.php tests/Feature/Housing/Screens/LandLockTest.php tests/Feature/Housing/Screens/HousingBuyerChoiceTest.php`
Expected: PASS

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/Housing/HsContractListController.php resources/views/housing/contracts/edit-custom-order.blade.php tests/Feature/Housing/Screens/ProjectLotCustomOrderTest.php
git commit -m "$(cat <<'EOF'
fix: 契約一覧の注文住宅の契約の編集でも取られた区画を出さない

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 6: 全件テスト・ビューの lint・変異テスト

**Files:**
- Create（git の外）: `.claude/route-coverage-tools/mutate/mutate_plc.py`（main repo の `.claude/route-coverage-tools/mutate/mutate_rcb.py` を写し、表だけ替える）・結果 `results-project-lot-claims.{json,txt}`

- [ ] **Step 1: 全件テスト**

Run（裏で）: `.claude/plc/t.sh`
Expected: `OK (… tests, … assertions)`・警告なし

- [ ] **Step 2: コンパイル済みビューの lint**

Run: APP_KEY を環境変数で渡して php@8.3 の `artisan view:cache` → `storage/framework/views/*.php` をすべて `php -l` → `artisan view:clear`（docs/RULES.md Bug #26 の手順。scratchpad のスクリプトを絶対パスで起動する）
Expected: INVALID 0

- [ ] **Step 3: 土地のクラスが変わっていない**

Run: `git diff 13.x -- app/Support/ProcurementLotClaims.php app/Support/HousingProcurementLots.php`
Expected: 空

- [ ] **Step 4: 変異テスト（Bug #44 の作法。流す前に表の期待を書く）**

各変異は「狙った 1 か所を exact 置換 1 回 → `git diff --stat` が非空 → 関係するテスト（`tests/Feature/RealEstate` と `tests/Feature/Housing`）を流す → 落ちたテストの組と理由の 1 行目を記録 → `git checkout --` で戻す → `git status --porcelain` が空」。少なくとも次を当てる:

| id | 変異 | 落ちるはずのテスト |
|---|---|---|
| C0 | カナリア: `TAKEN` の文の「ほかの」を「別の」に | 断りの文を見るテスト全部 |
| K1 | 取るものから契約を外す | ProjectLotClaimsTest・契約の区画の断り |
| K2 | 注文住宅のステータスの絞りを外す（見積りも取る） | 見積りどうしの共有・見積りの区画が一覧に出る |
| K3 | `$except` を無視 | 自分を数えない・今の区画のまま保存（各画面） |
| K4 | `excludedLotIds()` が今の区画を残さない | 編集画面の選択肢・API の今の持ち主 |
| K5 | `refusal()` の「変えた」をいつも真に | 今の区画のまま保存（各画面） |
| K6 | `refusal()` が `$selfTakes` を見ない | 「契約」へ進む断り（編集画面・小窓） |
| K7 | 保存済みの区画を今の属性で読む | `test_the_held_lot_is_read_from_the_saved_value` |
| R1 | `lotOptions()` の除外を外す | 契約の API・登録画面の選択肢 |
| R2 | 契約の保存の断りを外す | 登録・編集の断り |
| R3 | 登録画面の `init()` の区画の外しを消す | 戻った画面 |
| R4 | 金額の空けを消す ／ 条件を外していつも空ける | 戻った画面の自動の金額 ／ 手で打った金額 |
| R5 | 編集画面の `init()` の区画の外しを消す | 編集画面の断りのあとの戻った画面 |
| H1 | API の除外を外す | 住宅事業の API・登録画面の選択肢 |
| H2 | API が `current_custom_order_id` を読まない | 注文住宅の編集画面の API |
| H3 | 建売の保存の断りを外す | 建売の登録・手組みの更新 |
| H4 | 建売の `_form` に `&exclude_hs=1` を戻す | 送った要求の URL |
| O1 | 注文住宅の保存の断りを外す | 見積りが取られた区画を選ぶ・「契約」へ進む |
| O2 | 注文住宅の保存の `$selfTakes` を false に | 編集画面で「契約」へ進む |
| O3 | 小窓の確かめを外す | 小窓の断り |
| O4 | 編集画面の fetch から今の持ち主を外す | 注文住宅の編集画面の API |
| L1 | `editCustomOrder()` の除外を外す | 契約の編集の選択肢 |
| L2 | `updateCustomOrder()` の断りを外す | 契約の編集の断り |
| L3 | `editCustomOrder()` が一覧に無い区画も選んだ値にする | 戻った画面 |

Expected: すべて期待どおり（等価は理由を表に書く）。穴が出たらテストを足して当て直す

- [ ] **Step 5: 記録とコミット**

計画書の末尾に「実測記録 — Task 6」（全件の本数・lint・変異の表と結果）を足してコミット（`docs: 分譲地の区画の変異テストの結果を記録する`）

---

### Task 7: 実ブラウザ

使い捨ての環境（main repo の `.claude/route-coverage-tools/browser/README.md` の手順。worktree に `.env` は作らない・作業場所でビルドした CSS）で、アプリ内のブラウザ（`mcp__Claude_Browser__*`。localhost）を使う。

- [ ] **Step 1:** 区画 3 つの分譲地で、1 つに建売・1 つに契約を付ける → 不動産の契約の登録・建売の登録・注文住宅の登録の区画の選択肢に、空いた区画だけが出る
- [ ] **Step 2:** 契約の登録画面で空いた区画を選んだあと、別のタブでその区画に建売を付けてから送る → 断りの文が全文で出て、区画は未選択・自動で入った金額は空・原価は残る
- [ ] **Step 3:** 注文住宅の一覧の小窓で、取られた区画の見積りを「契約」へ → alert に断りの文・ステータスは変わらない
- [ ] **Step 4:** 1440px・375px で `main` の横スクロール 0・断りの文は枠の中・コンソールのエラー 0
- [ ] **Step 5:** 計画書に「実測記録 — Task 7」を足してコミット（`docs: 分譲地の区画の実ブラウザの確認を記録する`）

---

### Task 8: 記録・最後の点検・本番反映の手順

- [ ] **Step 1:** 最新の 13.x で RULES の最後の Bug 番号を数える。通常の画面で起きる欠陥（契約前の建売の区画を不動産の契約で選べる）なので、Bug の行を 1 つ足す（番号は数えた次）。足すなら CLAUDE.md の「全 N 件」も直す
- [ ] **Step 2:** `docs/BACKLOG.md` に節「分譲地の区画にも「1 区画 1 件」を入れる」（直したこと・決めたこと・検証・範囲外・本番反映の手順）と、末尾の「バックログ完了状況」に 1 段落。`docs/ARCHITECTURE.md` の `re_project_lots` の行に「付けられるのは契約・建売・契約以降の注文住宅のうち 1 件（`ProjectLotClaims`）」
- [ ] **Step 3:** コミット（`docs: 分譲地の区画の「1 区画 1 件」を記録する`）
- [ ] **Step 4:** 別の担当（いちばん強いモデル・読み取りだけ）に枝全体（`13.x..HEAD`）を点検してもらい、Critical・Important を直す
- [ ] **Step 5:** 本番反映の手順を利用者に出して承認を待つ（DB 変更なし・新しいクラスあり）: 本番の読み取り（変わるファイルの md5・`laravel.log` が Nov 18 01:45 のまま・重なり 0 件）→ `ExitWorktree(keep)` → main repo で `git checkout 13.x && git merge --ff-only project-lot-claims` → main repo の cwd で `composer dump-autoload --no-dev --optimize` → `./deploy.sh` → 反映後の読み取り。各段は利用者の言葉で承認を取る（push は「push して」のときだけ）

---

## 実測記録 — Task 6

### Step 1〜3（b94302a9）

- 全件: **OK (5907 tests, 71742 assertions)**・4 分 03 秒・183.50 MB・警告なし（`.claude/plc/t.sh`）
- コンパイル済みビュー: **329 本 / INVALID 0**
- 土地のクラス: `git diff 13.x -- app/Support/ProcurementLotClaims.php app/Support/HousingProcurementLots.php` は空

### Step 4: 変異テスト

- 実行役: `.claude/route-coverage-tools/mutate/mutate_plc.py`（git の外。main repo の `mutate_rcb.py` を写して表を替えた）。流したテストは `tests/Feature/RealEstate` と `tests/Feature/Housing`（1264 本）
- 作法（docs/RULES.md Bug #44）: 狙った 1 か所を exact 置換 1 回（置換前の文字がファイルにちょうど 1 回あることを確かめる）→ `git diff --stat` が非空 → テストを流す → 落ちたテストの組と理由を表の期待と突き合わせる → `git checkout --` で戻す → `git status --porcelain` が空。期待は流す前に書いた
- 結果: `results-project-lot-claims.{json,txt}`（1 回目・31 通り・2689 秒）・`results-project-lot-claims.rerun-K4-K5.{json,txt}`（K4・K5 の当て直し）
- 1 回目: 31 通りのうち 29 通りが期待どおり（MATCH）・2 通り（K4・K5）が DIFF。DIFF はどちらも、表に書いていない `LandCostAutoTest` の 4 本も落ちた（EXTRA）だけで、表の期待のテストはすべて期待の理由で落ちていた＝**期待の書き漏れ**。`LandCostAutoTest` は同じ分譲地の区画に建売と注文住宅を付けた食い違いのデータで画面を開くテストで、変異で今の区画が選択肢から外れる（K4）・今の区画のままの保存が断られる（K5）ので落ちる＝変異の効き方として正しい。期待に 4 本ずつ足して K4・K5 だけ当て直し、2 通りとも MATCH（K4 8 本・K5 12 本。流したあと `git status --porcelain` は空）
- **穴（緑のまま通った変異）は 0・等価の変異は 0**。テストは足していない

| id | 変異 | 落ちたテスト（本数） | 結果 |
|---|---|---|---|
| C0 | カナリア: `TAKEN` の文の「ほかの」を「別の」に | 断りの文を見るテスト 20 本（ProjectLotClaimsTest 5・契約の画面 5・注文住宅 7・建売 3） | MATCH |
| K1 | 取るものから不動産の契約を外す（`whereRaw('1 = 0')`） | 10 本（ProjectLotClaimsTest 5・契約の API と登録画面の選択肢・注文住宅の「契約」へ進む断りと小窓・建売の登録の断り） | MATCH |
| K2 | 注文住宅のステータスの絞りを外す（見積りも取る） | 14 本（ProjectLotClaimsTest 6・見積りどうしの共有・登録画面の選択肢・住宅事業の API） | MATCH |
| K3 | `takers()` が `$except`（自分）を除かない | 2 本（ProjectLotClaimsTest の「自分を数えない」「名前の出し方」） | MATCH（※1） |
| K4 | `excludedLotIds()` が今の区画を残さない | 8 本（ProjectLotClaimsTest・契約の編集画面・注文住宅の 2 本・LandCostAutoTest 4） | DIFF → 期待を直して MATCH |
| K5 | `refusal()` の「変えた」をいつも真に | 12 本（ProjectLotClaimsTest 2・契約の編集画面・注文住宅 4・建売の編集・LandCostAutoTest 4） | DIFF → 期待を直して MATCH |
| K6 | `refusal()` が `$selfTakes` を見ない | 3 本（ProjectLotClaimsTest・注文住宅の編集画面と小窓の「契約」へ進む断り） | MATCH |
| K7 | 保存済みの区画を今の属性（`getAttribute`）で読む | 1 本（`test_the_held_lot_is_read_from_the_saved_value`） | MATCH |
| R1 | `lotOptions()` が取られた区画を外さない | 5 本（契約の API・登録画面の選択肢・戻った画面・編集画面 2） | MATCH |
| R2 | 契約の保存の断り（分譲地の区画）を外す | 6 本（登録・戻った画面・打った金額・JSON の float・`+` 付き・編集の断り） | MATCH |
| R3 | 登録画面の `init()` で一覧に無い区画を外さない | 2 本（戻った画面の 2 本） | MATCH |
| R4a | 登録画面の `init()` で自動で入れた土地の契約額を空にしない | 1 本（`test_the_returned_screen_drops_the_taken_lot_and_its_auto_amount`） | MATCH |
| R4b | 登録画面の `init()` で土地の契約額をいつも空にする | 1 本（`test_a_typed_land_amount_survives_the_refusal`） | MATCH |
| R5 | 編集画面の `init()` で一覧に無い区画を外さない | 1 本（`test_the_edit_refuses_switching_to_a_taken_lot`） | MATCH |
| H1 | 住宅事業の区画の API が取られた区画を外さない | 8 本（API・登録画面の選択肢・今の持ち主・読めない持ち主 3・建売の登録の往復） | MATCH |
| H2 | API が `current_custom_order_id` を読まない | 1 本（`ProjectLotPropertyTest::test_the_api_keeps_the_current_owners_lot`） | MATCH（※2） |
| H3 | 建売の保存の断り（分譲地の区画）を外す | 3 本（登録の断り・手組みの更新 2） | MATCH |
| H4 | 建売の `_form` の区画の fetch に `&exclude_hs=1` を戻す | 2 本（登録画面の選択肢・建売の登録の往復） | MATCH |
| O1 | 注文住宅の保存の断り（分譲地の区画）を外す | 4 本（見積りが取られた区画を新しく選ぶ・手組み・「契約」へ進む・戻った画面） | MATCH |
| O2 | 注文住宅の保存の `$selfTakes` を false に | 1 本（編集画面で「契約」へ進む断り） | MATCH |
| O3 | 一覧の小窓の確かめを外す | 1 本（小窓の断り） | MATCH |
| O4 | 注文住宅の編集画面の fetch から今の持ち主を外す | 1 本（`test_the_edit_screen_api_keeps_the_orders_own_lot`） | MATCH |
| L1 | `editCustomOrder()` が取られた区画を外さない | 2 本（契約の編集の選択肢・断り） | MATCH |
| L2 | `updateCustomOrder()` の断り（分譲地の区画）を外す | 2 本（契約の編集の断り・手組み） | MATCH |
| L3 | `editCustomOrder()` が一覧に無い区画も選んだ値にする | 2 本（JsEmbeddingTest の戻った画面・契約の編集の断り） | MATCH |
| S1 | 不動産の契約（分譲地）の `lot_id` の規則から `integer` を外す | 1 本（`test_a_non_integer_lot_id_cannot_bypass_the_claim_check`） | MATCH |
| S2 | 建売の `re_project_lot_id` の規則から `integer` を外す | 1 本（手組みの更新の「a decimal」） | MATCH |
| S3 | 注文住宅の `re_project_lot_id` の規則から `integer` を外す | 1 本（手組みの編集の「a decimal」） | MATCH |
| S4 | 契約一覧の注文住宅の契約の編集の `re_project_lot_id` の規則から `integer` を外す | 1 本（手組みの契約の編集の「a decimal」） | MATCH |
| S5 | `refusal()` が区画の id を `digits()` で読む | 7 本（`+` 付きの id のテスト 5・JSON の float のテスト 2） | MATCH |
| S6 | `idAsIntegerRuleReads()` が int と文字のほか（float・true）を読まない | 2 本（JSON の型のテスト 2。`+` 付きのテストは緑のまま） | MATCH |

※1 K3 は画面のテストでは落ちない（画面では等価）。保存で断るのは「区画を変えた」か「『契約』へ進む」ときだけで、そのとき自分は新しい区画を DB でまだ持っていない（「契約」へ進む注文住宅は保存済みのステータスが見積りなので取るものに入らない）。そのため自分を数えても結果が変わらない。単体のテスト 2 本だけが止める（守りの重ね）。
※2 H2 を止めるのは建売の画面のテストの 1 本だけ。注文住宅の編集画面の API のテスト（`test_the_edit_screen_api_keeps_the_orders_own_lot`）は送った URL を見るので O4 を止めるが、API が今の持ち主を読むかは見ない（Task 4 の後回しの小さな指摘のまま）。

## 実測記録 — Task 7（2026-11-30・アプリ内のブラウザ）

使い捨ての環境: main repo の `.claude/route-coverage-tools/browser/demo.sqlite` の写しを scratchpad に置き、2026-11-26 の手順で後から足された表と列を足して `artisan migrate --force`（決裁の 3 本）。作業場所に `.env` は無いことを起動のスクリプトが確かめる。CSS は main repo のビルドへのリンク（この枝で新しい Tailwind のクラスは足していない）。確かめたあと、仮のログインのルートとリンクを外し、作業ツリーは空。

データ: 平井分譲地の区画 3 つ（どれも販売中）。1 号地に建売 HS-901・2 号地に不動産の契約・3 号地は空き。注文住宅 CO-901 は見積りで 1 号地。

| Step | 確かめたこと | 結果 |
|---|---|---|
| 1 | 不動産の契約の登録（分譲地）・建売の登録・注文住宅の登録で、平井分譲地を選んだときの区画の選択肢 | 3 画面とも 3 号地だけ（契約の画面は「区画3（18,300,000円）」・住宅事業の 2 画面は「3号地（203㎡）— 販売中」） |
| 2 | 契約の登録で 3 号地を選ぶ（土地の契約額 18,300,000・原価 33,334 が自動で入る）→ 送る前に建売 HS-902 を 3 号地に付ける → 「登録する」 | 入力エラーに「この区画（3号地）は建売物件「HS-902 田中の建売」に紐づいています。ほかの区画を選んでください。」が全文で出る・区画は未選択・土地の契約額は空・原価は 33,334 のまま・分譲地と契約種別は残る・契約は増えない |
| 3 | 注文住宅の一覧の小窓で CO-901（見積り・1 号地）を「契約」へ | 確認のあと alert に「この区画（1号地）は建売物件「HS-901 確認の家」に紐づいています。ほかの区画を選んでください。」・ステータスは見積りのまま（DB も） |
| 4 | Step 2 の戻った画面を 375px と 1440px で・3 つの登録画面を 375px と 1440px の iframe で | `main` の横スクロール 0（8 通りすべて）・断りの文は入力エラーの枠の中（375px で文の右端 335 ／ 枠 359）・コンソールのエラーは Step 3 で意図した 422 の 1 件だけ |

⚠ Step 3 の alert と確認は、画面の `window.alert`・`window.confirm` を差し替えて文を読んだ（ブラウザの小窓が自動で閉じられるため）。差し替えたのは表示の関数だけで、送る要求と応答は画面の JS のまま。
