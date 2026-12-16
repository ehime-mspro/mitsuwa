# 土地の区画管理の画面（土地の区画管理 その2）Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 土地の仕入れ案件の区画を、分譲地と同じ見え方の「区画管理」の画面（10 列の表・合計の 6 枚・按分の注記）で扱う。仕入れ案件の詳細には分譲地と同じ要約のカードを置き、区画の追加・編集・削除と「分譲地に変える」は新しい画面へ移す。

**Architecture:** 新しいルート `GET /realestate/procurements/{procurement}/lots`（`realestate.procurements.lots`・全員が開ける）と `ProcurementLotController::index()`。表と合計の値はサーバーで作る（新しいクラス `App\Support\ProcurementLotTable`）。送り方は今のままふつうのフォームの送信で、送ったあとはこの画面へ戻る。今の `realestate/procurements/_lot_section.blade.php` は新しい画面へ移して消す。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade + Alpine.js 3 / Tailwind v4 / PHPUnit（SQLite）

**Spec:** `docs/superpowers/specs/2026-12-09-land-lot-management-design.md` の §6（承認済み 2026-12-09）。**その1（`docs/superpowers/plans/2026-12-09-land-lot-status-auto.md`）を終えてから実行する**（その1 の Task 5 が `ProcurementController::show()` の区画の追加の初期値を変えており、この計画はそれを新しい画面へ移す）。行番号はどれも aabff7b8 のもの（動いていたら grep で探す）

## Global Constraints

- 画面の文は設計書 §6 のまま:
  - 見出しとパンくず「{仕入れ案件番号} 区画管理」・その下に物件名と所在地・右上に「← 仕入れ案件の詳細に戻る」
  - 土地でない仕入れ案件で開くと詳細へ戻し、`ProcurementLotController::LAND_ONLY`（「区画を登録できるのは、物件種別が土地の仕入れ案件だけです。」）を出す
  - 按分の注記「※ 原価按分: 区画が 1 つなら原価の全額、2 つ以上なら全区画の販売価格が入力済みのときに販売価格比率で按分します。」
  - 詳細のカードの見出し「区画管理」とリンク「区画管理を開く」
- 画面の上からの順: 結果の帯（`lot_notice`・`lot_error`・入力エラー）→ 選べない理由の黄色の 1 行（`ContractProcurementLots::unselectableNote()`）→「区画一覧」のカード（「操作ボタン表示」「＋ 区画追加」→ 追加のフォーム → 表 → 合計の 6 枚と按分の注記）→「分譲地に変える」
- 表は 10 列（号地・面積・坪数・販売坪単価・販売価格・原価額・粗利額・ステータス・紐づいているもの・操作）。備考は列にしない（編集の行で直せる）。粗利額は緑（`#059669`）
- 今の id はそのまま使う: `lot`・`lot-unselectable-note`・`lot-notice`・`lot-body-{id}`・`lot-row-{id}`・`lot-delete-form-{id}`・`lot-edit-row-{id}`・`lot-edit-form-{id}`・`lot-{id}-lot-number` などの欄・`lot-create-form`・`lot-new-*`・`lot-link-notice`・`lot-new-link`・`convert-form`・`convert-refusal`。hidden の `lot_form` と二度押し止め（`_partials._submit_once`）も今のまま
- 変えないもの: 区画の登録・更新・削除と分譲地に変える処理の中身と文（行き先だけ変える）・削除の歯止め・Bug #146 のつなぎ方・「分譲地に変える」のあとの行き先（分譲地の詳細）・分譲地の区画管理の画面・住宅事業の画面・契約の画面の選択肢の決まり・DB・その1 で入れた区画のステータスの動き
- ボタンとフォームは今の役割で出し分ける（区画の追加・編集と分譲地に変えるは経営層・管理者、削除は経営層）。使えない人に送り先を出さない（Bug #152・`VisibleTargetGateScanTest`）
- 表は横スクロールの枠（`overflow-x-auto`）の中に置く（`MobileLayoutTest`）。列の幅を中身で決める表のセルには `wrap-anywhere` を付けない（Bug #115）
- `x-show` の要素に `:style` を併用しない。`x-show` の要素は最初 `style="display: none;"`。`x-data` に値を書くときは `{{ \Illuminate\Support\Js::from(…) }}`（`@json` を属性に入れない＝Bug #23）
- `resources/views/approvals/` と `.env` 系は触らない。git stash・`--no-verify`・push は使わない
- サブエージェントは sonnet 以上（haiku は使わない）。コミットの末尾は `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`。`git commit -F <scratchpad のメッセージファイル>`
- テストは作業場所の cwd で `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations <パス>`。DataProvider は `#[DataProvider]` 属性。テストの期待の文と値は直書きする
- zsh では `grep -rn … '--include=*.php'` と引用する
- 変異は先にコミットしてから当てる: `git status --porcelain` が空 → 当てる → `git diff --stat` が非空 → 落ちたテストを理由の文まで期待と比べる → 戻して porcelain が空

## 決めたこと（設計書 §9 の任された所）

1. 画面は `ProcurementLotController::index(ReProcurement $procurement)`（区画のほかの処理と同じコントローラ）。ビューは `resources/views/realestate/procurements/lots.blade.php`
2. 表と合計の値はサーバーで作る（`App\Support\ProcurementLotTable::build()`）。Alpine は「操作ボタン表示」・「＋ 区画追加」・編集の行の開け閉めだけ
3. 合計の 6 枚: 区画数 ／ 面積合計（全区画の面積の和）／ 販売価格合計（`ReProcurement::getLotSellingPriceTotal()`。価格のある区画が 1 つも無ければ「—」）／ 原価合計（区画ごとの原価額の和。どれか 1 つでも「—」なら「—」）／ 粗利合計（全区画の粗利額がそろうときだけその和、無ければ「—」）／ 粗利率（全区画に価格と原価額があるときだけ。丸めと形は分譲地の画面の粗利率を写す）
4. 「操作ボタン表示」は最初は隠す（分譲地と同じ）。入力エラーで戻った画面（`$errors->any()`）では開いておく。「操作ボタン表示」「＋ 区画追加」のボタンは経営層・管理者にだけ出す
5. 詳細の要約のカードは部品にしない（分譲地の詳細の 349〜434 行の作りを写す。共用にすると分譲地の画面に触ることになる）
6. 土地でない仕入れ案件で開いたときの文は、レイアウトの赤い帯（`error`）で出す（詳細から区画の欄が無くなるため）
7. 横スクロールのヒント（`scroll-fade-right`）は、分譲地の区画管理の画面が使っているときだけ写し、そのときは `LayoutMeasuringScriptTest` の分類に `PARSE_AND_DCL` で足す

