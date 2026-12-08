# 注文住宅の 2 画面に「区画を選べない理由」を出す Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 見積り以前の注文住宅（土地元が仕入れ案件・区画を選んでいない）の土地の区画がどれもほかに紐づいているとき、注文住宅の編集画面と、契約一覧から開く注文住宅の契約の編集画面で、隠れる区画の欄の代わりに「区画を選べない理由」と保存の案内を出す。

**Architecture:** 判定は `App\Support\HousingProcurementLots::lotlessNote()`（区画の選択肢 `lotOptions()` をそのまま読む＝選択肢と箱が食い違わない。Bug #41）。2 つのコントローラの edit が理由の文をビューへ渡し、共通の部品 `housing/_lotless_note.blade.php` を 2 画面が仕入れ案件の選択欄のすぐ下で読み込む。見せるかは今ある画面の JS（`showsLegacyNotice()` と `procurementLots`）で決める。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade + Alpine.js 3 / Tailwind v4 / PHPUnit（SQLite）

**Spec:** `docs/superpowers/specs/2026-12-08-housing-lotless-note-design.md`（承認済み 2026-12-08。範囲は案 2・候補 C を入れる）

## Global Constraints

- 文は設計書 §3.2 のまま（1 字も変えない）。理由は定数、保存の案内は画面ごとの今の文
  - 理由: `区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画を選ぶときは、仕入れ案件の詳細で区画を足してから、この画面を開き直して選んでください。`
  - 注文住宅の編集の案内: `区画を選ばずに保存すると、今のまま（区画なし）で保存します（「契約」へ進めるときは区画を選んでください）。`
  - 契約の編集の案内: `区画を選ばずに保存すると、今のまま（区画なし）で保存します。`
  - 候補 C（不動産の ②）: `区画を選べません。空いている区画（:numbers）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の詳細の区画の表で区画を「販売中」にしてから、この画面を開き直して選んでください。`
- 変えないもの（設計書 §3.3）: DB・ルート・保存の動き（区画の必須・「契約」へ進めない断り・1 区画 1 件）・区画の選択肢・区画の欄の中の今の案内・建売の画面・契約以降の読み取り専用の表示・不動産の契約の箱（② の文の 1 か所を除く）
- 住宅事業は区画をステータスで絞らない。不動産の判定（`ContractProcurementLots`）を使い回さない
- `x-show` の要素に `:style` を併用しない。`x-show` の要素は最初 `style="display: none;"`。`<option>` は触らない
- 保存済みの値は `getRawOriginal()` で読む。列を絞ったモデルを渡さない
- `resources/views/approvals/` は触らない。git stash・`--no-verify`・push は使わない
- テストは作業場所の cwd で: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit <パス>`（全件は `--display-phpunit-deprecations`）。DataProvider は `#[DataProvider]`
- テストの期待の文は直書きする（定数を引くと、文を変える変異が緑のまま通る）
- コミットは `git commit -F <メッセージファイル>`・末尾に `Co-Authored-By: Claude Fable 5.2 <noreply@anthropic.com>`。変異は先にコミットしてから当てる

## Review Focus

1. **保存の案内の文は、隠れた区画の欄の中にも描かれる**（Bug #43）→ ページ全体で文を探さず、箱の要素（`<div id="lotless-note"`）を切り出して見る（Task 2）
2. **仕入れ案件を選び直したとき**: 区画の無い土地・選べる区画のある土地に替えたら箱は隠れ、元に戻したらまた出る（Task 2）
3. **入力エラーで戻った画面**: 同じ仕入れ案件のままなら箱が出る・別の仕入れ案件を選んで戻ったら隠れる（Task 2）
4. **未販売・成約の空いた区画があれば出ない**（住宅事業はステータスで絞らない）・見積りの注文住宅が付いただけの区画は空いている（Task 1・Task 2）
5. **契約以降（土地が読み取り専用）と登録画面では出ない**・区画を選んでいる注文住宅では出ない（Task 1・Task 2）

---

### Task 0: 作業場所を整える

**Files:** なし（`vendor/` は git の管理外）

