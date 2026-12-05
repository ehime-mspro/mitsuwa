# 区画の無い仕入れ案件にも「1 件だけ」を入れる 実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 区画の無い仕入れ案件（区画をまだ足していない土地・中古戸建など）に付けられる「取るもの」を 1 件だけにし、ステータスを区画の「成約」と同じきっかけで動かす。

**Architecture:** 判定は `App\Support\ProcurementLotClaims` に区画の無い案件用のメソッドを足して 1 か所に置き（取るものの顔ぶれ・名前の形・保存済みの値の読み方を区画の判定と共用）、選択肢・保存の断り・ステータスの連動・手でのステータス変更がすべてそれを読む。ステータスを動かす処理は `ReProcurement` の static メソッドにまとめ、不動産の契約の `settleProcurement()` を置き換えて住宅事業からも呼ぶ（Bug #41）。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade + Alpine.js 3 / PHPUnit（SQLite のテスト用スキーマ）

**Spec:** `docs/superpowers/specs/2026-12-04-landless-procurement-claims-design.md`（利用者の承認 2026-12-04）

## Global Constraints

- 「区画の無い仕入れ案件」＝その案件の `re_procurement_lots` が今 0 件。区画が 1 つでもあれば今の区画の決まりで動く（変えない）
- 「取るもの」＝不動産の契約（`procurement_id` あり・契約のステータスは見ない）・建売（土地元の種別が `procurement`・契約の前から）・契約以降の注文住宅（`CustomOrderStatus::isContractedOrLater()`）。見積り以前の注文住宅は取らない
- 「売れたことにするもの」＝不動産の契約・契約のある建売（`whereHas('contract')`）・契約以降の注文住宅
- 保存の断りの文（逐語）: `この仕入れ案件は:takerに紐づいています。ほかの仕入れ案件を選んでください。`（`:taker` は `takerLabel()` と同じ形＝契約「…（… 様）」・建売物件「HS-001 …」・注文住宅「CO-001 …」）
- 手でのステータス変更の新しい文（逐語）: `この仕入れ案件は建売・注文住宅の契約に使われているため、ステータスは「販売済」から変えられません。建売の契約を削除するか、注文住宅を「見積り」以前に戻すと「販売中」に戻ります。`
- 不動産の契約の登録画面の注記（逐語・新）: `※ ステータスが「販売中」で、契約・建売・注文住宅に使われていない案件と、空いている区画のある土地を表示`
- 不動産の契約どうしの今の断り（`unique:re_contracts,procurement_id`・文「この仕入れ案件にはすでに契約があります。契約の一覧で確かめてください。」）と `STATUS_LOCKED_BY_CONTRACT` の文は変えない
- 今持っている仕入れ案件をそのまま保存するだけなら、ほかに取られていても断らない（Bug #130）。持ち主の「今」は `getRawOriginal()` で読む
- 番号の読み方: 入力は `IntegerRuleId::read()`、保存済みは `ProcurementLotClaims` の `digits()`（区画の判定と同じ）
- DB 変更なし・ロック／一意の索引は足さない・本番のデータは書き換えない
- 区画のある土地の決まり（区画の選択・1 区画 1 件・`syncStatusFromLots()`・Bug #145 のステータスの歯止め）、分譲地の区画の決まり、Bug #142（契約済みの土地は読み取り専用）、Bug #146（区画を足すときつなぐ）は変えない
- `resources/views/approvals/` は触らない
- テストのコマンド（以下 `$PHPUNIT` と書く。作業場所の cwd で）: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations`
- 送る値は描いた画面のフォームを分解して作る（Bug #47）。小窓は画面の JS が組んだ要求を送る。「古い画面」は、取られていない状態で画面を描いてフォームを組み、そのあとで取るものを作ってから送る
- コミットは Conventional Commits（件名は日本語・72 文字以内・句点なし）。末尾に空行のあと `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`。`git stash`・`--no-verify` は使わない

## Review Focus

1. 食い違ったデータ（区画の無い案件に取るものが 2 件）でも、今持っている案件のまま何も変えずに保存できる（不動産の契約の編集・建売の編集・注文住宅の編集・契約一覧から開く注文住宅の契約の編集）→ Task 3・Task 4 に守りのテスト
2. 見積りの注文住宅は取らない: 同じ案件に何件でも付けたままにできるが、取られた案件を新しく選ぶ・見積りのまま「契約」へ進めるのは断る → Task 4
3. 手で組んだ番号の書き方（`'+N'`・JSON の本文の `true`・配列）で断りをすり抜けない → Task 1（単体）と Task 4（建売の画面で `'+N'`）
4. 不動産の契約どうしは今の `unique` の文だけが出て、新しい断りを同じ欄に重ねない → Task 3
5. 売れたことにするものが残っているあいだは、1 件を外しても「販売中」に戻さない（今ある食い違ったデータ） → Task 2

---

### Task 1: 区画の無い仕入れ案件の判定

**Files:**
- Modify: `app/Support/ProcurementLotClaims.php`
- Test: `tests/Feature/RealEstate/LandlessProcurementClaimsTest.php`（新規。`Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase` を継承）

**Interfaces:**
- Consumes: 既存の `takerLabel()` の名前の組み立て（`DeletionBlockers::assemble()`）・`contractedOrderStatuses()`・`savedProcurementId()`・`digits()`・`IntegerRuleId::read()`
- Produces（すべて `public static`）:
  - `const PROCUREMENT_TAKEN = 'この仕入れ案件は:takerに紐づいています。ほかの仕入れ案件を選んでください。'`
  - `takenProcurementIds(array $procurementIds, ReContract|HsProperty|HsCustomOrder|null $except = null): array` — 指定した案件のうち、区画が 0 件で取るものが付いている案件の id（int・重なりなし・昇順）。`$except` 自身は数えない
  - `procurementTakerLabel(int $procurementId, ReContract|HsProperty|HsCustomOrder|null $except = null): ?string` — 取っているものの名前（`takerLabel()` と同じ形。無ければ null）
  - `procurementRefusal(mixed $procurementId, ReContract|HsProperty|HsCustomOrder|null $current, bool $selfTakes): ?string` — 断りの文か null
  - `hasSoldTaker(int $procurementId, ReContract|HsProperty|HsCustomOrder|null $except = null): bool` — 売れたことにするものがあるか（区画の有無は見ない。呼ぶ側が区画の無い案件でだけ使う）
  - private `procurementTakers(array $procurementIds, $except): array{0: Builder, 1: Builder, 2: Builder}` — [契約, 建売, 契約以降の注文住宅] の問い合わせ（`takers()` と同じ形。建売・注文住宅は `land_source_type = procurement`）

- [ ] **Step 1: 落ちるテストを書く**

`setUp()` で次を作る（`procurement()` は中古戸建・`landProcurement()` は土地。どれも区画 0 件。`#lotted` だけ区画 1 つ）:
`$free`（何も付いていない）・`$byContract`（不動産の契約 1）・`$byProperty`（契約の前の建売 1）・`$byPropertyContract`（契約のある建売 1）・`$byEstimate`（見積りの注文住宅 1）・`$byOrder`（契約の注文住宅 1）・`$lotted`（区画 1 つ・区画を選んでいない契約 1＝#21 の形）。
契約・建売・注文住宅の作り方は `tests/Feature/RealEstate/ProcurementLotClaimsTest.php` の `contractOn` / `propertyOn` / `orderOn` と同じ形（`re_procurement_lot_id` は null）。

