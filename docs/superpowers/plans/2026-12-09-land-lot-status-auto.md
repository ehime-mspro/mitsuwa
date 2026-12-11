# 区画のステータスの自動の動き（土地の区画管理 その1）Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 仕入れ案件（土地）と分譲地の区画のステータスを案件のステータスに合わせて動かす。案件を販売中にしたら未販売の区画を販売中に、販売中より前に戻したら何にも紐づいていない販売中の区画を未販売にする。区画を足すときの初期値・契約の無い建売につなぐとき・紐付けが外れて区画を戻すときも「売れていない区画のステータス」にそろえる。

**Architecture:** 決まりは新しいクラス `App\Support\LotStatusAutomation` の 1 か所（判定は 2 つの enum のメソッド）。案件の 4 つの保存の経路（仕入れ案件・分譲地の `update`・`updateStatus`）は、案件の保存と区画の書き換えを 1 つのトランザクションにする。紐付けが外れて区画を戻す所（W6）は `ReProcurementLot::markReleased()` と新しい `ReProjectLot::markReleased()` に集め、戻し先は戻す前の案件のステータスで決める。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade + Alpine.js 3 / Tailwind v4 / PHPUnit（SQLite）

**Spec:** `docs/superpowers/specs/2026-12-09-land-lot-management-design.md` の §5（承認済み 2026-12-09）。§6 は別の計画 `docs/superpowers/plans/2026-12-09-land-lot-management-screen.md`（この計画のあとに実行する）。⚠ §2.1 の `ReContractController` の行番号は W5 と W6 が入れ違い。正しくは W5（成約にする）= 389・414・863・871 ／ W6（販売中に戻す）= 386・413・444・458。行番号はどれも aabff7b8 のもの（前の Task で動いていたら grep で探す）

## Global Constraints

- 言葉は設計書 §5.1 のまま:
  - **販売中より前**: 仕入れ案件は 情報入手・現地調査・査定・検討・交渉中・契約・決済完了 ／ 分譲地は 情報入手・検討・交渉中・契約・決済完了
  - **売っている**: 販売中・販売済（enum では `ProcurementStatus::Selling`・`Sold` ／ `ProjectStatus::Selling`・`SoldOut`）
  - **終わり**: 不成約（仕入れ案件）・不成立（分譲地）＝ `Lost`。「売っている」「販売中より前」のどちらでもない
  - **売れていない区画のステータス**: 案件が「売っている」なら販売中（`on_sale`）、それ以外（終わり・null を含む）なら未販売（`unsold`）
- 変えないもの: 一覧の小窓の応答（JSON `{success, status: {value, label, badge_class}}`）・成功の文（「仕入れ案件「…」を更新しました。」「分譲地「…」を更新しました。」）・案件のステータスの歯止め（`ReProcurement::statusRefusal()`・`ProcurementController::statusLockRule()`＝Bug #139・#145）・分譲地の `updateStatus` に歯止めを足さない・`syncStatusFromLots()`（両モデル）・`ContractProcurementLots::SELECTABLE_STATUSES`・W5（区画を成約にする所）・W7（`ProcurementToProjectConverter` はステータスをそのまま写す）・分譲地の区画管理の画面の見た目と Ajax（追加の初期値だけ変える）・DB とルート
- 住宅事業の区画をステータスで絞らない（範囲外）。本番のデータは自動で書き換えない（反映のときに読み取りで数えて利用者が決める。設計書 §7）
- `x-show` の要素に `:style` を併用しない。`x-show` の要素は最初 `style="display: none;"`
- 保存前のステータスは update の**前**に `$case->status` で取る（update のあとは `getOriginal()` も新しい値になる）。列を絞ったモデルを渡さない
- `resources/views/approvals/` と `.env` 系は触らない。git stash・`--no-verify`・push は使わない
- サブエージェントは sonnet 以上（haiku は使わない）。コミットの末尾は自分の文脈が示す Co-Authored-By の行（この会話では `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`）。`git commit -F <scratchpad のメッセージファイル>`
- テストは作業場所の cwd で `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations <パス>`。DataProvider は `#[DataProvider]` 属性（`@dataProvider` は使わない）。テストの期待の文と値は直書きする（定数を引かない）
- zsh では `grep -rn … '--include=*.php'` と引用する
- 変異は先にコミットしてから当てる: `git status --porcelain` が空 → 当てる → `git diff --stat` が非空 → 落ちたテストを**理由の文まで**期待と比べる → 戻して porcelain が空

## 決めたこと（設計書 §9 の任された所）

1. 決まりは `App\Support\LotStatusAutomation`（static メソッドだけ）。判定は `ProcurementStatus`・`ProjectStatus` に同じ名前の `isSellingOrSold()`・`isBeforeSelling()`
2. 販売中にした（前が `Selling` でなく後が `Selling`）→ その案件の未販売の区画を全部販売中。紐付けは見ない（§5.2）。前が販売済・終わり・null でも同じ
3. 前が「売っている」・後が「販売中より前」→ 販売中の区画のうち取られていないものを未販売。「取られている」は `ProcurementLotClaims::takenLotIds()`・`ProjectLotClaims::takenLotIds()`（契約・建売〈契約の前から〉・契約以降の注文住宅。見積りの注文住宅だけが付いた区画は取られていない）（§5.3・§10 の 4）
4. ほか（終わりへ・販売中より前どうし・売っているどうし・販売中より前 → 販売済）は何もしない。集約（`syncStatusFromLots()`）は呼ばない（どの場合も集約の結果は変わらない）
5. 区画の書き換えはクエリビルダの update（`$case->lots()->where('status', …)->update([...])`。今の `mark()` と同じくモデルのイベントを通さない）
6. W6 は `markReleased(?int $lotId): void`: 区画を `unsoldLotStatus(その時点の案件のステータス)` にしてから案件の `syncStatusFromLots()`。土地は `ReProcurementLot::markOnSale()` の改名、分譲地は `ReProjectLot` に同じ名前・同じ形で足す。呼び出し側に今ある集約の呼び出しは消さずに残す（同じ集約をもう一度呼ぶだけ）
7. 区画を足すフォームの初期値（W1・W4）と、契約の無い建売につなぐとき（W2。Bug #146 の候補の指紋も）は `unsoldLotStatus(案件のステータス)`

