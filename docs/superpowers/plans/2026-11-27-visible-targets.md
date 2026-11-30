# 押せないボタン・リンクを出さない 実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 送り先のルートの門（役割・部署・決裁の門番）で断られる人には、そのボタン・リンクを出さない。測定で見つけた 12 件（＋下調べで見つけた 1 件）を直し、新しい画面やボタンが同じ形になったら止まる走査テストを置く。

**Architecture:** 役割の出し分けは既存の書き方（`@if(…isManagerOrAbove())` など）で包む。部署をまたぐリンクは新しい `User::canAccessDepartment()` と匿名の部品 `<x-department-link>` で「入れる人には `<a>`、ほかの人には文字だけ」にする。守りは 2 段で、画面ごとの回帰テスト（描いた HTML の送り先をその人でルートの門に当てる部品 `ChecksVisibleTargets`）と、ビューのソースを読む全件分類の走査テスト（`VisibleTargetGateScanTest`）。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade / Alpine.js 3 / PHPUnit（SQLite）

**Spec:** `docs/superpowers/specs/2026-11-27-visible-targets-design.md`（枝 `button-audit`・`8241b42a`）。実行する人は設計メモとこの計画の両方を読む。

**作業場所:** `/Users/masanori/site/manage/.claude/worktrees/button-audit`（枝 `button-audit`。vendor は入れてある・`.env` は作らない）

## Global Constraints

- テストの流し方（CLAUDE.md）: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit`（全件は `--display-phpunit-deprecations` を付けて警告 0 を見る）。`composer test`・`php artisan test` は使わない
- ルートの門（`role`・`department.access`・決裁の門番）・サーバーの応答・DB・依存は変えない
- `resources/views/approvals/` は直さない（「社内決裁申請」の会話の担当）。走査の対象からも外す
- 見えている情報は隠さない（部署をまたぐリンクも文字は残す）
- 画面の文言は日本語。コード・名前は英語
- コミットは Conventional Commits・件名は日本語 72 字以内・1 コミット 1 関心事・末尾に `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`。`--no-verify` は使わない。`git stash` は使わない（共有。止めたいときは一時のコミット）
- テストは「落ちるテストを先に書いて赤を確かめる」。赤の理由の文まで見る。DataProvider は `#[DataProvider]` の属性で書く（doc-comment は PHPUnit の非推奨の警告になる）
- 複雑なシェルは scratchpad（`/private/tmp/claude-501/-Users-masanori-site-manage/e19790b4-8e7e-483b-9b18-368da07cabaf/scratchpad/`）のスクリプトにして絶対パスで起動する
- 本番の読み取り（ssh）・13.x の早送り・`./deploy.sh`・push は、そのたびに利用者の言葉で承認を取る（push は「push して」と言われたときだけ）

## 計画で決めたこと（設計メモが任せた細部）

1. **`<x-department-link>` の `<span>` は呼び出し側の `class`・`style` を受け取らない**（地の文字にする）。青い下線のまま押せない文字にすると押せそうに見えるため。設計メモ 5.1 は「両方に渡す」と書いたが、§10 で属性の渡し方はビルダーに任せている。`href`・`target`・`rel` は `<a>` のときだけ付ける
2. 部品の `department` 属性はカンマ区切りの部署コードも受け、`canAccessDepartment(...explode(',', $department))` で判定する。走査は属性の部署の集合と送り先の `department.access:…` の部署の集合が一致することを見る
3. テナントダッシュボードのカードを `<div>` で出すときは、クラス `building-card-static` を足してホバーの影を付けず、カーソルは既定にする（`dashboard/tenant.blade.php` の `<style>`）
4. 建売契約の物件選択で、一般担当の行の「アクション」の欄は「—」。空の画面（未契約の物件が 0 件）の「建売物件を新規登録する」のボタンも一般担当には出さない（測定で拾えなかった 13 件目。テストのデータに未契約の物件があったため）
5. 経営試算表の一覧の案内は、経営層には今の文とリンク、ほかの人には「項目の追加・編集は、経営層が「項目マスター」から行います」（買主の一覧の案内と同じ形）
6. 走査の「出し分けの印」の判定の語:
   - 役割: `isExecutive(`・`isManagerOrAbove(`
   - 部署: `canAccessDepartment(`・`belongsToDepartment(`
   - 決裁: `isApprovalAdmin(`・`LaunchState::opensFor(`・`ApprovalMenu::pendingCount(`
   - `$can` で始まる変数（`$canEdit` など）はどの種類の印にも数える（名前を信じる。死角に書く）
   - 同じビューの `@php` の中で、上の語か印の変数を含む式から代入した変数も、その種類の印に数える（たどれるだけたどる。例: サイドバーの `$approvalsOpen` ← `$approvalPending` ← `ApprovalMenu::pendingCount(`）
7. 送り先の HTTP の方式: `route('名前', …)` は名前でルートが 1 つに決まるので、そのルートで見る。`url('/パス')` は GET のルートに当てる
8. **走査が、直したもの（下の表）のほかに狭い送り先を見つけたら、直さずに止まって報告する**（直し方を利用者に確かめる）
9. 回帰テストの利用者は `ChecksVisibleTargets::userWith()` で作る。部署の行は `Department::firstOrCreate(['code' => $code], ['name' => $code])`。`DepartmentSeeder` を流す土台（住宅事業）では、先に `$this->member()` を 1 回呼んで種を流してから `userWith()` を使う（逆順だと種の `create()` が `code` の一意制約で落ちる）

直すもの（設計メモ 2 章の番号）:

| # | ビュー | 直し方 | Task |
|---|---|---|---|
| 1 | `housing/properties/index.blade.php:86` | 「新規登録」を `isManagerOrAbove()` で包む | 3 |
| 2 | `housing/custom-orders/index.blade.php:75` | 同上 | 3 |
| 3 | `housing/contracts/index.blade.php:68-95` | 「新規契約登録」のドロップダウンごと包む | 3 |
| 4 | `housing/contracts/select-building-property.blade.php:74`・`:144` | 「建売物件を新規登録する」と「この物件で契約登録」を包む（一般担当の欄は「—」） | 3 |
| 5 | `zeal/members/show.blade.php:111`・`:290-305`・プラン変更と退会のモーダル | `isManagerOrAbove()` で包む | 4 |
| 6 | `layouts/partials/sidebar.blade.php:153`・`:475` | 「経営試算表」を `$isManagerOrAbove` で包む | 4 |
| 7 | `zeal/simulations/index.blade.php:35` | 経営層だけリンク・ほかは文だけ | 4 |
| 8 | `buyers/surveys/edit.blade.php:12-16` | 削除のフォームを `isExecutive()` で包む | 5 |
| 9 | 住宅事業の 6 画面（下の Task 6） | `<x-department-link department="realestate">`・URL の対応表を包む | 6 |
| 10 | `realestate/_partials/_deletion_blockers.blade.php:18`・`realestate/procurements/_lot_section.blade.php:98` | `DeletionBlockers` の項目に `department`・`<x-department-link>` | 7 |
| 11 | `dashboard/_tenant_buildings.blade.php:4` | 入れない人には `<div class="building-card building-card-static">` | 8 |
| 12 | `layouts/partials/sidebar.blade.php:227`・`:548` | 「マスター設定」の行を消す | 4 |
| — | `realestate/contracts/show.blade.php:323` の成約の小窓・`tenant/customers/show.blade.php:235` の削除の小窓 | 開くボタンと同じ条件で包む（今は無害。走査が数えるため） | 7・8 |

## Review Focus

1. **部署の紐付けが 0 件の経営層** → 部署をまたぐリンクは出る（`canAccessDepartment()` が経営層を通す）。Task 6 の `test_land_links_open_only_for_realestate_members` のデータに入れる
2. **2 部署に所属する管理者**（住宅事業＋不動産）→ 両方のリンクが出る（直しすぎを止める）。Task 6・7 のデータに入れる
3. **建売契約の物件選択で未契約の物件が 0 件** → 一般担当には「建売物件を新規登録する」も出ない。Task 3 の `test_empty_building_picker_hides_the_create_button_from_staff`
4. **共用のアンケート編集を不動産の URL で開く**（名前を部署で組む `route("{$department}…")`）→ 削除の出し分けが効く。Task 5 を住宅事業と不動産の両方で書く
5. **注文住宅の契約の編集で不動産に入れない人** → JS の「→ 仕入れ案件を開く」「→ 分譲地を開く」の URL の対応表が空（`<script>` の中なので走査は見ない）。Task 6 の `test_contract_edit_has_no_land_urls_for_outsiders`

---

### Task 0: 準備