## Review Focus

1. **一般担当は見るだけ**（「操作ボタン表示」「＋ 区画追加」・編集・削除・分譲地に変えるのボタンとフォームが無く、送り先も HTML に無い）→ Task 2
2. **入力エラーで戻っても区画管理の画面**（詳細へ行かない）で、打った値が残り、操作の列と追加のフォームが開いている → Task 2・Task 3
3. **区画が 1 つなら、販売価格が空でも原価額は原価の全額**（「—」にしない）→ Task 1
4. **区画が 2 つ以上で価格の無い区画があると、原価額は全区画「—」**、原価合計・粗利合計・粗利率も「—」（販売価格合計は価格のある区画の和）→ Task 1・Task 2
5. **375px で `main` の横のはみ出し 0**（10 列の表は枠の中でスクロールする）→ Task 2（`MobileLayoutTest`）・Task 6（実ブラウザ）

---

### Task 0: 作業場所を整える

**Files:** なし

- [ ] **Step 1: その1 が入っていることを確かめる**

Run: `cd /Users/masanori/site/manage/.claude/worktrees/land-lot-management && git status --porcelain && git log --oneline -3 && ls app/Support/LotStatusAutomation.php && git merge-base --is-ancestor 13.x HEAD && echo ancestor-ok`
Expected: porcelain は空・最後のコミットはその1 の記録・`LotStatusAutomation.php` がある・`ancestor-ok`

- [ ] **Step 2: 変異の実行役を用意する**

Run: `cp .claude/route-coverage-tools/mutate/mutate_lsa.py .claude/route-coverage-tools/mutate/mutate_llm.py`
Expected: `mutate_llm.py` がある（中の表は Task 6 で書き換える）

- [ ] **Step 3: 不動産と住宅事業のテストが緑で、本数を控える**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing`
Expected: `OK`

---

### Task 1: 表と合計の値を作る部品

**Files:**
- Create: `app/Support/ProcurementLotTable.php`
- Test: Create `tests/Feature/RealEstate/ProcurementLotTableTest.php`（`Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase` を継ぐ）

**Interfaces:**
- Consumes: `ReProcurement::landCostForLot()`（161 行。区画 0〜1 は原価の全額・2 以上は全区画に価格があれば比率で分けた額、無ければ null）・`getLotSellingPriceTotal()`（138 行）・`AreaConverter::sqmToTsubo()`・`TsuboPrice::perTsuboManLabel()`（分譲地の区画管理の画面と同じ呼び方）
- Produces: `ProcurementLotTable::build(ReProcurement $procurement): array` — 形は `['rows' => list<array{lot: ReProcurementLot, tsubo: float, perTsuboLabel: ?string, cost: ?int, profit: ?int}>, 'totals' => array{count: int, areaSqm: float, sellingPrice: ?int, cost: ?int, profit: ?int, profitRate: ?float}]`。行の並びは今の `ProcurementController::show()` の `$lots` と同じ（号地の順）。Task 2 が使う

- [ ] **Step 1: 失敗するテストを書く**

仕入れ案件の原価は、今のテストの原価の行の作り方を写して 30,000,000 にする（区画 1 つのデータだけ 15,000,000）。

| テスト | 区画 | 期待 |
|---|---|---|
| `test_a_single_lot_without_price_gets_the_full_cost`（Review Focus 3） | 1 号地・面積 132.69・価格なし（原価 15,000,000） | 行: cost 15000000・profit null ／ 合計: count 1・sellingPrice null・cost 15000000・profit null・profitRate null |
| `test_a_single_priced_lot` | 1 号地・132.69・25,000,000（原価 15,000,000） | 行: tsubo 40.13・perTsuboLabel に `62.3` を含む・cost 15000000・profit 10000000 ／ 合計: sellingPrice 25000000・cost 15000000・profit 10000000・profitRate は分譲地と同じ丸めで 40 |
| `test_two_priced_lots_split_the_cost_by_price` | 1 号地 20,000,000・2 号地 40,000,000 | cost 10000000・20000000 ／ profit 10000000・20000000 ／ 合計 cost 30000000・profit 30000000・profitRate 50 |
| `test_a_missing_price_makes_every_cost_a_dash`（Review Focus 4） | 1 号地 20,000,000・2 号地 価格なし | cost null・null ／ profit null・null ／ 合計 sellingPrice 20000000・cost null・profit null・profitRate null |
| `test_no_lots` | なし | rows は空 ／ count 0・areaSqm 0.0・sellingPrice null・cost null・profit null・profitRate null |
| `test_area_total_and_order` | 2 号地 100.00・1 号地 32.69 の順に作る | 行の号地は 1・2 の順 ／ areaSqm 132.69（`assertEqualsWithDelta` で 0.001） |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/ProcurementLotTableTest.php`
Expected: FAIL（`Class "App\Support\ProcurementLotTable" not found`）

- [ ] **Step 3: `build()` を実装する**

決めたこと 3 のとおり。区画は `$procurement->lots()` を今の `show()` と同じ並びで読む。粗利率の丸めは `realestate/projects/lots.blade.php`（か分譲地の区画管理のコントローラ）の粗利率の式を読んで同じにし、テストの期待もその形に合わせる。

- [ ] **Step 4: 緑を確かめる**

Run: Step 2 と同じ ／ Expected: `OK`

- [ ] **Step 5: コミット**

件名 `feat: 土地の区画の表と合計の値を作る部品を足す`

---

### Task 2: 区画管理の画面