## Review Focus

1. **保存が途中で落ちたら、案件も区画も変わらない**（4 つの経路とも。画面は今どおり 500）→ Task 3 の失敗のテスト
2. **販売中のまま保存し直しても、手で未販売にした区画はそのまま**（きっかけは「販売中でなかった → 販売中」だけ）→ Task 2・Task 3
3. **追加の画面を開いたあとで案件が販売中になったら**、候補の指紋が変わり `LINK_STALE` で断る（画面の「（区画は未販売）」と違う値で保存しない）→ Task 5
4. **売るのをやめても**、契約・建売（契約の前も）・契約以降の注文住宅が付いた区画と、商談中・成約の区画は変えない。見積りの注文住宅だけが付いた区画は未販売になる → Task 2
5. **販売中 → 不成約／不成立や、販売中より前どうしの変化では区画を変えない** → Task 2・Task 3

---

### Task 0: 作業場所を整える

**Files:** なし（`vendor/` と `.claude/route-coverage-tools/` は git の管理外）

- [ ] **Step 1: 状態を確かめる**

Run: `cd /Users/masanori/site/manage/.claude/worktrees/land-lot-management && git status --porcelain && git log --oneline -1 && git merge-base --is-ancestor 13.x HEAD && echo ancestor-ok && ls vendor/bin/phpunit`
Expected: porcelain は空・HEAD は 2 本の計画のコミット・`ancestor-ok`・phpunit がある

- [ ] **Step 2: 変異の実行役の置き場所を作る**

Run: `mkdir -p .claude/route-coverage-tools/mutate && cp /Users/masanori/site/manage/.claude/route-coverage-tools/mutate/mutate_lth.py .claude/route-coverage-tools/mutate/mutate_lsa.py`
Expected: `mutate_lsa.py` がある（中の表は Task 6 で書き換える）

- [ ] **Step 3: 不動産と住宅事業のテストが緑であることを確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing tests/Unit/RealEstate`
Expected: `OK (… tests, … assertions)`。本数を控える（Task 6 で比べる）

---

### Task 1: 案件のステータスの判定と「売れていない区画のステータス」

**Files:**
- Modify: `app/Enums/ProcurementStatus.php`・`app/Enums/ProjectStatus.php`
- Create: `app/Support/LotStatusAutomation.php`
- Test: `tests/Unit/RealEstate/ProcurementStatusTest.php`（`PHPUnit\Framework\TestCase` のまま広げる）・Create `tests/Unit/RealEstate/ProjectStatusTest.php`・`tests/Unit/Support/LotStatusAutomationTest.php`

**Interfaces:**
- Produces: `ProcurementStatus::isSellingOrSold(): bool`・`ProcurementStatus::isBeforeSelling(): bool`（`ProjectStatus` も同じ名前）・`LotStatusAutomation::unsoldLotStatus(ProcurementStatus|ProjectStatus|null $status): LotStatus`

- [ ] **Step 1: 失敗するテストを書く**

`ProcurementStatusTest` に足す（`ProjectStatusTest` も同じ形で、値は info_obtained・assessment・negotiating・contracted・settled が `[false, true]`・selling・sold_out が `[true, false]`・lost が `[false, false]`）:

```php
#[DataProvider('statuses')]
public function test_selling_and_before_selling(string $value, bool $sellingOrSold, bool $beforeSelling): void
{
    $status = ProcurementStatus::from($value);
    $this->assertSame($sellingOrSold, $status->isSellingOrSold());
    $this->assertSame($beforeSelling, $status->isBeforeSelling());
}

public static function statuses(): array
{
    return [
        'info_obtained' => ['info_obtained', false, true],
        'site_survey' => ['site_survey', false, true],
        'assessment' => ['assessment', false, true],
        'negotiating' => ['negotiating', false, true],
        'contracted' => ['contracted', false, true],
        'settled' => ['settled', false, true],
        'selling' => ['selling', true, false],
        'sold' => ['sold', true, false],
        'lost' => ['lost', false, false],
    ];
}

public function test_every_status_is_listed(): void
{
    $this->assertSame(count(ProcurementStatus::cases()), count(self::statuses()));
}
```

`LotStatusAutomationTest`（`PHPUnit\Framework\TestCase`）: 2 つの enum の全部の値と null を 1 つの DataProvider に並べ、`unsoldLotStatus()` の返す `LotStatus` の値を見る。selling・sold・sold_out → `'on_sale'` ／ ほかの全部と null → `'unsold'`。データの数が `count(ProcurementStatus::cases()) + count(ProjectStatus::cases()) + 1` と同じことも見る。

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Unit/RealEstate tests/Unit/Support/LotStatusAutomationTest.php`
Expected: FAIL（`Call to undefined method …::isSellingOrSold()`・`Class "App\Support\LotStatusAutomation" not found`）

