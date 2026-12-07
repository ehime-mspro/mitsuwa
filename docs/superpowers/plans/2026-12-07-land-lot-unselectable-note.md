# 土地の詳細に「不動産の契約の登録画面で選べない理由」を出す Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 販売中なのに不動産の契約の登録画面の選択肢に出ない区画のある土地の詳細に、理由と次にすることを 1 行で出す。

**Architecture:** 「不動産の契約で新しく選べる土地の区画」の決まりと理由の文を新しいクラス `App\Support\ContractProcurementLots` の 1 か所に置き、
`ReContractController::procurementChoices()`（契約の登録・編集の選択肢）と `ProcurementController::show()`（詳細）の両方がそれを使う。
画面は `_lot_section.blade.php` の見出しのすぐ下に黄色の `<p>` を 1 つ出すだけ。DB・ルート・サーバーの応答の形は変えない。

**Tech Stack:** Laravel 12 / PHP 8.3（本番）/ Blade / PHPUnit 11（SQLite）

**Spec:** `docs/superpowers/specs/2026-12-07-land-lot-unselectable-note-design.md`

## Global Constraints

- 出すときだけ: 仕入れ案件のステータスが「販売中」（`ProcurementStatus::Selling`）で、区画が 1 つ以上あり、契約の登録画面に出ないとき（設計書の ② か ③）。① と区画の無い案件には出さない
- ② の文（`:numbers` は空いている区画の号地を号地の順に「・」でつなぐ）: `空いている区画（:numbers）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画の表で区画を「販売中」にしてください。`
- ③ の文: `区画がどれも契約・建売・注文住宅に紐づいているため、不動産の契約の登録画面では選べません。`
- 「空いている区画」＝ 契約・建売（契約の前から）・契約以降の注文住宅のどれにも紐づいていない区画（`ProcurementLotClaims::takenLotIds()` に無い区画。見積り以前の注文住宅だけが付いた区画も空いている）
- どの役割にも出す（一般担当にも）。リンクは置かない。色は削除の枠と同じ黄色（`bg-amber-50 border-amber-200 text-amber-900`）
- 契約の登録・編集の選択肢と保存の確かめの動き、住宅事業（建売・注文住宅）の画面、区画の無い案件のカード（Bug #158）、区画を足すときにつなぐ仕組み（Bug #146）は変えない
- DB・ルートは変えない。本番のデータは触らない。`resources/views/approvals/` は触らない
- テストの流し方（作業場所の cwd）: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit <パス>`。全件は `--display-phpunit-deprecations` を付ける
- テストは `#[DataProvider]` 属性で書く（doc-comment の `@dataProvider` は PHPUnit の非推奨の警告になる）。`git stash` を使わない・`--no-verify` を使わない
- コミットは Conventional Commits（件名は日本語・72 文字以内・句点なし）で、末尾に `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- 本番の読み取り（ssh）・13.x の早送り・`./deploy.sh`・push は、どれも利用者の一言の承認を取ってから（push は「push して」と言われたときだけ）

## Review Focus

1. 見積り以前の注文住宅だけが付いた区画 — 取られていない（空いている）区画として数え、未販売なら ② に号地を出す（契約の登録画面でも選べない＝同じ）。→ Task 1 `test_an_estimation_order_does_not_take_a_lot`・Task 2 の突き合わせの形 `estimation_on_unsold`
2. 紐付けの無い「成約」の区画（#21 の形・Bug #146 の前に作った区画）— 空いている区画として ② に号地を出す（区画の表で「販売中」にすれば選べる）。→ Task 1 `test_a_sold_lot_without_a_link_counts_as_free`・Task 2 の形 `sold_without_link`
3. 契約（区画は成約）と契約の前の建売（区画は販売中）が混ざって全区画を取っている（土地は販売中のまま）— ③ の文。→ Task 1 `test_all_linked_lots_give_the_all_taken_note`・Task 2 の形 `all_linked`
4. 不成約（lost）の契約が付いた区画 — 契約の登録画面は取られた区画として出さない。詳細も同じ判定（突き合わせが一致する）。→ Task 2 の形 `lost_contract_on_only_lot`
5. 空いた未販売の区画が多い土地（10 区画）— 号地の順に全部並べ、375px でも区画の欄の枠の中で折り返す。→ Task 1 `test_free_lot_numbers_are_listed_in_lot_order`（並び）・Task 3 の実ブラウザ（幅）

---

## File Structure

| ファイル | 役割 |
|---|---|
| `app/Support/ContractProcurementLots.php`（新規） | 不動産の契約で新しく選べる土地の区画の決まり（`selectable()`）と、詳細に出す 1 行（`unselectableNote()`）。選べるステータスの定義もここ |
| `app/Http/Controllers/RealEstate/ReContractController.php` | `SELECTABLE_LOT_STATUSES` を新しいクラスの定数に向ける。`procurementChoices()` の絞り込みを `selectable()` に置き換える（動きは同じ） |
| `app/Http/Controllers/RealEstate/ProcurementController.php` | `show()` で `$lotUnselectableNote` を作ってビューへ渡す |
| `resources/views/realestate/procurements/_lot_section.blade.php` | 見出しのすぐ下に 1 行を出す |
| `tests/Feature/RealEstate/ContractProcurementLotsTest.php`（新規） | クラスの単体（DB を使う） |
| `tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php`（新規） | 詳細の画面の位置・役割・出ないとき、契約の登録画面との突き合わせ |

---

### Task 1: 判定のクラスと契約の選択肢の置き換え

**Files:**
- Create: `app/Support/ContractProcurementLots.php`
- Modify: `app/Http/Controllers/RealEstate/ReContractController.php`（`use` の並び・`SELECTABLE_LOT_STATUSES` の定義〈38〜43 行目〉・`procurementChoices()` の `$free` の無名関数〈704 行目あたり〉とその docblock）
- Test: `tests/Feature/RealEstate/ContractProcurementLotsTest.php`

**Interfaces:**
- Consumes: `ProcurementLotClaims::takenLotIds(array $procurementIds, ReContract|HsProperty|HsCustomOrder|null $except = null): array<int,int>`（既存）・`ReProcurement::lots()`（号地の順・既存）
- Produces:
  - `final class App\Support\ContractProcurementLots`
  - `public const SELECTABLE_STATUSES = [LotStatus::OnSale, LotStatus::Negotiating];`
  - `public const NOT_ON_SALE`・`public const ALL_TAKEN`（Global Constraints の文そのまま。`NOT_ON_SALE` は `:numbers` を含む）
  - `public static function selectable(Collection $lots, array $takenLotIds, ?int $heldLotId = null): Collection` — `$lots`（`ReProcurementLot` の Collection）のうち、`id === $heldLotId` の区画（ステータス・取られているかを問わない）と、`$takenLotIds` に無く `status` が `SELECTABLE_STATUSES` にある区画。並びは `$lots` のまま（`values()` で詰める）
  - `public static function unselectableNote(ReProcurement $procurement): ?string` — 詳細に出す 1 行。出さないときは null

- [ ] **Step 1: 失敗するテストを書く**（`namespace Tests\Feature\RealEstate;`・`extends Screens\RealEstateScreenTestCase`。区画は `procurementLot()`、仕入れ案件は `landProcurement()` で作る。紐付けの private の手助け `contractOn($land, $lot, string $status = 'contracted')`・`buildingOn($land, $lot)`・`orderOn($land, $lot, string $status)` をこのクラスに書く〈`ContractProcurementLotTest` の `contractOn()`・`buildingOn()` と `ProcurementLotScreensTest` の `order()` と同じ形。契約は `procurement_lot_id` 付き・建売は契約なし＝契約の前・注文住宅は `status` を引数で〉。どれもモデルを直接作る〈コントローラを通さないので、仕入れ案件のステータスは販売中のまま〉）

```php
private const NOTE_1 = '空いている区画（1号地）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画の表で区画を「販売中」にしてください。';