- [ ] **Step 1:** `cp -a /Users/masanori/site/manage/vendor ./vendor` → `/opt/homebrew/opt/php@8.3/bin/php /opt/homebrew/bin/composer install --no-scripts --no-interaction`
- [ ] **Step 2:** 関係するテストを流して緑を確かめる: `tests/Feature/Housing/Screens/ProcurementLotCustomOrderTest.php`・`tests/Feature/RealEstate/ContractProcurementLotsTest.php`・`tests/Feature/RealEstate/Screens/ContractEditLotlessNoteTest.php`
  Expected: OK（着手前の全件は 2026-12-07 に OK (6177 tests, 77213 assertions)）

### Task 1: 理由の判定

**Files:**
- Modify: `app/Support/HousingProcurementLots.php`
- Test: `tests/Feature/Housing/Screens/HousingLotlessNoteTest.php`（新規・`HousingScreenTestCase` を継ぐ）

**Interfaces:**
- Consumes: `HousingProcurementLots::lotOptions(ReProcurement, HsProperty|HsCustomOrder|null): array`・`ProcurementLotClaims`（区画を取る顔ぶれ）
- Produces:
  - `HousingProcurementLots::LOTLESS_ALL_TAKEN`（public const string。Global Constraints の理由の文）
  - `HousingProcurementLots::lotlessNote(ReProcurement $procurement, HsCustomOrder $order): ?string`

- [ ] **Step 1: 赤のテストを書く**（期待の文は直書き）。土地は `landProcurement()`・区画は `procurementLot()`。区画を取るものはモデルを直接作る（不動産の契約・建売〈契約の前〉・契約以降の注文住宅）

| テスト | データ | 期待 |
|---|---|---|
| `test_the_note_is_returned_when_every_lot_is_taken` | 3 区画を契約・建売・契約の注文住宅が 1 つずつ取る。見積りの区画なしの注文住宅 | 理由の文（全文） |
| `test_no_note_while_a_free_lot_remains`（DataProvider: 販売中・未販売・成約・商談中） | 2 区画のうち 1 つだけ取られ、残りがそのステータス | null |
| `test_a_lot_held_only_by_an_estimate_is_free` | 1 区画に別の見積りの注文住宅が付いているだけ | null |
| `test_no_note_for_an_order_that_has_a_lot` | 全区画が取られ、注文住宅は見積りで区画 1 を選んでいる（区画 1 にほかの取り手も付いた食い違いの形） | null |
| `test_no_note_for_another_land_source`（DataProvider: 別の仕入れ案件・分譲地区画・お客様の土地） | 判定に渡す土地は全区画が取られている | null |
| `test_no_note_for_a_land_without_lots` | 区画 0 の土地・区画なしの注文住宅 | null |
| `test_the_saved_link_decides_not_the_unsaved_one` | 保存済みは区画なし。保存前の属性に区画 id を入れただけ（`$order->re_procurement_lot_id = …` で save しない） | 理由の文 |
| `test_the_note_does_not_look_at_the_status` | 契約以降の区画なしの注文住宅（#21 の形）・全区画がほかに取られている | 理由の文（出すかはコントローラが決める） |

- [ ] **Step 2: 赤を確かめる** — Expected: `Call to undefined method App\Support\HousingProcurementLots::lotlessNote()`
- [ ] **Step 3: 実装** — 判定の順は設計書 §5.1: ①保存済みの土地元が `procurement` でない・保存済みの仕入れ案件が `$procurement->id` でない・保存済みの区画がある → null ②案件に区画が無い → null ③`self::lotOptions($procurement, $order) !== []` → null ④定数。保存済みの値は `getRawOriginal()`・番号は今ある `digits()`
- [ ] **Step 4: 緑を確かめる**（新しいテストと `ProcurementLotCustomOrderTest`）
- [ ] **Step 5: コミット** — `feat: 注文住宅の土地の区画がどれも取られているときの理由を判定する`

### Task 2: 2 画面に箱を出す