- [ ] **Step 3: 実装する**

enum の 2 つのメソッドは `match ($this)` で case を名指しする（`default` を書かない＝ case を足したら落ちる）。`unsoldLotStatus()` は `$status?->isSellingOrSold() ? LotStatus::OnSale : LotStatus::Unsold`。

- [ ] **Step 4: 緑を確かめる**

Run: Step 2 と同じ
Expected: `OK`

- [ ] **Step 5: コミット**

`git add app/Enums/ProcurementStatus.php app/Enums/ProjectStatus.php app/Support/LotStatusAutomation.php tests/Unit/RealEstate tests/Unit/Support/LotStatusAutomationTest.php` → 件名 `feat: 区画の戻し先を案件のステータスで決める部品を足す`

---

### Task 2: 案件のステータスの変化に合わせて区画を書き換える

**Files:**
- Modify: `app/Support/LotStatusAutomation.php`
- Test: Create `tests/Feature/RealEstate/CaseStatusLotAutomationTest.php`（`Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase` を継ぐ）

**Interfaces:**
- Consumes: Task 1 の全部・`ProcurementLotClaims::takenLotIds(array $procurementIds, … $except = null)`（51 行）・`ProjectLotClaims::takenLotIds(array $projectIds, … $except = null)`（39 行）
- Produces: `LotStatusAutomation::afterCaseStatusChange(ReProcurement|ReProject $case, ProcurementStatus|ProjectStatus|null $before): void`（`$case->status` は保存したあとの値。Task 3・その2 が使う）

- [ ] **Step 1: 失敗するテストを書く**

どのテストも DataProvider で土地と分譲地の両方を回す（データの名前に `procurement`・`project` を入れる。分譲地の「販売済」は `sold_out`）。案件を前のステータスで作り、区画を作り、`$case->update(['status' => <後>])` → `LotStatusAutomation::afterCaseStatusChange($case, <前の enum か null>)` → 区画を `fresh()` して `status->value` を見る。取る側の作り方は今のテストを写す（土地: `ProcurementContractLockTest::landWithLots()`・`buildingOn()`・`orderOn()` ／ 分譲地: `ProjectLotClaimsTest` の作り方）。

| テスト | 前 → 後 | 区画（前） | 期待（後） |
|---|---|---|---|
| `test_setting_selling_puts_every_unsold_lot_on_sale`（前を settled・info_obtained・lost・sold〈sold_out〉・null で回す） | <前> → selling | 未販売（空き）・未販売（契約に取られている）・商談中・成約・販売中 | on_sale・on_sale・negotiating・sold・on_sale |
| `test_saving_selling_again_keeps_unsold_lots` | selling → selling | 未販売 | unsold |
| `test_turning_back_frees_only_untaken_on_sale_lots`（前を selling・sold〈sold_out〉、後を settled・info_obtained で回す） | <前> → <後> | 販売中（空き）・販売中（契約）・販売中（契約の無い建売）・販売中（見積りの注文住宅だけ）・商談中・成約 | unsold・on_sale・on_sale・unsold・negotiating・sold |
| `test_moving_to_lost_changes_nothing` | selling → lost | 販売中（空き）・未販売 | on_sale・unsold |
| `test_moves_within_before_selling_change_nothing`（settled → contracted・info_obtained → settled） | <前> → <後> | 未販売・販売中（空き） | unsold・on_sale |
| `test_moving_from_before_selling_to_sold_changes_nothing` | settled → sold〈sold_out〉 | 未販売 | unsold |
| `test_lots_of_another_case_are_untouched` | settled → selling | ほかの案件（settled）の未販売 | unsold |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/CaseStatusLotAutomationTest.php`
Expected: FAIL（`Call to undefined method App\Support\LotStatusAutomation::afterCaseStatusChange()`）

- [ ] **Step 3: `afterCaseStatusChange()` を実装する**

決めたこと 2〜5 のとおり。取られている区画は土地なら `ProcurementLotClaims::takenLotIds([$case->id])`、分譲地なら `ProjectLotClaims::takenLotIds([$case->id])`（返す形は読んで確かめ、区画の id の配列にして `whereNotIn('id', …)` に渡す）。区画は `$case->lots()`（両モデルの hasMany）。無ければ止めて報告する。

- [ ] **Step 4: 緑を確かめる**

Run: Step 2 と同じ ／ Expected: `OK`

- [ ] **Step 5: コミット**

件名 `feat: 案件のステータスの変化に合わせて区画のステータスを書き換える`

---

### Task 3: 案件の 4 つの保存の経路で、案件と区画を 1 つのトランザクションで変える

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ProcurementController.php`（`update` 300〜311・`updateStatus` 317〜）
- Modify: `app/Http/Controllers/RealEstate/ProjectController.php`（`update` 249〜・`updateStatus` 265〜）
- Test: Create `tests/Feature/RealEstate/Screens/CaseStatusLotScreensTest.php`（`RealEstateScreenTestCase` を継ぎ、`Tests\Concerns\FailsImportWrites`・`Tests\Concerns\ExpectsSaveFailure` を使う）

**Interfaces:**
- Consumes: Task 2 の `LotStatusAutomation::afterCaseStatusChange($case, $before)`
- Produces: なし（その2 も同じ 4 つの経路を通る）