**Files:**
- Modify: `routes/web.php`（区画のルートの並び 832〜855 に GET を足す）
- Modify: `app/Http/Controllers/RealEstate/ProcurementLotController.php`（`index()` を足す）
- Create: `resources/views/realestate/procurements/lots.blade.php`
- Modify（必要なら）: `tests/Feature/VisibleTargetGateScanTest.php` の `VARIABLE_TARGETS`・`tests/Feature/JsEchoClassificationTest.php` の分類表・`tests/Feature/LayoutMeasuringScriptTest.php` の分類
- Test: Create `tests/Feature/RealEstate/Screens/ProcurementLotsScreenTest.php`

**Interfaces:**
- Consumes: Task 1 の `ProcurementLotTable::build()` ／ 今の `ProcurementController::show()` が区画の欄のために作る `$lots`・`$lotBlockers`・`$lotLinks`・`$lotLinkFingerprint`・`$lotUnselectableNote`・`$lotCreateDefaults`・`$conversionRefusal`（その1 の Task 5 で直した追加の初期値を含む）
- Produces: ルート名 `realestate.procurements.lots`（GET・全員・`->missing()` で一覧へ）・`ProcurementLotController::index(ReProcurement $procurement)`。Task 3〜5 が使う

- [ ] **Step 1: 失敗するテストを書く**

| テスト | 中身 | 期待 |
|---|---|---|
| `test_the_screen_shows_the_heading_and_back_link` | 土地の仕入れ案件で GET | 200・「{番号} 区画管理」・物件名・所在地・「← 仕入れ案件の詳細に戻る」が詳細の URL を指す |
| `test_the_sections_are_in_order` | 選べない理由が出る土地（区画 1 つ・未販売） | `id="lot-unselectable-note"` → `id="lot"` → `id="convert-form"` の順に出る |
| `test_the_table_shows_ten_columns` | 区画 2 つ（Task 1 の比率で分ける形） | 見出し 10 列の文字・`132.69 ㎡` の形・`10,000,000円`・粗利額のセルに `#059669`・「—」の行が無い |
| `test_a_missing_price_shows_dashes`（Review Focus 4） | Task 1 の価格なしの形 | 原価額のセル 2 つが「—」・原価合計・粗利合計・粗利率の 3 枚が「—」・販売価格合計は `20,000,000円` |
| `test_the_cost_note_is_shown` | 区画 1 つ | 按分の注記の全文 |
| `test_buttons_follow_the_role`（Review Focus 1・`#[DataProvider]` で経営層・管理者・一般担当） | 区画 1 つの土地 | 経営層: 操作ボタン表示・＋ 区画追加・編集・削除・分譲地に変えるのフォーム ／ 管理者: 削除のフォームだけ無い ／ 一般担当: どれも無く、表は出る。`Tests\Concerns\ChecksVisibleTargets` の確かめ（今の部署の `VisibleTargetsTest` の呼び方を写す）で断られる送り先が 0 |
| `test_actions_are_hidden_at_first` | GET | `x-data` の `showActions` が `false`・操作の列の要素が `style="display: none;"` |
| `test_a_non_land_procurement_goes_back_to_the_detail` | 中古戸建で GET | 詳細へ 302 ・着いた画面に LAND_ONLY の全文 |
| `test_a_missing_procurement_goes_to_the_list` | 無い番号で GET | 一覧へ 302 |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/Screens/ProcurementLotsScreenTest.php`
Expected: FAIL（ルート `realestate.procurements.lots` が無い）

- [ ] **Step 3: ルートと `index()` を作る**

ルートは区画のほかのルートと同じグループ・同じ並びに、役割の門を付けずに足し、`->missing()` は一覧へ戻す。`index()` は土地でなければ決めたこと 6 で詳細へ戻し、土地なら Step 4 の画面に、上の「Consumes」の値と `ProcurementLotTable::build()` を渡す（値の作り方は今の `show()` から写す。`show()` 側はまだ消さない＝Task 4 で消す）。

- [ ] **Step 4: 画面を作る**

見た目は `realestate/projects/lots.blade.php`（分譲地の区画管理）を写し、中身は今の `realestate/procurements/_lot_section.blade.php` から移す（帯・黄色の 1 行・追加のフォーム・編集の行・削除の歯止め・「分譲地に変える」。id と hidden の `lot_form` は今のまま）。分譲地の画面の Ajax の部分は写さない。`x-data` は `{ showActions: …, … }` で、`showActions` の初期値は `{{ \Illuminate\Support\Js::from($errors->any()) }}`。追加のフォームの開き方は今の `_lot_section` のまま。表は `overflow-x-auto` の枠の中。「操作ボタン表示」・操作の列（見出しとセル）・追加のフォームは経営層・管理者にだけ描き（`@if(auth()->user()->isManagerOrAbove())`。削除は今どおり `isExecutive()`）、操作の列は `x-show="showActions"` で最初は `style="display: none;"`（`:style` と一緒に使わない）。

- [ ] **Step 5: 緑を確かめ、走査のテストを流す**

Run: テストのコマンドに `tests/Feature/RealEstate/Screens/ProcurementLotsScreenTest.php tests/Feature/VisibleTargetGateScanTest.php tests/Feature/JsEchoClassificationTest.php tests/Feature/JsStringEchoScanTest.php tests/Feature/CsrfTokenReadAtSendScanTest.php tests/Feature/MobileLayoutTest.php tests/Feature/LongUnbrokenValueWrapTest.php tests/Feature/LayoutMeasuringScriptTest.php`
Expected: `OK`。走査が新しいビューを名指しして落ちたら、今の `_lot_section` の分類の行を写して新しいビューの名前で足す（理由の文は今のまま。古い行は Task 4 で消す）

- [ ] **Step 6: コミット**

件名 `feat: 土地の区画管理の画面を足す`

---

### Task 3: 送ったあとを区画管理の画面へ戻す

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ProcurementLotController.php`（戻り先 215 行）
- Modify: `app/Http/Controllers/RealEstate/ProcurementController.php`（`convertToProject` の断り 363・367 行）
- Modify: `ProcurementListRow`（74 行の「区画」のリンク。`grep -rln 'class ProcurementListRow' app/` で探す）
- Modify: 詳細の区画の欄を読んでいる既存のテスト（Step 4）
- Test: `tests/Feature/RealEstate/Screens/ProcurementLotsScreenTest.php` に足す