public function test_an_unsold_free_lot_gives_the_not_on_sale_note(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);
    $this->assertSame(self::NOTE_1, ContractProcurementLots::unselectableNote($land->fresh()));
}

public function test_free_lot_numbers_are_listed_in_lot_order(): void
{
    $land = $this->landProcurement();
    foreach ([3, 10, 1, 2, 4, 5, 6, 7, 8, 9] as $n) {   // わざと号地の順でなく作る
        $this->procurementLot($land, ['lot_number' => $n, 'status' => 'unsold']);
    }
    $this->assertSame(
        '空いている区画（1号地・2号地・3号地・4号地・5号地・6号地・7号地・8号地・9号地・10号地）がどれも販売中・商談中でないため、不動産の契約の登録画面では選べません。土地として売るときは、区画の表で区画を「販売中」にしてください。',
        ContractProcurementLots::unselectableNote($land->fresh()),
    );
}

public function test_a_sold_lot_without_a_link_counts_as_free(): void   // #21 の形
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'sold']);
    $this->assertSame(self::NOTE_1, ContractProcurementLots::unselectableNote($land->fresh()));
}

public function test_only_free_lots_are_listed_when_some_are_linked(): void
{
    $land = $this->landProcurement();
    $first = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
    $this->procurementLot($land, ['lot_number' => 2, 'status' => 'unsold']);
    $this->procurementLot($land, ['lot_number' => 3, 'status' => 'unsold']);
    $this->contractOn($land, $first);
    $this->assertSame(str_replace('1号地', '2号地・3号地', self::NOTE_1), ContractProcurementLots::unselectableNote($land->fresh()));
}