送り方は今のテストを写す（要求を手で組まない）:
- 仕入れ案件の一覧の小窓: `ProcurementContractLockTest::chooseOnList()`（35 行）の形。`htmlOf(route('realestate.procurements.index', ['status' => '<前>']))` → 手順 `data.select(data.options.find(function (o) { return o.value === "<後>"; }));` → `driveAlpine($html, 'realestateStatusCell', xData($html, 'realestateStatusCell'), $steps)` → `sendCaptured($run['requests'][0])`
- 仕入れ案件の編集: `ProcurementLotScreensTest::procurementEditForm()`（663 行）の形（`browserForm(…, 'procurementForm', …, ['function supplierPicker('])`）で `status` だけ書き換えて送る
- 分譲地の一覧の小窓: `ProjectScreensTest::test_the_status_is_changed_from_the_list`（135〜150 行）の形（`projectStatusCell`）。一覧の既定の絞り込みで案件が出ないときは `?status=` を付ける
- 分譲地の編集: `parseForm($this->htmlOf(route('realestate.projects.edit', $p)), 'action="' . route('realestate.projects.update', $p) . '"')` → `status` を書き換えて `submit()`（`ProcurementConversionTest` 620 行の形）

- [ ] **Step 1: 失敗するテストを書く**

| テスト | 経路 | 案件（前 → 後） | 区画（前） | 期待 |
|---|---|---|---|---|
| `test_setting_selling_from_the_procurement_list_puts_unsold_lots_on_sale` | 仕入れ案件の小窓 | 土地 決済完了 → 販売中 | 未販売・商談中 | 200・JSON の `success` が true で `status.value` が `selling`・区画 on_sale・negotiating |
| `test_turning_back_from_the_procurement_edit_frees_untaken_lots` | 仕入れ案件の編集 | 土地 販売中 → 決済完了 | 販売中（空き）・販売中（契約の無い建売） | 詳細へ転送・帯「仕入れ案件「{番号}」を更新しました。」・区画 unsold・on_sale |
| `test_setting_selling_from_the_project_list_puts_unsold_lots_on_sale` | 分譲地の小窓 | 決済完了 → 販売中 | 未販売・成約 | 200・区画 on_sale・sold |
| `test_turning_back_from_the_project_edit_frees_untaken_lots` | 分譲地の編集 | 販売中 → 決済完了 | 販売中（空き）・販売中（契約の無い建売） | 詳細へ転送・帯「分譲地「{番号}」を更新しました。」・区画 unsold・on_sale |
| `test_saving_the_edit_as_selling_again_keeps_unsold_lots`（土地・分譲地の DataProvider） | 編集 | 販売中 → 販売中（備考だけ変える） | 未販売 | 区画 unsold（Review Focus 2） |
| `test_moving_to_lost_from_the_list_keeps_lots` | 仕入れ案件の小窓 | 土地 販売中 → 不成約 | 販売中（空き）・未販売 | 区画 on_sale・unsold（Review Focus 5） |
| `test_a_failed_lot_write_rolls_back_the_case`（4 経路の DataProvider） | 4 経路 | 決済完了 → 販売中 | 未販売 | `FailsImportWrites::failQuery('/^update "re_procurement_lots" /i')`（分譲地は `re_project_lots`）＋ `assertSaveFails(fn () => …)` → 案件は決済完了のまま・区画 unsold（Review Focus 1） |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/Screens/CaseStatusLotScreensTest.php`
Expected: FAIL。書き換えるはずの区画が `unsold` のまま／`on_sale` のまま・失敗のテストは例外が出ない（区画を書き換えないので落とす所に届かない）。保存し直し・不成約の 2 本は今の動きのまま緑でよい

- [ ] **Step 3: 4 つの経路を直す**

どれも同じ形: 入力チェックのあと、update の**前**に `$before = $procurement->status;`（分譲地は `$project`）を取り、今の update（`updated_by` を含む）と `LotStatusAutomation::afterCaseStatusChange($procurement, $before)` を `DB::transaction(function () use (…) { … })` で包む。入力チェック・`statusLockRule()`・応答（転送と帯の文・JSON）は 1 字も変えない。

- [ ] **Step 4: 緑を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing`
Expected: `OK`。前からあるテストが落ちたら、理由が「案件を販売中にしたので区画が unsold → on_sale になった（または戻した）」ことだけかを見る。そうならテストの前提を新しい決まりに合わせ、コメント「案件を販売中にすると未販売の区画も販売中になる（2026-12-09 の決まり）」を添える。別の理由なら止めて報告する

- [ ] **Step 5: コミット**

件名 `feat: 案件のステータスを手で変えたら区画のステータスも 1 つのトランザクションで変える`

---

### Task 4: 紐付けが外れた区画を、案件のステータスに合わせて戻す（W6）

**Files:**
- Modify: `app/Models/ReProcurementLot.php`（`markOnSale()` 116 → `markReleased()`・`markSold()` の docblock 108 の「旧の区画を markOnSale()」）
- Modify: `app/Models/ReProjectLot.php`（`markReleased()` を足す）
- Modify: W6 の呼び出し — `app/Models/HsProperty.php` 160・165（docblock 154〜157）／ `app/Http/Controllers/RealEstate/ReContractController.php` 386・413・444・458 ／ `app/Http/Controllers/Housing/CustomOrderController.php` 687・699（`syncLotStatus`。三項を if／else に）・714・725（`releaseLot`）／ docblock `app/Models/ReProcurement.php` 225・271
- Test: Create `tests/Feature/RealEstate/LotReleaseTest.php`。改名: `grep -rln markOnSale tests/` が示すファイル（`ProcurementLotPartsTest` 46・52・57・63・64 ／ `ProcurementLotModelTest` 128・132・135〜137 ／ `ProcurementLotClaimsTest` 338・349〜350）