**Interfaces:**
- Consumes: Task 2 の `realestate.procurements.lots`
- Produces: 区画の追加・編集・削除と「分譲地に変える」の断りの戻り先は区画管理の画面（`#lot` は付けない＝結果の帯は画面の上にある）。土地でない仕入れ案件への送信だけは詳細へ戻し、レイアウトの赤い帯（`error`）に LAND_ONLY（区画管理の画面へ戻すと `index()` がさらに詳細へ送り、2 段の転送でフラッシュが消える＝Bug #63）。「分譲地に変える」のあとの行き先（分譲地の詳細）と、二度押しの 2 回目の行き先（一覧）は変えない

- [ ] **Step 1: 失敗するテストを書く**

送る値は区画管理の画面が描いたフォームを分解して作る（今の区画のテストの `parseForm` の使い方を写す）。成功・断りの文は今のテストの期待の文を写す。

| テスト | 中身 | 期待 |
|---|---|---|
| `test_a_saved_lot_comes_back_to_this_screen` | 追加のフォームを送る | 区画管理の画面へ 302・着いた画面に今の成功の文 |
| `test_an_update_and_a_delete_come_back_to_this_screen`（`#[DataProvider]` で編集・削除） | 編集・削除のフォーム（削除は経営層） | 同上 |
| `test_an_input_error_stays_on_this_screen`（Review Focus 2） | 編集のフォームの面積を空にして送る | 区画管理の画面へ 302 ・着いた画面に面積の入力エラーの全文・打った号地が残る・`showActions` の初期値が `true`・その区画の編集の行が開いている（今の `_lot_section` の開き方のまま） |
| `test_a_lot_sent_to_a_non_land_procurement_goes_to_the_detail` | 描いた追加のフォームを、送る前に物件種別を中古戸建に変えてから送る | 詳細へ 302 ・着いた画面の赤い帯に LAND_ONLY の全文 |
| `test_a_refused_conversion_comes_back_to_this_screen` | 紐付けの無い土地で描いた `convert-form` を、送る前に契約を作ってから送る | 区画管理の画面へ 302 ・着いた画面に今の断りの文 |
| `test_the_list_row_links_to_this_screen` | 仕入れ案件の一覧 | 土地の行の「区画」の href が区画管理の画面の URL |

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/Screens/ProcurementLotsScreenTest.php`
Expected: 足したテストが FAIL（戻り先が詳細・一覧のリンクが詳細）

- [ ] **Step 3: 戻り先を変える**

Produces のとおり。入力エラーの戻り先が 215 行と別の書き方なら同じ行き先にそろえる。フラッシュのキー（`lot_notice`・`lot_error`）は今のまま。

- [ ] **Step 4: 詳細の区画の欄を読んでいる既存のテストを直す**

Run: `grep -rln -e 'lot-create-form' -e 'lot-edit-form' -e 'lot-delete-form' -e 'convert-form' -e 'lot-notice' -e 'lot-new-' -e "'#lot'" tests/`
Expected: 設計書 §9 の 10 本（`Housing/Screens/StaleLotLinkEditTest`・`RealEstate/ContractProcurementLotsTest`・`RealEstate/Screens/` の `ContractProcurementLotTest`・`LandLotDisplayTest`・`ProcurementConversionTest`・`ProcurementLotLinkScreensTest`・`ProcurementLotScreensTest`・`ProcurementLotUnselectableNoteTest`・`RealEstateScreenTestCase`・`VisibleTargetGateScanTest`）と、その1 で足したテスト。数が違えば数え直す

区画のフォームと区画の欄の中身は区画管理の画面（`route('realestate.procurements.lots', …)`）の HTML から読み、戻り先の期待を区画管理の画面に変える。期待の文と値は変えない。`VisibleTargetGateScanTest` の分類の行は Task 4 で直す。

- [ ] **Step 5: 緑を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing`
Expected: `OK`

- [ ] **Step 6: コミット**

件名 `feat: 区画の送信のあとを区画管理の画面へ戻す`

---

### Task 4: 詳細の区画管理のカード

**Files:**
- Modify: `app/Models/ReProcurement.php`（`getSoldLotCount()` を足す）
- Modify: `app/Http/Controllers/RealEstate/ProcurementController.php`（`show()`）
- Modify: `resources/views/realestate/procurements/show.blade.php`（195 行の include をカードに）
- Delete: `resources/views/realestate/procurements/_lot_section.blade.php`
- Modify: 走査の分類表の `_lot_section` の行（Task 2 Step 5 で足した走査のテスト）
- Test: Create `tests/Feature/RealEstate/Screens/ProcurementLotSummaryCardTest.php` ／ Modify `tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php`

**Interfaces:**
- Consumes: `realestate.procurements.lots` ／ 詳細の原価のカードの Alpine の `effectiveTotal`（分譲地の詳細 `realestate/projects/show.blade.php` 349〜434 行が使う形を写す）
- Produces: `ReProcurement::getSoldLotCount(): int`（ステータスが成約の区画の数。`ReProject::getSoldLotCount()` 172 行と同じ形）

- [ ] **Step 1: 失敗するテストを書く**

| テスト | データ | 期待 |
|---|---|---|
| `test_sold_lot_count` | 成約 1・販売中 1・未販売 1 | `getSoldLotCount()` が 1 |
| `test_a_land_detail_shows_the_lot_card` | 1 号地 成約 20,000,000・2 号地 販売中 40,000,000 | 見出し「区画管理」・「区画管理を開く」が区画管理の画面の URL・区画数 2・成約 1・販売価格合計 `60,000,000円`・簡単な表に 2 行（号地・面積・坪数・販売価格・ステータスの 5 列） |
| `test_cost_and_profit_come_from_the_cost_card` | 同じ・仕入れ案件の原価 30,000,000 | 詳細のコンポーネントを `driveAlpine()` で動かし、原価合計・粗利合計の `x-text` が `30,000,000円`・`30,000,000円`、粗利率は分譲地の詳細のカードと同じ形の 50 |
| `test_a_land_without_lots_shows_no_table` | 区画なし | カードと 6 枚は出る（区画数 0）・簡単な表は無い |
| `test_the_card_is_only_for_land` | 中古戸建 | 「区画管理を開く」が無い |
| `test_the_detail_no_longer_edits_lots` | 区画 1 つの土地・経営層 | `id="lot-create-form"`・`id="convert-form"`・`id="lot-notice"`・区画の更新の送り先がどれも無い |