**Files:**
- Create: `.superpowers/sdd/2026-11-27-visible-targets/progress.md`（台帳。Git の外・既存の流儀）

- [ ] **Step 1: 枝と作業ツリーを確かめる**

Run: `git -C /Users/masanori/site/manage/.claude/worktrees/button-audit log --oneline -2 && git -C /Users/masanori/site/manage/.claude/worktrees/button-audit status --porcelain`
Expected: 先頭が計画のコミット・設計メモ `8241b42a`、作業ツリーは空

- [ ] **Step 2: 全件の基準を流す**（バックグラウンド）

Run: 上の流し方に `--display-phpunit-deprecations`
Expected: `OK (5728 tests, …)`・警告 0。本数を台帳に書く

### Task 1: 部署の判定と部品 `<x-department-link>`

**Files:**
- Modify: `app/Models/User.php`（`belongsToDepartment()` の近く）
- Modify: `app/Http/Middleware/CheckDepartmentAccess.php:54-60`（所属の判定のループ）
- Create: `resources/views/components/department-link.blade.php`
- Test: `tests/Feature/DepartmentLinkTest.php`

**Interfaces:**
- Produces: `User::canAccessDepartment(string ...$codes): bool` — 経営層なら `true`。ほかは `$codes` のどれかに所属していれば `true`、`$codes` が空なら `false`
- Produces: `<x-department-link department="realestate" :href="…">文字</x-department-link>` — 許されれば `<a href="…" {属性}>`、許されなければ `<span>文字</span>`（計画で決めたこと 1・2）

- [ ] **Step 1: 落ちるテストを書く**

`tests/Feature/DepartmentLinkTest.php`（`RefreshDatabase`）:
- `test_executive_can_access_every_department_without_rows`: 部署の行が無い経営層で `canAccessDepartment('realestate')` が true・`canAccessDepartment()` も true
- `test_members_can_access_only_their_departments`: housing だけの管理者で `canAccessDepartment('housing')` true・`('realestate')` false・`('realestate', 'housing')` true・`()` false
- `test_link_renders_an_anchor_for_members`: `$this->actingAs(住宅事業＋不動産の管理者)`、`Blade::render('<x-department-link department="realestate" href="/x/1" class="c" target="_blank">名前</x-department-link>')` に `<a href="/x/1"`・`class="c"`・`target="_blank"`・`>名前</a>` がある
- `test_link_renders_plain_text_for_outsiders`: housing だけの管理者で同じものを描くと、`<span>名前</span>` で、`href`・`class="c"`・`target` が無い
- `test_link_accepts_a_comma_list`: `department="housing,realestate"` は housing だけの人に `<a>`

- [ ] **Step 2: 赤を確かめる**

Run: `… vendor/bin/phpunit tests/Feature/DepartmentLinkTest.php`
Expected: FAIL（`Call to undefined method …canAccessDepartment()` と、部品が無い `Unable to locate a class or view for component [department-link]`）

- [ ] **Step 3: `canAccessDepartment()` と部品を書き、`CheckDepartmentAccess` の所属のループを `$user->canAccessDepartment(...$codes)` に置き換える**（経営層の早い return と、部署が決まらないときの 403 はそのまま）

- [ ] **Step 4: 通ることと、部署の門のテストが緑のままであることを確かめる**

Run: `… vendor/bin/phpunit tests/Feature/DepartmentLinkTest.php` と `--filter 'DepartmentAccess|CheckDepartment'`
Expected: PASS

- [ ] **Step 5: コミット** — `feat: 部署に入れる人にだけリンクにする部品を足す`

### Task 2: 確かめの部品 `ChecksVisibleTargets`

**Files:**
- Create: `tests/Concerns/ChecksVisibleTargets.php`
- Test: `tests/Feature/ChecksVisibleTargetsTest.php`

**Interfaces:**
- Consumes: なし（`User::canAccessDepartment()` は使わず、門の判定はミドルウェアと同じ規則を自分で持つ＝実装の写しでなく門の写し）
- Produces（trait のメソッド。Task 3〜8 が使う）:
  - `visibleTargets(string $html): list<array{kind: string, method: string, path: string, route: ?string}>` — `<a href>` とフォームの `action`（方式は `method` と `_method`）。`<script>` の中は見ない。ローカルの URL だけ（`http://localhost…` か `/…`）を「パス＋クエリ」にする（`#` 以降は落とす）
  - `refusalsFor(\Illuminate\Routing\Route $route, User $user): list<string>` — `gatherMiddleware()` の `role:…`・`department.access[:…]`・`approval.admin`・`approval.launched` と、決裁のみの人の締め出し（`approvals.*`・`password.change`・`password.update`・`logout`・`guest` のほかは断る）を判定。部署の門で部署が決まらない（本文で受け取る API）ときは判定しない
  - `assertEveryTargetOpensFor(string $html, User $user): void` — 断られる送り先が 1 つでもあれば「「{方式} {パス}」（{ルート名}）は {役割}・部署 {コード} では {門} で断られるのに出ている」で落とす
  - `assertTargetShown(string $html, string $method, string $url): void` と `assertTargetNotShown(...)` — `$url` は `route()` の戻り値をそのまま渡す。方式とパス＋クエリの完全一致で比べる（`…/customers/1` が `…/customers/1/edit` に当たらない）
  - `userWith(UserRole $role, string ...$departments): User` — `must_change_password => false`・部署は計画で決めたこと 9
- 移植元（読み方の参考。Git の外）: `/Users/masanori/site/manage/.claude/route-coverage-tools/button-probe/TestCase.probe-buttons.php` の `probeTargets()`（`<script>` の URL を拾う部分は除く）・`probeLocalUrl()`・`probeMatchRoute()`・`probeStatic()`

- [ ] **Step 1: 落ちるテストを書く**（本物のルートを使う。`RefreshDatabase`）

- `test_a_role_gated_link_is_reported`: housing の一般担当と `<a href="{route('housing.properties.create')}">` → `assertEveryTargetOpensFor` が `AssertionFailedError` を投げ、文に `housing.properties.create` と `role:executive,manager` がある
- `test_a_department_gated_link_is_reported`: housing だけの管理者と `realestate.procurements.index` へのリンク → 落ち、文に `department.access:realestate`
- `test_executives_pass_department_gates`: 部署の行の無い経営層は同じリンクで落ちない
- `test_form_method_override_is_matched`: `<form method="POST" action="{route('housing.customers.surveys.destroy', [1, 1])}"><input type="hidden" name="_method" value="DELETE">` が `method => 'DELETE'`・`route => 'housing.customers.surveys.destroy'` で読まれ、管理者では落ちる（`role:executive`）
- `test_script_urls_are_not_targets`: `<script>var u = "{route('housing.properties.create')}";</script>` だけの HTML は送り先 0
- `test_shown_compares_the_whole_path`: `/housing/customers/1/edit` だけの HTML で、`assertTargetShown('GET', route('housing.customers.show', 1))` が落ち、`assertTargetNotShown` は通る
- `test_approval_only_users_are_refused_outside_approvals`: 決裁のみの人と `route('housing.properties.index')` → 文に `approval_only`

- [ ] **Step 2: 赤を確かめる** — Expected: FAIL（`Trait "Tests\Concerns\ChecksVisibleTargets" not found`）

- [ ] **Step 3: trait を書く**

- [ ] **Step 4: 通る** — Run: `… vendor/bin/phpunit tests/Feature/ChecksVisibleTargetsTest.php` Expected: PASS

- [ ] **Step 5: コミット** — `test: 描いた送り先をその人でルートの門に当てる部品を足す`

### Task 3: 住宅事業の役割の出し分け（#1〜#4）

**Files:**
- Modify: `resources/views/housing/properties/index.blade.php:86`・`resources/views/housing/custom-orders/index.blade.php:75`・`resources/views/housing/contracts/index.blade.php:68-95`・`resources/views/housing/contracts/select-building-property.blade.php:74`・`:144`
- Test: `tests/Feature/Housing/Screens/VisibleTargetsTest.php`（`HousingScreenTestCase` を継承し `ChecksVisibleTargets` を使う）

**Interfaces:**
- Consumes: Task 2 の `visibleTargets`・`assertEveryTargetOpensFor`・`assertTargetShown`・`assertTargetNotShown`・`userWith`、土台の `member()`

- [ ] **Step 1: 落ちるテストを書く**

