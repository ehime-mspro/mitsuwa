# 不動産の契約で選べる土地の区画を「販売中・商談中」に絞る — 実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 不動産の契約（仕入れ土地販売）で、未販売・成約の土地の区画を新しく選べないようにする（今の区画はステータスを問わない）。

**Architecture:** `ReContractController` の中だけで、分譲地の区画（Bug #156）と同じ定数 `SELECTABLE_LOT_STATUSES` を土地の区画にも当てる。
選択肢（`procurementChoices()`）と保存の確かめ（`validateContract()` の `after()`）が同じ定数を見る。住宅事業と共用の `ProcurementLotClaims` は変えない。

**Tech Stack:** Laravel 12 / PHP 8.3（テスト）/ Blade + Alpine.js（画面の JS は PHPUnit から node の vm で動かす）

**Spec:** `docs/superpowers/specs/2026-12-07-land-lot-status-check-design.md`

## Global Constraints

- 作業場所: `/Users/masanori/site/manage/.claude/worktrees/land-lot-status`（枝 `land-lot-status`）。`cd` で main repo に出ない
- テストの流し方: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit`（1 本だけなら末尾にファイルか `--filter`）。全件は `--display-phpunit-deprecations` 付き
- 断りの文は分譲地と同じ `ReContractController::LOT_NOT_SELECTABLE`（「この区画（:number号地）はステータスが「:status」のため選べません。販売中・商談中の区画を選んでください。」）。新しい文は作らない
- 選べるステータスは `SELECTABLE_LOT_STATUSES`（`[LotStatus::OnSale, LotStatus::Negotiating]`）の 1 か所
- 区画の番号は `IntegerRuleId::read()`（入力チェックの `integer` と同じ読み方。Bug #154）。保存済みの値は `idOf()`
- 変えないもの: `app/Support/ProcurementLotClaims.php`・`app/Support/HousingProcurementLots.php`・`app/Models/ReProcurement.php`・住宅事業の画面・分譲地の区画の動き・DB・ルート
- `git stash` を使わない・`--no-verify` を使わない・push しない。コミットは Conventional Commits（日本語・72 文字以内・句点なし）＋ `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- `resources/views/approvals/` は触らない・`.env` 系は読まない

## 決めたこと（この計画で決めた細部。利用者に伝える）

1. **案件の注記も直す**（設計書は区画の注記だけ）: 登録画面の仕入れ案件の注記を
   「※ ステータスが「販売中」で、契約・建売・注文住宅に使われていない案件と、販売中・商談中の空いている区画のある土地を表示」にする。
   空いている区画がどれも未販売の土地は選択肢から消える（設計書 §6）ので、今の「空いている区画のある土地を表示」のままだと画面と食い違う。
   テストの定数 `NOTE`（`ContractProcurementLotTest`・`ContractLandlessProcurementTest` の 2 つ）とコントローラのコメント 2 か所（141・309 行目あたり）も合わせる
2. **区画の注記**（登録・編集の 2 画面）: 「※ 販売中・商談中で、ほかの契約・建売・注文住宅に紐づいていない区画を表示。選ぶと土地の契約額に区画の販売価格、原価に区画の分の原価が入ります」
3. **#21 の形（区画の無い契約がある土地に、あとから区画を足した）のテストの書き直し**: 今のテスト
   `test_a_legacy_contract_without_a_lot_saves_as_is` は、紐付けの無い「成約」の区画を作り、編集画面に出て選べることを見ている。
   直したあとは成約の区画は選べないので、こう書き直す: 区画は成約のまま → 編集画面に区画の選択欄は出ず、そのまま保存できる（区画は空のまま）→
   区画の表でその区画を「販売中」にした（利用者が直した）あと → 選択欄に出て案内の文も出る → 選んで保存すると区画と土地が成約。
   本番に成約で紐付けの無い土地の区画は 2026-11-23 の読み取りで 0 件（反映の前にもう一度数える＝Task 3）

## Review Focus