テスト（名前とアサーション）:
- `test_taken_procurements_are_the_lotless_ones_with_a_taker`: `takenProcurementIds([全部の id])` が `[$byContract, $byProperty, $byPropertyContract, $byOrder]` の id の昇順（`$free`・`$byEstimate`・`$lotted` は入らない）
- `test_the_owner_itself_is_not_counted`: `takenProcurementIds([$byProperty->id], その建売)` が `[]`
- `test_the_taker_label_has_the_same_form_as_the_lot_one`: 契約は `'契約「勝山の家（山田 太郎 様）」'`・建売は `'建売物件「HS-001 平井 建売 1」'` の形（`takerLabel()` のテストの期待値と同じ組み立て）・注文住宅は `'注文住宅「CO-001 …」'`・`$free` は null
- `test_choosing_a_taken_procurement_is_refused`: `procurementRefusal($byProperty->id, null, false)` が `'この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。'`（全文）
- `test_ids_are_read_like_the_integer_rule`: `'+' . $byProperty->id`・`(string) $byProperty->id . ' '` 相当（`IntegerRuleId::read()` が読む形）・JSON の `true`（id が 1 の案件で）が断られ、`'abc'`・`['1']`・`null`・`$lotted->id`・無い id・`$free->id` は null
- `test_keeping_the_current_procurement_is_not_refused`: 同じ案件にもう 1 件の建売を足した食い違ったデータで、`procurementRefusal(その案件, 1 件目の建売, false)` が null
- `test_changing_to_a_taken_procurement_is_refused_for_an_owner`: `$free` に付いた建売が `$byOrder->id` へ替えると断る
- `test_an_estimate_entering_contract_is_refused_only_with_self_takes`: `$byProperty` に付けた見積りの注文住宅で `procurementRefusal($byProperty->id, 見積り, false)` は null・`true` は断る
- `test_sold_takers`: `hasSoldTaker` が `$byContract`・`$byPropertyContract`・`$byOrder` で true、`$byProperty`・`$byEstimate`・`$free` で false、`hasSoldTaker($byOrder->id, その注文住宅)` が false

- [ ] **Step 2: 落ちることを確かめる**

Run: `$PHPUNIT tests/Feature/RealEstate/LandlessProcurementClaimsTest.php`
Expected: FAIL（`Call to undefined method …takenProcurementIds()` などメソッドが無い）

- [ ] **Step 3: 実装する**

`ProcurementLotClaims` に上の Interfaces のメソッドを足す。区画の有無は `whereDoesntHave('lots')`（`ReProcurement::lots()`）か `ReProcurementLot` の存在で見る。`procurementRefusal()` は区画の `refusal()` と同じ流れ: id を `IntegerRuleId::read()` で読む → 読めない・案件が無い・区画がある → null → `$changed = $current === null || ! $current->exists || self::savedProcurementId($current) !== $id` → `! $changed && ! $selfTakes` なら null → 名前が null なら null → `strtr(self::PROCUREMENT_TAKEN, [':taker' => $label])`。`$except` の除き方は `takers()` と同じ。クラスの docblock に区画の無い案件の決まりを 3 行で足す（設計書の名前を書く）。

- [ ] **Step 4: 通ることを確かめる**

Run: `$PHPUNIT tests/Feature/RealEstate/LandlessProcurementClaimsTest.php tests/Feature/RealEstate/ProcurementLotClaimsTest.php`
Expected: OK

- [ ] **Step 5: コミット**