- `test_list_create_buttons_follow_the_role`（`#[DataProvider]`: 3 画面 `housing.properties.index`・`housing.custom-orders.index`・`housing.contracts.index` × 3 役割）: 住宅事業の利用者で描き、`assertEveryTargetOpensFor`。経営層・管理者には `housing.properties.create`（建売の一覧）・`housing.custom-orders.create`（注文住宅の一覧・契約一覧）・`housing.contracts.select-building-property`（契約一覧）の GET が出て、一般担当には出ない
- `test_building_picker_hides_the_contract_button_from_staff`: 未契約の建売を 1 件作り、`housing.contracts.select-building-property` を描く。一般担当は `assertEveryTargetOpensFor` が通り `route('housing.contracts.create', $property)` が出ず、その行に「—」。管理者には出る
- `test_empty_building_picker_hides_the_create_button_from_staff`（Review Focus 3）: 未契約の建売が 0 件。一般担当には `housing.properties.create` が出ず、文「未契約の建売物件がありません」は出る。管理者には出る

- [ ] **Step 2: 赤を確かめる** — Expected: 一般担当のデータが「…は 一般担当・部署 housing では role:executive,manager で断られるのに出ている」で FAIL、経営層・管理者は PASS

- [ ] **Step 3: 4 つのビューを直す**（表の #1〜#4。`auth()->user()->isManagerOrAbove()` で包む。既存のビューの書き方 `auth()->user()->role->isManagerOrAbove()` に合わせてよい）

- [ ] **Step 4: 通る** — Run: `… vendor/bin/phpunit tests/Feature/Housing` Expected: PASS（既存の住宅事業のテストも緑のまま）

- [ ] **Step 5: コミット** — `fix: 住宅事業の一覧と物件選択で、一般担当に登録のボタンを出さない`

### Task 4: ZEAL の会員・経営試算表とサイドバー（#5・#6・#7・#12）

**Files:**
- Modify: `resources/views/zeal/members/show.blade.php:111-115`・`:290-305`・プラン変更のモーダル（`:377` 付近から）・退会のモーダル（`:470` 付近から）
- Modify: `resources/views/zeal/simulations/index.blade.php:35`
- Modify: `resources/views/layouts/partials/sidebar.blade.php:153`・`:475`（経営試算表）・`:227`・`:548`（マスター設定の行を消す）
- Test: `tests/Feature/Zeal/VisibleTargetsTest.php`（`MemberScreenTestCase` を継承）・`tests/Feature/SidebarVisibleTargetsTest.php`

**Interfaces:**
- Consumes: Task 2 の部品

- [ ] **Step 1: 落ちるテストを書く**

`tests/Feature/Zeal/VisibleTargetsTest.php`:
- `test_member_show_buttons_follow_the_role`（`#[DataProvider]` 3 役割・ZEAL の部署の利用者）: `zeal.members.show` を描いて `assertEveryTargetOpensFor`。経営層・管理者には `zeal.members.edit` の GET・`zeal.members.change-plan` の POST・`zeal.members.withdraw` の POST が出る。一般担当には 3 つとも出ず、文「プラン変更」「退会処理」のボタンも無い
- `test_simulation_index_links_the_item_master_only_for_executives`: `zeal.simulations.index`（`CreatesZealSimulationSchema`）。経営層には `admin.master.zeal-simulation-categories.index` の GET が出る。管理者には出ず、文「項目の追加・編集は、経営層が「項目マスター」から行います」がある

`tests/Feature/SidebarVisibleTargetsTest.php`（サイドバーを描く画面は `password.change`。だれでも開けて準備が要らない）:
- `test_simulation_link_follows_the_role`: ZEAL の一般担当で `url('/zeal/simulations')` の GET が出ない・`assertEveryTargetOpensFor` が通る。ZEAL の管理者には出る（展開と引き出しの 2 か所＝ `<a href="…/zeal/simulations"` がちょうど 2 個）
- `test_there_is_no_master_settings_link`: 経営層の画面に `/admin/settings` へのリンクが 0 個・文「マスター設定」も無い

- [ ] **Step 2: 赤を確かめる** — Expected: 一般担当・管理者のデータと 2 本のサイドバーのテストが、それぞれの送り先と門を名指しして FAIL（マスター設定は「…/admin/settings が 0 個でない」）

- [ ] **Step 3: 直す**（表の #5・#6・#7・#12。モーダルはフォームごと包む。サイドバーは `@if($isManagerOrAbove)`）

- [ ] **Step 4: 通る** — Run: `… vendor/bin/phpunit tests/Feature/Zeal tests/Feature/SidebarVisibleTargetsTest.php` と `--filter 'Sidebar|Layout'` Expected: PASS

- [ ] **Step 5: コミット** — ZEAL とサイドバーで 2 つに分ける（1 コミット 1 関心事）:
  - `fix: ZEAL の会員の詳細と試算表の案内で、使えない人にボタンとリンクを出さない`
  - `fix: サイドバーの経営試算表を管理者以上にだけ出し、無いマスター設定を消す`

### Task 5: アンケートの編集の削除（#8）

**Files:**
- Modify: `resources/views/buyers/surveys/edit.blade.php:12-16`
- Test: `tests/Feature/Housing/Screens/VisibleTargetsTest.php`・`tests/Feature/RealEstate/Screens/VisibleTargetsTest.php`（新規。`RealEstateScreenTestCase` を継承）

- [ ] **Step 1: 落ちるテストを書く**（両部署に 1 本ずつ。前回の `ChecksBuyerScreenButtons` の作り方で買主とアンケートを作る）

- `test_survey_edit_shows_delete_only_to_executives`（`#[DataProvider]` 経営層・管理者）: `{部署}.customers.surveys.edit` を描いて `assertEveryTargetOpensFor`。経営層には `{部署}.customers.surveys.destroy` の DELETE が出て、管理者には出ない（Review Focus 4 は不動産の側）

- [ ] **Step 2: 赤** — Expected: 管理者のデータが `role:executive` で FAIL

- [ ] **Step 3: 削除のフォームを `@if(auth()->user()->isExecutive())` で包む**

- [ ] **Step 4: 通る** — Run: 2 つのファイル Expected: PASS

- [ ] **Step 5: コミット** — `fix: アンケートの編集で、管理者に削除のボタンを出さない`

### Task 6: 住宅事業 → 不動産のリンク（#9）

**Files:**
- Modify: `resources/views/housing/properties/show.blade.php:71`・`:73`・`resources/views/housing/properties/_form.blade.php:71`・`:81`・`resources/views/housing/custom-orders/show.blade.php:74`・`:76`・`resources/views/housing/custom-orders/_form.blade.php:84`・`:91`・`resources/views/housing/contracts/show-custom-order.blade.php:171`・`:178`・`resources/views/housing/contracts/edit-custom-order.blade.php:335-343`（URL の対応表）・`:439`・`:457`
- Test: `tests/Feature/Housing/Screens/VisibleTargetsTest.php`

**Interfaces:**
- Consumes: Task 1 の `<x-department-link>`・Task 2 の部品

- [ ] **Step 1: 落ちるテストを書く**

- `test_land_links_open_only_for_realestate_members`（`#[DataProvider]`: 6 画面 `housing.properties.show`・`housing.properties.edit`・`housing.custom-orders.show`・`housing.custom-orders.edit`・`housing.contracts.show-custom-order`・`housing.contracts.edit-custom-order` × 3 人）。土地元が分譲地の区画のものと仕入れ案件のもの（両方の形を 1 画面ずつ作る。注文住宅は契約前のもの＝編集画面で土地を選べる形も見る）:
  - 住宅事業だけの管理者: `assertEveryTargetOpensFor` が通り、`realestate.projects.show`・`realestate.procurements.show` の GET が 0 個、分譲地名・仕入れ案件の表示の文字は出る
  - 住宅事業＋不動産の管理者（Review Focus 2）: そのリンクが出る
  - 部署の行の無い経営層（Review Focus 1）: そのリンクが出る
- `test_contract_edit_has_no_land_urls_for_outsiders`（Review Focus 5）: `housing.contracts.edit-custom-order` を住宅事業だけの管理者で描くと、画面の JS の `procurementUrls: []`・`projectLotUrls: []`。住宅事業＋不動産の管理者では仕入れ案件の URL が入る

- [ ] **Step 2: 赤** — Expected: 住宅事業だけの管理者のデータが `department.access:realestate` で FAIL・対応表のテストは URL が入っていて FAIL

- [ ] **Step 3: 直す**（リンクを `<x-department-link department="realestate" :href="route(…)">`。対応表は `@php($procurementUrls = []) @php($projectLotUrls = [])` のあと、組む `@php … @endphp` を `@if(auth()->user()->canAccessDepartment('realestate'))` で包む＝設計メモ 6.3 の 5）

- [ ] **Step 4: 通る** — Run: `… vendor/bin/phpunit tests/Feature/Housing` Expected: PASS