1. 今の区画が成約・未販売（食い違ったデータ）でも、編集画面にその区画が選ばれたまま出て、何も変えずに保存できる（Bug #130）— Task 1 の `test_the_edit_keeps_its_current_land_lot_whatever_its_status`
2. 取られていてステータスも成約の区画は、ステータスでなく「誰に取られているか」の文だけが出る — Task 1 の `test_a_taken_land_lot_reports_the_taker_rather_than_its_status`
3. 手で組んだ「+N」の番号・JSON の本文の float と true でステータスの確かめをすり抜けない — Task 1 の `test_a_hand_crafted_unsold_land_lot_is_refused`（「+」）と `test_a_typed_land_lot_id_cannot_bypass_the_status_check`
4. 断られて戻った画面に、選べない区画とその区画が自動で入れた金額・原価が残らない — Task 1 の `test_registering_on_a_land_lot_that_went_off_sale_after_the_screen_opened_is_refused` の後半
5. 住宅事業（建売）は今どおり未販売の土地の区画を選べる（判定を共用の部品へ入れる誤りを止める）— Task 1 の `test_an_unsold_lot_can_still_be_chosen_for_a_building`

---

### Task 1: 選択肢と保存の確かめを販売中・商談中にする

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ReContractController.php`（`SELECTABLE_LOT_STATUSES` の説明・`notSelectableLot()`・`procurementChoices()`・`validateContract()` の `after()`・コメント 2 か所）
- Modify: `resources/views/realestate/contracts/create.blade.php`（61・77 行目の注記）
- Modify: `resources/views/realestate/contracts/edit.blade.php`（66 行目の注記）
- Test: `tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php`（新しい節・`NOTE`・#21 のテストの書き直し）
- Test: `tests/Feature/RealEstate/Screens/ContractLandlessProcurementTest.php`（`NOTE`）
- Test: `tests/Feature/Housing/Screens/ProcurementLotPropertyTest.php`（守りの 1 本）

**Interfaces:**
- Produces: `private function notSelectableLot(string $lotClass, mixed $lotId, ?int $heldId): ?string`
  （`$lotClass` は `ReProjectLot::class` か `ReProcurementLot::class`。`$heldId` は保存済みの区画の id。今の分譲地の呼び出しは
  `$this->notSelectableLot(ReProjectLot::class, $request->input('lot_id'), $this->idOf($current?->getRawOriginal('lot_id')))` に変える）

- [ ] **Step 1: 失敗するテストを書く**

`ContractProcurementLotTest` に節「新しく選ぶ土地の区画は販売中・商談中だけ（今の区画はステータスを問わない）」を足す。
文の組み立ては `ContractProjectLotTest` と同じ形（`private const NOT_SELECTABLE` と `notSelectable(int $number, string $status)`）。
データプロバイダは `offSaleStatuses()`（`'未販売' => ['unsold', '未販売'], '成約' => ['sold', '成約']`）・`lotIdPrefixes()`（`'数字だけ' => [''], '「+」付き' => ['+']`）・
`currentLotCases()`（`'成約' => ['sold', '']`・`'未販売（食い違ったデータ）' => ['unsold', '']`・`'未販売で「+N」' => ['unsold', '+']`）を同じ名前で置く。
土地は `twoLotLand()`（区画 1 は 20,000,000・区画 2 は 10,000,000・どちらも販売中）。

```php
// 選択肢: 未販売・成約の区画は出ない・商談中は出る。空いている区画がどれも選べない土地は仕入れ案件の選択肢にも出ない
public function test_unsold_and_sold_land_lots_are_not_offered(): void
{
    [$land, $first, $second] = $this->twoLotLand(['procurement_code' => 'RE-PRC-001']);
    $third = $this->procurementLot($land, ['lot_number' => 3, 'status' => 'negotiating']);
    $first->update(['status' => 'unsold']);
    $second->update(['status' => 'sold']);
    $closed = $this->landWithCost(['procurement_code' => 'RE-PRC-002', 'property_name' => '売り出す前の土地']);
    $this->procurementLot($closed, ['status' => 'unsold']);

    $html = $this->htmlOf($this->createUrl());

    $this->assertSame([$third->id], $this->lotOptionIds($html, 'contractForm', $land, 'contractForm()'));
    $this->assertStringNotContainsString('<option value="' . $closed->id . '">', $html, '選べる区画の無い土地が選択肢に出ている');
    $this->assertStringContainsString('※ 販売中・商談中で、ほかの契約・建売・注文住宅に紐づいていない区画を表示', $html);
}

