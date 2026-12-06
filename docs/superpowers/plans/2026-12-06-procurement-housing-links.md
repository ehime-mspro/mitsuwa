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