```bash
git add app/Support/ProcurementLotClaims.php tests/Feature/RealEstate/LandlessProcurementClaimsTest.php
git commit -m "feat: 区画の無い仕入れ案件の取り手を判定する

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: ステータスの連動と手でのステータス変更

**Files:**
- Modify: `app/Models/ReProcurement.php`（`settleFromTakers()`・`settleForHousing()`・`STATUS_LOCKED_BY_HOUSING`・`statusRefusal()`）
- Modify: `app/Http/Controllers/RealEstate/ReContractController.php`（`settleProcurement()` の 3 か所の呼び出しを置き換え、メソッドを消す）
- Modify: `app/Http/Controllers/Housing/ContractController.php`（`updateLotStatusOnSold()`）
- Modify: `app/Models/HsProperty.php`（`releaseLots()`）
- Modify: `app/Http/Controllers/Housing/CustomOrderController.php`（`syncLotStatus()`・`releaseLot()`）
- Test: `tests/Feature/Housing/Screens/LandlessProcurementStatusTest.php`（新規。`HousingScreenTestCase` を継承）
- Test: `tests/Feature/RealEstate/Screens/ProcurementContractLockTest.php`（手でのステータス変更の節を足す）

**Interfaces:**
- Consumes: Task 1 の `ProcurementLotClaims::hasSoldTaker()`
- Produces:
  - `public static function settleFromTakers(int $procurementId, ReContract|HsProperty|HsCustomOrder|null $leaving = null): void` — 区画のある案件は `syncStatusFromLots()`、区画の無い案件は `hasSoldTaker($procurementId, $leaving)` なら販売済・でなければ販売中（クエリビルダで更新＝`settleProcurement()` と同じ。戻る先は覚えない）
  - `public static function settleForHousing(HsProperty|HsCustomOrder $owner, bool $leaving): void` — 保存済みの土地元の種別が `procurement`・`re_procurement_id` あり・`re_procurement_lot_id` が空のときだけ `settleFromTakers(id, $leaving ? $owner : null)`。ほかは何もしない
  - `public const STATUS_LOCKED_BY_HOUSING`（Global Constraints の新しい文）

- [ ] **Step 1: 落ちるテストを書く**

`LandlessProcurementStatusTest`（`procurement()`＝中古戸建・決済完了で作る。区画 0 件）:
- `test_registering_a_building_contract_marks_the_procurement_sold`: 案件を土地元にした建売を作り、建売の契約の登録画面（`housing.contracts.create`）のフォームを `browserForm`＋`chooseBuyer` で組んで送る → 案件のステータス `sold`
- `test_deleting_the_building_contract_returns_it_to_selling`: 契約のある建売（`contract()`）・案件は `sold` → 建売の詳細画面の契約の削除フォーム（`HousingDeleteTransactionTest::deleteFrom` の形）を送る → `selling`
- `test_deleting_a_contracted_building_returns_it_to_selling`: 契約のある建売を建売の詳細画面の削除フォームで消す → `selling`
- `test_a_custom_order_entering_and_leaving_contract_moves_the_status`: 見積りの注文住宅を一覧の小窓で「契約」へ（`ProcurementLotCustomOrderTest::changeStatusFromList` の形）→ `sold`、「見積り」へ戻す → `selling`
- `test_deleting_a_contracted_custom_order_returns_it_to_selling`: 契約の注文住宅を詳細画面の削除フォームで消す → `selling`
- `test_a_building_before_contract_does_not_move_the_status`: 契約の前の建売を登録画面から登録・詳細画面から削除しても `settled` のまま
- `test_it_stays_sold_while_another_sold_taker_remains`（Review Focus 5）: 食い違ったデータ＝同じ案件に契約のある建売 2 件（案件は `sold`）→ 1 件の契約を削除しても `sold`。もう 1 件も削除すると `selling`
- `test_a_real_estate_contract_deleted_beside_a_building_contract_keeps_it_sold`: 同じ案件に不動産の契約（`ContractProcurementLotTest::contractOn` の形）と契約のある建売（食い違ったデータ）→ 不動産の契約を詳細画面の削除フォームで消しても `sold`
- `test_a_lotted_land_is_left_to_its_lots`: 区画のある土地（区画 1 つ・販売中）を土地元に区画を選んで建売の契約を登録 → 区画が成約・案件は区画から集約（今と同じ動き。区画の無い分岐に入らないこと）

`ProcurementContractLockTest` に節「建売・注文住宅の契約」（一覧の小窓と編集画面の両方。今ある `chooseOnList` / `editForm` の形）:
- `test_a_procurement_used_by_a_building_contract_cannot_leave_sold`: 区画の無い案件（`sold`）に契約のある建売 → 「販売中」は断られ、文は `ReProcurement::STATUS_LOCKED_BY_HOUSING` の全文
- `test_a_procurement_used_by_a_contracted_order_cannot_leave_sold`: 契約の注文住宅で同じ
- `test_a_building_before_contract_does_not_lock_the_status`: 契約の前の建売だけなら「販売中」へ変えられる
- `test_a_real_estate_contract_keeps_the_old_message`: 不動産の契約と契約のある建売の両方があるときは今の `STATUS_LOCKED_BY_CONTRACT` の文

- [ ] **Step 2: 落ちることを確かめる**

Run: `$PHPUNIT tests/Feature/Housing/Screens/LandlessProcurementStatusTest.php tests/Feature/RealEstate/Screens/ProcurementContractLockTest.php`
Expected: FAIL（ステータスが `settled` / `selling` のまま・断りが出ない。`STATUS_LOCKED_BY_HOUSING` が無い）。`test_a_building_before_contract_does_not_move_the_status`・`test_a_lotted_land_is_left_to_its_lots`・`test_a_building_before_contract_does_not_lock_the_status`・`test_a_real_estate_contract_keeps_the_old_message` は守りなので緑のままでよい

- [ ] **Step 3: 実装する**

- `ReProcurement` に `settleFromTakers()`・`settleForHousing()`・`STATUS_LOCKED_BY_HOUSING` を足す。`statusRefusal()` の区画の無い分岐を「販売済へ → null ／ 不動産の契約がある → `STATUS_LOCKED_BY_CONTRACT` ／ `ProcurementLotClaims::hasSoldTaker($this->id)` → `STATUS_LOCKED_BY_HOUSING` ／ ほか → null」に（docblock の区画の無い案件の行も直す）
- `ReContractController`: `markLotSoldOnStore()`・`update()`・`destroy()` の `settleProcurement(…)` を `ReProcurement::settleFromTakers(…)` に置き換え（どれも DB を変えたあとで呼ぶので `$leaving` は渡さない）、`settleProcurement()` を消す。⚠ `update()` は付け替えのときだけ旧・新の両方を呼ぶ今の形を保つ。呼び出しは `$contract->update(...)` と別の文に置く（`ContractModelEventPathTest` の誤検出の向き）
- `Housing\ContractController::updateLotStatusOnSold()` の最後で `ReProcurement::settleForHousing($property, false)`
- `HsProperty::releaseLots()` の最後で `ReProcurement::settleForHousing($this, true)`（⚠ `PropertyController::destroy()` は契約の行がまだある時点で呼ぶので `$leaving` が要る）
- `CustomOrderController::syncLotStatus()`: 契約へ進んだとき `settleForHousing($order, false)`・戻ったとき `settleForHousing($order, true)`。`releaseLot()`: `settleForHousing($order, true)`

- [ ] **Step 4: 通ることを確かめる**

Run: `$PHPUNIT tests/Feature/Housing tests/Feature/RealEstate`
Expected: OK（`ContractModelEventPathTest` を含む）

- [ ] **Step 5: コミット**

```bash
git add app/Models/ReProcurement.php app/Models/HsProperty.php app/Http/Controllers/RealEstate/ReContractController.php app/Http/Controllers/Housing/ContractController.php app/Http/Controllers/Housing/CustomOrderController.php tests/Feature/Housing/Screens/LandlessProcurementStatusTest.php tests/Feature/RealEstate/Screens/ProcurementContractLockTest.php
git commit -m "feat: 区画の無い仕入れ案件のステータスを建売と注文住宅の契約で動かす

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: 不動産の契約の選択肢・保存・戻った画面

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ReContractController.php`（`procurementChoices()`・`validateContract()` の `after()`・`create()`／`edit()` の渡す値・`getProcurementCost()` の原価の計算を private `procurementCostAmount()` へ）
- Modify: `resources/views/realestate/contracts/create.blade.php`（注記・JS の `init()`）
- Modify: `resources/views/realestate/contracts/edit.blade.php`（JS の `init()`）
- Modify: `tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php:33`（`NOTE` を新しい注記に）
- Test: `tests/Feature/RealEstate/Screens/ContractLandlessProcurementTest.php`（新規。`RealEstateScreenTestCase` を継承）

**Interfaces:**
- Consumes: Task 1 の `takenProcurementIds()`・`procurementRefusal()`
- Produces:
  - `private function procurementCostAmount(ReProcurement $procurement): int`（原価の行の確定額か見込み額の合計。`getProcurementCost()` の `cost_amount` と同じ値）
  - ビューへ渡す `procurementIds`（選択肢に出す案件の id の文字の配列）と `procurementAuto`（`['name' => ?string, 'address' => ?string, 'cost' => ?string]`。`old('procurement_id'[, 保存済み])` の案件の物件名・所在地と、区画の無い案件のときだけ原価。案件が無ければどれも null）

- [ ] **Step 1: 落ちるテストを書く**

データ: `procurement()`（中古戸建・販売中）を土地元にした建売・契約の注文住宅・見積りの注文住宅を作る形と、`landProcurement()`（区画 0 件）。買主は `buyer()`。登録画面のフォームは `browserForm`（`contractForm` の関数名。今ある `ContractProcurementLotTest` の組み方）で、種別 `procurement_house` / `procurement_land` を選び仕入れ案件を選ぶ。

- `test_a_procurement_taken_by_a_building_is_not_offered`: 案件に契約の前の建売 → 登録画面の仕入れ案件の `<select name="procurement_id">` の選択肢にその id が無い。契約の注文住宅・区画の無い土地の建売でも同じ（3 データ）
- `test_an_estimate_does_not_take_the_procurement`: 見積りの注文住宅だけの案件は選択肢に出る
- `test_the_note_names_buildings_and_orders`: 登録画面に新しい注記の全文
- `test_saving_from_a_stale_screen_is_refused`: 何も付いていない案件で登録画面のフォームを組む → 建売をその案件に作る → 送る → 入力エラーの箱に `この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。`（`assertErrorItem`）・契約は増えない
- `test_a_real_estate_contract_keeps_the_unique_message_alone`（Review Focus 4）: 古い画面から、不動産の契約と建売の両方が付いた案件（食い違ったデータ）へ送る → `この仕入れ案件にはすでに契約があります。契約の一覧で確かめてください。` が出て、新しい断りの文は出ない
- `test_the_edit_screen_keeps_the_current_procurement`（Review Focus 1）: 契約の付いた案件に、あとから建売も付いた食い違ったデータ → 契約の編集画面の選択肢に今の案件があり、描いたフォームをそのまま送ると保存できる（`契約情報を更新しました。`）
- `test_moving_to_a_taken_procurement_on_edit_is_refused`: 編集画面で建売に取られた別の案件へ替えて送ると断る（古い画面の形）
- `test_the_returned_screen_drops_the_taken_procurement`: 古い画面から断られて戻った画面を `browserForm` で組む → `procurement_id`・`property_name`・`address`・`cost_amount` が `''`、手で打った `contract_amount_land` は残る（直す前は「x-model の値が選択肢に無い」で道具が止まる）
- `test_the_returned_edit_screen_drops_a_taken_procurement`: 編集画面で別の案件へ替えて断られて戻った画面も同じ（今の案件へは戻さず空）

- [ ] **Step 2: 落ちることを確かめる**

Run: `$PHPUNIT tests/Feature/RealEstate/Screens/ContractLandlessProcurementTest.php`
Expected: FAIL（選択肢に出る・保存される・注記が古い・戻った画面で道具が「x-model の値が選択肢に無い」で止まる）。`test_an_estimate_does_not_take_the_procurement`・`test_a_real_estate_contract_keeps_the_unique_message_alone`・`test_the_edit_screen_keeps_the_current_procurement` は守りなので緑のままでよい

- [ ] **Step 3: 実装する**

- `procurementChoices()`: 「販売中」の絞り込みから `->where(fn ($free) => $free->has('lots')->orWhereDoesntHave('contracts'))` を外し、取ったあとで区画の無い候補を `takenProcurementIds(区画の無い候補の id, $current)` で外す（今の案件 `$current?->procurement_id` は残す）。区画のある土地の扱いは変えない
- `validateContract()` の `after()`: 今の区画の断りのあとに、仕入れ系で `procurement_id`・`procurement_lot_id` に誤りが無いときだけ `procurementRefusal($request->input('procurement_id'), $current, false)` を `procurement_id` に足す（今の早期 return の守りをそのまま使う）
- `create()`／`edit()`: `procurementIds`・`procurementAuto` を渡す（`edit()` は `old('procurement_id', $contract->procurement_id)`）。原価は `procurementCostAmount()` を `getProcurementCost()` と共用
- 両ビュー: 注記（create だけ）・JS に `procurementIds: @json(...)`・`autoProcurement: @json(...)` を足し、`init()` の今の区画の確かめの前で「`procurementId` が空でなく `procurementIds` に無い → `procurementId = ''`、`propertyName`・`addressVal`・`costAmount` のうち `autoProcurement` の値と文字で同じものを `''`」

- [ ] **Step 4: 通ることを確かめる**

Run: `$PHPUNIT tests/Feature/RealEstate tests/Feature/JsEchoClassificationTest.php tests/Feature/JsStringEchoScanTest.php`
Expected: OK（`ContractProcurementLotTest` は `NOTE` を直したうえで緑）

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/RealEstate/ReContractController.php resources/views/realestate/contracts/create.blade.php resources/views/realestate/contracts/edit.blade.php tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php tests/Feature/RealEstate/Screens/ContractLandlessProcurementTest.php
git commit -m "fix: 建売と注文住宅に使われた仕入れ案件で不動産の契約を作らせない

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: 住宅事業の選択肢・保存・一覧の小窓

**Files:**
- Modify: `app/Support/HousingProcurementLots.php`（`offered()`）
- Modify: `app/Http/Controllers/Housing/PropertyController.php`（入力チェックの `after()`・区画の断りのあと）
- Modify: `app/Http/Controllers/Housing/CustomOrderController.php`（`validateOrder()` の `after()`・`updateStatus()`）
- Modify: `app/Http/Controllers/Housing/HsContractListController.php`（`updateCustomOrder()` の `after()`）
- Test: `tests/Feature/Housing/Screens/LandlessProcurementTest.php`（新規。`HousingScreenTestCase` を継承）

**Interfaces:**
- Consumes: Task 1 の `takenProcurementIds()`・`procurementRefusal()`
- Produces: なし（`offered()` の引数・戻り値は今のまま）

- [ ] **Step 1: 落ちるテストを書く**

データ: `procurement()`（中古戸建・決済完了）を土地元に、ほかの取るものを作る。フォームの組み方は `ProcurementLotCustomOrderTest` の `selectProcurement`・`createForm`・`changeStatusFromList`・`procurementOptionIds`・`contractEditForm` と同じ（このファイルに写す）。建売は `PropertyScreensTest` の登録画面の組み方。

- `test_a_taken_procurement_is_not_offered_to_buildings_and_orders`: 建売に取られた案件は、建売・注文住宅の登録画面の `procurements`（JS）と、見積りの注文住宅を契約一覧から開いた契約の編集の選択肢に無い。区画の無い土地・契約の注文住宅・不動産の契約でも同じ（データ 4 つ）
- `test_an_estimate_keeps_its_procurement_offered`: 見積りの注文住宅だけの案件は出る
- `test_registering_a_second_building_from_a_stale_screen_is_refused`: 空いた案件で建売の登録画面のフォームを組む → 別の建売をその案件に作る → 送る → `re_procurement_id` の入力エラーに `この仕入れ案件は建売物件「HS-001 平井 建売 1」に紐づいています。ほかの仕入れ案件を選んでください。`・建売は増えない
- `test_a_plus_sign_id_does_not_bypass`（Review Focus 3）: 同じ送信で `re_procurement_id` を `'+' . id` に書き換えても同じ断り
- `test_a_contracted_order_from_a_stale_screen_is_refused`: 注文住宅の登録（ステータス「契約」）で同じ
- `test_an_estimate_order_can_share_but_cannot_newly_take`（Review Focus 2）: 見積りで登録するのは、建売に取られた案件でも古い画面からでも断る（新しく選ぶので）。見積りどうし（取るものの無い案件に見積り 2 件）は登録できる
- `test_an_estimate_entering_contract_on_the_list_is_refused`: 建売と同じ案件に付いた見積り（食い違ったデータ）を一覧の小窓で「契約」へ → 422・alert に断りの全文・見積りのまま
- `test_an_estimate_entering_contract_on_the_edit_screen_is_refused`: 同じ見積りの編集画面でステータスを「契約」にして送ると断る
- `test_the_current_procurement_stays_on_every_edit_screen`（Review Focus 1）: 同じ案件に建売 2 件（食い違ったデータ）→ 1 件目の建売の編集画面をそのまま送ると保存できる。注文住宅の編集（見積り・同じ案件）・契約一覧から開く注文住宅の契約の編集（契約の注文住宅と建売が同じ案件）も同じ
- `test_moving_an_order_to_a_taken_procurement_on_the_contract_list_is_refused`: 見積りの注文住宅を契約一覧から開いた契約の編集で、取られた案件へ替える（古い画面の形）と断る

- [ ] **Step 2: 落ちることを確かめる**

Run: `$PHPUNIT tests/Feature/Housing/Screens/LandlessProcurementTest.php`
Expected: FAIL（選択肢に出る・保存される・小窓が 200）。`test_an_estimate_keeps_its_procurement_offered`・`test_the_current_procurement_stays_on_every_edit_screen` と見積りどうしの登録は守りなので緑のままでよい

- [ ] **Step 3: 実装する**

- `HousingProcurementLots::offered()`: 区画のある土地の今の外し方のあとで、区画の無い候補のうち `takenProcurementIds(区画の無い候補の id, $current)` に入るものを外す（`$currentId` は残す）
- 3 つの保存の経路: 今の区画の断り（`ProcurementLotClaims::refusal()`）のあとに、土地元の種別が `procurement` で `land_source_type`・`re_procurement_id`・`re_procurement_lot_id` に誤りが無いときだけ `procurementRefusal($request->input('re_procurement_id'), $current, $selfTakes)` を `re_procurement_id` に足す（`$selfTakes` は建売 false・注文住宅は今の区画の断りと同じ変数・契約の編集 false）
- `updateStatus()`: 今の区画の断り（土地・分譲地）のあとに `ProcurementLotClaims::procurementRefusal(土地元の種別が procurement なら re_procurement_id ・でなければ null, $customOrder, true)` を足し、文があれば 422 `['success' => false, 'message' => 文]`

- [ ] **Step 4: 通ることを確かめる**

Run: `$PHPUNIT tests/Feature/Housing tests/Feature/RealEstate`
Expected: OK

- [ ] **Step 5: コミット**

```bash
git add app/Support/HousingProcurementLots.php app/Http/Controllers/Housing/PropertyController.php app/Http/Controllers/Housing/CustomOrderController.php app/Http/Controllers/Housing/HsContractListController.php tests/Feature/Housing/Screens/LandlessProcurementTest.php
git commit -m "fix: 区画の無い仕入れ案件に建売と注文住宅を 1 件だけ付ける

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: 住宅事業の断られて戻った画面