**Files:**
- Create: `resources/views/housing/_lotless_note.blade.php`
- Modify: `app/Http/Controllers/Housing/CustomOrderController.php`（`edit()`）・`app/Http/Controllers/Housing/HsContractListController.php`（`editCustomOrder()`）
- Modify: `resources/views/housing/custom-orders/_form.blade.php`（仕入れ案件の選択の `</div>` の直後・区画の欄の前。`@else`＝土地を変えられる側）・`resources/views/housing/contracts/edit-custom-order.blade.php`（同じ位置）
- Test: `tests/Feature/Housing/Screens/CustomOrderLotlessNoteTest.php`（新規）

**Interfaces:**
- Consumes: `HousingProcurementLots::lotlessNote()`（Task 1）・`HsCustomOrder::isLandLockedByContract()`・画面の JS の `showsLegacyNotice()` と `procurementLots`
- Produces:
  - ビューの変数 `$lotlessNote`（`?string`。2 つの edit が渡す。登録画面は渡さない＝ `_form` は `$lotlessNote ?? null` で受ける）
  - 部品 `housing._lotless_note`（引数 `note`・`saveNote`・`class`）。開きタグは `<div id="lotless-note" x-show="showsLegacyNotice() && procurementLots.length === 0" style="display: none;" class="…">`、中は黄色の理由（`<p class="px-4 py-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-900">`）と灰色の保存の案内（`<p class="text-xs text-gray-500 mt-1">`）

- [ ] **Step 1: 赤のテストを書く**。2 画面は DataProvider（`screens()`: 注文住宅の編集〈`customOrderForm`・保存の案内は長いほう〉／契約の編集〈`customOrderEditForm`・短いほう〉）で回す。手助け: `noteOf($html)`（箱の要素を `balancedElement()` で切り出す）・`noteShown($html, $function, $steps, $responses)`（描いた x-show の式を画面の JS の状態で評価する）・`allTakenLand()`（2 区画を不動産の契約と建売が取る）

| テスト | 見ること |
|---|---|
| `test_the_note_stands_in_for_the_hidden_lot_field` | 箱の開きタグの全文・理由の `<p>` の全文・保存の案内（その画面の文）が**箱の中**にある・箱は `name="re_procurement_id"` の select より後ろで `name="re_procurement_lot_id"` の select より前・`noteShown` が true・JS の `procurementLots` が空 |
| `test_the_note_follows_the_chosen_procurement` | 区画の無い土地に替えると false・選べる区画のある土地に替えると false・元に戻すと true（API の応答は `apiResponse()`） |
| `test_the_note_survives_an_input_error` | 同じ仕入れ案件のまま入力エラー（注文住宅の編集は案件名を空・契約の編集は契約日を空）で戻った画面に箱があり `noteShown` true ／ 別の仕入れ案件（区画なし）を選んで入力エラーで戻ると箱は描かれるが `noteShown` false |
| `test_the_order_still_saves_without_a_lot` | 箱の出ている画面をそのまま保存できる（区画は null のまま・帯は今の文） |
| `test_moving_to_contracted_is_still_refused`（注文住宅の編集だけ） | 「契約」へ進める保存は `区画のある土地で区画を選んでいないため、「契約」へ進められません。区画を選んでください。` で断られ、戻った画面にも箱がある |
| `test_no_note_in_other_shapes`（DataProvider × 2 画面） | 箱が描かれない: 空いた区画あり（販売中・未販売・成約）／見積りの注文住宅だけが付いた区画あり／区画を選んでいる／区画の無い土地／土地元が分譲地区画・お客様の土地 |
| `test_no_note_once_the_land_is_locked`（2 画面） | 契約以降の区画なしの注文住宅（全区画がほかに取られている）: 箱が描かれない・`viewData('lotlessNote')` が null |
| `test_no_note_on_the_registration_screen` | 登録画面（`housing.custom-orders.create`）に箱が無い・200 |
| `test_the_note_and_the_lot_options_agree`（DataProvider `shapes()` × 2 画面） | 見積りの区画なしの注文住宅で、区画のある土地について「JS の `procurementLots` が空」⇔「箱が描かれる」（Bug #41） |