**Interfaces:**
- Consumes: Task 1 の `LotStatusAutomation::unsoldLotStatus()`
- Produces: `ReProcurementLot::markReleased(?int $lotId): void`・`ReProjectLot::markReleased(?int $lotId): void`（null・無い区画なら何もしない ／ 区画を `unsoldLotStatus(その時点の案件のステータス)` にしてから、案件の `syncStatusFromLots()`）

- [ ] **Step 1: 失敗するテストを書く**

`LotReleaseTest`（`RealEstateScreenTestCase` を継ぐ）:

| テスト | 中身 | 期待 |
|---|---|---|
| `test_a_released_land_lot_follows_the_case_status`（DataProvider: 決済完了・情報入手・販売中・販売済・不成約） | 区画 1 つ（成約）の土地で `ReProcurementLot::markReleased($lot->id)` | 決済完了・情報入手・不成約 → unsold ／ 販売中・販売済 → on_sale ／ 案件は 販売済 → 販売中（集約）、ほかは変わらない |
| `test_a_released_project_lot_follows_the_case_status`（決済完了・販売中・販売済〈sold_out〉・不成立） | 分譲地で `ReProjectLot::markReleased()` | 同じ（sold_out → selling） |
| `test_releasing_nothing_does_nothing`（土地・分譲地） | `markReleased(null)`・無い id | 例外なし・何も変わらない |
| `test_callers_release_by_case_status`（DataProvider で経路ごと） | 下の表 | 下の表 |

経路（送り方はそれぞれの画面が描いたフォーム。小窓は画面の JS が組んだ要求）:

| 経路 | 案件 | 期待（外れた区画） |
|---|---|---|
| 不動産の契約の削除（土地の区画 458） | 土地 決済完了 | unsold |
| 不動産の契約の削除（分譲地の区画 444） | 分譲地 決済完了 | unsold |
| 不動産の契約の区画の付け替え（土地 413・分譲地 386） | 販売中 | 旧 on_sale・新 sold |
| 建売の契約の削除（`HsProperty::releaseLots()` 160・165） | 土地・分譲地とも 決済完了 | unsold |
| 注文住宅を一覧の小窓で見積りへ戻す（687・699） | 決済完了 | unsold |
| 契約以降の注文住宅の削除（714・725） | 販売中 | on_sale |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/LotReleaseTest.php`
Expected: FAIL（`markReleased()` が無い・決済完了の行が `on_sale`）

- [ ] **Step 3: 実装する**

`markOnSale()` を `markReleased()` に改名して戻し先を変え、`ReProjectLot` に同じ名前・同じ形で足す。W6 の呼び出しを全部 `markReleased()` にする（分譲地の区画を直接 `update(['status' => LotStatus::OnSale])` していた所も）。呼び出しのあとにある集約（`syncStatusFromLots()`・`settleForHousing()`）は残す（決めたこと 6）。docblock の「販売中に戻す」を「案件のステータスに合わせて未販売か販売中に戻す」に。テストの `markOnSale` も改名する。

- [ ] **Step 4: 緑を確かめる**

Run: `grep -rn markOnSale app/ tests/`（Expected: 0 件）→ テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing tests/Unit`
Expected: `OK`。前からあるテストは「紐付けが外れたら区画は販売中」を前提にしているものが落ちる（候補 19 ファイル: `AjaxErrorFeedbackTest` ／ RealEstate の `ProjectSoldStatusTransitionTest`・`ProcurementLotPartsTest`・`DeletionGuardTest`・`ProcurementLotStatusSyncTest`・`ReContractBuyerRankTest` ／ RealEstate/Screens の `ProjectScreensTest`・`ContractProcurementLotTest`・`ProcurementLotModelTest`・`ProcurementLotScreensTest`・`ProcurementConversionTest`・`ContractScreensTest`・`ProcurementLotLinkScreensTest`・`ContractProjectLotTest`・`ContractBuyerChoiceTest` ／ Housing/Screens の `ProcurementLotCustomOrderTest`・`HousingDeleteTransactionTest`・`PropertyDeleteLotReleaseTest`・`ProcurementLotPropertyTest`）。⚠ `HousingScreenTestCase::procurement()` の既定は決済完了なので、住宅事業のテストはとくに多い。書き直すのは、落ちた理由が `on_sale` のはずが `unsold` で、案件が販売中より前のときだけ（期待を `unsold` に直し、コメント「案件が決済完了なので未販売に戻る（2026-12-09 の決まり）」）。ほかの理由で落ちたら止めて報告する

- [ ] **Step 5: コミット**

件名 `feat: 紐付けが外れた区画を案件のステータスに合わせて未販売か販売中に戻す`

---

### Task 5: 区画の追加の初期値と、契約の無い建売につなぐ区画のステータス

**Files:**
- Modify: `app/Support/ProcurementLotLinks.php`（private `statusFor()` 〜103 行と、それを呼ぶ `candidates()`）
- Modify: `app/Http/Controllers/RealEstate/ProcurementController.php`（`show()` の `$lotCreateDefaults` 223・229 の `'status'`）
- Modify: `app/Http/Controllers/RealEstate/ProjectController.php`（`lots()` 330〜・compact 410 に `$newLotStatus`）・`resources/views/realestate/projects/lots.blade.php`（`<select id="add-status">` 77 の選択肢 78〜81 に `@selected`・JS 309 と 392 の `status: 'unsold'` を `@json($newLotStatus)`）
- Test: `tests/Feature/RealEstate/Screens/ProcurementLotScreensTest.php`・`ProcurementLotLinkScreensTest.php`・`ProjectScreensTest.php`（足す）