**Files:**
- Modify: `app/Support/HousingProcurementLots.php`（`listedId()`）
- Modify: `app/Http/Controllers/Housing/PropertyController.php`（`create()`・`edit()`・`computedLandCost()`）
- Modify: `app/Http/Controllers/Housing/CustomOrderController.php`（`create()`・`edit()`・`computedLandCost()`）
- Modify: `app/Http/Controllers/Housing/HsContractListController.php`（`editCustomOrder()`）
- Modify: `resources/views/housing/properties/_form.blade.php`・`resources/views/housing/custom-orders/_form.blade.php`（`selectedProcurementId` の初期値）
- Modify: `resources/views/housing/contracts/edit-custom-order.blade.php`（`$reProcurementIdValue`）
- Test: `tests/Feature/Housing/Screens/LandlessProcurementTest.php`（節を足す）

**Interfaces:**
- Consumes: Task 4 で取られた案件が外れた `formOptions()`／`offered()`
- Produces:
  - `HousingProcurementLots::listedId(mixed $procurementId, array $listedIds): ?int` — 数字として読めて一覧にある id か null
  - `computedLandCost()`（2 つのコントローラ）に `?int $procurementId` の引数を足す（土地原価はこの id からだけ計算する）
  - `initialSelection()` に渡す仕入れ案件は `listedId()` を通したもの（戻り値 `procurementId` が一覧にある id か null になる）