- [ ] **Step 2: 赤を確かめる** — Expected: 箱が見つからない（`理由の箱が描かれていない`）。守りのテスト（出ない側）は直す前から緑
- [ ] **Step 3: 実装**
  - 2 つの edit: `$lotlessNote = ! $order->isLandLockedByContract() && $order->procurement !== null ? HousingProcurementLots::lotlessNote($order->procurement, $order) : null;` を足して `compact` に入れる（`procurement` は読み込み済みのリレーション＝列を絞っていない）
  - 部品を作り、2 画面で `@if(($lotlessNote ?? null) !== null) @include('housing._lotless_note', ['note' => $lotlessNote, 'saveNote' => '…その画面の案内の文…', 'class' => '…']) @endif`。区画の欄の中の今の案内は動かさない
- [ ] **Step 4: 緑を確かめる**（新しいテスト・`tests/Feature/Housing`・全ビューの走査 `JsEchoClassificationTest`・`JsStringEchoScanTest`・`VisibleTargetGateScanTest`・`AlpineXShowDisplayConflictTest`・`LongUnbrokenValueWrapTest`・`MobileLayoutTest`・`OldInputRuleCoverageTest`）
- [ ] **Step 5: コミット** — `feat: 注文住宅の 2 画面に区画を選べない理由と保存の案内を出す`

### Task 3: 候補 C（不動産の契約の ② の文）

**Files:**
- Modify: `app/Support/ContractProcurementLots.php:36`（`LOTLESS_NOT_ON_SALE`）
- Test: `tests/Feature/RealEstate/ContractProcurementLotsTest.php:24`（直書きの `LOTLESS_1`）・`tests/Feature/RealEstate/Screens/ContractEditLotlessNoteTest.php`（文を直に持つ所があれば）

- [ ] **Step 1:** テストの直書きの文を新しい文（Global Constraints）に直す → 流して赤（今の定数は「この画面で選んでください。」）
- [ ] **Step 2:** 定数を直す（③ の `LOTLESS_ALL_TAKEN` は変えない）→ 緑
- [ ] **Step 3: コミット** — `fix: 契約の編集画面の区画を選べない理由に、開き直してから選ぶことを書く`

### Task 4: 全件・lint・変異・実ブラウザ

- [ ] **Step 1: 全件** — `… vendor/bin/phpunit --display-phpunit-deprecations`。Expected: OK・警告と非推奨 0（6177 本＋足した本数）
- [ ] **Step 2: ビューの lint** — `artisan view:cache` → `storage/framework/views/*.php` を 1 本ずつ `php -l`（scratchpad のスクリプト）→ `artisan view:clear`。Expected: 331 本 / INVALID 0（部品の 1 本が増える）
- [ ] **Step 3: 変異**（実行役は作業場所の `.claude/route-coverage-tools/mutate/mutate_hln.py`。main repo の `mutate_celn.py` を写して直す。住宅事業と不動産のテストで流し、落ちたテストの組と理由の文まで突き合わせる）

| # | 変異 | 落ちる見込み |
|---|---|---|
| C0 | カナリア: `_form` の区画の欄の中の今の案内の文を変える | `ProcurementLotCustomOrderTest::test_a_legacy_order_without_a_lot_saves_as_is` |
| N1 | `lotlessNote()`: 保存済みの区画があっても進む | Task 1 `…that_has_a_lot`・Task 2 の「区画を選んでいる」 |
| N2 | 保存済みの仕入れ案件を比べない | Task 1 `…another_land_source`（別の仕入れ案件） |
| N3 | 保存済みの土地元の種別を見ない | Task 1 `…another_land_source`（分譲地区画・お客様の土地） |
| N4 | 区画の無い土地でも進む | Task 1 `…land_without_lots`・Task 2 の「区画の無い土地」 |
| N5 | `getRawOriginal()` を保存前の属性に | Task 1 `…saved_link_decides…` |
| N6 | 選べる区画を不動産と同じくステータスで絞る | Task 1 `…free_lot_remains`（未販売・成約）・Task 2 の同じ形・突き合わせ |
| N7 | 理由の文を変える | Task 1・Task 2 の全文のアサート |
| K1・K2 | 2 つの edit: `isLandLockedByContract()` の条件を外す | Task 2 `…once_the_land_is_locked`（`viewData`） |
| K3・K4 | 2 つの edit: 理由を渡さない | Task 2 の箱が出るテスト |
| V1 | 部品の x-show から `&& procurementLots.length === 0` を外す | 開きタグの全文 |
| V2 | 部品の x-show から `showsLegacyNotice() &&` を外す | `…follows_the_chosen_procurement`（区画の無い土地に替えたとき） |
| V3 | 部品の `style="display: none;"` を外す | 開きタグの全文 |
| V4・V5 | 2 画面: 箱を区画の欄の後ろへ動かす | 位置のアサート |
| V6 | 2 画面の保存の案内の文を取り違える | 箱の中の保存の案内 |
| V7 | `_form` で `@else` の外（読み取り専用の側）にも出す | `…once_the_land_is_locked` |
| S1 | 候補 C の文を元に戻す | `ContractProcurementLotsTest` の直書き |