**Interfaces:**
- Consumes: Task 1 の `LotStatusAutomation::unsoldLotStatus()`
- Produces: `ProcurementLotLinks::statusFor(ReContract|HsProperty|HsCustomOrder $owner, ReProcurement $procurement): LotStatus`（private。契約の無い建売 → `unsoldLotStatus($procurement->status)`・ほか → `Sold`）。ビューの変数 `$newLotStatus`（`LotStatus` の値の文字列）

- [ ] **Step 1: 失敗するテストを書く**

| テスト | 中身 | 期待 |
|---|---|---|
| `ProcurementLotScreensTest::test_the_add_form_starts_unsold_before_selling`（DataProvider: 土地 決済完了 → `unsold` ／ 販売中 → `on_sale`、それぞれ区画 0 件と 1 件） | 詳細を描く | 追加フォームの `lot-new-status` の選ばれている選択肢 |
| `ProcurementLotLinkScreensTest::test_a_building_without_a_contract_is_linked_by_case_status`（決済完了・販売中） | 区画を選んでいない契約の無い建売がある土地の詳細 → 描いた追加フォームを送る | 案内と hidden の指紋が `property:{id}=unsold`（販売中は `=on_sale`）・案内の「（区画のステータスは「未販売」になります）」（販売中は「販売中」）・作られた区画のステータス |
| `ProcurementLotLinkScreensTest::test_the_case_turning_selling_after_opening_is_link_stale` | 決済完了の土地で追加フォームを描く → 案件を `selling` に直接 update → 描いたフォームを送る | 入力エラー「区画を選んでいない契約・建売物件・注文住宅が、画面を開いたあとで変わりました。紐づけるものを確かめて、もう一度登録してください。」・区画は増えない（Review Focus 3） |
| `ProjectScreensTest::test_the_lot_add_starts_unsold_before_selling`（決済完了 → `unsold` ／ 販売中 → `on_sale`） | 区画管理の画面を描く | `<select id="add-status">` の選ばれている選択肢。`add-status` に `x-model` が付いていたら、`driveAlpine()` で開いた直後の `data.newLot.status` も同じ値 |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに 3 つのファイル
Expected: FAIL（決済完了でも `on_sale`・`unsold` が選ばれたまま・指紋が `=on_sale`）。直接 update のテストは、今は指紋が変わらないので区画が作られて落ちる

- [ ] **Step 3: 実装する**

`statusFor()` に案件を渡し（`candidates()` が受け取っている案件）、指紋もこの値で組まれる（`fingerprint()` は `candidates()` の `status` をつなぐだけ）。`show()` の 2 か所と `lots()` は `LotStatusAutomation::unsoldLotStatus($case->status)->value`。

- [ ] **Step 4: 緑を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing tests/Unit`
Expected: `OK`。落ちた前からあるテスト（指紋の `=on_sale`・追加の初期値・`ProcurementLotClaimsTest` の `linkedStatuses`）は Task 4 と同じ決まりで扱う

- [ ] **Step 5: コミット**

件名 `feat: 区画の追加の初期値と紐づける区画のステータスを案件のステータスに合わせる`

---

### Task 6: 全件・ビューの lint・変異・実ブラウザ

**Files:**
- Create: `.claude/route-coverage-tools/mutate/mutate_lsa.py`（作業場所の中・git の外。Task 0 で写した `mutate_lth.py` を元にする）・結果 `results-land-lot-status-auto.*`
- Modify: この計画の末尾に「実測記録 — Task 6」

**Interfaces:**
- Consumes: Task 1〜5 のすべて（コードは変えない。穴が見つかったときだけテストを足す）

- [ ] **Step 1: 全件を流す**

Run: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations`（作業場所の cwd・裏で流す）
Expected: `OK (N tests, …)`・警告・非推奨 0。N は Task 0 の本数より増えている

- [ ] **Step 2: コンパイル済みビューの lint**

Run: `php artisan view:cache` → `storage/framework/views/*.php` を 1 本ずつ `php -l` → `php artisan view:clear`（php は 8.3 を名指し）
Expected: 331 本 / INVALID 0

- [ ] **Step 3: 変異の表を書き、流す前に期待を埋める**

先にコミット済み・`git status --porcelain` が空であることを確かめる。1 通りずつ「当てる → `git diff --stat` が空でない → 不動産と住宅事業と `tests/Unit` のテストを流す → 落ちたテストの組と理由の 1 行目を記録 → `git checkout -- <当てたファイル>` → porcelain が空」。