`ProcurementLotUnselectableNoteTest` の画面のテストは、`#[DataProvider]` で `realestate.procurements.show` と `realestate.procurements.lots` の 2 画面を回す（詳細ではカードの見出しのすぐ下・6 枚の前に 1 行が出る）。

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに `tests/Feature/RealEstate/Screens/ProcurementLotSummaryCardTest.php tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php`
Expected: FAIL（`getSoldLotCount` が無い・カードが無い）

- [ ] **Step 3: カードを作り、区画の欄を消す**

カードは決めたこと 5 のとおり分譲地の詳細を写す（土地のときだけ・カードの id は `lot`・黄色の 1 行は id `lot-unselectable-note` のまま見出しのすぐ下）。`show()` からは区画の欄だけが使っていた `$lotBlockers`・`$lotLinks`・`$lotLinkFingerprint`・`$lotCreateDefaults`・`$conversionRefusal` を消し、`$lots`・`$lotUnselectableNote` は残す。`_lot_section.blade.php` を消す。

- [ ] **Step 4: 緑を確かめ、走査のテストを流す**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing tests/Feature/VisibleTargetGateScanTest.php tests/Feature/JsEchoClassificationTest.php tests/Feature/LongUnbrokenValueWrapTest.php tests/Feature/MobileLayoutTest.php tests/Feature/LayoutMeasuringScriptTest.php`
Expected: `OK`。走査が「分類に書いた `_lot_section` が実在しない」で落ちたら、その行を消す

- [ ] **Step 5: コミット**

件名 `feat: 仕入れ案件の詳細に区画管理のカードを置く`

---

### Task 5: 区画を変える場所の案内を付け替える

**Files:**
- Modify: `app/Support/ContractProcurementLots.php`（`NOT_ON_SALE`・`LOTLESS_NOT_ON_SALE`・`LOTLESS_ALL_TAKEN`）
- Modify: `app/Support/HousingProcurementLots.php`（`LOTLESS_ALL_TAKEN`）
- Modify: 下の文を期待に持つテスト

| 定数 | 今（例の号地を入れた形） | 直したあと |
|---|---|---|
| `ContractProcurementLots::NOT_ON_SALE` | 空いている区画（1号地）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画の表で区画を「販売中」にしてください。 | 空いている区画（1号地）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画管理の画面で区画を「販売中」にしてください。 |
| `ContractProcurementLots::LOTLESS_NOT_ON_SALE` | 区画を選べません。空いている区画（1号地・3号地）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の詳細の区画の表で区画を「販売中」にしてから、この画面を開き直して選んでください。 | 区画を選べません。空いている区画（1号地・3号地）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の区画管理の画面で区画を「販売中」にしてから、この画面を開き直して選んでください。 |
| `ContractProcurementLots::LOTLESS_ALL_TAKEN` | 区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画につなぐときは、仕入れ案件の詳細で区画を足してください（足した区画は、区画を選んでいない契約・建売・注文住宅のどれかに紐づきます）。 | 区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画につなぐときは、仕入れ案件の区画管理の画面で区画を足してください（足した区画は、区画を選んでいない契約・建売・注文住宅のどれかに紐づきます）。 |
| `HousingProcurementLots::LOTLESS_ALL_TAKEN` | 区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画を選ぶときは、仕入れ案件の詳細で区画を足してから、この画面を開き直して選んでください。 | 区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画を選ぶときは、仕入れ案件の区画管理の画面で区画を足してから、この画面を開き直して選んでください。 |

号地を入れる置き換え文字は今のまま。

- [ ] **Step 1: テストの期待を新しい文にする**

Run: `grep -rln -e '区画の表で区画を' -e '仕入れ案件の詳細の区画の表' -e '仕入れ案件の詳細で区画を足し' tests/`
期待の文を上の表の「直したあと」に直す（直書きのまま）

- [ ] **Step 2: 赤を確かめる**

Run: テストのコマンドに Step 1 のファイル
Expected: FAIL（今の文が出る）

- [ ] **Step 3: 4 つの定数を直す**

- [ ] **Step 4: 緑を確かめ、古い言い方が残っていないことを見る**

Run: テストのコマンドに `tests/Feature/RealEstate tests/Feature/Housing` ／ `grep -rn -e '区画の表で区画を' -e '仕入れ案件の詳細の区画の表' -e '仕入れ案件の詳細で区画を足し' app/ resources/ tests/`
Expected: `OK` ／ grep は 0 件

- [ ] **Step 5: コミット**

件名 `fix: 区画を変える場所の案内を区画管理の画面に向ける`

---

### Task 6: 全件・ビューの lint・変異・実ブラウザ

**Files:**
- Create: `.claude/route-coverage-tools/mutate/mutate_llm.py`（作業場所の中・git の外。Task 0 で写したもの）・結果 `results-land-lot-management-screen.*`
- Modify: この計画の末尾に「実測記録 — Task 6」

**Interfaces:**
- Consumes: Task 1〜5 のすべて（コードは変えない。穴が見つかったときだけテストを足す）

- [ ] **Step 1: 全件を流す**

Run: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations`（作業場所の cwd・裏で流す）
Expected: `OK (N tests, …)`・警告・非推奨 0。N は Task 0 の本数より増えている

- [ ] **Step 2: コンパイル済みビューの lint**