- [ ] **Step 4: 実ブラウザ**（手順は main repo の `.claude/route-coverage-tools/browser/README.md`。使い捨ての SQLite＋`artisan serve`＋Playwright）— 全区画が取られた土地の見積りの注文住宅で、2 画面とも: 仕入れ案件の選択欄のすぐ下に黄色の理由と灰色の案内・区画の欄は出ない／仕入れ案件を替えると消え、戻すと出る／そのまま保存できる／1440px・375px で箱が枠の中・`main` の横のはみ出し 0／コンソールのエラー 0

### Task 5: 最後の点検と記録

- [ ] **Step 1: 最後の点検** — 別の担当（いちばん強いモデル・読み取りだけ）に、13.x からの差分を設計書と突き合わせて見てもらう。Critical・Important は直し、Minor は直すか範囲外に書く
- [ ] **Step 2: 記録** — `docs/BACKLOG.md`（新しい節・「バックログ完了状況」の段落・前の節の「契約以降の注文住宅」の書き違いと push の注記・② の文）・`docs/RULES.md`（Bug #159 の追記）・この計画の末尾に「実測記録」
- [ ] **Step 3: コミット** — `docs: 注文住宅の 2 画面の区画を選べない理由の表示を記録する`

本番反映（13.x の早送り・`./deploy.sh`・本番の読み取り・push）は、それぞれ利用者の一言の承認を取ってから。DB 変更・ルート変更・新しい PHP クラスは無い見込み＝ `./deploy.sh` だけ。

## 実測記録（2026-12-08）

### コミット

| コミット | 中身 |
|---|---|
| `8fc2cd4c` | Task 1: `HousingProcurementLots::lotlessNote()`・定数 `LOTLESS_ALL_TAKEN`・`HousingLotlessNoteTest` |
| `4a759420` | Task 2: 2 つのコントローラの `$lotlessNote`・部品 `housing/_lotless_note`・2 画面の箱 `#lotless-note`・`CustomOrderLotlessNoteTest` |
| `f856644d` | Task 3: 候補 C（不動産の契約の ② の文に「この画面を開き直して」） |
| （このコミット） | Task 5: 最後の点検の結果と記録（BACKLOG の節・完了状況・RULES の Bug #159 の追記・この実測記録） |

### 全件・lint

- 着手前（Task 0 の土台は前の作業の最後）: OK (6177 tests, 77213 assertions)
- Task 4 Step 1（`f856644d`）: OK (6239 tests, 77983 assertions)・`--display-phpunit-deprecations` で警告・非推奨 0／コンパイル済みビュー 331 本 INVALID 0（部品の 1 本が増えた）
- 最後の点検（opus の reviewer 1 人・範囲 `25ab5d21..f856644d`）: Ready to merge: Yes・Critical 0・Important 0・Minor 3（Minor 3 は記録の直しで、このコミットで直した。Minor 1・2 は BACKLOG の節の範囲外に書いた）。reviewer の手元で新しいテスト 3 ファイル OK (87 tests, 796 assertions)

### 変異（住宅事業と不動産のテスト・実行役は作業場所の `.claude/route-coverage-tools/mutate/mutate_hln.py`・結果は `results-housing-lotless-note.*`）

