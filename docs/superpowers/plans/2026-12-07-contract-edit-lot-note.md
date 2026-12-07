# 契約の編集画面で「区画を選べない理由」を出す（区画を選んでいない古い契約） Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 不動産の契約（仕入れ系）の編集画面で、区画を選んでいない古い契約（#21 の形）の土地に選べる区画が 1 つも無いとき、隠れてしまう区画の欄の代わりに「区画を選べない理由と次にすること」と「区画を選ばずに保存すると…」の案内を出す。

**Architecture:** 理由の判定を `App\Support\ContractProcurementLots` に 1 メソッド足し、②・③ の決め方は土地の詳細の 1 行（`unselectableNote()`）と private の 1 メソッドで共用する。`ReContractController::edit()` は、今の `$legacyLotlessProcurementId` を出すときだけ理由を求めてビューへ渡す。`edit.blade.php` は仕入れ案件の選択欄のすぐ下に、Alpine の `x-show`（今の案件のまま・区画の欄が隠れている）で出す。

**Tech Stack:** Laravel 12 / PHP 8.3 / Blade + Alpine.js 3 / PHPUnit（画面の JS は `DrivesAlpineFetch` で node の vm に動かす）

**Spec:** `docs/superpowers/specs/2026-12-07-contract-edit-lot-note-design.md`（関連: `2026-12-07-land-lot-unselectable-note-design.md`）

## Global Constraints

- DB・ルート・新しい PHP クラス・依存は変えない。本番反映は `./deploy.sh` だけ（`composer dump-autoload` は要らない）
- 変えないもの: 契約の登録画面・保存の確かめ（`requiresLot()`・`refusal()`・`notSelectableLot()`）・`procurementChoices()`・土地の詳細の 1 行（文も出す条件も）・住宅事業の画面・Bug #146 の仕組み
- 文は設計書 §3 のまま（定数で持つ）:
  - ② `LOTLESS_NOT_ON_SALE`: `区画を選べません。空いている区画（:numbers）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の詳細の区画の表で区画を「販売中」にしてから、この画面で選んでください。`
  - ③ `LOTLESS_ALL_TAKEN`: `区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画につなぐときは、仕入れ案件の詳細で区画を足してください（足した区画は、区画を選んでいない契約・建売・注文住宅のどれかに紐づきます）。`
  - 続けて今と同じ案内: `区画を選ばずに保存すると、今のまま（区画なし）で保存します。`
- 号地は区画の並び（`ReProcurement::lots()` は号地の順）で `1号地・3号地` のように「・」でつなぐ（土地の詳細と同じ）
- 仕入れ案件のステータスは見ない（土地の詳細の 1 行と違う点）
- `x-show` の要素に `:style` を併用しない（Top trap #5・Bug #32）。最初は `style="display: none;"`
- テストは worktree の cwd で: `APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit <パス>`（全件は `--display-phpunit-deprecations` を付ける。以下「…/phpunit」と書く）
- `git stash` を使わない・`--no-verify` を使わない・push しない。`resources/views/approvals/` は触らない
- コミットの末尾: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- 変異は先にコミットしてから当て、落ちたテストの組と理由の文まで突き合わせる（docs/RULES.md Bug #44）

## Review Focus

1. **同じ案内の文が画面に 2 回ある**（区画の欄の中の今の案内は、区画の欄が隠れていても HTML には描かれる）。ページ全体の `assertStringContainsString(案内の文)` は新しい箱から文を消しても緑になる（Bug #43）→ Task 2 のテストは箱（`<div id="lotless-note"`）の要素を切り出して、その中で見る
2. **仕入れ案件を区画の無い別の土地に替えたとき**、区画の欄は出ないままなので、`showsLegacyNotice()` を見ないと箱が残る → Task 2 の `test_switching_the_land_hides_the_note`（画面に描いた `x-show` の式を読んで動かす）
3. **入力エラーで戻った画面**（`old('procurement_id')` が今の案件のまま）でも箱が出る → Task 2 の `test_the_note_stays_after_an_input_error`
4. **仕入れ案件が販売中でない古い契約**（契約があるので販売済などのことが多い）でも出す。土地の詳細の判定をそのまま呼ぶと黙って出なくなる → Task 1 の `test_the_land_status_is_not_looked_at`・Task 2 の突き合わせの形 `land_sold_status`
5. **長い号地の並び（空いた区画が多い）でも 375px で枠からはみ出さない** → Task 3 の実ブラウザ（空いた未販売の区画 10 個）