public function test_all_linked_lots_give_the_all_taken_note(): void
{
    $land = $this->landProcurement();
    $first = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'on_sale']);   // 契約の前の建売（区画は販売中のまま）
    $second = $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']);     // 契約
    $this->buildingOn($land, $first);
    $this->contractOn($land, $second);
    $this->assertSame(ContractProcurementLots::ALL_TAKEN, ContractProcurementLots::unselectableNote($land->fresh()));
    $this->assertSame('区画がどれも契約・建売・注文住宅に紐づいているため、不動産の契約の登録画面では選べません。', ContractProcurementLots::ALL_TAKEN);
}

#[DataProvider('selectableStatuses')]
public function test_a_selectable_free_lot_gives_no_note(string $status): void   // ['販売中' => ['on_sale'], '商談中' => ['negotiating']]
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['lot_number' => 1, 'status' => 'unsold']);
    $this->procurementLot($land, ['lot_number' => 2, 'status' => $status]);
    $this->assertNull(ContractProcurementLots::unselectableNote($land->fresh()));
}

#[DataProvider('closedLandShapes')]
public function test_a_land_not_on_sale_gives_no_note(string $procurementStatus, string $shape): void
// $procurementStatus は 'settled'・'sold'・'negotiating'、$shape は 'unsold'（② の形）・'all_linked'（③ の形）の 6 通り
{
    $land = $this->landProcurement(['status' => $procurementStatus]);
    $lot = $this->procurementLot($land, ['status' => $shape === 'unsold' ? 'unsold' : 'on_sale']);
    if ($shape === 'all_linked') {
        $this->buildingOn($land, $lot);
    }
    $this->assertNull(ContractProcurementLots::unselectableNote($land->fresh()));
}

public function test_a_land_without_lots_gives_no_note(): void
{
    $this->assertNull(ContractProcurementLots::unselectableNote($this->landProcurement()->fresh()));
}

public function test_an_estimation_order_does_not_take_a_lot(): void
{
    $land = $this->landProcurement();
    $lot = $this->procurementLot($land, ['status' => 'unsold']);
    $this->orderOn($land, $lot, 'estimation');
    $this->assertSame(self::NOTE_1, ContractProcurementLots::unselectableNote($land->fresh()));
}

public function test_selectable_drops_taken_and_off_sale_lots(): void
{
    // 号地 1 unsold・2 on_sale（取られている）・3 negotiating・4 sold・5 on_sale を作り、$taken = [2 の id]
    $this->assertSame([$third->id, $fifth->id], ContractProcurementLots::selectable($land->fresh()->lots, [$second->id])->pluck('id')->all());
}

public function test_selectable_keeps_the_held_lot_whatever_its_status(): void
{
    // 号地 1 sold（取られている・今の区画）・2 unsold・3 on_sale
    $this->assertSame([$first->id, $third->id], ContractProcurementLots::selectable($land->fresh()->lots, [$first->id], $first->id)->pluck('id')->all());
}
```

- [ ] **Step 2: 流して落ちることを確かめる**

Run: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit tests/Feature/RealEstate/ContractProcurementLotsTest.php`
Expected: FAIL（`Class "App\Support\ContractProcurementLots" not found`）

- [ ] **Step 3: `ContractProcurementLots` を書く**

`HousingProcurementLots` と同じく `final class`・static だけ・クラスの docblock に設計書の名前と「`procurementChoices()` と詳細が同じ決まりを使う（Bug #41）・住宅事業は区画のステータスで絞らない（Bug #159）ので `ProcurementLotClaims` には置かない」を書く。`unselectableNote()` の順:
1. `$procurement->status !== ProcurementStatus::Selling` か `$procurement->lots` が空 → null
2. `$taken = ProcurementLotClaims::takenLotIds([$procurement->id])`（今の契約は無い＝新しく登録するときの契約の登録画面と同じ判定）
3. `selectable($procurement->lots, $taken)` が 1 つ以上 → null
4. 取られていない区画が無い → `ALL_TAKEN`
5. それ以外 → `NOT_ON_SALE` の `:numbers` を、取られていない区画の `lot_number . '号地'` を `$procurement->lots` の並び（号地の順）で `'・'` でつないだもので置き換える

- [ ] **Step 4: 契約の選択肢をこのクラスに向ける**

`ReContractController`: `use App\Support\ContractProcurementLots;` を足す。`private const SELECTABLE_LOT_STATUSES = ContractProcurementLots::SELECTABLE_STATUSES;`（docblock に「定義は `ContractProcurementLots`。分譲地の区画の選択肢・`notSelectableLot()` もこの名前で使う」と書く）。`procurementChoices()` の `$free = $p->lots->filter(fn …)` を `$free = ContractProcurementLots::selectable($p->lots, $taken, $held);` に置き換え、docblock の該当の文を「土地の区画は `ContractProcurementLots::selectable()`（詳細の 1 行と同じ決まり）」に直す。ほかの行は変えない。