| # | 変異 | 結果 | 落ちた本数 |
|---|---|---|---|
| C0 | カナリア: 注文住宅の編集の区画の欄の中の保存の案内（今ある文）を別の文にする | MATCH | 1 |
| N1 | 判定: 保存済みの区画がある注文住宅でも理由を返す | MATCH | 1 |
| N2 | 判定: 保存済みの仕入れ案件がこの案件でなくても理由を返す | MATCH | 1 |
| N3 | 判定: 土地元の種別を見ない | MATCH | 6 |
| N4 | 判定: 区画の無い土地でも理由を返す | MATCH | 3 |
| N5a | 判定: 土地元の種別を保存前の値で読む | 1 回目 DIFF（24 本・`getAttribute()` が enum を返し別の仕組みで落ちた）→ キャストを通さない `getAttributes()` に作り直して MATCH | 1 |
| N5b | 判定: 仕入れ案件を保存前の値で読む | MATCH | 1 |
| N5c | 判定: 区画を保存前の値で読む | MATCH | 1 |
| N6 | 判定: 区画をステータスで絞る（不動産の決まり） | MATCH | 10 |
| N7 | 判定: 理由の文から「開き直して」を落とす | MATCH | 7 |
| K1 | 注文住宅の編集: 契約以降でも理由を渡す | MATCH | 1 |
| K2 | 契約の編集: 契約以降でも理由を渡す | MATCH | 1 |
| K3 | 注文住宅の編集: 理由を渡さない | MATCH | 10 |
| K4 | 契約の編集: 理由を渡さない | MATCH | 9 |
| V1 | 部品: x-show から「選べる区画が無い」を外す | MATCH | 4 |
| V2 | 部品: x-show から「今の案件のまま」を外す | MATCH | 6 |
| V3 | 部品: 最初は隠して描くのをやめる | MATCH | 2 |
| V4 | 注文住宅の編集: 箱を区画の欄の後ろへ動かす | MATCH | 1 |
| V5 | 契約の編集: 箱を区画の欄の後ろへ動かす | MATCH | 1 |
| V6a | 注文住宅の編集: 箱の保存の案内を契約の編集の文にする | MATCH | 1 |
| V6b | 契約の編集: 箱の保存の案内を注文住宅の編集の文にする | MATCH | 1 |
| V7 | 注文住宅の編集: 読み取り専用の側にも箱の読み込みを置く | MATCH（等価＝コントローラが null を渡す） | 0 |
| S1 | 不動産の契約の編集の ② の文から「開き直して」を落とす | MATCH | 4 |

- 流した範囲: `tests/Feature/Housing` と `tests/Feature/RealEstate`（1560 本。等価の V7 の実行は OK (1560 tests, 32361 assertions)）
- 23 通りすべて期待どおり・穴 0・等価 1（V7）

### 実ブラウザ（使い捨ての SQLite＋`artisan serve`＋Playwright）

- データ（scratchpad の `hln-demo.php` で作った）: 区画 3 つが不動産の契約・建売・契約の注文住宅に 1 つずつ取られた土地 A・空いた区画（販売中）のある土地 B・区画の無い土地 C と、A を土地元にした区画なしの見積りの注文住宅（id 2・CO-001）・契約の注文住宅（id 3・CO-002）
- 注文住宅の編集（id 2）: 1440px で箱が仕入れ案件の選択欄のすぐ下・選択欄と同じ幅（290〜1370）・区画の欄は出ない・カードの中・`main` の横のはみ出し 0 ／ B に替えると箱が消え区画の欄（1号地）が出る・C では両方出ない・A に戻すとまた箱が出る ／ そのまま保存でき、土地は A・区画は空のまま ／ 375px で箱は 54〜321・はみ出し 0
- 契約の編集（id 2）: 1440px で箱の文が全文どおり（理由＋契約の編集の案内）・選択欄と同じ幅（351〜1309）・区画の欄は出ない ／ B・C・A への切り替えは注文住宅の編集と同じ ／ 375px で箱・親・選択欄とも 37〜338・段落の横のはみ出し 0 ／ 「更新する」で契約の詳細へ移り「契約を更新しました。」・土地は A・区画は空・見積りのまま
- 契約以降（id 3）: 注文住宅の編集・契約の編集とも `#lotless-note` が描かれず、理由の文も無い
- コンソールの警告・エラー 0（セッション全体）
- 終わったあと一時のログインルートと public/build のリンクを外し、作業ツリーは空