Run: `php artisan view:cache` → `storage/framework/views/*.php` を 1 本ずつ `php -l` → `php artisan view:clear`（php は 8.3 を名指し）
Expected: 331 本 / INVALID 0（`lots.blade.php` が 1 本増え、`_lot_section.blade.php` が 1 本減る）。違えば数え直して理由を書く

- [ ] **Step 3: 変異の表を書き、流す前に期待を埋める**

先にコミット済み・`git status --porcelain` が空であることを確かめる。1 通りずつ「当てる → `git diff --stat` が空でない → 不動産と住宅事業と `tests/Unit` と走査のテスト（Task 2 Step 5 の 7 本）を流す → 落ちたテストの組と理由の 1 行目を記録 → `git checkout -- <当てたファイル>` → porcelain が空」。

| # | 変異 | 期待（落ちるテストと理由） |
|---|---|---|
| C0 | カナリア: 按分の注記の文を 1 字変える | `test_the_cost_note_is_shown` だけ |
| T1 | `ProcurementLotTable::build()` が区画 1 つでも販売価格の比率で按分する | `test_a_single_lot_without_price_gets_the_full_cost`（Review Focus 3） |
| T2 | 原価合計を「—」の区画を飛ばした和にする | Task 1 の `test_a_missing_price_makes_every_cost_a_dash`・Task 2 の `test_a_missing_price_shows_dashes`（Review Focus 4） |
| T3 | 粗利率を原価が「—」でも出す | 同上 |
| T4 | 並びを号地の順でなく id の順にする | `test_area_total_and_order` |
| S1 | 区画管理の画面のルートに `role:executive,manager` を付ける | `test_buttons_follow_the_role` の一般担当（Review Focus 1） |
| S2 | `index()` の「土地でなければ詳細へ」を外す | `test_a_non_land_procurement_goes_back_to_the_detail` |
| S3 | 削除のフォームを `isManagerOrAbove()` で包む | `test_buttons_follow_the_role` の管理者・`VisibleTargetGateScanTest` がその行を名指し |
| S4 | `showActions` の初期値をいつも `true` にする | `test_actions_are_hidden_at_first` |
| S5 | `showActions` の初期値をいつも `false` にする | `test_an_input_error_stays_on_this_screen`（Review Focus 2） |
| R1 | 区画の登録・更新・削除の戻り先を詳細に戻す | Task 3 の `test_a_saved_lot_comes_back_to_this_screen`・`test_an_update_and_a_delete_come_back_to_this_screen` |
| R2 | 土地でない案件への送信も区画管理の画面へ戻す | `test_a_lot_sent_to_a_non_land_procurement_goes_to_the_detail`（2 段の転送で帯が消える＝Bug #63） |
| R3 | 「分譲地に変える」の断りの戻り先を詳細に戻す | `test_a_refused_conversion_comes_back_to_this_screen` |
| R4 | 一覧の行の「区画」のリンクを詳細に戻す | `test_the_list_row_links_to_this_screen` |
| D1 | 詳細の区画管理のカードを土地でなくても出す | `test_the_card_is_only_for_land` |
| D2 | `ReProcurement::getSoldLotCount()` が全区画の数を返す | `test_sold_lot_count`・`test_a_land_detail_shows_the_lot_card` |
| D3 | 詳細から黄色の 1 行（`lot-unselectable-note`）を外す | `ProcurementLotUnselectableNoteTest` の詳細のデータ |
| W1〜W4 | Task 5 の 4 つの定数を 1 つずつ直す前の文に戻す | その文を期待に持つテストだけ |

1 回目で期待と違ったら、落ちた理由を読み、表の書き方の誤りか穴かを決める。穴ならテストを足してコミットしてから、その行だけ当て直す。

- [ ] **Step 4: 実ブラウザ**

main repo の `.claude/route-coverage-tools/browser/README.md` の手順（使い捨ての SQLite・`artisan serve`・Playwright・画面が見えている状態）。作業場所で `npm run build` してから、区画 3 つ（うち 1 つは販売価格なし）の土地と、区画 2 つ（どちらも販売価格あり）の土地で:
1. 区画管理の画面: 見出し・戻るリンク・合計 6 枚・表 10 列・按分の注記・粗利の緑。販売価格なしの土地は原価・粗利・粗利率が「—」
2. 「操作ボタン表示」を押す → 操作の列と追加のフォームが出る。区画を足す → 同じ画面に戻り、帯が出る
3. 区画の編集で面積を空にして送る → 同じ画面に戻り、操作の列が開いたまま・その行の編集が開いたまま・打った値が残る（Review Focus 2）
4. 一般担当でログインし直す → 表と合計は見え、「操作ボタン表示」と操作の列が無い
5. 仕入れ案件の詳細: 区画管理のカード（6 つの数・簡単な表・「区画管理を開く」）。原価合計と粗利は原価のカードと同じ値
6. 紐付けのある土地で「分譲地に変える」を押す → 区画管理の画面に戻り、断りの文が出る
7. 2 画面 × 1440px・375px で `main` の横のはみ出し 0（Review Focus 5）・表は枠の中でスクロールする・コンソールのエラー 0

- [ ] **Step 5: 記録してコミット**

この計画の末尾に「実測記録 — Task 6」（全件の本数・lint・変異の表の結果〈MATCH／穴／等価〉・実ブラウザの 7 項目）。件名 `docs: 土地の区画管理の画面の検証を記録する`

---

### Task 7: 最後の点検と記録

**Files:**
- Modify: `docs/BACKLOG.md`（新しい節「## ✅ 土地の区画管理の画面（土地の区画管理 その2）— 未反映」と「バックログ完了状況」に 1 段落）
- Modify: `CLAUDE.md`（Completed modules の「不動産 仕入れ案件」の行の「土地の区画〈複数〉」を「土地の区画〈複数・区画管理の画面〉」に）
- Modify: `docs/ARCHITECTURE.md`（`re_procurement_lots` の行に「区画の登録・編集・削除は区画管理の画面（`realestate.procurements.lots`）。詳細は区画管理のカードだけ」）
- Modify: この計画の末尾

**Interfaces:**
- Consumes: Task 1〜6

- [ ] **Step 1: 最後の点検**