// 画面を開いたあとで区画 1 が販売中でなくなった（古い画面から送る）
#[DataProvider('offSaleStatuses')]
public function test_registering_on_a_land_lot_that_went_off_sale_after_the_screen_opened_is_refused(string $status, string $label): void
// createForm(..., $this->chooseLot($first)) → completed() → $first->update(['status' => $status]) → submit
// assertErrorItem($html, $this->notSelectable(1, $label))・ReContract::count() は 0・$first の status は $status のまま
// 戻った画面: browserForm(store) の lotAndAmounts() が ['', '', '']（区画・土地の契約額・原価とも外れる）
// 残った区画 2 を選び直して登録できる（contract_amount_land・cost_amount が 10,000,000）

#[DataProvider('lotIdPrefixes')]
public function test_a_hand_crafted_unsold_land_lot_is_refused(string $prefix): void
// $first を unsold にしてから画面を開き、区画 2 を選んだフォームの procurement_lot_id を $prefix . $first->id に書き換えて送る
// assertErrorItem($html, $this->notSelectable(1, '未販売'))・契約 0 件・$first は unsold のまま

#[DataProvider('typedLotIds')]   // 今ある 'float（1.0）' => ['1.0'], 'true' => ['true'] を使う
public function test_a_typed_land_lot_id_cannot_bypass_the_status_check(string $json): void
// $first（id 1 を前提にアサート）を unsold、区画 2 を選んだフォームを JSON の本文で送る（今ある test_a_typed_lot_id_of_a_json_body_cannot_bypass_the_claim_check と同じ組み方）
// 422・errors.procurement_lot_id.0 が notSelectable(1, '未販売')・契約 0 件

public function test_a_negotiating_land_lot_can_be_registered(): void
// $first を negotiating → 画面で区画 1 を選んで登録 → 帯「契約を登録しました。」・契約の procurement_lot_id が $first・$first は sold

#[DataProvider('currentLotCases')]
public function test_the_edit_keeps_its_current_land_lot_whatever_its_status(string $status, string $prefix): void
// contractOn($land, $first) → $first->update(['status' => $status]) → 編集画面の browserForm(editNeedle) の procurement_lot_id が (string) $first->id
// lotOptionIds(..., 'contractEditForm', ...) に $first->id がある・memo と procurement_lot_id（$prefix . $first->id）を書き換えて送る
// 帯「契約情報を更新しました。」・procurement_lot_id は $first・memo が入る

public function test_the_edit_refuses_switching_to_an_unsold_land_lot(): void
// contractOn($land, $first) → $second を unsold → 編集画面のフォームの procurement_lot_id を $second->id に書き換えて送る
// assertErrorItem($html, $this->notSelectable(2, '未販売'))・契約の区画は $first のまま・戻った画面の procurement_lot_id は (string) $first->id ではなく ''（選べない区画を選んだまま描かない）