- [ ] **Step 5: コミット** — `fix: 住宅事業の画面で、不動産に入れない人には土地元を文字だけで出す`

### Task 7: 不動産 → 住宅事業のリンクと成約の小窓（#10）

**Files:**
- Modify: `app/Support/DeletionBlockers.php:277-325`（`assemble()` の項目に `'department'`）
- Modify: `resources/views/realestate/_partials/_deletion_blockers.blade.php:18`・`resources/views/realestate/procurements/_lot_section.blade.php:98`
- Modify: `resources/views/realestate/contracts/show.blade.php:323` 付近（成約の小窓を開くボタンと同じ `isManagerOrAbove()` で包む）
- Test: `tests/Feature/RealEstate/Screens/VisibleTargetsTest.php`

**Interfaces:**
- Produces: `DeletionBlockers::assemble()` の項目は `array{name: string, url: string, department: string}`（契約 `realestate`・建売物件と注文住宅 `housing`）。`summarize()`・`countsLabel()`・`ProcurementLotClaims`・`ProcurementLotLinks` は変えない

- [ ] **Step 1: 落ちるテストを書く**

- `test_blocker_items_carry_their_department`: `DeletionBlockers::assemble()` に契約・建売・注文住宅を 1 件ずつ渡し、`department` が `realestate`・`housing`・`housing`
- `test_lot_owners_link_to_housing_only_for_housing_members`（`#[DataProvider]` 3 人）: 区画のある土地の仕入れ案件の区画に建売と契約以降の注文住宅を紐付け、`realestate.procurements.show` を描く。不動産だけの管理者は `assertEveryTargetOpensFor` が通り、`housing.properties.show`・`housing.custom-orders.show` が 0 個で名前の文字は出る。不動産＋住宅事業の管理者・部署の行の無い経営層には出る
- `test_project_blockers_link_to_housing_only_for_housing_members`: 分譲地の区画に建売を紐付け、`realestate.projects.show` の削除できない理由の欄で同じことを見る
- `test_contract_close_modal_is_not_rendered_for_staff`: 仲介の募集中の契約で `realestate.contracts.show`。不動産の一般担当には `realestate.contracts.close` の PATCH が出ず、管理者には出る

- [ ] **Step 2: 赤** — Expected: `department` のキーが無い・`department.access:housing`・`role:executive,manager` で FAIL

- [ ] **Step 3: 直す**（ビューは `<x-department-link :department="$item['department']" :href="$item['url']">`）

- [ ] **Step 4: 通る** — Run: `… vendor/bin/phpunit tests/Feature/RealEstate tests/Unit` と `--filter 'DeletionBlockers|LotClaims|LotLinks'` Expected: PASS

- [ ] **Step 5: コミット** — `DeletionBlockers` とビューで 1 つ、成約の小窓で 1 つ:
  - `fix: 不動産の画面で、住宅事業に入れない人には紐づく建売・注文住宅を文字だけで出す`
  - `fix: 不動産の契約の詳細で、成約の小窓を開ける人にだけ描く`

### Task 8: テナントダッシュボードのカードと顧客の削除の小窓（#11）

**Files:**
- Modify: `resources/views/dashboard/_tenant_buildings.blade.php:4`（`@if(auth()->user()->canAccessDepartment('tenant'))` で `<a>`、`@else` で `<div class="building-card building-card-static">`）・`resources/views/dashboard/tenant.blade.php:196-208`（`.building-card-static` のホバーとカーソル）
- Modify: `resources/views/tenant/customers/show.blade.php:228` 付近（削除の小窓を、開くボタンと同じ `isExecutive() && ! $customer->hasContracts()` で包む）
- Test: `tests/Feature/Tenant/Screens/VisibleTargetsTest.php`（ダッシュボードの準備は `tests/Feature/DashboardControllerTest.php` に合わせる）

- [ ] **Step 1: 落ちるテストを書く**

- `test_building_cards_link_only_for_tenant_members`（`#[DataProvider]` 3 人）: テナントの物件を 1 件作り `dashboard.tenant` を描く。住宅事業だけの一般担当は `assertEveryTargetOpensFor` が通り、`tenant.properties.show` が 0 個でビル名の文字は出る。テナントの一般担当・部署の行の無い経営層には出る
- `test_customer_delete_modal_is_only_for_executives`: 契約の無い顧客で `tenant.customers.show`。テナントの管理者には `tenant.customers.destroy` の DELETE が出ず、経営層には出る

- [ ] **Step 2: 赤** — Expected: `department.access:tenant`・`role:executive` で FAIL

- [ ] **Step 3: 直す**

- [ ] **Step 4: 通る** — Run: 新しいファイルと `tests/Feature/DashboardControllerTest.php`・`tests/Feature/Tenant` Expected: PASS

- [ ] **Step 5: コミット** — ダッシュボードと小窓で 1 つずつ:
  - `fix: テナントダッシュボードで、テナントに入れない人にはビルのカードを押せない形で出す`
  - `fix: テナントの顧客の詳細で、削除の小窓を消せる人にだけ描く`

### Task 9: 走査の読み手と見本

**Files:**
- Create: `tests/Concerns/ScansVisibleTargets.php`（読み手。静的メソッドの trait）
- Create: `tests/Feature/VisibleTargetGateScanTest.php`（この Task では見本だけ）

**Interfaces:**
- Consumes: `tests/Concerns/BindsOldInputToPages.php` の `blankBladeComments()`・`bladeIncludes()`（使い回す）
- Produces（Task 10 が使う。名前と形は変えてよいが、Task 10 の手順と合わせる）:
  - `gateOf(\Illuminate\Routing\Route $route): array{roles: list<string>, departments: ?list<string>, approvalAdmin: bool, approvalLaunched: bool}` — `gatherMiddleware()` で読む。`roles` は `role:` の積（無ければ基幹の 3 役割）。`departments` は `department.access:…` のコード、引数の無い門はルートの部署（`defaults` の `department` か URL の先頭）、決まらなければ / 門が無ければ `null`
  - `narrowness(array $pageGate, array $targetGate): list<string>` — `role`（画面を開ける役割のどれかが送り先で断られる）・`department`（経営層でない役割が両方で通り、画面を開ける部署のどれかが送り先の部署に入らない。画面に部署の門が無ければ全部署）・`approval`（送り先に決裁の門があり画面に無い）
  - `markerVariables(string $source): array<string, list<string>>` — 計画で決めたこと 6 の、同じビューの `@php` の印の変数 → 種類
  - `targetsIn(string $source, ?string $department): array{targets: list<array{route: ?string, url: ?string, expression: ?string, line: int, markers: list<string>, departmentLink: ?list<string>}>, unreadable: list<array{line: int, text: string}>}` — 設計メモ 6.1 の 3 の形（`route('名前'`・`route("{$department}.…"`〈`$department` で置き換える〉・`url('/パス'`）と変数の送り先（`href="{{ $x }}"`・`action="{{ $x }}"`・`:href="$x"`・`:action="$x"`）。`<script>` の中と JS の属性（`x-data`・`x-init`・`x-on:*`・`@…`・`on…`・`:` で始まる属性のうち `:href`・`:action` 以外）は数えない。`@php` の中は数える。`markers` は囲む `@if`/`@elseif`/`@else`/`@unless` の条件の印の種類の和、`departmentLink` は `<x-department-link>` の `href` のときの `department` の部署の集合。名前を変数で組む `route($x)` などは `unreadable`

- [ ] **Step 1: 見本を書く**（`VisibleTargetGateScanTest` に `test_samples_…` として。実データが通らない分かれ目を全部通す＝Bug #61 ③）

- `test_samples_read_gates`: 実在のルートで `housing.properties.create` → roles `[executive, manager]`・departments `['housing']`。`api.customers.rank.update`（引数の無い部署の門・部署は本文で受け取る）→ departments `null`。`approvals.admin.users.index` → approvalAdmin true
- `test_samples_judge_narrowness`: 役割だけ・部署だけ・両方・決裁・狭くない（画面と同じ門）の 5 通り。経営層だけが通る画面から部署の門の送り先は `department` にならない
- `test_samples_read_targets`: 次の Blade の文字列で、拾う／拾わない・印・行を確かめる
  - `@if(auth()->user()->isManagerOrAbove()) <a href="{{ route('a.b') }}"> @endif` → markers `['role']`
  - `@unless(...)`・`@else` の枝・入れ子の `@if` の和
  - `@php $hasX = $isExecutive || $user->belongsToDepartment('x'); @endphp @if($hasX)` → `['department']`（`$isExecutive` は `@php` で `isExecutive(` から代入）。2 段たどる変数も
  - `{{-- route('c.d') --}}` は拾わない
  - `<script>fetch("{{ route('e.f') }}")</script>` と `x-data="f('{{ route('g.h') }}')"`・`@click="go('{{ route('i.j') }}')"` は拾わない
  - `@php $u = route('k.l'); @endphp` は拾い、Blade の `@if` で包めば印が付き、`@php` の中の PHP の `if` は印にしない
  - `route("{$department}.m.n")` は `realestate.m.n` に置き換わる
  - `<x-department-link department="housing,realestate" :href="route('o.p')">` → departmentLink `['housing', 'realestate']`
  - `href="{{ $item['url'] }}"` → expression `$item['url']`
  - `route($name)` → unreadable