---

### Task 0: 作業場所の vendor を整える

**Files:** なし（`vendor/` は git の外）

- [ ] **Step 1: vendor を実体コピーして dev の部品を入れる**（worktree の cwd で、1 つずつ）

```bash
cp -a /Users/masanori/site/manage/vendor ./vendor
```
```bash
/opt/homebrew/opt/php@8.3/bin/php /opt/homebrew/bin/composer install --no-scripts --no-interaction
```
Expected: `vendor/bin/phpunit` がある。`git status --porcelain` に差分が無い（`composer.lock` は変わらない）

- [ ] **Step 2: 着手前の全件を流して本数を控える**

Run: `…/phpunit --display-phpunit-deprecations`
Expected: `OK (6153 tests, …)`（違えば数字を記録して進む）

---

### Task 1: 理由の判定（`ContractProcurementLots::lotlessContractNote()`）

**Files:**
- Modify: `app/Support/ContractProcurementLots.php`
- Test: `tests/Feature/RealEstate/ContractProcurementLotsTest.php`

**Interfaces:**
- Produces:
  - `public const LOTLESS_NOT_ON_SALE`・`public const LOTLESS_ALL_TAKEN`（文は Global Constraints）
  - `public static function lotlessContractNote(ReProcurement $procurement, ReContract $contract): ?string`
    1. 契約の保存済みの区画（`getRawOriginal('procurement_lot_id')`）が null でない・保存済みの仕入れ案件（`(int) getRawOriginal('procurement_id')`）が `$procurement->id` でない・`$procurement->lots` が空 → null
    2. 取られている区画 = `ProcurementLotClaims::takenLotIds([$procurement->id], $contract)`
    3. あとは `unselectableNote()` と共用の private メソッド（`selectable($lots, $taken)` が 1 つ以上 → null ／ 取られていない区画が無い → ③ ／ それ以外 → ② に号地）
  - `unselectableNote()` の返す値は変えない（「販売中でない・区画が無い → null」を先に見て、同じ private メソッドを `NOT_ON_SALE`・`ALL_TAKEN` で呼ぶ）

- [ ] **Step 1: 失敗するテストを書く**（今の `contractOn()`・`buildingOn()`・`orderOn()`・`selectableStatuses()` を使う）