public function test_a_taken_land_lot_reports_the_taker_rather_than_its_status(): void
// formOnFirstTaken()（区画 1 が契約に取られ、区画 2 を選んだフォーム）→ $first を sold → procurement_lot_id を $first->id に書き換えて送る
// assertErrorItem(取り手の文「この区画（1号地）は契約「勝山の土地（山田 太郎 様）」に紐づいています。ほかの区画を選んでください。」)
// assertStringNotContainsString(e($this->notSelectable(1, '成約')), $html)・契約は 1 件のまま
```

`ProcurementLotPropertyTest` に守りの 1 本:

```php
// 住宅事業は今のまま: 未販売の土地の区画にも建売を建てられる（判定を共用の ProcurementLotClaims へ入れる誤りを止める）
public function test_an_unsold_lot_can_still_be_chosen_for_a_building(): void
// [$land, $first] = $this->twoLotLand(); $first->update(['status' => 'unsold']);
// createForm(..., $this->chooseLot($first)) の re_procurement_lot_id が (string) $first->id → property_name を入れて送る
// 帯「建売物件「HS-001」を登録しました。」・HsProperty::sole() の re_procurement_lot_id が $first
```

`test_a_legacy_contract_without_a_lot_saves_as_is` を「決めたこと 3」のとおりに書き直す（区画は成約で作る → 編集画面の
`lotOptionIds` が `[]`・`procurement_lot_id` の欄は送られない（`?? null` が null）・そのまま保存できて区画は空・区画は成約のまま →
`$lot->update(['status' => 'on_sale'])` → 編集画面の `lotOptionIds` が `[$lot->id]` で `showsLegacyNotice()` が true → 区画を選んで保存 →
`procurement_lot_id` が `$lot`・区画と土地がどちらも sold → 案内の文は false）。説明のコメントも直す。

- [ ] **Step 2: 失敗することを確かめる**

Run: `…/phpunit tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php tests/Feature/Housing/Screens/ProcurementLotPropertyTest.php`
Expected: 新しいテストのうち、選択肢（未販売・成約が出る）・古い画面と手組みと JSON の本文（「入力エラーに…が出ていない」／ 422 でない）・付け替え・
書き直した #21 のテスト（成約の区画が選択肢に出る）が FAIL。商談中・今の区画・取り手が先・住宅事業の守りは PASS（守りのテスト）。

- [ ] **Step 3: `ReContractController` を直す**

- `notSelectableLot(string $lotClass, mixed $lotId, ?int $heldId): ?string` に広げる（中身は今と同じ: `IntegerRuleId::read()` で読み、null か `$heldId` と同じなら null・
  `$lotClass::find()` が null か選べるステータスなら null・それ以外は `LOT_NOT_SELECTABLE` に号地とステータスの名前）。説明は「分譲地の区画・土地の区画」に
- 分譲地の枝の呼び出しを新しい形に変える（動きは同じ）
- 仕入れ土地販売の枝: `$refusal = ProcurementLotClaims::refusal(...) ?? $this->notSelectableLot(ReProcurementLot::class, $request->input('procurement_lot_id'), $this->idOf($current?->getRawOriginal('procurement_lot_id')));`
  （取り手の断りが先。コメント「ほかに取られている区画は、ステータスより先に「誰に取られているか」を出す」を分譲地と同じく置く）
- `procurementChoices()`: `$free` を「今の区画（`$held`）か、取られていなくて `SELECTABLE_LOT_STATUSES` のステータスの区画」にする（`filter`）。説明に「区画は販売中・商談中だけ（今の区画はステータスを問わない）」を足す
- `SELECTABLE_LOT_STATUSES` の説明を「分譲地の契約・仕入れ土地販売で新しく選べる区画のステータス（選択肢 lotOptions()・procurementChoices() と保存の確かめ notSelectableLot() が同じものを使う）。住宅事業は使わない（設計書 2026-12-07）」に
- 141・309 行目あたりのコメントの「空いている区画のある土地」を「販売中・商談中の空いている区画のある土地」に

試作の差分（測った形）: `/private/tmp/claude-501/s/716843532218/scratchpad/lls-proto.diff`

- [ ] **Step 4: 注記を直す**

`create.blade.php` 61 行目を「決めたこと 1」の文に、77 行目と `edit.blade.php` 66 行目を「決めたこと 2」の文にする。
`ContractProcurementLotTest`・`ContractLandlessProcurementTest` の `NOTE` を新しい文に合わせる。

- [ ] **Step 5: 通ることを確かめる**

Run: `…/phpunit tests/Feature/RealEstate tests/Feature/Housing`
Expected: OK（試作では、ここで落ちたのは書き直す前の #21 のテスト 1 本だけだった）

- [ ] **Step 6: コミット**

```bash
git add app/Http/Controllers/RealEstate/ReContractController.php resources/views/realestate/contracts/create.blade.php resources/views/realestate/contracts/edit.blade.php tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php tests/Feature/RealEstate/Screens/ContractLandlessProcurementTest.php tests/Feature/Housing/Screens/ProcurementLotPropertyTest.php
git commit -m "fix: 不動産の契約で新しく選ぶ土地の区画を販売中・商談中に絞る" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 2: 変異テスト・全件・ビューの lint・実ブラウザ

**Files:**
- Create（git の外）: `.claude/route-coverage-tools/mutate/mutate_lls.py`（作業場所の中。`/Users/masanori/site/manage/.claude/route-coverage-tools/mutate/mutate_lsc.py` を写して `WT`・`TARGETS`・`RESULT`・表を変える）
- Modify: この計画の末尾に「実測記録」

**Interfaces:**
- Consumes: Task 1 のテスト名と `notSelectableLot()` の形