- [ ] **Step 5: 新しいテストと契約の既存のテストを流す**

Run: `… vendor/bin/phpunit tests/Feature/RealEstate/ContractProcurementLotsTest.php tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php tests/Feature/RealEstate/Screens/ContractProjectLotTest.php`（`…` は Step 2 と同じ前半）
Expected: OK（Bug #159・#156 のテストも緑＝選択肢の動きは同じ）

- [ ] **Step 6: コミット**

```bash
git add app/Support/ContractProcurementLots.php app/Http/Controllers/RealEstate/ReContractController.php tests/Feature/RealEstate/ContractProcurementLotsTest.php
git commit -m "$(cat <<'EOF'
feat: 不動産の契約で選べる土地の区画の決まりを 1 か所にまとめる

契約の登録画面の選択肢と、土地の詳細に出す「選べない理由」が同じ決まりを使う（Bug #41）。
選択肢の動きは変えない。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 2: 詳細の画面に 1 行を出す

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ProcurementController.php`（`show()` の区画のブロック〈202〜215 行目あたり〉と `compact`）
- Modify: `resources/views/realestate/procurements/_lot_section.blade.php`（見出しの `</div>` のすぐあと・`@if(session('lot_notice'))` の前）
- Test: `tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php`

**Interfaces:**
- Consumes: `ContractProcurementLots::unselectableNote(ReProcurement $procurement): ?string`・`ContractProcurementLots::NOT_ON_SALE`・`ALL_TAKEN`（Task 1）
- Produces: ビューの変数 `$lotUnselectableNote`（`?string`）・画面の要素 `<p id="lot-unselectable-note" …>`

- [ ] **Step 1: 失敗するテストを書く**（`extends RealEstateScreenTestCase`。詳細は `route('realestate.procurements.show', $land)`、契約の登録画面は `route('realestate.contracts.create')`。紐付けの手助けは Task 1 と同じ形を private で書く）

```php
private const NOTE_ID = 'id="lot-unselectable-note"';

public function test_the_note_is_shown_once_right_below_the_lot_heading(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);
    $html = $this->actingAs($this->user)->withSession(['lot_notice' => '区画を登録しました。'])
        ->get(route('realestate.procurements.show', $land))->assertOk()->getContent();

    $this->assertSame(1, substr_count($html, self::NOTE_ID));
    $this->assertMatchesRegularExpression(
        '/>区画<\/h2>\s*<\/div>\s*<p id="lot-unselectable-note" class="[^"]*bg-amber-50[^"]*">' . preg_quote(str_replace(':numbers', '1号地', ContractProcurementLots::NOT_ON_SALE), '/') . '<\/p>/u',
        $html,
    );
    $this->assertLessThan(strpos($html, 'id="lot-notice"'), strpos($html, self::NOTE_ID), '結果の帯より前に出ていない');
    $this->assertLessThan(strpos($html, self::NOTE_ID), strpos($html, '<div id="lot"'), '区画の欄の外に出ている');
}

public function test_staff_sees_the_note(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);
    $this->actingAs($this->userWithRole(UserRole::Staff))->get(route('realestate.procurements.show', $land))
        ->assertOk()->assertSee(self::NOTE_ID, false);
}

public function test_the_all_taken_note_is_shown(): void   // 区画 1 に契約の前の建売
{
    $this->assertStringContainsString('>' . ContractProcurementLots::ALL_TAKEN . '</p>', $html);
}

#[DataProvider('quietShapes')]
public function test_no_note_is_shown(string $shape): void
// 'offered'（区画 1 が販売中で空いている）・'not_selling'（土地が決済完了・区画 1 が未販売）・'no_lots'（区画が無い土地）
{
    $this->assertStringNotContainsString(self::NOTE_ID, $this->htmlOf(route('realestate.procurements.show', $land)));
}

/** 契約の登録画面の選択肢に出ること と、詳細に 1 行が出ないことが一致する（判定の食い違いを止める） */
#[DataProvider('landShapes')]
public function test_the_note_and_the_contract_screen_agree(string $shape, bool $offered): void
{
    $land = $this->shape($shape);   // private: match で各形を作る。どの形も procurement_code は 'RE-PRC-001'
    $listed = str_contains($this->htmlOf(route('realestate.contracts.create')), '<option value="' . $land->id . '">RE-PRC-001 ');
    $noted = str_contains($this->htmlOf(route('realestate.procurements.show', $land)), self::NOTE_ID);

    $this->assertSame($offered, $listed, '契約の登録画面の選択肢がこの形の期待と違う（テストの前提）');
    $this->assertSame(! $listed, $noted, '契約の登録画面と詳細の 1 行が食い違う');
}

/** @return array<string, array{0: string, 1: bool}> */
public static function landShapes(): array
{
    return [
        '販売中の空いた区画'              => ['on_sale_free', true],
        '商談中の空いた区画'              => ['negotiating_free', true],
        '未販売の区画だけ'                => ['unsold_only', false],
        '紐付けの無い成約の区画（#21）'    => ['sold_without_link', false],
        '一部が紐づき残りが未販売'         => ['partly_linked_rest_unsold', false],
        '一部が紐づき残りが販売中'         => ['partly_linked_rest_on_sale', true],
        '全区画が紐づいている'             => ['all_linked', false],
        '未販売の区画に見積りの注文住宅'    => ['estimation_on_unsold', false],
        '販売中の区画に見積りの注文住宅'    => ['estimation_on_on_sale', true],
        '唯一の区画に不成約の契約'          => ['lost_contract_on_only_lot', false],   // 契約は status 'lost'
    ];
}
```