| # | 変異 | 期待（落ちるテストと理由） |
|---|---|---|
| C0 | カナリア: 分譲地の更新の成功の文を 1 字変える | その文を見るテストだけ |
| M1 | `isSellingOrSold()` から `Sold`・`SoldOut` を外す | Task 1 の enum のテスト・Task 2 の `test_turning_back_frees_only_untaken_on_sale_lots` の前が販売済のデータ |
| M2 | `isBeforeSelling()` に `Lost` を足す／`Settled` を外す | Task 1 の enum のテスト・足す形は `test_moving_to_lost_changes_nothing`（Review Focus 5）・外す形は `test_turning_back_frees_only_untaken_on_sale_lots` の後が決済完了のデータ |
| M3 | `afterCaseStatusChange()` の「前が `Selling` でない」を外す | Task 2 の `test_saving_selling_again_keeps_unsold_lots` と Task 3 の同じ形の行（Review Focus 2） |
| M4 | 戻すときに `takenLotIds()` で外すのをやめる | Task 2・3 の「取られている区画は戻さない」（Review Focus 4） |
| M5 | 戻すときに商談中も未販売にする | 同上（商談中は残る） |
| M6 | 戻す条件を `isBeforeSelling()` でなく `! isSellingOrSold()` にする | Review Focus 5（販売中 → 不成約で区画が変わる） |
| M7〜M10 | 4 つの経路（仕入れ案件の更新・一覧の小窓・分譲地の更新・一覧の小窓）の `DB::transaction` を 1 つずつ外す | Task 3 の失敗の DataProvider のその経路の 1 データ（Review Focus 1） |
| M11 | 4 つの経路のどれかで `$before` を更新のあとで取る | その経路の「決済完了 → 販売中で未販売が販売中になる」 |
| M12・M13 | `markReleased()` がいつも `OnSale`（土地・分譲地） | Task 4 のモデルのテストと 6 行の表の「決済完了 → 未販売に戻る」 |
| M14 | `HsProperty` 165 行を直す前の「販売中にする」に戻す | Task 4 の建売の削除の行 |
| M15 | `ProcurementLotLinks::statusFor()` が案件を見ずにいつも `OnSale` | Task 5 の指紋・案内のテストと LINK_STALE のテスト（Review Focus 3） |
| M16・M17 | 仕入れ案件の詳細の 223・229 行を直す前の `OnSale` に戻す | Task 5 の追加の初期値のテスト |
| M18 | 分譲地の区画の画面の `@selected` を外す | Task 5 の分譲地の追加の初期値のテスト |
| M19 | `afterCaseStatusChange()` に更新のあとのステータスを前として渡す | Task 3 の「決済完了 → 販売中」の行 |

1 回目で期待と違ったら、落ちた理由を読み、表の書き方の誤りか穴かを決める。穴ならテストを足してコミットしてから、その行だけ当て直す。

- [ ] **Step 4: 実ブラウザ**

main repo の `.claude/route-coverage-tools/browser/README.md` の手順（使い捨ての SQLite・`artisan serve`・Playwright・画面が見えている状態）。作業場所で `npm run build` してから:
1. 仕入れ案件の一覧の小窓で、未販売の区画を持つ決済完了の土地を「販売中」→ 詳細の区画の表で未販売が販売中・取られている区画は変わらない
2. 同じ土地を「決済完了」に戻す → 取られていない販売中が未販売・商談中はそのまま
3. 分譲地の一覧の小窓で同じ 2 つ
4. 区画の追加の初期値: 決済完了の土地・分譲地 → 未販売、販売中 → 販売中
5. 1440px・375px で `main` の横のはみ出し 0・コンソールのエラー 0

- [ ] **Step 5: 記録してコミット**

この計画の末尾に「実測記録 — Task 6」（全件の本数・lint・変異の表の結果〈MATCH／穴／等価〉・実ブラウザの 5 項目）。件名 `docs: 区画のステータスの自動の動きの検証を記録する`

---

### Task 7: 最後の点検と記録

**Files:**
- Modify: `docs/BACKLOG.md`（新しい節「## ✅ 区画のステータスの自動の動き（土地の区画管理 その1）— 未反映」と「バックログ完了状況」に 1 段落）
- Modify: `docs/ARCHITECTURE.md`（`re_procurement_lots`・`re_project_lots` の行に「区画のステータスは案件のステータスにも合わせて動く（`LotStatusAutomation`）」）
- Modify: この計画の末尾

**Interfaces:**
- Consumes: Task 1〜6

- [ ] **Step 1: 最後の点検**

いちばん強いモデル（opus 以上）のサブエージェントに、読み取りだけで `13.x..HEAD` を見てもらう。渡すもの: この計画の Global Constraints・Review Focus・設計書 §5。返してもらうもの: Critical／Important／Minor とマージしてよいか。Important は直す前に赤のテストを書いてから直し、範囲を絞った点検をもう一度。Minor は BACKLOG の範囲外へ書く。

- [ ] **Step 2: 記録を書く**

BACKLOG の節には: 直す前・決めたこと 1〜7・直したこと（表）・検証（全件・lint・変異・実ブラウザ・点検）・範囲外（住宅事業の区画をステータスで絞ること・本番のデータの書き換え）・本番反映の手順。RULES.md には行を足さない（直したのは前からの欠陥でなく決まりの追加）。

- [ ] **Step 3: 全件をもう一度流してからコミット**

Run: Task 6 Step 1 と同じ
Expected: `OK`・警告・非推奨 0
件名 `docs: 区画のステータスの自動の動きを記録する`

- [ ] **Step 4: 変異の実行役と結果を main repo へ写す**

作業場所を消す前に（`ExitWorktree(keep)` のあと）、作業場所の `.claude/route-coverage-tools/mutate/mutate_lsa.py`・`results-land-lot-status-auto.*` を main repo の同じ場所へ写す（git の外）。

---

## 本番反映（この計画の外・利用者の承認を取ってから）

- 13.x の早送り・`./deploy.sh`・本番の読み取り（ssh）・push は、それぞれ利用者の一言の承認を取ってから
- DB 変更・ルート変更は無い。新しいクラス `App\Support\LotStatusAutomation` があるので、main repo の cwd で `composer dump-autoload --no-dev --optimize`（php は 8.3）のあと `./deploy.sh`
- 反映の前に、設計書 §7 の本番のデータ（土地 #9 の区画 1・#18 の区画 1 など、案件のステータスと区画のステータスが新しい決まりと食い違う区画）を読み取りで数え、書き換えるかは利用者が決める（自動では書き換えない）
- その2（区画管理の画面）と一緒に出すかは利用者が決める