- [ ] **Step 1: 落ちるテストを書く**

- `test_the_returned_building_screen_drops_the_taken_procurement`: 古い画面から断られて戻った建売の登録画面を `composedForm` で組む → `re_procurement_id` が `''`・土地原価の表示が空（直す前は道具が「x-model の値が選択肢に無い」で止まる）
- `test_the_returned_order_screen_drops_the_taken_procurement`: 注文住宅の登録で同じ
- `test_the_returned_contract_edit_drops_the_taken_procurement`: 契約一覧から開く注文住宅の契約の編集で取られた案件へ替えて断られて戻った画面 → 仕入れ案件の選択が空
- `test_the_current_procurement_is_kept_on_return`: 今の案件のまま、別の欄の入力エラーで戻った編集画面（食い違ったデータ）→ 今の案件が選ばれたまま

- [ ] **Step 2: 落ちることを確かめる**

Run: `$PHPUNIT tests/Feature/Housing/Screens/LandlessProcurementTest.php`
Expected: 新しい 3 本が FAIL（「x-model の値が選択肢に無い」）。今の案件の 1 本は緑

- [ ] **Step 3: 実装する**

5 つの画面（建売の登録・編集、注文住宅の登録・編集、契約一覧から開く注文住宅の契約の編集）で、`old('re_procurement_id', 保存済み)` を `listedId(…, 選択肢の id)` に通してから `initialSelection()`・`computedLandCost()` に渡し、ビューの初期値はその結果（`$procurementLotSelection['procurementId']`）から作る。区画の選択の扱い（`initialSelection()` の中身）は変えない。