- [ ] **Step 2: 流して落ちることを確かめる**

Run: `… vendor/bin/phpunit tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php`
Expected: FAIL — 1 行が出るテスト（位置・一般担当・③）と、突き合わせの `false` の形が「契約の登録画面と詳細の 1 行が食い違う」で落ちる。出ないテストと突き合わせの `true` の形は緑

- [ ] **Step 3: `show()` と画面を直す**

`show()`: 区画のブロックのコメントに `$lotUnselectableNote` の 1 行を足し、`$lotUnselectableNote = $procurement->property_type?->isLandOnly() ? ContractProcurementLots::unselectableNote($procurement) : null;`、`compact` に `'lotUnselectableNote'`。
`_lot_section.blade.php`: 見出しの `</div>` のすぐあとに、設計書 §5.3 の `@if($lotUnselectableNote) <p id="lot-unselectable-note" …>{{ $lotUnselectableNote }}</p> @endif` をそのまま置く。先頭の Blade コメントに「見出しの下の黄色の 1 行＝不動産の契約の登録画面で選べない理由（`ContractProcurementLots`）」を 1 行足す。

- [ ] **Step 4: 新しいテストと詳細の既存のテストを流す**

Run: `… vendor/bin/phpunit tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php tests/Feature/RealEstate/Screens/ProcurementLotScreensTest.php tests/Feature/RealEstate/Screens/ProcurementHousingLinksTest.php tests/Feature/RealEstate/Screens/ProcurementLotLinkScreensTest.php`
Expected: OK（`ProcurementHousingLinksTest::test_rows_do_not_query_per_row` も緑＝増える `re_procurement_lots` の問い合わせは 1 本で、建売・注文住宅の数によらない）

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/RealEstate/ProcurementController.php resources/views/realestate/procurements/_lot_section.blade.php tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php
git commit -m "$(cat <<'EOF'
feat: 土地の詳細に不動産の契約の登録画面で選べない理由を出す

販売中なのに選択肢に出ない区画のある土地で、区画の欄の見出しの下に理由と次にすることを 1 行出す。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 3: 確かめと記録

**Files:**
- Create: `.claude/route-coverage-tools/mutate/mutate_llun.py`（作業場所の中。git の外）
- Modify: `docs/superpowers/plans/2026-12-07-land-lot-unselectable-note.md`（末尾に「実測記録」）・`docs/BACKLOG.md`（Bug #159 の節のあと・「## バックログ完了状況」の前に新しい節）

**Interfaces:**
- Consumes: Task 1・2 のテスト名（変異の期待に使う）

- [ ] **Step 1: 全件テスト**