- [ ] **Step 1: 変異の表を書いてから流す**（Bug #44 の作法: 1 通りずつ、作業ツリーが空 → 置き換え 1 か所 → `git diff --stat` が非空 → `tests/Feature/RealEstate` と `tests/Feature/Housing` を `--log-junit` で流す → `git checkout --` → 空）

| # | 変異 | 落ちるはずのテスト |
|---|---|---|
| C0 | カナリア: 区画の注記（create 77 行目）の文を変える | `test_unsold_and_sold_land_lots_are_not_offered` |
| M1 | `procurementChoices()` のステータスの条件を外す（取られていなければ全部） | 選択肢・#21 の書き直し・付け替えの戻った画面 |
| M2 | `procurementChoices()` の `$held` の例外を外す（今の区画もステータスで外す） | 今の区画の 3 データ（選択肢に今の区画が無い） |
| M3 | 仕入れ土地販売の枝で `notSelectableLot()` を呼ばない | 古い画面 2・手組み 2・JSON の本文 2・付け替え |
| M4 | `notSelectableLot()` の `$heldId` の比べを外す | 今の区画の「未販売」2 データ |
| M5 | 仕入れ土地販売の枝で、ステータスの断りを取り手の断りより先にする | 取り手が先 |
| M6 | `notSelectableLot()` の `IntegerRuleId::read()` を `idOf()` に | 手組みの「+」・JSON の本文 2・今の区画の「+N」（分譲地の「+」付きも落ちる） |
| M7 | `SELECTABLE_LOT_STATUSES` から `Negotiating` を外す | 商談中（土地・分譲地とも）・選択肢 |
| M8 | 仕入れ土地販売の枝で `ReProjectLot::class` を渡す | 古い画面・手組み・付け替え（別の表を引いて null） |
| M9 | 仕入れ土地販売の枝の `$heldId` を `lot_id` の列から読む | 今の区画の「未販売」2 データ |
| M10 | 住宅事業: `ProcurementLotClaims::refusal()` の先頭で未販売の区画を断る | `test_an_unsold_lot_can_still_be_chosen_for_a_building` |

Expected: どの行も、表のテストが狙った理由（「入力エラーに…が出ていない」など）で落ちる。表に無いテストが落ちたら理由を読んで、表の誤りか穴かを分ける。
緑のまま通る行が出たら、テストを足して当て直す。

- [ ] **Step 2: 全件・ビューの lint**

Run: `…/phpunit --display-phpunit-deprecations`
Expected: OK・警告と非推奨 0（着手前は 6106 本）

Run: `/opt/homebrew/opt/php@8.3/bin/php artisan view:cache && for f in storage/framework/views/*.php; do /opt/homebrew/opt/php@8.3/bin/php -l "$f" >/dev/null || echo "INVALID: $f"; done; /opt/homebrew/opt/php@8.3/bin/php artisan view:clear`（`APP_KEY` を付ける）
Expected: INVALID 0（330 本）

- [ ] **Step 3: 実ブラウザ**（使い捨ての SQLite の写し＋`artisan serve` ＋ Playwright。作業場所で `npm run build`）

1. 区画 2 つ（1 号地 未販売・2 号地 販売中）の土地: 登録画面で土地を選ぶと区画の選択肢は 2 号地だけ・注記が新しい文
2. 区画がどれも未販売の土地は、仕入れ案件の選択肢に出ない
3. 2 号地を選んで、送る前に DB で 2 号地を未販売にしてから送る → 全文の断り・区画と土地の契約額と原価が空で戻る
4. 契約のある区画を成約のまま編集画面で開き、メモだけ変えて保存できる
5. 375px・1440px で `main` の横のはみ出し 0・コンソールのエラーは意図した入力エラーのほか 0

- [ ] **Step 4: 記録してコミット**

この計画の末尾に「実測記録」（変異の表の結果・全件の本数・lint・実ブラウザ）を書く。

