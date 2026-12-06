# 仕入れ案件の詳細に建売・注文住宅のカードを出す Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 仕入れ案件の詳細画面に、その案件を土地元にしている建売・注文住宅の表（種別・番号と名前・区画・ステータス・契約日）と、区画の無い案件が使われているときの「選べません」の 1 行を出す。

**Architecture:** `ReProcurement` に土地元の建売・注文住宅のリレーションを 2 つ足し、`ProcurementController::show()` が表の行と 1 行の文を組んで渡す。画面は新しい部品 `_housing_links` を「契約情報」の直後で読み込む。取り手の判定は今の `ProcurementLotClaims::procurementTakerLabel()` を使う。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade / PHPUnit（SQLite）

**Spec:** `docs/superpowers/specs/2026-12-06-procurement-housing-links-design.md`

## Global Constraints

- 作業場所 `.claude/worktrees/procurement-housing-links`（枝 `procurement-housing-links`）。テストは CLAUDE.md の形: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations`
- DB 変更・ルートの追加・新しいクラスは無し（`composer dump-autoload` は要らない）
- 部署をまたぐリンクは `<x-department-link department="housing" :href="…">`（Bug #152）
- 表は `overflow-x: auto` の枠の中・列の幅を中身で決める表のセルに `wrap-anywhere` を付けない（Bug #115）。取り手の 1 行の `<p>` には `wrap-anywhere`
- バッジは enum の `badgeStyle()`・日付だけの列は `->format('Y/m/d')`
- 文（逐語）:
  - 見出し: `建売・注文住宅`
  - 1 行: `この仕入れ案件は:takerに紐づいているため、ほかの契約・建売・注文住宅の登録画面では選べません。`
  - 注記: `※ 建売物件（契約の前から）と「契約」以降の注文住宅は、この仕入れ案件を使います（区画のある土地は、選んだ区画を使います）。見積り以前の注文住宅は使いません。`
- コミットの最後に `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- git stash・`--no-verify` を使わない。`resources/views/approvals/` に触らない

## Review Focus

1. 建売が何件も付いた案件 → 行ごとに建売の契約・区画を問い合わせない（先読み）。Task 1 の `test_rows_do_not_query_per_row` が固定する
2. 空白の無い長い名前の取り手 → 1 行が 375px で枠からはみ出さない。Task 1 の `test_the_in_use_sentence_can_wrap` が構造で固定し、Task 2 の実ブラウザで測る
3. 土地元の種別が仕入れ案件でないのに `re_procurement_id` が残った古い行 → 表に出さない（取り手の数え方と同じ）。Task 1 の `test_only_housing_using_this_procurement_as_land_source_is_listed`
4. 住宅事業に入れない人 → 名前は文字だけで出し、住宅事業へのリンクを出さない。Task 1 の `test_housing_links_open_only_for_housing_members`
5. 見積りの注文住宅だけが付いた区画の無い案件 → カードは出すが「選べません」の 1 行は出さない（選択肢に出るので）。Task 1 の `test_the_in_use_sentence_names_the_taker` の 1 データ

---

### Task 1: 建売・注文住宅のカード

**Files:**
- Modify: `app/Models/ReProcurement.php`（`lots()` の後ろにリレーション 2 つ）
- Modify: `app/Support/ProcurementLotClaims.php`（定数 `PROCUREMENT_IN_USE` とメソッド `procurementInUseMessage()`）
- Modify: `app/Http/Controllers/RealEstate/ProcurementController.php`（`show()` と private メソッド `housingLinkRows()`）
- Create: `resources/views/realestate/procurements/_housing_links.blade.php`
- Modify: `resources/views/realestate/procurements/show.blade.php`（「契約情報」のカードの `@endif` の直後・「原価管理」の前で `@include('realestate.procurements._housing_links')`）
- Test: `tests/Feature/RealEstate/Screens/ProcurementHousingLinksTest.php`（`RealEstateScreenTestCase` を継承・`use ChecksVisibleTargets;`）