```php
private const LOTLESS_1 = '区画を選べません。空いている区画（1号地）がどれも販売中・商談中でないためです。区画につなぐときは、仕入れ案件の詳細の区画の表で区画を「販売中」にしてから、この画面で選んでください。';

/** 区画を選んでいない契約（#21 の形）。値は contractOn() と同じで procurement_lot_id だけ null */
private function lotlessContractOn(ReProcurement $land): ReContract

public function test_a_lotless_contract_on_an_unsold_lot_gets_the_not_on_sale_reason(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);

    $this->assertSame(self::LOTLESS_1, ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
    $this->assertSame(self::LOTLESS_1, str_replace(':numbers', '1号地', ContractProcurementLots::LOTLESS_NOT_ON_SALE));
}

public function test_lotless_reason_lists_only_free_lots_in_lot_order(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['lot_number' => 3, 'status' => 'unsold']);   // わざと号地の順でなく作る
    $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);     // 紐付けの無い成約＝空いている
    $this->contractOn($land, $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']));

    $this->assertSame(str_replace('1号地', '1号地・3号地', self::LOTLESS_1),
        ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
}

public function test_a_lotless_contract_on_all_taken_lots_gets_the_all_taken_reason(): void
{
    $land = $this->landProcurement();
    $this->buildingOn($land, $this->procurementLot($land, ['lot_number' => 1, 'status' => 'on_sale']));   // 契約の前の建売
    $this->contractOn($land, $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']));

    $this->assertSame(ContractProcurementLots::LOTLESS_ALL_TAKEN,
        ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
    $this->assertSame('区画を選べません。この土地の区画はどれも、ほかの契約・建売・注文住宅に紐づいています。区画につなぐときは、仕入れ案件の詳細で区画を足してください（足した区画は、区画を選んでいない契約・建売・注文住宅のどれかに紐づきます）。',
        ContractProcurementLots::LOTLESS_ALL_TAKEN);
}

#[DataProvider('selectableStatuses')]
public function test_a_selectable_free_lot_gives_no_lotless_reason(string $status): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['lot_number' => 1, 'status' => 'unsold']);
    $this->procurementLot($land, ['lot_number' => 2, 'status' => $status]);

    $this->assertNull(ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
}

public function test_the_land_status_is_not_looked_at(): void
{
    $land = $this->landProcurement(['status' => 'sold']);
    $this->procurementLot($land, ['status' => 'unsold']);

    $this->assertSame(self::LOTLESS_1, ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
    $this->assertNull(ContractProcurementLots::unselectableNote($land->fresh()), '土地の詳細の 1 行は今どおり販売中でなければ出ない');
}

public function test_a_contract_with_a_lot_or_on_another_land_gets_no_lotless_reason(): void
{
    $land = $this->landProcurement();
    $held = $this->procurementLot($land, ['lot_number' => 1, 'status' => 'sold']);
    $this->procurementLot($land, ['lot_number' => 2, 'status' => 'unsold']);
    $other = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
    $elsewhere = $this->lotlessContractOn($other);

    $this->assertNull(ContractProcurementLots::lotlessContractNote($land->fresh(), $this->contractOn($land, $held)), '区画を選んでいる契約');
    $this->assertNull(ContractProcurementLots::lotlessContractNote($land->fresh(), $elsewhere), 'ほかの土地の契約');
    $this->assertNull(ContractProcurementLots::lotlessContractNote($other->fresh(), $elsewhere), '区画の無い土地');
}

public function test_an_estimation_order_does_not_take_a_lot_for_the_lotless_reason(): void
{
    $land = $this->landProcurement();
    $this->orderOn($land, $this->procurementLot($land, ['status' => 'unsold']), 'estimation');

    $this->assertSame(self::LOTLESS_1, ContractProcurementLots::lotlessContractNote($land->fresh(), $this->lotlessContractOn($land)));
}
```

- [ ] **Step 2: 赤を確かめる**

Run: `…/phpunit tests/Feature/RealEstate/ContractProcurementLotsTest.php`
Expected: 新しいテストが `Call to undefined method …lotlessContractNote()` か `Undefined constant …LOTLESS_…` で落ちる。今のテストは緑

- [ ] **Step 3: 2 つの定数と `lotlessContractNote()` を足し、②・③ の決め方を private の 1 メソッドに寄せる**

寄せる先の形（名前は任せる）: `(Collection $lots, array $takenLotIds, string $notOnSale, string $allTaken): ?string`。`use App\Models\ReContract;` を足す。docblock に「仕入れ案件のステータスは見ない（設計書 2026-12-07-contract-edit-lot-note §5.1）」と書く。

- [ ] **Step 4: 緑を確かめる**（同じコマンド → `OK`。今のテストも含めて全部）

- [ ] **Step 5: コミット**