```bash
git add docs/superpowers/plans/2026-12-07-land-lot-status-check.md
git commit -m "docs: 土地の区画のステータスの確かめの変異と実ブラウザの記録" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 3: 文書と本番反映

**Files:**
- Modify: `docs/RULES.md`（Bug の行を 1 つ足す。番号は書く直前に最新の `13.x` で数える＝今は #159）
- Modify: `docs/BACKLOG.md`（節を 1 つ・「バックログ完了状況」に 1 段落）
- Modify: `CLAUDE.md`（「全 158 件」の件数）

- [ ] **Step 1: 文書を書いてコミット**

RULES の行: 症状（古い画面・手で組んだ送信で、未販売・成約の土地の区画に不動産の契約が付いた）・原因（選択肢も保存もステータスを見ていなかった。分譲地は Bug #156 で直したが土地は残っていた）・
直し方（`SELECTABLE_LOT_STATUSES` を土地にも・今の区画は問わない・取り手の文が先・住宅事業は変えない・#21 の形は区画を販売中にしてからつなぐ）・テストと変異の数。

```bash
git add docs/RULES.md docs/BACKLOG.md CLAUDE.md
git commit -m "docs: 不動産の契約で選ぶ土地の区画を販売中・商談中に絞った記録" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

- [ ] **Step 2: 本番の読み取り**（利用者の一言の承認を取ってから。`ssh mitsuwa-ud@www3586.sakura.ne.jp /bin/sh < 手順ファイル`・`artisan tinker --execute`・php は 8.3 を名指し。件数と id だけ）

- 紐付けの無い（取り手の無い）成約の土地の区画の数（#21 の形。0 でなければ、その土地の区画を販売中にしてから契約につなぐよう利用者に伝える）
- 販売中の土地のうち、空いている区画がどれも未販売か成約で、反映すると契約の登録画面の選択肢から消えるものの数と id
- 区画のある土地の不動産の契約で、今の区画が未販売のもの（今の区画のままなら保存できる。数えるだけ）
- 変わるファイル（コントローラ 1・ビュー 2）の md5 が今の `13.x` と一致・`laravel.log` が「Nov 18 01:45（3333 行）のまま」

- [ ] **Step 3: 早送りと反映**（利用者の一言の承認を取ってから）

`git merge-base --is-ancestor 13.x land-lot-status` と ListAgents で、13.x が進んでいないこと・13.x を動かすほかの会話が無いことを確かめる →
`ExitWorktree(keep)` → main repo で `git checkout 13.x && git merge --ff-only land-lot-status` → `vendor/bin/phpunit` が無いことを確かめて `./deploy.sh`
（DB 変更・新しいクラス・ルート・依存の変更なし＝ dump-autoload は要らない）

- [ ] **Step 4: 反映の後の読み取り**（承認のうえ）: 3 本の md5・`php -l`・コンパイル済みビューの lint（本番は 331 本の見込み）・`laravel.log` が「Nov 18 01:45（3333 行）のまま」

- [ ] **Step 5: 記録**: BACKLOG の節に「本番反映」の表・見出しを「本番反映済み」に。変異の実行役と結果（作業場所の `.claude/route-coverage-tools/mutate/mutate_lls.py`・`results-land-lot-status*`）を main repo の同じ場所へ写す。push は「push して」と言われたときだけ

---

## 実測記録（2026-12-07）

### Task 1

- 足したテストは、守りのテスト（商談中を選べる・今の区画はステータスを問わない・取り手の文が先・住宅事業は未販売も選べる）を除き、直す前のコードで「入力エラーに…が出ていない」「未販売・成約の区画が選択肢に出ている」の赤を確かめてから直した（`8a32d460`）
- 不動産と住宅事業のテスト: OK (1441 tests, 31364 assertions)

### Task 2 — 変異（作業場所の `.claude/route-coverage-tools/mutate/mutate_lls.py`・不動産と住宅事業のテスト 1441 本で流す）

1 回目（`results-land-lot-status.{json,txt}`・12 行・1291 秒）は 8 行が MATCH、4 行（M2・M4・M5・M9）が DIFF。DIFF はどれも表に無いテストが**多く**落ちただけ（期待のテストは期待の理由で落ちた）で、落ちた理由を読むと同じ仕組みだった＝**期待の書き方の誤り**。表を広げて 4 行だけ当て直し（`results-land-lot-status.rerun-M2-M4-M5-M9.*`）、4 行とも MATCH。
計画の M10（住宅事業の**保存**で未販売を断る）は、実行役では選択肢の側に当てていた → 保存の側を M10b として足して当てた（`results-land-lot-status.rerun-M10b.*`）。