---

## 実測記録 — Task 6（2026-12-11）

### 全件と lint

- 全件 **OK (6355 tests, 78960 assertions)**（PHP 8.3・`--display-phpunit-deprecations` で警告・非推奨 0・4 分 49 秒・186.00 MB。着手前は 6246 本）
- コンパイル済みビュー **331 本 / INVALID 0**

### 変異（22 行）

実行役は作業場所の `.claude/route-coverage-tools/mutate/mutate_lsa.py`、結果は `results-land-lot-status-auto.*`（どれも git の外）。
流したのは不動産・住宅事業・`tests/Unit` のテスト 2684 本。1 通りずつ「当てる → `git diff --stat` が空でない → 流す → 戻す → porcelain が空」。

| # | 変異 | 落ちた数 | 結果 |
|---|---|---|---|
| C0 | カナリア: 分譲地の編集の成功の文を変える | 2 | 1 回目 DIFF（同じ成功の文を見る `test_saving_the_edit_as_selling_again_keeps_unsold_lots` の「分譲地」のデータも落ちた＝表の書き漏れ）→ 期待を広げて当て直し MATCH |
| M1a | 仕入れ案件: 販売済を「販売中か販売済」から外す | 15 | MATCH |
| M1b | 分譲地: 完売を「販売中か完売」から外す | 7 | MATCH |
| M2 | 仕入れ案件: 不成約を「売り出す前」に入れる | 3 | MATCH |
| M2b | 仕入れ案件: 決済完了を「売り出す前」から外す | 4 | MATCH |
| M3 | 販売中のまま保存し直しても未販売の区画を販売中にする | 4 | MATCH |
| M4 | 戻すとき、取られた区画も未販売にする | 10 | MATCH |
| M5 | 戻すとき、商談中の区画も未販売にする | 8 | MATCH |
| M6 | 不成約・不成立へ動かしたときも未販売にする | 3 | MATCH |
| M7 | 仕入れ案件の編集のトランザクションを外す | 1 | MATCH |
| M8 | 仕入れ案件の一覧の小窓のトランザクションを外す | 1 | MATCH |
| M9 | 分譲地の編集のトランザクションを外す | 1 | MATCH |
| M10 | 分譲地の一覧の小窓のトランザクションを外す | 1 | MATCH |
| M11 | 仕入れ案件の編集: 保存したあとのステータスを「前」として渡す | 2 | MATCH |
| M12 | 土地の区画を戻すとき、いつも販売中にする | 6 | MATCH |
| M13 | 分譲地の区画を戻すとき、いつも販売中にする | 5 | MATCH |
| M14 | 建売の区画を戻すとき、分譲地の区画を直に販売中にする（今までの形） | 4 | MATCH |
| M15 | 契約の無い建売をつないだ区画をいつも販売中にする | 2 | MATCH |
| M16 | 土地の最初の区画の追加の初期値をいつも販売中にする | 1 | MATCH |
| M17 | 土地の 2 つ目からの区画の追加の初期値をいつも販売中にする | 1 | MATCH |
| M18 | 分譲地の区画の追加で販売中を選ばない | 1 | MATCH |
| M19 | 分譲地の編集: 保存したあとのステータスを「前」として渡す | 2 | MATCH |

- **穴 0・等価 0**。テストは足していない
- 表の M1・M2 は 2 行ずつに分けた（仕入れ案件と分譲地・足す形と外す形）。M11 は仕入れ案件の編集、M19 は分譲地の編集で当てた
- M14 は、`HsProperty` の分譲地の区画を直に `OnSale` で書く形を別の行として当てた（計画の置き換え前の行がほかの変異と重なるため）
- 流したあと porcelain は空・HEAD は 74840f71 のまま

### 実ブラウザ（5 項目すべて OK）

使い捨ての SQLite（scratchpad）・`artisan serve`・Playwright・1440×900。この枝は新しい Tailwind のクラスを足していないので、`npm run build` はせず、main repo の `public/build` を作業場所に一時のリンクで使った（終わったあと消した）。

1. **土地・決済完了 → 販売中（一覧の小窓）**: 区画 1（未販売）が販売中に。成約の 2・商談中の 3・建売に取られた 4 は変わらない。詳細の区画の表も同じで、追加の初期値は「販売中」
2. **同じ土地を販売中 → 決済完了**: 取られていない販売中の区画 1 が未販売に。成約の 2・商談中の 3・建売に取られた販売中の 4 はそのまま。追加の初期値は「未販売」
3. **分譲地（一覧の小窓）で同じ 2 つ**: 決済完了 → 販売中で区画 11 が販売中、販売中 → 決済完了で区画 11 が未販売。成約の 12・商談中の 13・建売に取られた販売中の 14 はどちらも変わらない
4. **区画の追加の初期値**: 決済完了の土地・分譲地 → 未販売、販売中の土地・分譲地 → 販売中
5. **はみ出しとコンソール**: 一覧・土地の詳細・分譲地の区画の画面を 375px・1440px で開き、`main` の横のはみ出し 0。コンソールのエラー 0（警告は手元に地図の API キーが無いことと `loading=async` の Google Maps のものだけ）

終わったあと: ブラウザを閉じ、`artisan serve` を止め、一時のログインのルートとリンクを戻した（porcelain 空・HEAD 74840f71）。