いちばん強いモデル（opus 以上）のサブエージェントに、読み取りだけで `13.x..HEAD` を見てもらう。渡すもの: この計画の Global Constraints・Review Focus・設計書 §6。返してもらうもの: Critical／Important／Minor とマージしてよいか。Important は直す前に赤のテストを書いてから直し、範囲を絞った点検をもう一度。Minor は BACKLOG の範囲外へ書く。

- [ ] **Step 2: 記録を書く**

BACKLOG の節には: 直す前（詳細の中の区画の欄で、区画ごとの原価・粗利が見えなかった）・決めたこと 1〜7・直したこと（表）・検証（全件・lint・変異・実ブラウザ・点検）・範囲外（住宅事業の区画をステータスで絞ること・本番に残る `_lot_section.blade.php` を消すこと）・本番反映の手順。RULES.md には行を足さない（欠陥を見つけたときだけ足す）。

- [ ] **Step 3: 全件をもう一度流してからコミット**

Run: Task 6 Step 1 と同じ
Expected: `OK`・警告・非推奨 0
件名 `docs: 土地の区画管理の画面を記録する`

- [ ] **Step 4: 変異の実行役と結果を main repo へ写す**

作業場所を消す前に（`ExitWorktree(keep)` のあと）、作業場所の `.claude/route-coverage-tools/mutate/mutate_llm.py`・`results-land-lot-management-screen.*` を main repo の同じ場所へ写す（git の外）。

---

## 本番反映（この計画の外・利用者の承認を取ってから）

- 13.x の早送り・`./deploy.sh`・本番の読み取り（ssh）・push は、それぞれ利用者の一言の承認を取ってから
- DB 変更は無い。ルートが 1 本増える（`route:cache` は `deploy.sh` が作り直す）。新しいクラス `App\Support\ProcurementLotTable` があるので、main repo の cwd で `composer dump-autoload --no-dev --optimize`（php は 8.3）のあと `./deploy.sh`
- 13.x の早送りでその1（区画のステータスの自動の動き）も一緒に入る。一緒に出すかは利用者が決める
- 本番のコンパイル済みビューの lint は 333 本の見込み（手元の 331 本＋本番に残る `components/app-layout`＋本番に残る `_lot_section.blade.php`。rsync は本番のファイルを消さない）。本番の `_lot_section.blade.php` は、利用者の承認のうえで、md5 が消す前の版と一致するときだけ消す（2026-10-26 の `PageNumbers.php` と同じ形）

---

## 実測記録 — Task 6（2026-12-16・`7a01b618` で測った）

### 全件・lint

- 全件: `OK (6388 tests, 79219 assertions)`（PHP 8.3・`--display-phpunit-deprecations` で警告・非推奨 0・4 分 54 秒・186.00 MB）
- コンパイル済みビュー: `view:cache` のあと **331 本 / INVALID 0**（`view:clear` で戻した）

### 変異（22 行・実行役は作業場所の `.claude/route-coverage-tools/mutate/mutate_llm.py`・結果は `results-land-lot-management-screen.*`。不動産と住宅事業ほか 2848 本で流した）

- 1 回目: MATCH 16・DIFF 6。DIFF はどれも狙ったテストが狙った理由で落ちていて、表に無いテストも同じ仕組みで落ちた＝期待の書き方の誤り
  - T4（並びを id の順に）: `ProcurementLotScreensTest::test_a_second_and_third_lot_can_be_added` も号地の順を見ていた
  - S1（区画管理の画面に role:executive,manager）: 一般担当で開く既存の 4 本（`ProcurementLotScreensTest` の 2・`ProcurementLotUnselectableNoteTest` の 1・`ProcurementLotsScreenTest` の一般担当）と走査 `VisibleTargetGateScanTest` も落ちた
  - S3（削除のフォームを `isManagerOrAbove()` で包む）: 期待に書いた走査 `VisibleTargetGateScanTest` は緑のまま（走査は印があるかだけを見る＝死角・計画の決めどおり）。止めたのは `ProcurementLotsScreenTest::test_buttons_follow_the_role` の管理者と `ProcurementLotScreensTest::test_a_manager_edits_but_cannot_delete`
  - R2（土地でない案件への送信も区画管理の画面へ）: `ProcurementLotScreensTest::test_a_lot_cannot_be_added_to_a_procurement_that_is_not_land` も落ちた
  - R4（一覧の「区画」のリンクを詳細へ）: `LandLotDisplayTest` の href の 3 データも落ちた
  - D1（区画管理のカードを土地でなくても出す）: 同じ `ProcurementLotScreensTest::test_a_lot_cannot_be_added_to_a_procurement_that_is_not_land` も落ちた（土地でない案件の詳細に `id="lot"` が無いことも見る）
- 表を広げて 6 行を当て直し: **6 行とも MATCH**（`results-land-lot-management-screen.rerun-T4-S1-S3-R2-R4-D1.*`）
- 合わせて **22 行すべて MATCH・穴 0・等価 0**（テストは足していない）

| # | 変異 | 結果 |
|---|---|---|
| C0 | カナリア: 按分の注記の文を 1 字変える | MATCH |
| T1〜T4 | 区画 1 つでも比率で按分・原価合計で「—」を飛ばす・原価が「—」でも粗利率・並びを id の順 | MATCH（T4 は 2 回目） |
| S1〜S5 | ルートに役割・土地でなければ詳細へを外す・削除を管理者以上に・showActions の初期値を true／false | MATCH（S1・S3 は 2 回目） |
| R1〜R4 | 区画の送信・断り・土地でない案件の戻り先・一覧の「区画」のリンク | MATCH（R2・R4 は 2 回目） |
| D1〜D4 | カードを土地でなくても・成約の数を全区画に・黄色の 1 行を外す・坪数の `number_format` を外す | MATCH（D1 は 2 回目） |
| W1〜W4 | 区画を変える場所の案内の文 4 つを直す前の文に | MATCH |

### 実ブラウザ（使い捨ての SQLite＋`artisan serve`＋Playwright・1440px と 375px）