- [ ] **Step 4: 通ることを確かめる**

Run: `$PHPUNIT tests/Feature/Housing tests/Feature/JsEchoClassificationTest.php tests/Feature/JsStringEchoScanTest.php`
Expected: OK

- [ ] **Step 5: コミット**

```bash
git add app/Support/HousingProcurementLots.php app/Http/Controllers/Housing resources/views/housing tests/Feature/Housing/Screens/LandlessProcurementTest.php
git commit -m "fix: 取られた仕入れ案件で断られて戻った住宅事業の画面で選んだままにしない

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: 変異テスト

**Files:**
- Create（git の外）: `.claude/route-coverage-tools/mutate/specs_landless.py`・`mutate_lds.py`（`mutate_crs.py` を写して直す）・結果 `results-landless-procurement-claims.*`

- [ ] **Step 1: 変異の表を書く（流す前に期待を書く）**

1 行 = 置き換え前・後（ちょうど 1 回当たる文字列）・落ちるはずのテスト・理由の文の一部。少なくとも次の 20 通り＋カナリア:
カナリア（断りの文を 1 字変える）／`takenProcurementIds` が区画のある案件も数える／`$except` を外す／建売の種別の条件を外す／契約以降の絞りを外す（見積りも取る）／`procurementRefusal` の `$changed` をいつも真に（Review Focus 1）／`! $changed && ! $selfTakes` の `$selfTakes` を外す／`IntegerRuleId::read` を `digits` に（Review Focus 3）／`hasSoldTaker` が契約の前の建売も数える／`settleFromTakers` が `$leaving` を見ない（Review Focus 5 と建売の削除）／`releaseLots()` の呼び出しを消す／`syncLotStatus()` の戻り側を消す／`statusRefusal` の新しい分岐を消す／RE の `procurementChoices` の外し方を消す／RE の `after()` の新しい断りを消す／RE の `after()` で `procurement_id` の誤りがあっても見る（Review Focus 4）／`offered()` の外し方を消す／建売・注文住宅・契約の編集の保存の断りを 1 つずつ消す（3 通り）／小窓の断りを消す／RE の `init()` の外し方を消す／`listedId()` を通さない

- [ ] **Step 2: 流す**

作法（Bug #44）: 先にコミット済み → 1 通りずつ当てる → `git diff --stat` が空でない → `$PHPUNIT tests/Feature/RealEstate tests/Feature/Housing --log-junit …` → `git checkout -- <ファイル>` → `git status --porcelain` が空。
Expected: カナリアは狙ったテストだけ・各変異は表の組と理由で落ちる。緑（穴）が出たらテストを足して当て直す（足したテストはこの Task のコミットに入れる）

- [ ] **Step 3: 計画の末尾の「実測記録」に結果の表を書いてコミット**

```bash
git add docs/superpowers/plans/2026-12-04-landless-procurement-claims.md
git commit -m "docs: 区画の無い仕入れ案件の変異テストの結果を記録する

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: 全件テスト・ビューの lint・実ブラウザ

- [ ] **Step 1: 全件**

Run: `$PHPUNIT`（2 分以上かかるので裏で流す）
Expected: `OK (…)` で警告なし。本数を記録（着手前 6033 本）

- [ ] **Step 2: コンパイル済みビューの lint**

Run: 作業場所の cwd で `/opt/homebrew/opt/php@8.3/bin/php artisan view:cache` のあと `storage/framework/views/*.php` を 1 本ずつ `php -l`、終わったら `view:clear`（ループは scratchpad のスクリプトで）
Expected: INVALID 0（手元 329 本）

- [ ] **Step 3: 実ブラウザ**（使い捨ての SQLite の写し＋`artisan serve`＋Playwright・画面が見えている状態）

確かめること: ①建売に取られた中古戸建が、不動産の契約の登録・注文住宅の登録の選択肢から消える ②古い画面から送ると全文の断りが出て、戻った画面で仕入れ案件・物件名・原価が空・手で打った金額は残る ③注文住宅の一覧の小窓で、取られた案件の見積りを「契約」へ → alert の全文・見積りのまま ④建売の契約を登録すると仕入れ案件の一覧のステータスが「販売済」、契約を消すと「販売中」 ⑤仕入れ案件の一覧の小窓で、建売の契約のある案件を「販売中」にすると新しい文 ⑥375px・1440px で `main` の横のはみ出し 0・コンソールのエラーは意図した 422 だけ

- [ ] **Step 4: 実測記録に書いてコミット**（Task 6 と同じ形の docs コミット）

---

### Task 8: 記録

- [ ] **Step 1: Bug の番号を数え直す**（最新の 13.x で `docs/RULES.md` のいちばん大きい番号＋1。今は #158 の見込み）
- [ ] **Step 2: `docs/RULES.md`** に Bug の行（症状・直す前に測ったこと・原因・直し方・回帰テスト・変異）を足す
- [ ] **Step 3: `CLAUDE.md`** の「全 N 件」・`@docs/RULES.md — Bug #1–N` を直す
- [ ] **Step 4: `docs/BACKLOG.md`** に節を足す（直す前・決めたこと・直したこと・検証・範囲外・本番反映の手順）と、「バックログ完了状況」に 1 段落
- [ ] **Step 5: コミット**