```bash
git add app/Support/ContractProcurementLots.php tests/Feature/RealEstate/ContractProcurementLotsTest.php
git commit -m "feat: 区画を選んでいない契約の編集画面に出す、区画を選べない理由の判定を足す

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: 編集画面に出す（コントローラ・ビュー・画面のテスト）

**Files:**
- Modify: `app/Http/Controllers/RealEstate/ReContractController.php`（`edit()` の `$legacyLotlessProcurementId` の直後と `compact()`）
- Modify: `resources/views/realestate/contracts/edit.blade.php`（仕入れ案件の選択欄の `</div>`（51 行目）と区画の欄の Blade コメント（53 行目）のあいだ）
- Create: `tests/Feature/RealEstate/Screens/ContractEditLotlessNoteTest.php`

**Interfaces:**
- Consumes: `ContractProcurementLots::lotlessContractNote()`・`LOTLESS_NOT_ON_SALE`・`LOTLESS_ALL_TAKEN`（Task 1）
- Produces: ビュー変数 `$lotlessNote`（`?string`）。コントローラは
  `$lotlessNote = $legacyLotlessProcurementId !== '' ? ContractProcurementLots::lotlessContractNote($currentProcurement, $contract) : null;`
  （`$currentProcurement` は `procurementChoices()` が `with(['lots', 'costs'])` で読んだ案件＝区画は号地の順で読み込み済み）。画面の要素:

```blade
@if($lotlessNote !== null)
    {{-- 区画を選んでいない古い契約で、区画の欄が隠れるときの理由と保存の案内（設計書 2026-12-07-contract-edit-lot-note） --}}
    <div id="lotless-note" x-show="showsLegacyNotice() && !hasLotOptions()" style="display: none;">
        <div class="fg" style="margin-bottom: 26px; max-width: 500px;">
            <p class="px-4 py-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-900">{{ $lotlessNote }}</p>
            <div class="fg-note">区画を選ばずに保存すると、今のまま（区画なし）で保存します。</div>
        </div>
    </div>
@endif
```

- [ ] **Step 1: 失敗するテストを書く**

`ContractEditLotlessNoteTest extends RealEstateScreenTestCase`。土台は `ProcurementLotUnselectableNoteTest` と同じ形の private の `contractOn(land, lot, status)`・`buildingOn(land, lot)`・`orderOn(land, lot, status)` と、区画を選んでいない契約 `lotlessContractOn(land)`、形を作る `shape(string): ReProcurement`。手助け:

```php
private const NOTE_START = '<div id="lotless-note"';
private const LEGACY = '区画を選ばずに保存すると、今のまま（区画なし）で保存します。';

/** 理由の箱の要素（無ければ null）: strpos(NOTE_START) の位置から $this->balancedElement($html, $at, 'div') */
private function noteOf(string $html): ?string

/** 編集画面の HTML: $this->htmlOf(route('realestate.contracts.edit', $contract)) */
private function editOf(ReContract $contract): string

/**
 * 箱が見えるか。描いた #lotless-note の x-show の式を読み（無ければ fail）、
 * showsLegacyNotice( / hasLotOptions( の前に data. を付けて
 * $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', $steps, evaluate: [$expr])['evaluated'][0] を返す
 */
private function noteShown(string $html, string $steps = ''): bool
```

テスト（値は Global Constraints の文と定数）:

```php
public function test_the_not_on_sale_reason_is_shown_in_place_of_the_lot_field(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);
    $html = $this->editOf($this->lotlessContractOn($land));
    $box = $this->noteOf($html);

    $this->assertNotNull($box, '理由の箱が描かれていない');
    $this->assertStringStartsWith('<div id="lotless-note" x-show="showsLegacyNotice() && !hasLotOptions()" style="display: none;">', $box);
    $this->assertMatchesRegularExpression('/<p class="[^"]*bg-amber-50[^"]*">'
        . preg_quote(str_replace(':numbers', '1号地', ContractProcurementLots::LOTLESS_NOT_ON_SALE), '/') . '<\/p>/u', $box);
    $this->assertStringContainsString('<div class="fg-note">' . self::LEGACY . '</div>', $box);
    $at = strpos($html, self::NOTE_START);
    $this->assertGreaterThan(strpos($html, 'name="procurement_id"'), $at, '仕入れ案件の選択欄より前に出ている');
    $this->assertLessThan(strpos($html, 'x-show="hasLotOptions()"'), $at, '区画の欄より後ろに出ている');
    $this->assertTrue($this->noteShown($html));
}