- `test_samples_require_markers`（Task 10 の判定の関数に見本を通す）: 役割で狭いのに部署の印だけ → 落ちる・部署で狭いのに `<x-department-link>` の部署が違う → 落ちる・印のある狭い送り先 → 通る

- [ ] **Step 2: 赤** — Expected: FAIL（trait が無い）

- [ ] **Step 3: 読み手を書く**

- [ ] **Step 4: 通る** — Run: `… vendor/bin/phpunit tests/Feature/VisibleTargetGateScanTest.php` Expected: PASS

- [ ] **Step 5: コミット** — `test: ビューの送り先と出し分けの印を読む走査の部品を足す`

### Task 10: 走査の本体（全件分類）

**Files:**
- Modify: `tests/Feature/VisibleTargetGateScanTest.php`

**Interfaces:**
- Consumes: Task 9 の読み手

- [ ] **Step 1: 本体のテストを書く**

`test_every_narrow_target_is_behind_a_marker`:
1. **画面**: 名前のある GET のルートのうち、アクションがコントローラのメソッドのもの。メソッドの本体（Reflection の行の範囲・コメントを落とす）の `view('…')`・`view("{$department}…")`（ルートの URL の先頭の部署で置き換える）から、いちばん上のビューを取る。`view(` を持たないメソッド（転送・JSON・ファイル）は画面でない。読めない書き方（変数のビュー名など）と、`view(` を持つクロージャのルートは `unreadable` に積む。`approvals/` のビューは外す
2. **画面の木**: `bladeIncludes()` でたどる（`@extends('layouts.app')` の木は別に、基幹の利用者全員の画面として 1 つ。`layouts/partials/sidebar_approval` は外す＝設計メモ 6.3 の 2）
3. 木の中のビューごとに `targetsIn()`、送り先ごとに `narrowness(画面の門, 送り先の門)`。狭い種類それぞれに印が要る（`department` は `markers` に部署の印があるか、`departmentLink` が送り先の部署の集合と一致）。足りなければ「{ビュー}:{行} {ルート名} は {狭い種類} で狭いのに出し分けの印が無い（画面 {ルート名}）」
4. 変数の送り先（`expression`）は分類表 `VARIABLE_TARGETS`（ビュー => [式 => 理由]）に無ければ落とす
5. どの画面の木にも入らないビューは分類表 `NOT_A_PAGE`（ビュー => 理由。メール・PDF・エラー画面など）に無ければ落とす
6. 分類表 `NARROW_ALLOWED`（ビュー => [ルート名 => 理由]）は空で始める（設計メモ 6.3 の 1。目標 0 件）
7. 分類表の古い行（当たらない行）は落とす
8. 下限 `MIN`: 画面・送り先・狭い送り先・印・変数の送り先。値は Step 2 の実測の少し下
9. テストの説明（docblock）に死角を書く（設計メモ 6.4 の 4 つ＝`<script>` の中で組む Ajax・条件の中身・コントローラの `$can…`・PHP で組むリンク）と、測定の道具の場所（`/Users/masanori/site/manage/.claude/route-coverage-tools/button-probe/`。死角はときどきこの道具で測り直して補う＝設計メモ 8 章）

- [ ] **Step 2: 流して、分類表と下限を実測で埋める**

Run: `… vendor/bin/phpunit tests/Feature/VisibleTargetGateScanTest.php --filter test_every`
Expected: 1 回目は `VARIABLE_TARGETS`（約 21 種。測定の道具の結果 `/Users/masanori/site/manage/.claude/route-coverage-tools/button-probe/hits-2026-11-27.txt` と突き合わせる）・`NOT_A_PAGE`・`unreadable` の行で落ちる。1 行ずつ読み、理由をつけて表に載せる。⚠ **狭い送り先の印が無いと出たら、直さずに止まって報告する**（計画で決めたこと 8）。`unreadable` が 10 件を超えたら読み手を直す（表に逃がさない）

- [ ] **Step 3: 直す前のビューで赤を確かめる**（先に Step 2 までをコミットしてから。Bug #44）

Run: `git checkout 8241b42a -- <Task 3〜8 で変えたビューの全部>`（配列で渡す。zsh は引用なしの変数を単語分割しない）→ 走査を流す → `git checkout HEAD -- <同じもの>` → `git status --porcelain` が空
Expected: 直した場所（表の #1〜#12 と空の画面のボタン・2 つの小窓）を、ビューと行で全部名指しして FAIL。名指しの一覧を台帳に書く。名指しされない場所があれば、その分かれ目の見本を Task 9 に足す

- [ ] **Step 4: 全件を流す**（バックグラウンド）— Expected: `OK`・警告 0

- [ ] **Step 5: コミット** — `test: 使えない人に送り先を出していないかを全ビューで走査する`

### Task 11: 変異テスト

**Files:**
- Create: `/Users/masanori/site/manage/.claude/worktrees/button-audit/.claude/route-coverage-tools/mutate/specs_visible_targets.py`（表。worktree の写しに置き、Task 14 のあとで main repo の同じ場所へ写す）
- 実行役: `/Users/masanori/site/manage/.claude/route-coverage-tools/mutate/` の既存の実行役（`mutate_bsb.py` など）を写して使う

- [ ] **Step 1: 流す前に、変異ごとに落ちるテストの組と理由を表に書く**。少なくとも:
  - 直した場所を 1 つずつ元に戻す（#1〜#12・空の画面・2 つの小窓）→ その画面の回帰テストと走査
  - `canAccessDepartment()` の経営層の通過を外す → 部署の行の無い経営層のデータ
  - 部品が常に `<a>` / 常に `<span>` を出す → 外の人のデータ / 直しすぎのデータ
  - 部品の `<span>` が `class` を受け取る → `test_link_renders_plain_text_for_outsiders`
  - `DeletionBlockers` の建売の `department` を `realestate` に → 不動産だけの管理者のデータ
  - 走査: `@php` の中を数えない・JS の属性を数える・`<x-department-link>` の部署の一致を見ない・印の変数をたどらない・下限を外す → 見本と本体
  - カナリア（サイドバーの「経営試算表」の文字を変える）→ サイドバーのテストだけ

- [ ] **Step 2: 1 通りずつ流す**（Bug #44: 先にコミット・前後で `git status --porcelain` が空・`git diff --stat` で着弾を確かめる・落ちたテストの組と理由の 1 行目まで突き合わせる）

Expected: 表どおり。違えば、期待の書き方の誤りか穴かを見分け、穴ならテストを足して当て直す

- [ ] **Step 3: 結果を台帳と計画の末尾の「実測記録」に書いてコミット** — `docs: 押せないボタンの直しの変異テストの結果を記録する`

### Task 12: 実ブラウザで確かめる

- [ ] **Step 1: 使い捨ての環境を立てる**（手順は `/Users/masanori/site/manage/.claude/route-coverage-tools/browser/README.md`。作業場所で `npm run build`・Playwright・画面が見えている状態）

- [ ] **Step 2: 見る**（1440px と 375px・コンソールのエラー 0・`main` の横スクロール 0）
  - 住宅事業の一般担当: 建売・注文住宅の一覧に「新規登録」が無い・契約一覧に「新規契約登録」が無い・物件選択に「この物件で契約登録」が無い
  - 住宅事業だけの管理者: 建売・注文住宅の詳細と注文住宅の契約の編集で、土地元の名前が文字で出て押せない（青い下線が無い）・契約の編集の「→ 仕入れ案件を開く」が出ない
  - 不動産だけの管理者: 仕入れ案件の詳細の区画の表で、建売・注文住宅の名前が文字で出る
  - 住宅事業だけの一般担当: テナントダッシュボードのカードにホバーの影が出ず押せない
  - ZEAL の一般担当: サイドバーに「経営試算表」が無い・会員の詳細に「編集」「プラン変更」「退会処理」が無い
  - 経営層: サイドバーに「マスター設定」が無い・ほかのリンクは今どおり出る

- [ ] **Step 3: 結果を計画の「実測記録」に書いてコミット**

### Task 13: 記録