**Interfaces:**
- Produces:
  - `ReProcurement::landSourceProperties(): HasMany` — `HsProperty`、`re_procurement_id`、`land_source_type = HousingLandSourceType::Procurement->value`、`orderBy('id')`
  - `ReProcurement::landSourceCustomOrders(): HasMany` — `HsCustomOrder`、同じ条件（ステータスは絞らない）、`orderBy('id')`
  - `ProcurementLotClaims::PROCUREMENT_IN_USE`（上の 1 行の文）と `ProcurementLotClaims::procurementInUseMessage(int $procurementId): ?string`（`procurementTakerLabel()` が null なら null）
  - ビューへ `$housingLinks`（`list<array{kind: string, name: string, url: string, lot: ?string, status_label: string, status_style: string, contract_date: ?string}>`。kind は `建売物件`／`注文住宅`・name は `番号 名前`・lot は `2号地` か null・contract_date は `2026/09/01` か null。建売が先）と `$procurementInUse`（`?string`。`$housingLinks` が空なら呼ばずに null）

- [ ] **Step 1: 失敗するテストを書く**

テストの道具（このファイルの private）:
- `card(string $html): ?string` — `id="housing-links"` を持つ要素を `balancedElement()` で切り出す（無ければ null）
- `rows(string $card): array` — `<tbody>` の各 `<tr>` の各 `<td>` を `strip_tags` して前後の空白を落とした文字の配列の配列
- 建売・注文住宅・不動産の契約・建売の契約の作り方は `ContractLandlessProcurementTest` の `buildingOn()` `orderOn()` `contractOn()` と同じ値（建売の契約は `HsContract::create(['property_id' => …, 'customer_name' => '平井 一郎', 'selling_price_land' => 10000000, 'selling_price_building' => 15000000, 'contract_date' => '2026-09-01', 'created_by' => $this->user->id])`）

テスト（どれも `$this->actingAs($this->user)->get(route('realestate.procurements.show', $p))->assertOk()` の HTML で見る）:

```php
public function test_the_card_is_hidden_without_housing_on_the_land(): void
// procurement() だけ ／ 不動産の契約だけ付けた案件 → どちらも card($html) が null

public function test_rows_show_kind_name_lot_status_and_contract_date(): void
// procurement()（中古戸建・区画無し）に 建売 HS-001「勝山の建売」status construction＋建売の契約 2026-09-01、
// 注文住宅 CO-001「大西邸」status estimation（contract_date 無し）
$this->assertSame([
    ['建売物件', 'HS-001 勝山の建売', '—', '建築中', '2026/09/01'],
    ['注文住宅', 'CO-001 大西邸', '—', '見積り', '—'],
], $this->rows($card));
// 見出し '建売・注文住宅' と注記（Global Constraints の逐語）がカードの中にある
// ⚠ 注文住宅を先に作り、建売をあとで作って、それでも建売が先に並ぶことを見る

public function test_a_lot_number_is_shown_for_land_with_lots(): void
// landProcurement()＋procurementLot(lot_number 2)、建売の re_procurement_lot_id = その区画
// → rows の 1 行目の 3 列目が '2号地'。'ほかの契約・建売・注文住宅の登録画面では選べません' はページのどこにも無い

public function test_only_housing_using_this_procurement_as_land_source_is_listed(): void
// この案件の建売 HS-001 のほかに、別の案件の建売 HS-002、
// land_source_type = 'customer_land' なのに re_procurement_id = この案件 の建売 HS-003（古い行）、別の案件の注文住宅 CO-009
// → rows は HS-001 の 1 行だけ

#[DataProvider('takers')]
public function test_the_in_use_sentence_names_the_taker(string $setup, ?string $sentence): void
// $sentence が null なら 'ほかの契約・建売・注文住宅の登録画面では選べません' がページに無い（カードは出ている）
public static function takers(): array
// '建売だけ' => ['building', 'この仕入れ案件は建売物件「HS-001 勝山の建売」に紐づいているため、ほかの契約・建売・注文住宅の登録画面では選べません。']
// '契約の注文住宅' => ['contracted_order', 'この仕入れ案件は注文住宅「CO-001 大西邸」に紐づいているため、…（同じ文末）']
// '不動産の契約と見積りの注文住宅' => ['contract_and_estimate', 'この仕入れ案件は契約「勝山の家（山田 太郎 様）」に紐づいているため、…']
// '見積りの注文住宅だけ' => ['estimate_only', null]

public function test_the_in_use_sentence_can_wrap(): void
// 建売だけの案件で、文を含む <p> の class に 'wrap-anywhere' がある（正規表現で <p …class="…wrap-anywhere…"…>この仕入れ案件は）

#[DataProvider('housingLinkUsers')]
public function test_housing_links_open_only_for_housing_members(UserRole $role, array $departments, bool $links): void
// VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members と同じ形・同じ 3 データ（区画の無い案件で）:
// assertEveryTargetOpensFor($html, $user) ／ 'HS-001 勝山の建売' と 'CO-001 大西邸' がある ／
// 2 つの URL を $links なら assertTargetShown、でなければ assertTargetNotShown

public function test_rows_do_not_query_per_row(): void
// 建売 3 件（どれも建売の契約あり・区画あり）の土地で、画面を開くあいだの問い合わせを DB::listen で数え、
// 'from "hs_contracts"' を含む select が 1 本以下、'from "re_procurement_lots"' を含む select が今の画面の本数＋1 以下
// ⚠ 区画の問い合わせは区画の表も引くので、まず建売 1 件で本数 N を測り、3 件でも N のままであることを見る（件数で増えないこと）
```