Run: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit --display-phpunit-deprecations`（裏で流す）
Expected: `OK (…)`・警告と非推奨 0（着手前は 6120 本）

- [ ] **Step 2: コンパイル済みビューの lint**

scratchpad に `view:cache` → `storage/framework/views/*.php` を 1 本ずつ `php -l`（PHP 8.3）→ `view:clear` するスクリプトを書き、絶対パスで起動する。
Expected: 330 本 / INVALID 0

- [ ] **Step 3: 変異テスト（docs/RULES.md Bug #44 の作法）**

main repo の `.claude/route-coverage-tools/mutate/mutate_lls.py` を写して `mutate_llun.py` にする（`WT` = この作業場所・`TARGETS = ['tests/Feature/RealEstate']`・`RESULT = 'results-land-lot-unselectable-note'`）。行（置き換えは各 1 か所・`--check` で確かめてから流す。期待は落ちるテストの組と理由の文）:

| 行 | 置き換え | 落ちるはずのテスト（理由） |
|---|---|---|
| C0 | `NOT_ON_SALE` の「土地として売るときは」→「土地として売る場合は」 | ② の文を全文で見るテスト（文の食い違い）＝カナリア |
| N1 | `unselectableNote()` の販売中の確かめを外す | `test_a_land_not_on_sale_gives_no_note`・`test_no_note_is_shown`（not_selling） |
| N2 | `unselectableNote()` の `$taken` を `[]` にする | ③・一部が紐づいた形・突き合わせ（all_linked・lost_contract_on_only_lot・partly_linked_rest_unsold） |
| N3 | `selectable()` のステータスの確かめを外す | Bug #159 の `test_unsold_and_sold_land_lots_are_not_offered` ほか・② のテスト（null が返る） |
| N4 | `selectable()` の取られた区画の確かめを外す | `test_selectable_drops_taken_and_off_sale_lots`・③・Bug #159 の取られた区画のテスト |
| N5 | `selectable()` の今の区画を残す枝を外す | `test_selectable_keeps_the_held_lot_whatever_its_status`・契約の編集の今の区画のテスト（`test_the_edit_keeps_its_current_land_lot_whatever_its_status` など） |
| N6 | `SELECTABLE_STATUSES` から `Negotiating` を外す | 商談中の形（Task 1 の DataProvider・突き合わせ negotiating_free・`test_a_negotiating_land_lot_can_be_registered`・分譲地の `test_a_negotiating_lot_can_be_registered`） |
| N7 | 取られていない区画が無いときも `NOT_ON_SALE` を返す | `test_all_linked_lots_give_the_all_taken_note`・`test_the_all_taken_note_is_shown` |
| N8 | 号地のつなぎ `'・'` → `'、'` | `test_free_lot_numbers_are_listed_in_lot_order`・`test_only_free_lots_are_listed_when_some_are_linked` |
| N9 | 号地を取られていない区画でなく全区画から並べる | `test_only_free_lots_are_listed_when_some_are_linked` |
| N10 | `procurementChoices()` の `$free` を、ステータスを `OnSale` だけで見る無名関数に戻す（食い違いを作る） | 突き合わせ negotiating_free（「契約の登録画面の選択肢がこの形の期待と違う」）・Bug #159 の商談中のテスト |
| N11 | `show()` の `$lotUnselectableNote` をいつも null にする | 1 行が出る画面のテスト・突き合わせの `false` の形 |
| N12 | `_lot_section` の `@if($lotUnselectableNote)` を外す（`<p>` をいつも描く） | `test_no_note_is_shown`・突き合わせの `true` の形 |
| N13 | 1 行のブロックを `<div id="lot"` の前へ動かす | `test_the_note_is_shown_once_right_below_the_lot_heading`（区画の欄の外） |
| N14 | 1 行のブロックを `@if(session('lot_notice'))` のブロックのあとへ動かす | 同じテスト（結果の帯より前に出ていない） |
| N15 | `@if($lotUnselectableNote)` を `@if($lotUnselectableNote && auth()->user()->isManagerOrAbove())` に | `test_staff_sees_the_note` |

1 回目に期待と違う行は、落ちた理由を読んで「表の書き方の誤り（狙ったテストは落ちた）」か「穴（緑のまま）」かを分け、穴ならテストを足して当て直す。結果は計画の「実測記録」に表で残す。

- [ ] **Step 4: 実ブラウザ（使い捨ての SQLite ＋ `artisan serve` ＋ Playwright。作業場所でビルドした CSS）**

確かめること: ① 区画 1 が未販売の土地の詳細で、見出しの下に黄色の 1 行（1440px・375px で区画の欄の枠の中・`main` の横のはみ出し 0）② 空いた未販売の区画が 10 個の土地でも 375px で枠の中に折り返す ③ 一般担当でも出る ④ 区画の表で区画 1 を「販売中」にして保存すると 1 行が消え、契約の登録画面の仕入れ案件の選択肢に土地が出る ⑤ コンソールのエラー 0。

- [ ] **Step 5: 記録してコミット**

計画の末尾に「実測記録」（全件・lint・変異の表・実ブラウザ）。BACKLOG に節「## ✅ 土地の詳細に、不動産の契約の登録画面で選べない理由を出す — 本番未反映」（設計書と計画へのリンク・直す前・決めたこと・直したこと・検証・範囲外・本番反映の手順〈新しいクラスがあるので main repo の cwd で `composer dump-autoload --no-dev --optimize` のあと `./deploy.sh`〉）。RULES に Bug の行は足さない（使い勝手の改善。CLAUDE.md の件数も変えない）。

```bash
git add docs/superpowers/plans/2026-12-07-land-lot-unselectable-note.md docs/BACKLOG.md
git commit -m "$(cat <<'EOF'
docs: 土地の詳細に選べない理由を出す変更の検証を記録する

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 4: 本番反映（どの段も利用者の一言の承認を取ってから）

- [ ] **Step 1: 反映の前の確かめ** — `git merge-base --is-ancestor 13.x land-lot-unselectable-note` と ListAgents・セッションの一覧で、13.x が進んでいないこと・13.x を動かすほかの会話が無いことを確かめる（進んでいれば枝へ取り込んで全件を流し直す）
- [ ] **Step 2: 本番の読み取り（ssh・読むだけ）** — 変わる 3 本（`ReContractController.php`・`ProcurementController.php`・`_lot_section.blade.php`）の md5 が今の 13.x と一致・新しい `app/Support/ContractProcurementLots.php` が無い・`laravel.log` が「Nov 18 01:45（3333 行）のまま」・本番の PHP で区画のある土地ごとに「ステータス・区画のステータス・取られている区画」を数え、反映後に 1 行が出る土地を見込む（設計書 §6: #9 に ②・#12 と #7・#18 は出ない）
- [ ] **Step 3: 早送りと読み込みの表** — `ExitWorktree(keep)` → main repo で `git checkout 13.x && git merge --ff-only land-lot-unselectable-note` → main repo の cwd で `/opt/homebrew/opt/php@8.3/bin/php /opt/homebrew/bin/composer dump-autoload --no-dev --optimize`（`ContractProcurementLots` が表に入り、作業場所のパスが 0・`vendor/bin/phpunit` が無い）
- [ ] **Step 4: `./deploy.sh`**
- [ ] **Step 5: 反映の後の読み取り** — 送ったファイル（アプリ 4 本と読み込みの表 2 本）の md5・変えた PHP の `php -l`・コンパイル済みビュー 331 本の lint（本番に残る `components/app-layout` の 1 本を含む）・`laravel.log`・本番の PHP で `ContractProcurementLots::unselectableNote()` を区画のある土地に当てて Step 2 の見込みと一致すること
- [ ] **Step 6: 記録** — BACKLOG の節に「本番反映」の表・見出しを「本番反映済み」に・「バックログ完了状況」に 1 段落。作業場所を消す前に `.claude/route-coverage-tools/mutate/` の `mutate_llun.py`・`results-land-lot-unselectable-note*` を main repo の同じ場所へ写す。push は「push して」と言われたときだけ

---

## 実測記録（Task 3・2026-12-07）

### 全件テストとビューの lint

| 見たこと | 結果 |
|---|---|
| 全件（`--display-phpunit-deprecations`・PHP 8.3） | **OK (6153 tests, 77054 assertions)**・4 分 52 秒・ピーク 182.00 MB・警告と非推奨 0（着手前 6120 本 → +33） |
| コンパイル済みビューの lint | **330 本 / INVALID 0** |

### 変異テスト（`.claude/route-coverage-tools/mutate/mutate_llun.py`・不動産のテスト 894 本で 1 通り約 1 分）

1 回目（`results-land-lot-unselectable-note.*`）は 13 行が期待どおり、3 行（C0・N4・N6）が DIFF。3 行とも狙ったテストは落ちていて、**表の書き方の誤り**だった（穴＝緑のまま通った行は 0）。表を広げて 3 行だけ当て直し（`results-land-lot-unselectable-note.rerun-C0-N4-N6.*`）、3 行とも MATCH。**16 行すべて期待どおり・穴 0・等価 0。**

| 行 | 置き換え | 落ちた本数 | 結果 |
|---|---|---|---|
| C0 | カナリア: ② の文の「土地として売るときは」を変える | 5 | 1 回目 DIFF → MATCH（表の誤り: 画面のテスト `test_the_note_is_shown_once_right_below_the_lot_heading` は期待の文を定数から組むので緑のまま＝正しい。文の字は Unit の 5 本が全文で固定している） |
| N1 | `unselectableNote()` の販売中の確かめを外す | 7 | MATCH |
| N2 | `unselectableNote()` の取られた区画を空にする | 5 | MATCH |
| N3 | `selectable()` のステータスの確かめを外す | 18 | MATCH（Bug #159 の選択肢・保存のテストも落ちる） |
| N4 | `selectable()` の取られた区画の確かめを外す | 10 | 1 回目 DIFF → MATCH（表の誤り: Bug #146・#159 の「取られた区画を戻った画面に残さない」「選べる区画が 1 つなら選ぶ」のテストも同じ仕組みで落ちた） |
| N5 | `selectable()` の今の区画を残す枝を外す | 7 | MATCH |
| N6 | `SELECTABLE_STATUSES` から商談中を外す（土地・分譲地とも） | 11 | 1 回目 DIFF → MATCH（表の誤り: 分譲地の区画のテストの土台に商談中の区画があり、定数を共用しているので分譲地の API・登録・編集のテストも落ちた） |
| N7 | 取られていない区画が無いときも ② の文を返す（③ を外す） | 2 | MATCH |
| N8 | 号地のつなぎ「・」→「、」 | 2 | MATCH |
| N9 | 号地を取られていない区画でなく全区画から並べる | 1 | MATCH |
| N10 | `procurementChoices()` の `$free` を、ステータスを販売中だけで見る無名関数に戻す（詳細と食い違う） | 3 | MATCH（突き合わせの negotiating_free の形が落ちる） |
| N11 | `show()` の `$lotUnselectableNote` をいつも null にする | 9 | MATCH |
| N12 | `_lot_section` の `@if($lotUnselectableNote)` を外す（`<p>` をいつも描く） | 7 | MATCH |
| N13 | 1 行のブロックを `<div id="lot"` の前へ動かす | 1 | MATCH |
| N14 | 1 行のブロックを結果の帯（`lot_notice`）のあとへ動かす | 1 | MATCH |
| N15 | `@if($lotUnselectableNote)` を経営層・管理者だけにする | 1 | MATCH |

### 実ブラウザ（使い捨ての SQLite ＋ `artisan serve` ＋ Playwright・作業場所でビルドした CSS）

データ: 区画 1 が未販売の土地（RE-PRC-001）・空いた未販売の区画が 10 個の土地（RE-PRC-002）・経営層と一般担当。

| # | 確かめたこと | 結果 |
|---|---|---|
| ① | RE-PRC-001 の詳細で、区画の欄の見出し「区画」のすぐ下に黄色の 1 行（背景は amber-50） | 1440px: 1 行は区画の欄（252〜1408）の中の 273〜1387・文字の右端 1361・2 行・`main` の横のはみ出し 0 ／ 375px: 区画の欄（16〜359）の中の 37〜338・文字の右端 320・5 行・はみ出し 0 |
| ② | RE-PRC-002（10 区画）の 1 行 | 「1号地・…・10号地」を並べる・1440px で 2 行（文字の右端 1359）・375px で 6 行（文字の右端 321）・どちらもはみ出し 0 |
| ③ | 一般担当で RE-PRC-001 の詳細 | 1 行が出る・区画の欄にボタンとフォームは無い |
| ④ | 経営層で区画の表から区画 1 を「販売中」にして「区画を更新する」 | 「区画を更新しました。」・1 行が消える ／ 契約の登録画面で「仕入れ土地販売」を選ぶと、仕入れ案件の選択肢に「RE-PRC-001 勝山の土地」が出る（RE-PRC-002 は出ない） |
| ⑤ | コンソール | エラー 0・警告 0 |

あと片付け: サーバーを止め、一時のログインのルート（`routes/web.php`）を戻し、作業場所の `public/build`・`.playwright-mcp`・使い捨ての DB・コンパイル済みビューを消した（`git status` は空）。

## 実測記録（Task 4・2026-12-07・本番反映）

どの段も利用者の一言の承認を取ってから流した。表の全体は `docs/BACKLOG.md` の「土地の詳細に、不動産の契約の登録画面で選べない理由を出す」の節の「本番反映」。

| Step | 結果 |
|---|---|
| 1 反映の前の確かめ | `git merge-base --is-ancestor 13.x land-lot-unselectable-note` は ok（13.x = `89798ea8` のまま）・ListAgents で 13.x を動かすほかの会話は無い |
| 2 本番の読み取り（反映の前） | 変わる 3 本の md5 が 13.x と一致・`ContractProcurementLots.php` は無い・`laravel.log` は Nov 18 01:45（3333 行）・区画のある土地 4 件の見込み: #7 出ない／#9 ②（1号地）／#12 出ない／#18 出ない（取られている区画はどれも 0） |
| 3 早送りと読み込みの表 | main repo の 13.x を `89798ea8` → `f2710be8`（push なし）・`composer dump-autoload --no-dev --optimize`（PHP 8.3）= 7,433 クラス・`ContractProcurementLots` が表に入った・作業場所のパス 0・`vendor/bin/phpunit` は無い |
| 4 `./deploy.sh` | 16:54 ごろ（日本時間）に exit 0・6 段すべて。送ったアプリのファイルは 4 本と読み込みの表 2 本とビルド（名前は前と同じ）。外から: ログイン画面 200・#9 の詳細はログイン画面へ 302 |
| 5 本番の読み取り（反映のあと） | 6 本の md5 が手元（`f2710be8`）と一致・変えた PHP 3 本の `php -l` ok・コンパイル済みビュー 331 本 / INVALID 0・`lot-unselectable-note` を含むコンパイル済みビュー 1 本・`laravel.log` は Nov 18 01:45（3333 行）のまま・本番の PHP で `unselectableNote()`: #7 出ない／#9 は ② の全文（1号地）／#12 出ない／#18 出ない＝ Step 2 の見込みと一致 |
| 6 記録 | BACKLOG の節を「本番反映済み」に・「本番反映」の表・「バックログ完了状況」に 1 段落。変異の実行役と結果を main repo の `.claude/route-coverage-tools/mutate/` へ写した |

していないこと: ログインした画面での確認・本番での保存や送信・origin への push（origin/13.x = `89798ea8`）。