**Files:**
- Modify: `docs/RULES.md`（Bug の行。番号は記録の直前に最新の 13.x で数える。今は #151 が最後）・`CLAUDE.md`（Conventions の Display か Top traps に 1 行。件数の「全 151 件」も直す）・`docs/BACKLOG.md`（節と完了状況の 1 行）

- [ ] **Step 1: RULES に行を足す**（症状＝12 件と空の画面のボタン・原因＝送り先の門を見ずにボタンを出していた／部署をまたぐリンク・直し方＝役割の判定・`canAccessDepartment()`・`<x-department-link>`・走査 `VisibleTargetGateScanTest`・回帰の部品 `ChecksVisibleTargets`・死角）

- [ ] **Step 2: CLAUDE.md に 1 行**: 「ボタン・リンクは送り先のルートの門と同じ判定で出し分ける（役割は `isManagerOrAbove()` など・部署をまたぐリンクは `<x-department-link>`）。走査 `VisibleTargetGateScanTest` が全ビューで止める」

- [ ] **Step 3: BACKLOG に節**（直す前・直したこと・決めたこと・検証・範囲外・本番反映の手順）

- [ ] **Step 4: コミット** — `docs: 押せないボタン・リンクを出さない直しを記録する`

### Task 14: 本番反映（段ごとに利用者の承認を取る）

DB・ルート・依存・新しい PHP クラスの変更は無い（`User` にメソッドを足し、部品はビューだけ）。本番反映は `./deploy.sh` だけ（`composer dump-autoload` は要らない）。

- [ ] **Step 1: 反映の前**: `git merge-base --is-ancestor 13.x button-audit` と `ListAgents` で、13.x が進んでいないこと・13.x を動かすほかの会話が無いことを確かめる。進んでいれば枝へ取り込んで全件を流し直す
- [ ] **Step 2: 本番の読み取り**（承認のうえ）: 変わるファイルの md5 が今の 13.x と一致・`laravel.log` が「Nov 18 01:45（3333 行）のまま」
- [ ] **Step 3: 早送りと `./deploy.sh`**（承認のうえ・main repo の cwd）
- [ ] **Step 4: 反映の後の読み取り**: 送ったファイルの md5・コンパイル済みビューの lint・`laravel.log`
- [ ] **Step 5: ログインした画面**（利用者の Chrome・見るだけ）: サイドバーに「マスター設定」が無い・経営層の画面のリンクが今どおり出る
- [ ] **Step 6: 記録**（BACKLOG の「本番反映」の表）。push は「push して」と言われたときだけ

## 実測記録

（実行しながら書き足す）

### 実測記録 — Task 11 変異テスト（2026-11-30）

- 土台: `b97749c2`（Task 10 の直しまで）。表 `specs_visible_targets.py`（43 通り）・実行役 `mutate_vt.py`（`mutate_bsb.py` を写し、編集に count・nth・regex、期待の理由に「全部を含む」のリストを足した）。どちらも worktree の `.claude/route-coverage-tools/mutate/`（git の外。Task 14 のあとで main repo の同じ場所へ写す）。結果は同じ場所の `results-visible-targets.json` / `.txt`、当て直しは `results-visible-targets-R2-R4.json` / `.txt`
- 流したテスト（1 通りごと・`--log-junit`）: `tests/Feature/Housing/Screens`・`RealEstate/Screens`・`Tenant/Screens`・`Zeal`・`SidebarVisibleTargetsTest`・`DepartmentLinkTest`・`ChecksVisibleTargetsTest`・`VisibleTargetGateScanTest`・`Security/DepartmentAccessMiddlewareTest`・`Tenant/AreaBuildingGeocodeTest`・`Tenant/AreaBuildingMapTabTest`・`RealEstate/DeletionGuardTest`・`RealEstate/ProcurementLotPartsTest`・`DashboardControllerTest`（変異の無い状態で OK (1140 tests, 26862 assertions)・1 通り約 2 分）
- 作法（Bug #44）: 流す前に表へ期待（落ちるテストのデータセットの名前まで・理由の文）を書いた → 1 通りずつ、作業ツリーが空 → 置き換え（当たる数を確かめる）→ `git diff --stat` が非空 → 流す → `git checkout --` → 作業ツリーが空。落ちたテストの組と理由の文を突き合わせた
- 結果: **43 通り。1 回目は 41 MATCH・2 DIFF（どちらも期待の書き方の誤り）→ 表を直して当て直し、2 通りとも MATCH。穴は 0（テストは足していない）**。等価は 1（R5）
- 期待の書き方の誤り:
  - **R2**（JS の属性の中の route() も数える）: 本体（`test_every_narrow_target_is_behind_a_marker`）も落ちる見込みにしたが緑。使い捨ての探り（変異の前後で全ビューの送り先を書き出して比べた）で、増える送り先は 8 つ（`tenant/properties/show` の行の onclick 5・`tenant/units/show` 1・`transactions/index` 1・`housing/properties/index` の x-data 1）と読めない書き方 1 つ（`transactions/summary` の `url('/transactions?ym=' . …)`）。テナントの詳細のルートは部署の中で役割が狭くなく、`housing.contracts.create` は `$canEditStatus` の中、`transactions/*` はどの画面の木にも入らない＝狭いのに印の無い送り先は増えない。分かれ目は見本（コメント・`<script>`・JS の属性…）が守る
  - **R4**（印の変数をたどらない）: `test_samples_read_includes` も落ちた（読み込みの見本の 17 行目が `@php` の印の変数）。書き漏らし
- 分かったこと（直していない・記録だけ）:
  - **JS の属性の送り先は走査の外**（`ScansVisibleTargets` の説明に「数えない」と書いてある形）。今の実物には JS で開く送り先が 8 つあり（行のクリック 7・x-data 1）、どれも狭くないか印の中。行のクリックで狭いルートを開く形を足しても、走査は止めない（画面ごとの回帰テストだけが止める）
  - V9f（`$canOpenRealEstate` をいつも true）: 走査は `$can…` の名前を信じるので緑。画面の回帰テスト（住宅事業だけの管理者の 2 データ）だけが止める
  - V5b（プラン変更・退会のボタンの役割の条件）: ボタンは小窓を開くだけで送り先を持たないので、走査には見えない。画面の回帰テストだけが止める（送り先の小窓は V5c で走査も止める）
  - R5（下限の確かめを外す）は今の数では等価。R5b（走査が空振り）は下限が止め、R5c（空振り＋下限なし）でも古い分類の確かめ（`VARIABLE_TARGETS` の行が当たらない）が止める
  - V12（マスター設定を戻す）は 26 本が落ちる（サイドバーのテストのほかの 25 本＝経営層で開く画面のテストと走査が、どれも `/admin/settings` に当たるルートが無いとして止める）