- [ ] **Step 2: 失敗を確かめる**

Run: `…/phpunit tests/Feature/RealEstate/Screens/ProcurementHousingLinksTest.php`
Expected: 隠れるテスト（`test_the_card_is_hidden…`）のほかは FAIL（`card()` が null／文が無い）。隠れるテストは今も緑（カードが無いので当然）

- [ ] **Step 3: リレーション・文・行・部品を書く**

- リレーション 2 つと `procurementInUseMessage()`（`strtr(self::PROCUREMENT_IN_USE, [':taker' => $taker])`）
- `housingLinkRows(ReProcurement $procurement): array` — `landSourceProperties()->with(['contract', 'procurementLot'])->get()` と `landSourceCustomOrders()->with('procurementLot')->get()` から上の形の配列を組む（url は `route('housing.properties.show', …)`／`route('housing.custom-orders.show', …)`・lot は `procurementLot?->lot_number . '号地'`・契約日は建売 `contract?->contract_date`、注文住宅 `contract_date`）
- `show()` の `compact()` に `housingLinks` と `procurementInUse`
- 部品: `@if($housingLinks)` で包み、「契約情報」のカードと同じ枠・見出しの形（緑の縦線＋`<h2>`）。見出しの下に `@if($procurementInUse)` の `<p class="… wrap-anywhere">`。表は 種別・番号と名前・区画・ステータス・契約日 の 5 列（`<thead>` と `<tbody>`）。名前は `<x-department-link department="housing" :href="$row['url']" class="…">`。バッジは `<span class="badge" style="{{ $row['status_style'] }}">`。空は `—`。表の下に注記

- [ ] **Step 4: 通ることを確かめる**

Run: 同じファイル → PASS。続けて `tests/Feature/RealEstate tests/Feature/VisibleTargetGateScanTest.php tests/Feature/MobileLayoutTest.php tests/Feature/LongUnbrokenValueWrapTest.php` → PASS

- [ ] **Step 5: コミット**

```bash
git add app/Models/ReProcurement.php app/Support/ProcurementLotClaims.php app/Http/Controllers/RealEstate/ProcurementController.php resources/views/realestate/procurements/_housing_links.blade.php resources/views/realestate/procurements/show.blade.php tests/Feature/RealEstate/Screens/ProcurementHousingLinksTest.php
git commit -m "feat: 仕入れ案件の詳細に土地元の建売・注文住宅を出す"
```

---

### Task 2: 確かめと記録

**Files:**
- Modify: `docs/superpowers/plans/2026-12-06-procurement-housing-links.md`（末尾に実測記録）
- Modify: `docs/BACKLOG.md`（末尾に節・「バックログ完了状況」に 1 段落）

- [ ] **Step 1: 全件テスト** — Expected: `OK (…)`・警告と非推奨 0（着手前は 6091 本）
- [ ] **Step 2: コンパイル済みビューの lint** — `php artisan view:cache` のあと全部を `php -l`・`view:clear`。Expected: INVALID 0（本数は 329＋1）
- [ ] **Step 3: 変異**（先にコミット → 当てる → `git diff --stat` が空でない → Task 1 のテストファイルと `VisibleTargetGateScanTest` で流す → `git checkout --` → `git status --porcelain` が空。理由の文まで見る）。少なくとも:
  - M1 `land_source_type` の条件を外す（2 つのリレーションそれぞれ）→ `test_only_…` が落ちる
  - M2 `orderBy('id')` を外し、行を注文住宅を先に組む → `test_rows_show_…` が落ちる
  - M3 `with([...])` を外す → `test_rows_do_not_query_per_row` が落ちる
  - M4 `<x-department-link>` を素の `<a>` に → `test_housing_links_…` と走査が落ちる
  - M5 `procurementInUseMessage()` をいつも null／`$housingLinks` が空でも出す形 → 該当のテストが落ちる
  - M6 `wrap-anywhere` を外す → `test_the_in_use_sentence_can_wrap` が落ちる
  - M7 区画の列を `null` に → `test_a_lot_number_…` が落ちる
  - M8 契約日を建売の契約でなく建売の行から読む（null になる）→ `test_rows_show_…` が落ちる
  - 緑のまま通ったらテストを足してから当て直す