| # | 変異 | 落ちた本数 | 結果 |
|---|---|---|---|
| C0 | カナリア: 登録画面の区画の注記を変える | 1 | MATCH（作業場所のコードを読んでいる） |
| M1 | 選択肢からステータスの絞り込みを外す（直す前の形） | 5 | MATCH |
| M2 | 選択肢で今の区画もステータスで外す | 6 | 1 回目 DIFF → 表を広げて MATCH（Bug #146 の古い画面の契約の編集・「ほかにも取られている今の区画」の保存と画面の 3 本も落ちる＝今の区画が成約の既存のテスト） |
| M3 | 保存の確かめを外す（直す前の形） | 7 | MATCH |
| M4 | 保存の確かめで今の区画もステータスで断る | 10 | 1 回目 DIFF → MATCH（Bug #146 の古い画面の契約の編集も「更新しました」が出ず落ちる） |
| M5 | 断りの順を逆にする（取られた区画でもステータスの文） | 2 | 1 回目 DIFF → MATCH（区画 2 つの土地に契約 2 件のテストも取り手の文が出ず落ちる） |
| M6 | 区画の番号を数字だけで読む（`+1`・1.0・true を読まない） | 4 | MATCH |
| M7a | 選択肢で商談中を外す | 2 | MATCH |
| M7b | 保存の確かめで商談中を断る | 2 | MATCH |
| M8 | 土地の確かめに分譲地の区画のクラスを渡す | 7 | MATCH |
| M9 | 「今の区画」を分譲地の欄（`lot_id`）から読む | 4 | 1 回目 DIFF → MATCH（M4 と同じ 1 本が増えた） |
| M10 | 住宅事業の区画の選択肢からも未販売を外す | 1 | MATCH |
| M10b | 住宅事業の建売の保存で未販売の区画を断る | 1 | MATCH（「帯（success）に「建売物件「HS-001」を登録しました。」が出ていない」） |

**穴 0・等価 0**（緑のまま通った行は無い）。どの行も当てる前に作業ツリーが空・当てたあと `git diff --stat` が 1 ファイル・戻したあと空。

### Task 2 — 全件・lint

- 全件（`--display-phpunit-deprecations`）: **OK (6120 tests, 76980 assertions)**・警告と非推奨 0・4 分 42 秒・182.00 MB（着手前は 6106 本＝+14）
- コンパイル済みビュー: **330 本 / INVALID 0**

### Task 2 — 実ブラウザ（使い捨ての SQLite＋`artisan serve`〈`APP_DEBUG=false`〉＋ Playwright の Chromium）

作業場所に `node_modules` が無いので、main repo のビルド（`app-o1yvrcrl.css`・`app-NiVQbl_Q.js`）を `public/build` へリンクした（今回は新しい Tailwind のクラスを足していない）。確認のあとでリンク・セッションのファイル・使い捨ての DB を消した。

| # | 確認 | 結果 |
|---|---|---|
| 1 | 1 号地 未販売・2 号地 販売中の土地: 登録画面で選ぶと区画の選択肢は 2 号地だけ（1 つなので自動で選ばれ、土地の契約額 10,000,000・原価 10,000,000）・注記は新しい文 | OK |
| 2 | 区画がどれも未販売の土地（RE-PRC-102）は、仕入れ案件の選択肢に出ない（出るのは 101・103） | OK |
| 3 | 2 号地を選んだあと DB で 2 号地を未販売にしてから送る → 「この区画（2号地）はステータスが「未販売」のため選べません。販売中・商談中の区画を選んでください。」・戻った画面は区画・土地の契約額・原価が空（その土地は選べる区画が無くなったので仕入れ案件の欄も空）・買主は残る・契約は増えない | OK |
| 4 | 区画が成約の契約（RE-PRC-103 の 1 号地）の編集画面: 今の区画が選ばれたまま（選択肢は成約の 1 号地と販売中の 2 号地）・メモだけ変えて「契約情報を更新しました。」・区画は 1 号地・成約のまま | OK |
| 5 | 登録・編集 × 1440px・375px で `main` の横のはみ出し 0・区画の選択欄は枠の中・コンソールのエラーは使い捨ての DB に `ms_*` が無い経営ダッシュボードの 500 の 1 件だけ | OK |