| ID | 変異 | 期待（落ちるテスト） | 1 回目 | 当て直し |
|---|---|---|---|---|
| C0 | カナリア: サイドバーの 1 つ目の「経営試算表」の文字を「マスター設定」に変える | 1 本: SidebarVisibleTargetsTest::test_there_is_no_master_settings_link | MATCH（1/1） |  |
| V1 | #1 建売の一覧の「新規登録」の @if を外す | 2 本: VisibleTargetsTest::test_list_create_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V2 | #2 注文住宅の一覧の「新規登録」の @if を外す | 2 本: VisibleTargetsTest::test_list_create_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V3 | #3 契約管理の「新規契約登録」のドロップダウンの @if を外す | 2 本: VisibleTargetsTest::test_list_create_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V4a | #4 空の物件選択の「建売物件を新規登録」の @if を外す | 2 本: VisibleTargetsTest::test_empty_building_picker_hides_the_create_button_from_staff・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V4b | #4 物件選択の「この物件で契約登録」の @if を外す | 2 本: VisibleTargetsTest::test_building_picker_hides_the_contract_button_from_staff・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V5a | #5 ZEAL の会員の詳細の「編集」の @if を外す | 2 本: VisibleTargetsTest::test_member_show_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V5b | #5 ZEAL の会員の詳細の「プラン変更」「退会処理」のボタンの役割の条件を外す | 1 本: VisibleTargetsTest::test_member_show_buttons_follow_the_role | MATCH（1/1） |  |
| V5c | #5 ZEAL の会員の詳細の小窓（プラン変更・退会）の @if を外す | 2 本: VisibleTargetsTest::test_member_show_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V6a | #6 サイドバー（展開）の経営試算表の @if を外す | 3 本: SidebarVisibleTargetsTest::test_simulation_link_follows_the_role・VisibleTargetsTest::test_member_show_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V6b | #6 サイドバー（引き出し）の経営試算表の @if を外す | 3 本: SidebarVisibleTargetsTest::test_simulation_link_follows_the_role・VisibleTargetsTest::test_member_show_buttons_follow_the_role・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V7 | #7 試算表の一覧の「項目マスター」のリンクの @if を外す | 2 本: VisibleTargetsTest::test_simulation_index_links_the_item_master_only_for_executives・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V8 | #8 アンケートの編集の削除のフォームの @if を外す | 3 本: VisibleTargetsTest::test_survey_edit_shows_delete_only_to_executives ×2・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V9a | #9 建売の詳細の土地元を素の <a> に戻す | 3 本: VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×2・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V9b | #9 建売の登録・編集のフォームの土地元を素の <a> に戻す | 3 本: VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×2・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V9c | #9 注文住宅の詳細の土地元を素の <a> に戻す | 3 本: VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×2・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V9d | #9 注文住宅の登録・編集のフォームの土地元を素の <a> に戻す | 3 本: VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×2・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V9e | #9 契約一覧から開く注文住宅の契約の詳細の土地元を素の <a> に戻す | 3 本: VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×2・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V9f | #9 注文住宅の契約の編集の $canOpenRealEstate をいつも true に（走査は $can… の名前を信じる＝死角） | 2 本: VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×2 | MATCH（2/2） |  |
| V9g | #9 注文住宅の契約の編集の URL の表を組む @if を外す | 2 本: VisibleTargetsTest::test_contract_edit_has_no_land_urls_for_outsiders・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V10a | #10 区画の表の「紐づいているもの」を素の <a> に戻す | 2 本: VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V10b | #10 削除できない理由の一覧を素の <a> に戻す | 3 本: VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members・VisibleTargetsTest::test_project_blockers_link_to_housing_only_for_housing_members・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（3/3） |  |
| V10c | #10 DeletionBlockers の建売の部署を realestate に | 3 本: VisibleTargetsTest::test_blocker_items_carry_their_department・VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members・VisibleTargetsTest::test_project_blockers_link_to_housing_only_for_housing_members | MATCH（3/3） |  |
| V11 | #11 テナントダッシュボードのビルのカードの @if を外す | 2 本: VisibleTargetsTest::test_building_cards_link_only_for_tenant_members・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| V12 | #12 サイドバー（展開）にマスター設定を戻す | 26 本: VisibleTargetsTest::test_list_create_buttons_follow_the_role ×3・VisibleTargetsTest::test_survey_edit_shows_delete_only_to_executives ×2・VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×14・VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members・VisibleTargetsTest::test_building_cards_link_only_for_tenant_members・VisibleTargetsTest::test_customer_delete_modal_is_only_for_executives・VisibleTargetsTest::test_member_show_buttons_follow_the_role・VisibleTargetsTest::test_simulation_index_links_the_item_master_only_for_executives・SidebarVisibleTargetsTest::test_there_is_no_master_settings_link・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（26/26） |  |
| M1 | 不動産の契約の詳細の成約の小窓から役割の条件を外す | 2 本: VisibleTargetsTest::test_contract_close_modal_is_not_rendered_for_staff・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| M2 | テナントの顧客の詳細の削除の小窓から役割の条件を外す | 2 本: VisibleTargetsTest::test_customer_delete_modal_is_only_for_executives・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| M2b | テナントの顧客の詳細の削除の小窓から契約の条件を外す | 1 本: CustomerScreensTest::test_a_customer_with_a_contract_is_not_deleted | MATCH（1/1） |  |
| U1 | canAccessDepartment() から経営層を通す分岐を外す | 18 本: DepartmentLinkTest::test_executive_can_access_every_department_without_rows・VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×12・VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members・VisibleTargetsTest::test_building_cards_link_only_for_tenant_members・DeletionGuardTest::test_project_show_lists_blockers_and_disables_delete・ProcurementLotScreensTest::test_the_table_shows_what_is_linked・ProcurementLotLinkScreensTest::test_adding_a_lot_links_the_only_contract_without_a_lot | MATCH（18/18） |  |
| C1 | 部品をいつも <a> に（@if(true)） | 13 本: DepartmentLinkTest::test_link_renders_plain_text_for_outsiders・VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×10・VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members・VisibleTargetsTest::test_project_blockers_link_to_housing_only_for_housing_members | MATCH（13/13） |  |
| C2 | 部品をいつも <span> に（@if(false)） | 28 本: DepartmentLinkTest::test_link_renders_an_anchor_for_members・DepartmentLinkTest::test_link_accepts_a_comma_list・VisibleTargetsTest::test_land_links_open_only_for_realestate_members ×20・VisibleTargetsTest::test_lot_owners_link_to_housing_only_for_housing_members ×2・VisibleTargetsTest::test_project_blockers_link_to_housing_only_for_housing_members・DeletionGuardTest::test_project_show_lists_blockers_and_disables_delete・ProcurementLotScreensTest::test_the_table_shows_what_is_linked・ProcurementLotLinkScreensTest::test_adding_a_lot_links_the_only_contract_without_a_lot | MATCH（28/28） |  |
| C3 | 部品の <span> に属性（class など）を渡す | 1 本: DepartmentLinkTest::test_link_renders_plain_text_for_outsiders | MATCH（1/1） |  |
| S1 | S1 経営層だけの印で部署の狭さを満たす決まりを外す | 2 本: VisibleTargetGateScanTest::test_samples_require_markers・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| S2 | S2 印の語から ApprovalMenu::unreadNotices を外す | 2 本: VisibleTargetGateScanTest::test_samples_read_targets・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（2/2） |  |
| S3 | S3 周辺ビル調査の一覧の座標の一括取得から $canEdit を外す（2 か所） | 1 本: VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（1/1） |  |
| S4 | S4 注文住宅の契約の編集の URL の表を @php の中の PHP の if に戻す（Task 6 の形） | 1 本: VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（1/1） |  |
| R1 | 走査: @php の中を PHP として数えない | 1 本: VisibleTargetGateScanTest::test_samples_read_targets | MATCH（1/1） |  |
| R2 | 走査: JS の属性の中の route() も送り先に数える | 1 本: VisibleTargetGateScanTest::test_samples_read_targets | DIFF（1/2） | MATCH（1/1） |
| R3 | 走査: <x-department-link> の部署と送り先の部署の突き合わせを外す | 1 本: VisibleTargetGateScanTest::test_samples_require_markers | MATCH（1/1） |  |
| R4 | 走査: 印の変数をたどらない | 5 本: VisibleTargetGateScanTest::test_samples_read_targets ×2・VisibleTargetGateScanTest::test_samples_read_marker_variables・VisibleTargetGateScanTest::test_samples_read_includes・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | DIFF（5/4） | MATCH（5/5） |
| R5 | 走査: 下限（MIN）の確かめを外す（今の走査は下限を超えるので等価の見込み） | 0 本: （落ちない＝等価） | MATCH（0/0） |  |
| R5b | 走査: targetsIn が送り先を 1 つも返さない（空振り） | 14 本: VisibleTargetGateScanTest::test_samples_read_targets ×13・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（14/14） |  |
| R5c | 走査: 空振り＋下限の確かめを外す（古い分類の確かめが代わりに止めるか） | 14 本: VisibleTargetGateScanTest::test_samples_read_targets ×13・VisibleTargetGateScanTest::test_every_narrow_target_is_behind_a_marker | MATCH（14/14） |  |

### 実測記録 — Task 12 実ブラウザ（2026-11-30）