- [ ] **Step 4: 実ブラウザ**（使い捨ての SQLite の写し＋`artisan serve`＋Playwright・作業場所でビルド）: 区画の無い中古戸建に建売 1 件・見積りの注文住宅 1 件 → カードと 1 行と注記 ／ 区画のある土地 → 号地 ／ 不動産だけの管理者 → 名前が文字だけ ／ 1440px・375px で `main` の横のはみ出し 0・1 行が枠の中・コンソールのエラー 0
- [ ] **Step 5: 記録してコミット**（実測記録・BACKLOG。`docs: …` で）

---

## 実測記録（2026-12-06）

### Task 1

- 実装 `57ec2621`。`ProcurementHousingLinksTest`（8 メソッド・13 本）は、隠れるテストのほかは直す前に「`card()` が null」「文が無い」で赤を確かめてから書いた
- Ruling（台帳）: `VisibleTargetGateScanTest` の `VARIABLE_TARGETS` に `_housing_links` の `$row['url']` を 1 行足した（変数の送り先は全件分類の決まり＝Bug #152。計画の変えるファイルに無かった）

### Task 2

**全件テスト**（`57ec2621`・PHP 8.3・`--display-phpunit-deprecations`）: `OK (6104 tests, 76301 assertions)`・警告と非推奨 0・4 分 33 秒・182.00 MB（着手前は 6091 本＝+13）

**コンパイル済みビューの lint**: 330 本 / INVALID 0（329＋新しい部品 1）

**変異**（実行役 scratchpad の `mut/mutate_phl.py`・`ProcurementHousingLinksTest` と `VisibleTargetGateScanTest` の 41 本で流した。どれも先にコミット → 置き換えがちょうど 1 回 → `git diff --stat` が空でない → 流す → `git checkout --` → `git status --porcelain` が空）

1 回目（`57ec2621`・12 通り）は **3 つが緑のまま通った**:

| ID | 変異 | 1 回目 | 穴の理由 |
|---|---|---|---|
| M1b | 注文住宅のリレーションの土地元の種別の条件を外す | 緑 | 土地元が仕入れ案件でない古い注文住宅をテストに置いていなかった |
| M2a | 建売のリレーションの `orderBy('id')` を外す | 緑 | テストの SQLite は並びを指定しなくても id の順に返す（Bug #70 の追記と同じ） |
| M3b | 注文住宅の区画を先読みしない | 緑 | 問い合わせを数えるテストに注文住宅がいなかった |

→ テストを足して（`22af3920`）当て直した: `test_only_…` に土地元がお客様の土地の注文住宅 CO-003 を置く ／ 新しい `test_rows_are_queried_in_id_order`（流れた SQL が `order by "id" asc` で終わることを 2 つの表で見る）／ `test_rows_do_not_query_per_row` で区画ごとに見積りの注文住宅も作る。あわせて注文住宅の `orderBy` を外す M2c を足した。

2 回目（`22af3920`・14 通り）は **すべて期待どおり**（穴 0・等価 0）:

| ID | 変異 | 落ちたテスト（理由） |
|---|---|---|
| C0 | カナリア: 注記の文を変える | `test_rows_show_…`（カードの中に注記が無い） |
| M1a | 建売のリレーションの土地元の種別の条件を外す | `test_only_…`（行が違う）・`test_rows_are_queried_in_id_order`（建売を土地元の種別で引く問い合わせが無い） |
| M1b | 注文住宅の同じ条件を外す | `test_only_…`・`test_rows_are_queried_in_id_order`（注文住宅の問い合わせが無い） |
| M2a | 建売の `orderBy('id')` を外す | `test_rows_are_queried_in_id_order`（建売の並びが id の順に決まっていない） |
| M2c | 注文住宅の `orderBy('id')` を外す | `test_rows_are_queried_in_id_order`（注文住宅の並び） |
| M2b | 行を注文住宅から先に組む | `test_rows_show_…`（行が違う）。`test_rows_do_not_query_per_row` も落ちるが、変異で注文住宅の行が二重になった副作用 |
| M3a | 建売の契約と区画を先読みしない | `test_rows_do_not_query_per_row`（建売の契約を建売ごとに問い合わせている） |
| M3b | 注文住宅の区画を先読みしない | `test_rows_do_not_query_per_row`（区画を建売・注文住宅ごとに問い合わせている） |
| M4 | `<x-department-link>` を素の `<a>` に | `test_housing_links_…` の「不動産だけの管理者」（`department.access:housing` で断られる）・走査 `test_every_narrow_target_is_behind_a_marker` |
| M5a | `procurementInUseMessage()` をいつも null | `test_the_in_use_sentence_names_the_taker` の 3 データ・`test_the_in_use_sentence_can_wrap` |
| M5b | 行が空でもカードを出す | `test_the_card_is_hidden_…` |
| M6 | 1 行から `wrap-anywhere` を外す | `test_the_in_use_sentence_can_wrap` |
| M7 | 建売の区画の列を null に | `test_a_lot_number_…` |
| M8 | 建売の契約日を建売の行から読む | `test_rows_show_…`（契約日が「—」） |

**実ブラウザ**（demo.sqlite の写し＋`artisan serve`〈`APP_DEBUG=false`・ポート 8047〉＋Playwright の Chromium・作業場所でビルドした CSS は本番と同じ名前 `app-o1yvrcrl.css`＝新しい Tailwind のクラスは無い）:

| 見たこと | 結果 |
|---|---|
| 区画の無い中古戸建（建売 HS-901〈名前に空白の無い英字 47 文字を足した〉＋建売の契約 2026-09-01・見積りの注文住宅 CO-902） | カード「建売・注文住宅」・行は `建売物件／HS-901 …／—／設計／2026/09/01` と `注文住宅／CO-902 大西邸／—／見積り／—`（建売が先）・1 行「この仕入れ案件は建売物件「HS-901 …」に紐づいているため、…選べません。」・注記・名前は住宅事業の詳細へのリンク。契約が無いので、カードは「仕入れ情報」の直後 |
| 1 行が枠の中に収まるか | 1440px: 文字の範囲 273〜1381 ／ 段落 273〜1387。375px: 6 行に折り返し、文字の範囲 37〜333.8 ／ 段落 37〜338 ／ カード 16〜359。`overflow-wrap: anywhere` |
| 区画のある土地（2 号地に建売 HS-902） | 区画の列「2号地」・1 行は出ない・注記は出る・375px／1440px とも `main` のはみ出し 0 |
| 不動産だけの管理者 | 名前は 2 行とも `<span>`（リンクでない）・ページに `/housing/` へのリンクは 0・1 行は出る |
| コンソール | 警告・エラー 0（セッション全体） |

⚠ 375px で、区画の無い中古戸建の画面だけ `main` が 79px はみ出した。原因は今ある黄色い枠「このデータを参照しているため削除できません」（`realestate/_partials/_deletion_blockers`）が、空白の無い英字 47 文字の名前をリンクのまま折り返さないこと。カードを DOM から外しても 79 のままで、この枝はその部品を変えていない＝前からの形（Bug #115 の形・範囲外）。ふつうの日本語の名前では起きない（区画のある土地の画面は 0）。

### 最後の点検と直し

- 別の担当（いちばん強いモデル・読み取りだけ）が枝全体を点検: 「マージしてよい」・Critical 0・Important 0・Minor 6
- Minor 1（注文住宅の行の区画・契約日を見るテストが無い）は Important に格上げして直した: `test_an_order_row_shows_its_lot_and_contract_date`（`ed05cda1`）。コードは正しかったので、赤は変異で見た — 注文住宅の区画を null にする M9・契約日を null にする M10 は、どちらも新しいテストだけが落とし、`82c90048` のテストでは 2 つとも `OK (14 tests)` のまま＝穴だった
- 全件（`ed05cda1`・PHP 8.3・`--display-phpunit-deprecations`）: `OK (6106 tests, 76311 assertions)`・警告と非推奨 0・4 分 26 秒・184.00 MB
- ほかの Minor（リンクの行き先が行と合うかを見るテストが無い・黄色い削除の枠とカードで古い行の数え方が違う・名前の組み立てが `DeletionBlockers::assemble()` の写し・カードの位置を見るテストが無い）は後回し