public function test_the_all_taken_reason_is_shown_and_the_contract_saves_as_is(): void
{
    $land = $this->landProcurement();
    $this->buildingOn($land, $this->procurementLot($land, ['lot_number' => 1, 'status' => 'on_sale']));
    $this->contractOn($land, $this->procurementLot($land, ['lot_number' => 2, 'status' => 'sold']));
    $contract = $this->lotlessContractOn($land);
    $url = route('realestate.contracts.edit', $contract);
    $html = $this->htmlOf($url);

    $this->assertStringContainsString('>' . ContractProcurementLots::LOTLESS_ALL_TAKEN . '</p>', (string) $this->noteOf($html));
    $this->assertStringContainsString(self::LEGACY, (string) $this->noteOf($html));
    $this->assertTrue($this->noteShown($html));

    $form = $this->browserForm($html, 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');
    $this->assertSame('', (string) ($form['fields']['procurement_lot_id'] ?? ''), '区画を送っている');
    $this->assertFlash($this->landed($this->submit($form, $url)), 'success', '契約情報を更新しました。');
    $this->assertNull($contract->fresh()->procurement_lot_id);
}

public function test_switching_the_land_hides_the_note(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);
    $bare = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);       // 区画の無い販売中の土地
    $offered = $this->landProcurement(['procurement_code' => 'RE-PRC-003', 'property_name' => '久米の土地']);    // 選べる区画のある土地
    $this->procurementLot($offered, ['status' => 'on_sale']);
    $html = $this->editOf($this->lotlessContractOn($land));

    $this->assertTrue($this->noteShown($html));
    $this->assertFalse($this->noteShown($html, 'data.procurementId = "' . $bare->id . '";'), '区画の無い土地に替えても出ている');
    $this->assertFalse($this->noteShown($html, 'data.procurementId = "' . $offered->id . '";'), '選べる区画のある土地に替えても出ている');
    $this->assertTrue($this->noteShown($html, 'data.procurementId = "' . $bare->id . '"; data.procurementId = "' . $land->id . '";'), '戻しても出ない');
}

public function test_the_note_stays_after_an_input_error(): void
{
    $land = $this->landProcurement();
    $this->procurementLot($land, ['status' => 'unsold']);
    $contract = $this->lotlessContractOn($land);
    $url = route('realestate.contracts.edit', $contract);
    $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.contracts.update', $contract) . '"', 'contractEditForm');

    $back = $this->landed($this->submit($this->fill($form, ['contract_date' => '']), $url));

    $this->assertNotNull($this->noteOf($back), '入力エラーで戻った画面に理由の箱が無い');
    $this->assertTrue($this->noteShown($back));
}

public function test_no_note_when_a_lot_can_be_chosen_or_the_contract_has_a_lot(): void
{
    $free = $this->landProcurement();
    $this->procurementLot($free, ['status' => 'on_sale']);
    $this->assertNull($this->noteOf($this->editOf($this->lotlessContractOn($free))), '選べる区画があるのに出ている');

    $held = $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '石井の土地']);
    $lot = $this->procurementLot($held, ['lot_number' => 1, 'status' => 'sold']);
    $this->procurementLot($held, ['lot_number' => 2, 'status' => 'unsold']);
    $this->assertNull($this->noteOf($this->editOf($this->contractOn($held, $lot))), '区画を選んでいる契約に出ている');
}

/** @return array<string, array{0: string, 1: bool}> 形, 編集画面に選べる区画があるか */
public static function lotlessShapes(): array
{
    return [
        '販売中の空いた区画'             => ['on_sale_free', true],
        '商談中の空いた区画'             => ['negotiating_free', true],
        '未販売の区画だけ'               => ['unsold_only', false],
        '紐付けの無い成約の区画（#21）'   => ['sold_without_link', false],
        '一部が紐づき残りが未販売'        => ['partly_taken_rest_unsold', false],
        '一部が紐づき残りが販売中'        => ['partly_taken_rest_on_sale', true],
        '全区画が紐づいている'            => ['all_taken', false],
        '未販売の区画に見積りの注文住宅'   => ['estimation_on_unsold', false],
        '唯一の区画に不成約の契約'         => ['lost_contract_on_only_lot', false],
        '土地が販売済・区画が未販売'       => ['land_sold_status', false],
    ];
}