土地 101「区画管理A 三区画」（区画 3・3号地は販売価格なし・原価 9,000,000）と土地 102「区画管理B 二区画」（区画 2・どちらも販売価格あり・原価 21,000,000）。

| # | 確かめたこと | 結果 |
|---|---|---|
| 1 | 区画管理の画面 | OK。見出し「RE-PRC-101 区画管理」・「← 仕入れ案件の詳細に戻る」・表 10 列（操作の列は閉じている）・按分の注記。101 は原価額・粗利額と原価合計・粗利合計・粗利率が「—」（販売価格合計は 25,000,000円）。102 は 6 枚が 区画数 2・面積合計 231.86㎡・販売価格合計 35,000,000円・原価合計 21,000,000円・粗利合計 14,000,000円・粗利率 40%、区画の原価額 12,000,000円／9,000,000円・粗利額 8,000,000円／6,000,000円（粗利は緑 rgb(5,150,105)） |
| 2 | 「操作ボタン表示」→ 区画を足す | OK。ボタンの文が「操作ボタン非表示」に・操作の列（編集・削除）が出る。「＋ 区画追加」で号地 3・販売中の追加のフォーム。80.50㎡・8,000,000円で登録 → 同じ画面に戻り、帯「区画を登録しました。」・3 行 |
| 3 | 編集で面積を空にして送る | OK。同じ画面に戻り、操作の列が開いたまま・2号地の編集の行だけ開いたまま（1号地は閉じたまま）・打った販売価格 15,500,000 と備考が残る・「面積（㎡）は必須です。」。追加のフォームも開く（計画の決めどおり・入力エラーのときは操作の列と追加のフォームを開く） |
| 4 | 一般担当でログインし直す | OK。6 枚と表は見え、「操作ボタン表示」・編集・削除・追加・「分譲地に変える」のフォームが無い（操作の見出しは DOM にあるが `display: none`） |
| 5 | 仕入れ案件の詳細の区画管理のカード | OK。「区画管理を開く」（/realestate/procurements/102/lots）・6 つの数（区画数 3・成約 0・販売価格合計 43,000,000円・原価合計 21,000,000円・粗利合計 22,000,000円・粗利率 51.2%）・簡単な表（号地・面積・坪数〈小数 2 桁〉・販売価格・ステータス）。原価合計は原価のカードの「原価合計（採用額）」21,000,000円と同じ（101 も 9,000,000円で同じ）。旧の区画の欄（追加のフォーム）と黄色の 1 行は詳細に無い |
| 6 | 紐付けのある土地で「分譲地に変える」 | OK。102 の区画管理の画面を開いたまま（変えられる状態）、使い捨ての DB で 1号地に契約をつないでから押す → 確認の小窓 → 区画管理の画面に戻り、区画の欄の帯（role="alert"）に「契約 1 件が紐づいているため、分譲地に変えられません。」。戻った画面のボタンは押せず、同じ文が `#convert-refusal` に出る。1号地は成約・紐づいているものに契約 |
| 7 | 2 画面 × 1440px・375px | OK。`main` と画面全体の横のはみ出しはどれも 0（区画管理の画面は操作の列と追加のフォームを開いても 0）。375px では表が枠（幅 299px）の中でスクロールする（区画管理の画面の表 755〜993px・詳細の表 640px／900px）。1440px では表が枠に収まる。コンソールのエラー・警告 0（測ったあいだ全部） |

- 観察（欠陥ではない）: 詳細の「収支シミュレーション」パターン A の「粗利額」は、想定販売価格（`getTargetSellingPriceTotal()`。この使い捨てのデータでは 0）から原価を引くので −21,000,000円と出る。区画管理のカードの粗利（区画の販売価格合計から引く）とは別の数で、分譲地の詳細と同じ作り（この計画では変えていない）
- 観察（欠陥ではない）: 詳細のカードの粗利合計・粗利率は「—」も緑で出る（分譲地の詳細のカードと同じ書き方。区画管理の画面の「—」は黒）
- 使い捨ての SQLite・一時のログイン用のルート・作業場所のビルド・Playwright の記録・サーバーは片付け、`git status --porcelain` は空

---

## 実測記録 — Task 7（2026-12-16・最後の点検と記録）

### 最後の点検（opus・読み取りだけ・`13.x..HEAD`）

- 判定「直してからマージ」・Critical 0・Important 1・Minor 4
- Important: 追加のフォーム（`#lot-create-form`）が表より後ろにあった → 直す前に赤のテスト（フォームが `<table` より前にあることを見る。`test_the_sections_are_in_order`）を書いてから、表より前（見出しの行のすぐ下）へ移した
- Minor 4: routes のコメント・`ContractProcurementLots` の説明を区画管理の画面に合わせる／「操作」の見出しを `@if($canEditLot)` の中へ／空の `<div >` を消す
- 直しのコミット `6d7ac415`（`.superpowers/sdd/2026-12-09-land-lot-management-screen/final-fix-report.md`）。範囲を絞った再点検（`final-rereview-report.md`）で 5 件とも ADDRESSED・新しい壊れ無し。残った Minor（空の行の colspan・編集の行の colspan の三項演算 など）は BACKLOG の範囲外に書いた

### 全件

- `OK (6388 tests, 79222 assertions)`（PHP 8.3・`--display-phpunit-deprecations` で警告・非推奨 0・5 分 46 秒・184.00 MB）

### 変異の証拠（Task 6）

- 実行役 `.claude/route-coverage-tools/mutate/mutate_llm.py`・結果 `results-land-lot-management-screen.json` / `.txt`・当て直し 6 行の `results-land-lot-management-screen.rerun-T4-S1-S3-R2-R4-D1.json` / `.txt`（どれも git の外。main repo の同じ場所へ写すのは Step 4・コントローラの担当）

### 記録

- BACKLOG に節「土地の区画管理の画面（土地の区画管理 その2）— 未反映」と「バックログ完了状況」の 1 段落・CLAUDE.md の Completed modules の行・ARCHITECTURE.md の `re_procurement_lots` の行を直した。RULES.md には行を足していない（新しい欠陥は無い）
- 本番へは出していない（反映の手順は BACKLOG の節）