- 環境: 使い捨ての SQLite（`route-coverage-tools/browser/demo.sqlite`・`gym.sqlite` の写しを scratchpad に置いた。作業場所に `.env` が無いことを起動のたびに確かめた）＋ `artisan serve`（127.0.0.1:8031・PHP 8.3）＋ Playwright の Chromium（画面が見えている状態＝`document.visibilityState` が visible・headed）。ログインは `/_dev/login-as/{id}`（`routes/web.php` に一時に足し、確認のあとで `git checkout -- routes/web.php` で戻した）
- 写しに足したもの: `artisan migrate --force`（決裁の migration 3 本）／ README の 2026-11-26 の節の不動産の表と列（`re_procurement_lots`・`re_contracts.procurement_lot_id`・`re_projects.source_procurement_code`・`hs_properties.re_procurement_lot_id`・`hs_custom_orders.re_procurement_lot_id`）／ `CreatesStructureTypeSchema`・`CreatesZealSimulationSchema`（＋項目の種。経営層のサイドバーの行き先を開いたら構造マスター・経営試算表・その項目マスターが `no such table` で 500 だったため。環境の欠けで、直しとは関係ない）
- 利用者（写しに作った）: 住宅事業の一般担当（2）・住宅事業だけの管理者（3）・不動産だけの管理者（4）・ZEAL の一般担当（5）・ZEAL の管理者（6）・テナントの一般担当（7）・住宅事業＋不動産の管理者（8）・部署の紐付けが 0 件の経営層（9）。経営層（1）は元からの全部署の人
- データ: 土地の仕入れ案件 RE-PRC-902「勝山の土地」（区画 1〜3）／建売 HS-901（土地元＝分譲地「平井分譲地」1号地・未契約）・HS-902（土地元＝勝山の土地 1号地・未契約）／注文住宅 CO-901（分譲地 3号地・契約）・CO-902（勝山の土地 2号地・契約）・CO-903（勝山の土地 3号地・相談＝土地を選べる）
- CSS: 作業場所で `vite build`（名前は本番と同じ `app-o1yvrcrl.css`＝新しい Tailwind のクラスは無い。`building-card-static` はビューの `<style>`）。確認のあとで `public/build` を消した
- 測り方: 1 画面ごとに login-as で開き直し、`main` の `scrollWidth − clientWidth`・コンソールのエラー（`console` の error と `pageerror`）を数え、DOM を読んだ。押せない文字は、文字を包む要素の tag・祖先の `<a>` の有無・計算された `text-decoration-line`・色・カーソル、`scrollIntoView` のあとの `document.elementFromPoint()` が `<a>` の中か、を見た。幅は 1440px と 375px（高さ 900px）
- **結果: 6 つの確認すべてが期待どおり。どの画面も `main` の横スクロール 0・コンソールのエラー 0（下の 1 件の注記を除く）。逆の側（使える人）にはボタン・リンクが今どおり出る＝直しすぎは無い。欠陥は見つからなかった**

| 確認 | 見る人 | 幅 | 結果 | 逆の側（使える人） |
|---|---|---|---|---|
| 建売の一覧の「新規登録」 | 住宅事業の一般担当 | 1440・375 | 文字 0・`/housing/properties/create` へのリンク 0 | 住宅事業だけの管理者: 1（見える） |
| 注文住宅の一覧の「新規登録」 | 同上 | 1440・375 | 文字 0・`/housing/custom-orders/create` 0 | 管理者: 1 |
| 契約一覧の「新規契約登録」 | 同上 | 1440・375 | ボタン 0・`/housing/contracts/create/…` 0 | 管理者: ボタン 1 |
| 物件選択の「この物件で契約登録」 | 同上 | 1440・375 | 未契約の 2 行とも、アクションの欄は `<span class="text-gray-400">—</span>`・`…/contract/create` へのリンク 0 | 管理者: 2 行とも `<a href="…/housing/properties/{1,2}/contract/create">` |
| （足した）物件選択が空（`?keyword=該当なし`）の「建売物件を新規登録する」 | 同上 | 1440・375 | 行 0・ボタン 0 | 管理者: ボタン 1（`/housing/properties/create`） |
| 建売の詳細（1・2）・建売の編集（1・2）・注文住宅の詳細（1・2）・注文住宅の編集（1・2）・注文住宅の契約の詳細（1・2）の土地元 | 住宅事業だけの管理者 | 1440・375 | 10 画面とも `/realestate/` へのリンク 0（サイドバーも含む）。土地元の名前は `<span>`（属性なし）・祖先の `<a>` なし・`text-decoration-line: none`・色は親の地の色（黒 rgb(0,0,0) か rgb(17,24,39)。青・緑ではない）・カーソル auto・`elementFromPoint` は `<a>` の外 | 住宅事業＋不動産の管理者（1440・375）と部署 0 件の経営層（1440）: 全画面で `<a>`（詳細は青の下線 rgb(29,78,216)・編集は緑・契約の詳細は緑 rgb(5,150,105)）、行き先は `/realestate/projects/1`・`/realestate/procurements/2` |
| 注文住宅の契約の編集（1＝分譲地・契約・土地は変更不可／2＝仕入れ案件・契約・変更不可／3＝仕入れ案件・相談・土地を選べる） | 住宅事業だけの管理者 | 1440・375 | 「→ 分譲地を開く」「→ 仕入れ案件を開く」とも 0。土地は `<p>` の文字。Alpine の `procurementUrls`・`projectLotUrls` は 0 件・0 件（3 は仕入れ案件と区画を選んだ状態でも JS がリンクを出さない） | 住宅事業＋不動産の管理者・部署 0 件の経営層: 1 は「→ 分譲地を開く」、2・3 は「→ 仕入れ案件を開く」が出る・URL の表は 2 件・3 件 |
| 仕入れ案件の詳細（RE-PRC-902）の区画の表の「紐づいているもの」＋削除できない理由の一覧 | 不動産だけの管理者 | 1440・375 | HS-902・CO-902・CO-903 の名前が 2 か所（理由の一覧と区画の表）で計 6 つ、どれも `<span>`・祖先の `<a>` なし・下線なし・カーソル auto・`elementFromPoint` は `<a>` の外。`/housing/` へのリンクは画面全体で 0 | 住宅事業＋不動産の管理者: 6 つとも `<a>`（`/housing/properties/2`・`/housing/custom-orders/2`・`/3`・カーソル pointer） |
| （足した）分譲地の詳細（RE-PRJ-001）の削除できない理由の一覧 | 不動産だけの管理者 | 1440・375 | HS-901・CO-901 は `<span>`・`/housing/` へのリンク 0 | 住宅事業＋不動産の管理者: `<a>`（`/housing/properties/1`・`/housing/custom-orders/1`） |
| テナントダッシュボードのビルのカード | 住宅事業の一般担当 | 1440・375 | `<div class="building-card building-card-static">`（href なし）・`/tenant/properties/` へのリンク 0・カーソル default・ホバーの前と後の box-shadow が同じ（`0 1px 3px rgba(0,0,0,.07), 0 1px 2px rgba(0,0,0,.05)`）・`elementFromPoint` は `<a>` の外・カードを押しても `/dashboard/tenant` のまま | テナントの一般担当: `<a class="building-card" href="…/tenant/properties/1">`・カーソル pointer・ホバーで影が `0 4px 12px rgba(0,0,0,.08), 0 2px 4px rgba(0,0,0,.05)` に変わる |
| サイドバーの「経営試算表」 | ZEAL の一般担当 | 1440・375 | 3 つのサイドバー（展開・折りたたみ・引き出し）とも `/zeal/simulations` へのリンク 0・文字 0 | ZEAL の管理者・経営層: 展開と引き出しに 1 つずつ（折りたたみはもとから ZEAL のアイコンだけ） |
| 会員の詳細の「編集」「プラン変更」「退会処理」 | ZEAL の一般担当 | 1440・375 | 編集のリンク 0・プラン変更 0・退会処理 0・小窓 0・`/zeal/members/1/…` へ送るフォーム 0。「契約履歴」のタブを開いても出ない | ZEAL の管理者: 編集 1・2 つのボタン 1 つずつ（タブを開くと見える）・小窓 2・フォーム 2（change-plan・withdraw）。経営層は削除のフォームも |
| （足した）経営試算表の一覧（`?list=1`）の案内 | ZEAL の管理者 | 1440・375 | 「項目の追加・編集は、経営層が「項目マスター」から行います」・リンク 0 | 経営層: 「…「項目マスター」から行います」と `/admin/master/zeal-simulation-categories` へのリンク |
| サイドバーの「マスター設定」 | 経営層 | 1440・375 | `/admin/settings` へのリンク 0・文字 0。リンクの数は展開 51・折りたたみ 8・引き出し 51（13.x のサイドバーの `<x-sidebar-item>` 126 → 124 ＝ マスター設定の 2 つだけ減った）。経営試算表・ユーザー管理などほかの項目は今どおり出る | ―（経営層がほかのリンクの側）。行き先 52 を経営層で GET: 51 が 200・`/dashboard` は 302 → `/dashboard/executive` の 200（404・500 は 0。表を足す前は上の環境の 3 本が 500） |

- 注記: コンソールのエラーは、セッション全体で 7 件あったが、どれも表を足す前にサイドバーの行き先を `fetch` で開いたときの 500（構造マスター・経営試算表・その項目マスター＝環境の欠け）。表を足したあとの確認では 0
- 見えている文字の色: 住宅事業だけの管理者の土地元の `<span>` は呼び出し側の `class`・`style` を受け取らないので、親の地の色（計画の決めたこと 1 のとおり）。注文住宅の契約の編集の `<p>` は今までどおりの灰色の文字
- 範囲外（見ていない）: 決裁の画面・アンケートの編集（#8）・不動産の契約の詳細の成約の小窓・テナントの顧客の詳細の削除の小窓（どれも回帰テストと変異が守る）