/** 同じ形で「編集画面の区画の選択肢が空」と「箱が描かれる」が一致する（procurementChoices と理由の判定が食い違わない。Bug #41） */
#[DataProvider('lotlessShapes')]
public function test_the_note_and_the_lot_options_agree(string $shape, bool $offered): void
{
    $html = $this->editOf($this->lotlessContractOn($this->shape($shape)));
    $count = $this->driveAlpine($html, 'contractEditForm', 'contractEditForm()', '', evaluate: ['data.lotOptions().length'])['evaluated'][0];

    $this->assertSame($offered, $count > 0, 'この形の期待と違う（テストの前提）');
    $this->assertSame(! $offered, $this->noteOf($html) !== null, '区画の選択肢と理由の箱が食い違う');
}
```

`shape()` は `ProcurementLotUnselectableNoteTest::shape()` と同じ作り（土地は `landProcurement()`）。`land_sold_status` だけ `landProcurement(['status' => 'sold'])` に 1 号地 `unsold`。

- [ ] **Step 2: 赤を確かめる**

Run: `…/phpunit tests/Feature/RealEstate/Screens/ContractEditLotlessNoteTest.php`
Expected: 箱が出る形のテストが「理由の箱が描かれていない」か、`noteShown()` の式が見つからない理由で落ちる。`test_no_note_…` と突き合わせの `true` の形は緑

- [ ] **Step 3: コントローラとビューを書く**（Interfaces のとおり。`use App\Support\ContractProcurementLots;` は既にある）

- [ ] **Step 4: 緑を確かめる**

Run: `…/phpunit tests/Feature/RealEstate/Screens/ContractEditLotlessNoteTest.php tests/Feature/RealEstate/Screens/ContractProcurementLotTest.php tests/Feature/RealEstate/Screens/ProcurementLotUnselectableNoteTest.php tests/Feature/RealEstate/ContractProcurementLotsTest.php`（1 本ずつでもよい）
Expected: `OK`

- [ ] **Step 5: コミット**

```bash
git add app/Http/Controllers/RealEstate/ReContractController.php resources/views/realestate/contracts/edit.blade.php tests/Feature/RealEstate/Screens/ContractEditLotlessNoteTest.php
git commit -m "feat: 区画を選んでいない契約の編集画面で、区画を選べない理由と保存の案内を出す

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: 確かめと記録

**Files:**
- Modify: `docs/RULES.md`（Bug #159 の行の末尾）・`docs/BACKLOG.md`（新しい節と「バックログ完了状況」の 1 段落）・この計画書（実測記録）
- 変異の表と実行役: worktree の `.claude/route-coverage-tools/mutate/specs_contract_edit_lot_note.py`・`mutate_celn.py`（git の外。main repo の `mutate_llun.py` を写して直す）

- [ ] **Step 1: 全件テストとビューの lint**

Run: `…/phpunit --display-phpunit-deprecations` → `OK`・警告と非推奨 0（本数を記録）
Run: `/opt/homebrew/opt/php@8.3/bin/php artisan view:cache` のあと `storage/framework/views/*.php` を 1 本ずつ `php -l`（scratchpad のスクリプトを絶対パスで起動）、終わったら `view:clear`
Expected: `INVALID 0`（330 本の見込み）

- [ ] **Step 2: 変異を当てる**（コミットしてから・1 つずつ `git status --porcelain` が空を確かめ、`git diff --stat` が非空で着弾を確かめ、戻す。流すのは不動産のテスト）

流す前に書いた期待（落ちたテストの組と理由の文まで突き合わせる）:

| # | 変異 | 期待して落ちるもの |
|---|---|---|
| C0 | カナリア: ③ の定数の文を 1 字変える | ③ の全文を見る `test_a_lotless_contract_on_all_taken_lots_gets_the_all_taken_reason` の 1 本 |
| M1 | 保存済みの区画を見ない（区画を選んでいる契約でも理由を返す） | Task 1 の `…_with_a_lot_or_on_another_land…`（Task 2 は `$legacyLotlessProcurementId` が先に止めるので緑） |
| M2 | 仕入れ案件の比べを外す | Task 1 の `…_with_a_lot_or_on_another_land…` |
| M3 | `takenLotIds()` に契約を渡さない | 等価（区画を選んでいない契約は区画を取らない）＝記録だけ |
| M4 | 仕入れ案件が販売中でなければ null を返す | Task 1 `test_the_land_status_is_not_looked_at`・Task 2 突き合わせの `land_sold_status` |
| M5 | ② と ③ を取り違える | ②・③ の文を見るテスト（Task 1・Task 2） |
| M6 | 号地を区切る「・」を「、」にする | Task 1 の `…_in_lot_order`（1 区画の形は区切りを使わないので緑） |
| M7 | コントローラで理由を求めない（null を渡す） | Task 2 の箱が出るテストと突き合わせの `false` の形 |
| M8 | ビューの `@if` を外して null でも箱を描く | Task 2 `test_no_note_…`・突き合わせの `true` の形 |
| M9 | `x-show` から `showsLegacyNotice() &&` を外す | `test_switching_the_land_hides_the_note`（区画の無い土地に替えた 1 つ） |
| M10 | `x-show` から `&& !hasLotOptions()` を外す | `test_switching_the_land_hides_the_note`（選べる区画のある土地に替えた 1 つ） |
| M11 | `style="display: none;"` を外す | ① の開きタグを見るテスト |
| M12 | 箱の中の今の案内の文を外す | ① と ③ のテスト（区画の欄の中の案内は残るので、ページ全体を見ると緑） |
| M13 | `unselectableNote()` が共用メソッドへ `LOTLESS_…` の文を渡す | `ContractProcurementLotsTest` と `ProcurementLotUnselectableNoteTest` の詳細の 1 行のテスト |

期待と違えば理由を調べ、穴ならテストを足してから当て直す（テストの穴は足して塞ぐ・表の書き違いは表を直す）。結果は計画書の「実測記録」に残す。

- [ ] **Step 3: 実ブラウザ**（使い捨ての SQLite ＋ `artisan serve`（`run_in_background`）＋ Playwright。手順は main repo の `.claude/route-coverage-tools/browser/README.md`）

確かめること: ② の形（空いた未販売の区画 10 個にして号地を長く）と ③ の形で、仕入れ案件の選択欄のすぐ下に黄色の理由と灰色の案内が出て区画の欄は出ない／仕入れ案件を区画のある別の土地に替えると箱が消え区画の欄が出る、戻すとまた出る／そのまま「更新する」で保存できる／1440px と 375px で `main` の横のはみ出し 0・箱は枠の中／コンソールのエラー 0。終わったら一時のログインルートなどを戻し、`git status --porcelain` が空。

- [ ] **Step 4: 記録してコミット**

- `docs/RULES.md` Bug #159 の行の末尾: 「⚠ 編集画面（2026-12-07）: 区画を選んでいない古い契約の土地に選べる区画が無いと、区画の欄と保存の案内が一緒に隠れていた → 仕入れ案件の選択欄の下に理由（②／③）と保存の案内を出す（`ContractProcurementLots::lotlessContractNote()`。土地の詳細の 1 行と決め方を共用・仕入れ案件のステータスは見ない）。テスト `ContractEditLotlessNoteTest`（突き合わせつき）。」
- `docs/BACKLOG.md`: 新しい節「✅ 区画を選んでいない契約の編集画面で、区画を選べない理由を出す — 本番未反映」（直す前・決めたこと・直したこと・検証・範囲外〈住宅事業の 2 画面〉・本番反映の手順＝`./deploy.sh` だけ）と、「バックログ完了状況」の 1 段落
- この計画書の末尾に「実測記録」（全件の本数・lint・変異の表の結果・実ブラウザ）

```bash
git add docs/RULES.md docs/BACKLOG.md docs/superpowers/plans/2026-12-07-contract-edit-lot-note.md
git commit -m "docs: 区画を選んでいない契約の編集画面の理由の表示を記録する

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

本番反映（`13.x` の早送り・`./deploy.sh`・本番の読み取り）と push は、それぞれ利用者の一言の承認を取ってから（この計画の外）。

---

## 実測記録（2026-12-07）

### コミット

| コミット | 中身 |
|---|---|
| `009fdbc4` | Task 1: `ContractProcurementLots::lotlessContractNote()`・定数 2 つ・共用の private メソッド `reasonWhenNoneSelectable()` |
| `405ab989` | Task 2: コントローラの `$lotlessNote`・編集画面の箱 `#lotless-note`・`ContractEditLotlessNoteTest` |
| `410097a1` | Task 3（実ブラウザで見つけた）: 編集画面の `<style>` に `.fg-note`・`test_the_save_notice_is_styled_as_a_note` |