```bash
git add docs/RULES.md CLAUDE.md docs/BACKLOG.md
git commit -m "docs: 区画の無い仕入れ案件の二重販売を止めた直しを記録する

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 9: 本番反映（段ごとに利用者の一言の承認）

- [ ] **Step 1: 本番の読み取り**（承認のうえ・`ssh mitsuwa-ud@www3586.sakura.ne.jp /bin/sh < 手順ファイル`・php は `/usr/local/php/8.3/bin/php`・件数だけ）: 区画の無い仕入れ案件のうち、取るものが 2 件以上のもの・建売／注文住宅が付いているもの・売れたことにするものがあるのに「販売済」でないもの／変わるファイルの md5 が今の 13.x と一致／`laravel.log` が「Nov 18 01:45（3333 行）のまま」。食い違いが 0 でなければ利用者に相談
- [ ] **Step 2: 早送り**（承認のうえ）: `git merge-base --is-ancestor 13.x landless-double-sale` と ListAgents・セッションの一覧で 13.x を動かすほかの会話が無いこと → `ExitWorktree(keep)` → main repo で `git checkout 13.x && git merge --ff-only landless-double-sale`（新しいクラスは無いので `composer dump-autoload` は要らない。足した場合は main repo の cwd で `composer dump-autoload --no-dev --optimize`）
- [ ] **Step 3: `./deploy.sh`**（承認のうえ）・`vendor/bin/phpunit` が無いことを先に確かめる
- [ ] **Step 4: 反映後の読み取り**: 送ったファイルの md5・変えた PHP の `php -l`・コンパイル済みビューの lint（本番は手元＋残っている `components/app-layout`）・`laravel.log`
- [ ] **Step 5: BACKLOG に「本番反映」の表を足してコミット**（push は「push して」と言われたときだけ）
- [ ] **Step 6:** 作業場所を消す前に、`.claude/route-coverage-tools/mutate/` の `specs_landless.py`・`mutate_lds.py`・`results-landless-procurement-claims*` を main repo の同じ場所へ写す

---

## 実測記録

### Task 6 変異テスト

道具は作業場所の `.claude/route-coverage-tools/mutate/` の `mutate_lds.py`・表 `specs_landless.py`・結果 `results-landless-procurement-claims.rerun-*`（どれも git の外）。1 行ずつ当てて `tests/Feature/RealEstate tests/Feature/Housing` を流し、落ちたテストの組と理由の文の一部を表と突き合わせた（Bug #44 の作法。流す前に全行が 1 回だけ当たることを確かめた）。

結果: **44 行（カナリアを含む）すべて MATCH・穴 12 行はテストを足して塞いだ・等価 0**。穴の 12 行は、テストを足す前に当てて緑（`OK (1404 tests, 30166 assertions)`）を確かめ、テストを足して（`b64f5658`）当て直すと、狙ったテストが狙った理由で落ちた。R1 は 2 回目に期待の書き漏れ（Bug #139 の選択肢のテスト 3 本も「契約のある案件が選択肢に出ている」で落ちた）→ 期待を足して当て直し MATCH。変異の無いコード: `OK (1412 tests, 30623 assertions)`・警告なし。

- C0 カナリア（断りの文を 1 字変える）: MATCH・22 本（テストを足す前は 18 本）
- M1 `takenProcurementIds` が区画のある案件も数える: MATCH・1 本
- M2 `$except` を外す（自分も数える）: MATCH・4 本
- M3a 建売の種別の条件を外す: 穴 → テストを足した（`test_a_building_or_order_on_another_land_source_does_not_take`）→ MATCH・1 本
- M3b 注文住宅の種別の条件を外す: 穴 → 同じテスト → MATCH・1 本
- M4 契約以降の絞りを外す（見積りも取る）: MATCH・9 本
- M5 `procurementRefusal` の `$changed` をいつも真に（Review Focus 1）: MATCH・5 本
- M6 `! $changed && ! $selfTakes` の `$selfTakes` を外す: MATCH・3 本
- M7 `IntegerRuleId::read` を `digits` に（Review Focus 3）: MATCH・2 本
- M8 `hasSoldTaker` が契約の前の建売も数える: MATCH・3 本
- M9 `settleFromTakers` が `$leaving` を見ない（建売の削除・Review Focus 5）: MATCH・2 本
- M9b 見積りだけで販売済にする: MATCH・2 本
- M9c 契約の付け替えで旧の区画の無い案件を決め直さない: MATCH・2 本
- M10 `statusRefusal` の新しい分岐を消す: MATCH・2 本
- H1 `releaseLots()` の `settleForHousing` の呼び出しを消す: MATCH・3 本
- H2 建売の契約の登録で `settleForHousing` を呼ばない: MATCH・1 本
- H3 `syncLotStatus()` の戻り側を消す: MATCH・1 本
- H4 `releaseLot()`（注文住宅の削除）の `settleForHousing` を消す: MATCH・1 本
- R1 RE の `procurementChoices` の外し方を消す: 期待の書き漏れ（DIFF）→ 期待を足した → MATCH・10 本
- R2 RE の `after()` の新しい断りを消す: MATCH・6 本
- R3 RE の `after()` で `procurement_id` の誤りがあっても見る（Review Focus 4）: MATCH・1 本
- J1c RE の登録画面の `init()` の外し方を消す: MATCH・2 本
- J1e RE の編集画面の `init()` の外し方を消す: MATCH・2 本
- J3c RE の登録画面: 戻った画面で原価をいつも空にする: 穴 → テストを足した（`test_the_returned_screen_keeps_a_hand_typed_cost`）→ MATCH・1 本
- J3e RE の編集画面: 戻った画面で原価をいつも空にする: 穴 → テストを足した（`test_the_returned_edit_screen_keeps_a_hand_typed_cost`）→ MATCH・1 本
- S1 `offered()` の外し方を消す: MATCH・9 本
- S2 建売の保存の断りを消す: MATCH・4 本
- S3 注文住宅の保存の断りを消す: MATCH・5 本
- S4 契約一覧から開く注文住宅の契約の編集の保存の断りを消す: MATCH・2 本
- S5 一覧の小窓の断りを消す: MATCH・1 本
- S6 `listedId()` を通さない: MATCH・5 本
- L1p 建売の登録画面で `listedId()` を通さない: MATCH・1 本
- L1c 注文住宅の登録画面で `listedId()` を通さない: MATCH・1 本
- L4 建売の編集画面で `listedId()` を通さない: 穴 → テストを足した（`test_the_returned_building_edit_does_not_select_the_taken_procurement`）→ MATCH・1 本
- L5 注文住宅の編集画面で `listedId()` を通さない: 穴 → テストを足した（`test_the_returned_order_edit_drops_the_taken_procurement`）→ MATCH・1 本
- L7 契約一覧から開く注文住宅の契約の編集で `listedId()` を通さない: MATCH・1 本
- L6p 建売の `computedLandCost` を戻す（`old()` の仕入れ案件から計算）: MATCH・2 本
- L6c 注文住宅の `computedLandCost` を戻す: MATCH・2 本
- G1 建売の保存: 土地の誤りがあっても案件の断りを足す: 穴 → テストを足した（`test_a_contracted_building_shows_only_the_land_lock`）→ MATCH・1 本
- G2 注文住宅の保存: 同じ: 穴 → テストを足した（`test_a_contracted_order_shows_only_the_land_lock`）→ MATCH・1 本
- G3 契約一覧から開く注文住宅の契約の編集: 同じ: 穴 → テストを足した（`test_a_contracted_order_on_the_contract_list_shows_only_the_land_lock`）→ MATCH・1 本
- G4p 建売の断りを `re_procurement_lot_id` に付ける: 穴 → 戻った画面のテストに「断りが仕入れ案件の選択欄の下に出る」を足した → MATCH・1 本
- G4c 注文住宅の断りを `re_procurement_lot_id` に付ける: 穴 → 同じ（登録・編集の 2 本）→ MATCH・2 本
- G4l 契約の編集の断りを `re_procurement_lot_id` に付ける: 穴 → 同じ → MATCH・1 本

### Task 7 全件テスト・ビューの lint・実ブラウザ

全件（`2b0a9cfe`・作業ツリーは空）: **`OK (6091 tests, 76230 assertions)`**（PHPUnit 11.5.55・PHP 8.3.37・`--display-phpunit-deprecations` で警告・非推奨 0・5 分 37 秒・184.00 MB。着手前は 6033 本＝+58）。1 回目は実ブラウザの準備（使い捨ての DB・lint）と時間が重なったので、片付けたあとで流し直した（1 回目も同じ本数で OK・4 分 34 秒・182.00 MB）。

コンパイル済みビューの lint: `view:cache` のあと `storage/framework/views/*.php` を 1 本ずつ `php -l` → **`TOTAL=329 INVALID=0`** → `view:clear`（流し直しのあとにも同じ結果）。

実ブラウザ: demo.sqlite の写し（scratchpad。migrate と区画の表・4 列を足し、区画の無い中古戸建 2 件〈RE-PRC-902 平井の中古戸建・原価 12,000,000／RE-PRC-903 勝山の中古戸建・原価 11,000,000。どちらも販売中〉を入れた）＋`artisan serve`（`APP_DEBUG=false`・ポート 8047）＋Playwright の Chromium（画面が見えている状態）。経営層でログインし、建売・注文住宅・契約は画面から作った。**6 項目すべて期待どおり・新しい欠陥 0**。

- 対照（取る前）: 不動産の契約の登録（中古戸建）の仕入れ案件の選択肢は 2・3、注記は「※ ステータスが「販売中」で、契約・建売・注文住宅に使われていない案件と、空いている区画のある土地を表示」／注文住宅の登録は 3・2。注文住宅 CO-902 平井の見積り（見積り）を平井で登録しても、建売の登録にまだ平井が出る（見積りは取らない）。そのあと建売 HS-902 平井の建売 を平井で登録
- ① 建売に取られた平井が消える: 不動産の契約の登録の選択肢は「— 販売中の案件から選択 —」と 3（RE-PRC-903 勝山の中古戸建）だけ・注文住宅の登録も [3]・建売の登録も [3]
- ② 古い画面から送る: 不動産の契約の登録で勝山を選び（物件名「勝山の中古戸建」・所在地・原価 11,000,000 が自動で入る）、買主・契約日と手で土地の契約金額 15,000,000 を入れる → 送る前に別の画面で建売 HS-903 勝山の建売 を勝山で登録 → 送ると入力エラーの帯に「この仕入れ案件は建売物件「HS-903 勝山の建売」に紐づいています。ほかの仕入れ案件を選んでください。」。戻った画面は仕入れ案件・物件名・所在地・原価が空・土地の契約金額 15000000 と買主・契約日は残る・仕入れ案件の選択肢は先頭の 1 つだけ・契約は 0 件。1440px・375px とも帯は枠の中
- ③ 注文住宅の一覧の小窓: CO-902（見積り）のバッジ →「契約」→ 確認「CO-902 のステータスを「契約」に変更しますか？」→ 422 → alert「この仕入れ案件は建売物件「HS-902 平井の建売」に紐づいています。ほかの仕入れ案件を選んでください。」→ 読み込み直しても見積り（DB も estimation）
- ④ 建売の契約で連動: 仕入れ案件の一覧（ステータス: すべて）で平井は販売中 → 建売 HS-902 の契約を登録（土地 15,000,000・建物 20,000,000・税率 10.00・2026-12-05）→「契約を登録しました。物件のステータスが「成約」に更新されました。」→ 一覧で平井が販売済（勝山は販売中のまま）→ 契約を削除（確認「契約を削除しますか？物件のステータスが「販売中」に戻ります。」）→「契約を削除しました。物件のステータスが「販売中」に戻りました。」→ 一覧で平井が販売中（DB も selling・建売の契約 0 件）
- ⑤ 仕入れ案件の一覧の小窓（建売の契約があるあいだ）: 平井を「販売中」→ 422 → alert「この仕入れ案件は建売・注文住宅の契約に使われているため、ステータスは「販売済」から変えられません。建売の契約を削除するか、注文住宅を「見積り」以前に戻すと「販売中」に戻ります。」→ バッジも読み込み直しても販売済
- ⑥ 幅とコンソール: 8 画面（不動産の契約の登録〈中古戸建〉・仕入れ案件の一覧〈すべて〉・注文住宅の一覧／登録／CO-902 の編集・建売の登録／HS-902 の編集／HS-902 の契約の登録）× 1440px・375px がすべて 200 で `main` の横のはみ出し 0。CO-902 の編集画面は、取られた平井を今の案件として選んだまま出る（選択肢は [2]）。コンソールのエラーは意図した 422 の 2 件だけ（`/housing/custom-orders/2/status`・`/realestate/procurements/2/status`）、警告は手元に地図の API キーが無いことの Google Maps の分だけ。サーバーの記録（laravel.log）は使い捨ての DB に `settings` の表が無いことの警告だけで、エラー 0

片付け: サーバーを止め、Playwright を閉じ、`public/build` の symlink と一時のログインのルート（`routes/web.php` は `git checkout --`）・セッションの控え・コンパイル済みビュー・`.playwright-mcp/` の自分のファイルを消し、`git status --porcelain` が空であることを確かめてから全件を流し直した。

### Task 9 本番反映

2026-12-05 に、段ごとに利用者の一言の承認を取って流した（読み取り → 早送りと `./deploy.sh` → 反映後の読み取り）。表は docs/BACKLOG.md の「区画の無い仕入れ案件にも「1 件だけ」を入れる（Bug #158）」の「本番反映（2026-12-05 実施）」。

- 反映の前の読み取り: 14 本の md5 が 13.x（`8d1e449b`）と一致・`laravel.log` は Nov 18 01:45（3333 行）のまま。仕入れ案件 31 件（区画あり 4・区画無し 27）。区画無しのうち取るものが 2 件以上 0・建売／注文住宅付き 0・売れたのに販売済でない 0・取られていて選択肢から消える販売中 0・見積り 0。売れたものが無いのに販売済が 1 件（#4）あるが、今回の直しはどの道も #4 に触れない
- 早送り: main repo の `13.x` を `8d1e449b` → `a0298349`（push なし）
- `./deploy.sh`: exit 0・送ったアプリのファイルは 14 本だけ・CSS / JS の名前は前と同じ・3 つのキャッシュとも成功。外から: ログイン画面 200・契約の登録はログイン画面へ 302
- 反映後の読み取り: 14 本の md5 が `a0298349` と一致・PHP 9 本の `php -l` ok・コンパイル済みビュー 330 本 / INVALID 0・`laravel.log` は Nov 18 01:45 のまま・`bootstrap/cache` は 12/5 23:58 に作り直し・新しいメソッドと定数が読める・区画無し 27 件のうち取られている 6 件（どれも不動産の契約で、もとから販売済）
- 手順ファイルと出力は scratchpad の `t9/`（`prod-read-before.sh`・`prod-read-after.sh`・`*.out`・`deploy.out`）