### 全件・lint

- 着手前（Task 0）: OK (6153 tests, 77054 assertions)
- Task 3 Step 1（`405ab989`）: OK (6176 tests, 77211 assertions)・`--display-phpunit-deprecations` で警告・非推奨 0／コンパイル済みビュー 330 本 INVALID 0
- 最後（`410097a1`）: OK (6177 tests, 77213 assertions)・警告・非推奨 0（4 分 41 秒・184.00 MB）／ビュー 330 本 INVALID 0

### 変異（不動産のテスト 917 本・実行役は作業場所の `.claude/route-coverage-tools/mutate/mutate_celn.py`・結果は `results-contract-edit-lot-note.*` と `.rerun-M4.*`）

| # | 結果 | 落ちた本数 | メモ |
|---|---|---|---|
| C0 | MATCH | 1 | ③ の全文を見るテスト |
| M1 | MATCH | 1 | 区画を選んでいる契約 |
| M2 | MATCH | 1 | ほかの土地の契約 |
| M3 | MATCH | 0 | 等価（区画を選んでいない契約は区画を取らない）＝記録だけ |
| M4 | 1 回目 DIFF → MATCH | 12 | 1 回目は EXTRA 10（編集画面が渡す仕入れ案件は `procurementChoices()` が列を絞って読んだもので status を持たない＝null なので、ステータスで絞る変異はどの土地でも null を返し、箱が出るテストがみな M7 と同じ理由で落ちた＝狙った仕組みどおり。⚠ 最初は「画面のテストの土地は販売中でない」と書いたが誤りで、最後の点検で直した）・MISSING 0・理由の食い違い 0 → 表を広げて M4 だけ流し直し MATCH |
| M5 | MATCH | 7 | ②・③ の文を見るテスト |
| M6 | MATCH | 3 | 号地の区切り |
| M7 | MATCH | 11 | 箱が出るテストと突き合わせの `false` の形 |
| M8 | MATCH | 4 | 箱が出ないテストと突き合わせの `true` の形 |
| M9 | MATCH | 2 | 区画の無い土地に替えたとき |
| M10 | MATCH | 1 | 開きタグの全文を見るテスト 1 本だけが止める（箱はサーバーが選べる区画の無い土地にだけ描くので、今の土地では見え方が同じ。実ブラウザで替えた先の土地で箱が消えることを確かめた） |
| M11 | MATCH | 1 | 開きタグの `style="display: none;"` |
| M12 | MATCH | 2 | 箱の中の保存の案内 |
| M13 | MATCH | 8 | 土地の詳細の 1 行に編集画面の文が混ざる |

穴 0。テストは足していない（`.fg-note` のテストは変異ではなく実ブラウザで見つけた）。

### 実ブラウザ（使い捨ての SQLite＋`artisan serve`＋Playwright）

- ② の形（空いた未販売の区画 10 個の土地の契約）: 仕入れ案件の選択欄のすぐ下に黄色の理由と灰色の小さな案内（rgb(107,114,128)・11px）が出て、区画の欄は出ない
- 仕入れ案件を選べる区画のある土地に替えると箱が消え区画の欄が出る・区画の無い土地に替えるとどちらも出ない・元に戻すとまた箱が出る
- そのまま「更新する」で「契約情報を更新しました。」・区画は空のまま
- ③ の形でも全文が出る
- 1440px・375px とも箱はカードの枠の中・`main` の横のはみ出し 0・コンソールのエラー・警告 0
- ⚠ 1 回目は保存の案内が本文と同じ黒い文字で出ていた（`.fg-note` の決まりが登録画面の `<style>` にしか無い）→ テストを先に書いて赤を確かめてから足した（`410097a1`）。今ある 4 つの注記も登録画面と同じ小さな灰色になる
- 終わったあと一時のログインルートと使い捨ての DB を消し、作業ツリーは空
