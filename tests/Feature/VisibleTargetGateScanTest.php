<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ScansVisibleTargets;
use Tests\TestCase;

/**
 * 使えない人に送り先（リンク・フォーム）を出していないかを、全ビューの Blade で走査する（設計メモ 2026-11-27-visible-targets 6 章）。
 *
 * 判定の決まりは 1 つ: 送り先のルートの門（役割・部署・決裁の門番）で断られる人がいる送り先は、出し分けの印の中に置く。
 *
 * - 画面: ビューを描くルート（GET でなくても。取込の確認画面は POST の preview が描く）のコントローラのメソッドの本体の
 *   `view('…')`・`view("{$department}…")`（ルートの URL の先頭の部署で置き換える）。いちばん上のビューから `@include`・`<x-…>` で
 *   たどった木の全部がその画面。レイアウト（`layouts/app` とその部品）は、基幹の利用者の全員（3 役割・部署はどれでも）の画面を 1 つ
 *   ＝ `@extends('layouts.app')` はたどらない（設計メモ 6.1 の 1・6.3 の 2）。`approvals/` と決裁のみの人のサイドバーは外す
 * - 画面を開ける人: 画面のルートの門（gateOf）。同じビューを描くルートが複数あれば、ルートごとに比べる
 * - 狭い送り先: 画面を開ける人のうち送り先の門で断られる人がいる送り先（narrowness）。狭い種類ごとに印が要る（missingMarkers）。
 *   読み込む場所を囲む親の `@if` の印も、子の送り先に効く（includesIn）。経営層だけの印（`@if(…isExecutive())` の最初の枝）は
 *   部署の狭さも満たす（経営層はどの部署の門も通る。CheckDepartmentAccess）
 * - 全件分類: 変数の送り先は VARIABLE_TARGETS、どの画面の木にも入らないビューは NOT_A_PAGE に理由つきで載せる。
 *   狭いのに印の無い送り先を認める NARROW_ALLOWED は 0 件が目標（設計メモ 6.3 の 1）。表の古い行も落とす。拾えた数の下限（MIN）を置く
 *
 * ⚠ 死角（黙って見落とす。ときどき測定の道具 /Users/masanori/site/manage/.claude/route-coverage-tools/button-probe/ で
 *   全件のテストが描いた画面を写しの利用者で描き直して測り、補う。設計メモ 8 章）:
 *   - `<script>` の中で URL を組み立てて送る Ajax（ボタンの出し分けは見ない）
 *   - 条件の中身が正しいか（印があることだけを見る。中身は画面ごとの回帰テストが見る）。`@else` の枝も `@if` の印を受け継ぐ
 *     （枝を入れ替えても印があることになる。経営層だけの印は `@else`・`@elseif`・`@unless` の枝と、`||`・`!`・比較・`?` を
 *     含む式では役割の印にとどめる）。`isManagerOrAbove() || belongsToDepartment()` は役割の印にも数える
 *   - コントローラが計算して渡す `$can…` の変数（名前を信じる）。`$can…` でない名前の変数で出し分けると、印が無いとして落ちる
 *   - PHP で組むリンク（変数の送り先は分類表に載っていることを見るが、行き先と正しさは見ない）
 *   - 引数の無い `department.access` で部署が決まらないルート（`api/…` の 3 本。部署を本文で受け取る）は部署の門が無いとみなすので、
 *     そこへの送り先の部署の狭さは見ない
 *   - `@include(条件 ? 'a' : 'b')` の条件は印に数えない（どちらの枝も印なしとして見る）
 *   - 空白を挟まない `=>route(`・`:route(`（`['u'=>route('x')]`・`$a ?:route('x')`）は呼び出しとして拾わない（VISIBLE_CALL。今の実物は 0 件）
 *   - `/` で始まらず `{{` も無い相対のパス（`href="users/1"`・`href="?sort=x"`）は送り先として見ない（`/` で始まる地の文字の
 *     パスと、地の文字のあとに `{{` が続く値は読めない書き方として落とす。visiblePlainLocalTarget）
 */
class VisibleTargetGateScanTest extends TestCase
{
    use ScansVisibleTargets;

    private const CORE = ['executive', 'manager', 'staff'];

    /** 基幹の利用者（経営層・管理者・一般担当。部署はどれでも）の全員が見る画面（設計メモ 6.1 の 1・6.3 の 2） */
    private const LAYOUT = 'layouts/app.blade.php';

    /** 走査しないビュー（`approvals/` のほか）。決裁のみの人のサイドバー（設計メモ 6.3 の 2） */
    private const SKIPPED_VIEWS = ['layouts/partials/sidebar_approval.blade.php'];

    /**
     * 変数の送り先（ビュー => [式 => 理由]）。`href="{{ $x }}"`・`action="{{ $x }}"`・部品の `:href="$x"` のように route() / url() を
     * 直に書かない送り先と、名前・パスを変数で組む `route($x)`・`url('…' . $id)`（読み手が読めない送り先）。
     * `<x-department-link>` の中の変数は `<x-department-link department="部署"> 式` の形で載せる（`:department="式"` の部署は
     * `:式`）。素の `<a>` に戻すと分類表に当たらず落ちる。表に無い変数の送り先が増えたら落ちる（設計メモ 6.1 の 6）
     */
    private const VARIABLE_TARGETS = [
        '_partials/_schedule_board.blade.php' => [
            'route($boardRoute)' => '工程表ボードの絞り込みとクリア。呼び出し側が realestate.schedules.index・housing.schedules.index（その画面そのもの）を渡す',
            "\$row['url']"        => 'ScheduleBoardService が組む工程の持ち主の詳細（scheduleUrl()＝ボードと同じ部署の仕入れ案件・分譲地・建売・注文住宅の show。役割の門は無い）',
        ],
        '_partials/_schedule_section.blade.php' => [
            '$scheduleImportUrl' => '工程表の取込の画面。建売の詳細のコントローラが isManagerOrAbove() のときだけ組み、ほかは null でボタンを描かない',
        ],
        'admin/mansion-import/_form.blade.php' => [
            '$templateUrl' => '呼び出し側（admin/mansion-import/index）の @include で route() から渡す（そこで送り先として数えている）',
            '$actionUrl'   => '同上',
        ],
        'admin/mansion-import/_preview.blade.php' => [
            '$actionUrl' => '同上',
        ],
        'admin/tenant-import/_form.blade.php' => [
            'route($templateRoute)' => '呼び出し側（admin/tenant-import/index）の @include で渡す admin.tenant-import.template.* の名前（画面と同じ経営層だけの admin の門）',
            'route($routeName)'     => '同上の admin.tenant-import.*（取込の送り先）',
        ],
        'admin/tenant-import/_preview.blade.php' => [
            'route($routeName)' => '同上',
        ],
        'admin/users/index.blade.php' => [
            "url('admin/users/'.\$u->id.'/restore')" => '削除済みの利用者の復元（admin.users.restore。画面と同じ経営層だけの admin の門）',
        ],
        'auth/change-password.blade.php' => [
            '$cancelUrl' => 'PasswordController が組む戻り先（直前の GET の画面か、その人のホーム）',
        ],
        'components/delete-confirm-modal.blade.php' => [
            '$action' => '部品が呼び出し側の :action（route()。呼び出し側で送り先として数えている）を出すだけ',
        ],
        'components/department-link.blade.php' => [
            '$href' => '部品が呼び出し側の :href を出すだけ（呼び出し側で数え、部品の department と送り先の部署を突き合わせている）',
        ],
        'components/form-actions.blade.php' => [
            '$cancelUrl' => '部品が呼び出し側の :cancel-url（route()。呼び出し側で送り先として数えている）を出すだけ',
        ],
        'components/pager.blade.php' => [
            '$paginator->previousPageUrl()' => 'ページ送り（今の画面の別のページ）',
            '$paginator->url($page)'        => '同上',
            '$paginator->nextPageUrl()'     => '同上',
        ],
        'components/sidebar-item.blade.php' => [
            '$href' => '部品が呼び出し側の :href（サイドバーの route()・url()。呼び出し側で送り先として数えている）を出すだけ',
        ],
        'components/sort-bar.blade.php' => [
            '\App\Support\ListSort::clearUrl(request())' => '並び替えの解除（今の画面）',
        ],
        'components/sortable-th.blade.php' => [
            '\App\Support\ListSort::url(request(), $column, $sort, $first, $isDefault)' => '列の見出しの並び替え（今の画面）',
        ],
        'housing/_dashboard_contracted.blade.php' => [
            "\$it['detail_url']" => 'HousingDashboardController が組む建売・注文住宅の詳細（housing.properties.show・housing.custom-orders.show。画面と同じ住宅事業の門で、役割の門は無い）',
        ],
        'housing/contracts/index.blade.php' => [
            "\$c['detail_url']" => 'HsContractListController が組む契約の詳細（housing.contracts.show-building・show-custom-order。画面と同じ住宅事業の門で、役割の門は無い）',
        ],
        'layouts/app.blade.php' => [
            'route(Auth::user()->homeRouteName())' => 'パンくずの「ホーム」（その人のホーム。User::homeRouteName() が役割で選ぶ）',
        ],
        'realestate/_partials/_deletion_blockers.blade.php' => [
            "<x-department-link department=\":\$item['department']\"> \$item['url']" => 'DeletionBlockers が組む参照元の詳細。部品が項目の部署ごとに出し分ける（RealEstate の画面の回帰テストが守る）',
        ],
        'realestate/procurements/_lot_section.blade.php' => [
            "<x-department-link department=\":\$item['department']\"> \$item['url']" => '同上（区画の表の「紐づいているもの」）',
        ],
        'realestate/procurements/lots.blade.php' => [
            "<x-department-link department=\":\$item['department']\"> \$item['url']" => '同上（土地の区画管理の画面の「紐づいているもの」。_lot_section と同じ）',
        ],
        'realestate/procurements/_housing_links.blade.php' => [
            "<x-department-link department=\"housing\"> \$row['url']" => 'ProcurementController::housingLinkRows() が route() で組む建売・注文住宅の詳細（housing.properties.show・housing.custom-orders.show。役割の門は無く住宅事業の部署の門だけなので、部品が住宅事業で出し分ける。ProcurementHousingLinksTest が守る）',
        ],
        'realestate/procurements/index.blade.php' => [
            '$row->lotsUrl' => 'ProcurementListRow が組む区画の画面（realestate.procurements.show#lot・realestate.projects.lots。画面と同じ不動産の門で、役割の門は無い）',
            '$row->showUrl' => 'ProcurementListRow が組む詳細（realestate.procurements.show・realestate.projects.show。同上）',
        ],
        'realestate/projects/create.blade.php' => [
            '$backUrl' => 'ProjectController が route() で組む戻り先（仕入れ案件一覧か分譲地一覧。画面と同じ不動産の門で、役割の門は無い）',
        ],
        'tenant/area-buildings/show.blade.php' => [
            '$building->googleMapsUrl()' => 'Google マップ（アプリの外）',
        ],
        'tenant/contracts/revise.blade.php' => [
            '$backUrl' => '同じビューの @php で route() から組む戻り先（その route() を送り先として数えている）',
        ],
        'zeal/simulations/edit.blade.php' => [
            '$actualUrl' => '同じビューの @php で route() から組む表示の切り替え（その route() を送り先として数えている）',
            '$budgetUrl' => '同上',
        ],
        'zeal/simulations/show.blade.php' => [
            '$actualUrl'  => '同上',
            '$budgetUrl'  => '同上',
            '$compareUrl' => '同上',
        ],
    ];

    /** どの画面の木にも入らないビュー（ビュー => 理由）。ルートが描かないビュー（メール・PDF・エラー画面など）だけを載せる */
    private const NOT_A_PAGE = [
        'errors/419.blade.php'             => 'Laravel が 419（送信の鍵が合わない）のときに描くエラー画面（ルートは描かない）',
        'mail/approval-notice.blade.php'   => 'メール（ApprovalNoticeMail）',
        'mail/approval-reminder.blade.php' => 'メール（ApprovalReminderMail）',
        'mail/backup-failed.blade.php'     => 'メール（BackupFailedMail）',
        'mail/ops-test.blade.php'          => 'メール（OpsTestMail）',
        'mail/password-reissued.blade.php' => 'メール（PasswordReissuedMail）',
        'transactions/index.blade.php'     => 'TransactionController にルートが無い（使われていないコード。Property の DELETION_IGNORED_RELATIONS の注記と同じ）',
        'transactions/summary.blade.php'   => '同上',
    ];

    /** 狭いのに出し分けの印が無い送り先を認めるもの（ビュー => [ルート名 => 理由]）。目標 0 件（設計メモ 6.3 の 1） */
    private const NARROW_ALLOWED = [];

    /**
     * 拾えた数の下限（走査の空振りを止める）。2026-11-30 の実測: 画面（ルートとビューの組＋レイアウト）187・送り先 1,064・
     * 狭い送り先 300・印のある送り先 315・変数の送り先 38（送り先はビューと行とルートで数え、画面をまたいで重ねない）
     */
    private const MIN = [
        'pages'     => 180,
        'targets'   => 1000,
        'narrow'    => 280,
        'markers'   => 290,
        'variables' => 35,
    ];

    // ---------- 本体（全件分類） ----------

    public function test_every_narrow_target_is_behind_a_marker(): void
    {
        $views = self::scannedViews();
        $unreadable = [];
        $includes = [];
        foreach ($views as $view => $source) {
            $read = self::includesIn($source);
            foreach ($read['unreadable'] as $problem) {
                $unreadable[] = "{$view}:{$problem['line']} {$problem['text']}";
            }
            // ⚠ `approvals/` と SKIPPED_VIEWS は $views に無いのでたどらない（読み込む先が無いビューは Blade が落とすので数えない）
            $includes[$view] = array_values(array_filter($read['includes'], fn (array $include) => isset($views[$include['view']])));
        }

        $routes = $this->app['router']->getRoutes();
        $pages = [[
            'name' => '（レイアウト）',
            'view' => self::LAYOUT,
            'gate' => ['roles' => self::CORE, 'departments' => null, 'approvalAdmin' => false, 'approvalLaunched' => false],
            'department' => null,
        ]];
        // ⚠ GET だけでなく、ビューを描くすべての方式のルートを画面にする（取込の確認画面は POST の preview が描く）
        foreach ($routes as $route) {
            $read = self::routePages($route, $views);
            array_push($pages, ...$read['pages']);
            array_push($unreadable, ...$read['unreadable']);
        }

        $count = array_fill_keys(array_keys(self::MIN), 0);
        $count['pages'] = count($pages);
        $inTree = [];
        $reads = [];
        $seen = ['targets' => [], 'narrow' => [], 'markers' => [], 'variables' => []];
        $missing = [];
        $usedVariables = [];
        $usedAllowed = [];
        foreach ($pages as $page) {
            foreach (self::treeViews($page['view'], $includes) as [$view, $inherited]) {
                $inTree[$view] = true;
                $read = $reads["{$view}|{$page['department']}"] ??= self::targetsIn($views[$view], $page['department']);
                $variables = [];
                foreach ($read['unreadable'] as $problem) {
                    if (str_starts_with($problem['text'], '送り先を読めない: ')) {
                        $variables[] = ['expression' => substr($problem['text'], strlen('送り先を読めない: ')), 'line' => $problem['line']];
                    } else {
                        $unreadable[] = "{$view}:{$problem['line']} {$problem['text']}";
                    }
                }
                foreach ($read['targets'] as $target) {
                    if ($target['expression'] !== null) {
                        // <x-department-link> の中の変数は部品の部署ごと分類する（素の <a> に戻すと分類表に当たらず落ちる）
                        $prefix = $target['departmentLink'] !== null ? '<x-department-link department="' . implode(',', $target['departmentLink']) . '"> ' : '';
                        $variables[] = ['expression' => $prefix . $target['expression'], 'line' => $target['line']];
                    }
                }
                foreach ($variables as $variable) {
                    $seen['variables']["{$view}:{$variable['line']} {$variable['expression']}"] = true;
                    if (isset(self::VARIABLE_TARGETS[$view][$variable['expression']])) {
                        $usedVariables["{$view} {$variable['expression']}"] = true;
                    } else {
                        $missing[] = "{$view}:{$variable['line']} の変数の送り先 {$variable['expression']} が分類表（VARIABLE_TARGETS）に無い";
                    }
                }

                foreach ($read['targets'] as $target) {
                    if ($target['expression'] !== null) {
                        continue;
                    }
                    $where = "{$view}:{$target['line']}";
                    $targetRoute = $target['route'] !== null ? $routes->getByName($target['route']) : self::routeForPath($routes, $target['url']);
                    if ($targetRoute === null) {
                        $missing[] = "{$where} の送り先 " . ($target['route'] ?? $target['url']) . ' に当たるルートが無い';

                        continue;
                    }
                    $name = $targetRoute->getName() ?? $targetRoute->uri();
                    // 読み込む場所を囲む親の @if の印も効く（includesIn）
                    $target['markers'] = array_values(array_unique(array_merge($target['markers'], $inherited)));
                    $seen['targets']["{$where} {$name}"] = true;
                    if ($target['markers'] !== [] || $target['departmentLink'] !== null) {
                        $seen['markers']["{$where} {$name}"] = true;
                    }
                    $targetGate = self::gateOf($targetRoute);
                    $narrow = self::narrowness($page['gate'], $targetGate);
                    if ($narrow !== []) {
                        $seen['narrow']["{$where} {$name}"] = true;
                    }
                    $lacking = self::missingMarkers($narrow, $target, $targetGate);
                    if ($lacking === []) {
                        continue;
                    }
                    if (isset(self::NARROW_ALLOWED[$view][$name])) {
                        $usedAllowed["{$view} {$name}"] = true;

                        continue;
                    }
                    $missing[] = "{$where} {$name} は " . implode('・', $lacking) . " で狭いのに出し分けの印が無い（画面 {$page['name']}）";
                }
            }
        }
        foreach (['targets', 'narrow', 'markers', 'variables'] as $what) {
            $count[$what] = count($seen[$what]);
        }

        $notInTree = array_values(array_diff(array_keys($views), array_keys($inTree)));
        foreach ($notInTree as $view) {
            if (! isset(self::NOT_A_PAGE[$view])) {
                $missing[] = "{$view} はどの画面の木にも入らない（ルートが描かないビューなら NOT_A_PAGE に理由つきで載せる）";
            }
        }

        // 名指しの一覧を先に見る（印を外すと下限も割るので、下限を先に見ると場所が出ない）
        $this->assertSame([], array_values(array_unique($unreadable)), '画面・送り先を読めない書き方がある（推測せずに落とす）');
        $this->assertSame([], array_values(array_unique($missing)), '使えない人に送り先を出している（送り先と同じ判定の @if で包むか、<x-department-link> にする）');
        foreach (self::MIN as $what => $min) {
            $this->assertGreaterThanOrEqual($min, $count[$what], "拾えた数（{$what}）が下限を割った（走査が空振りしている）");
        }

        foreach (self::VARIABLE_TARGETS as $view => $entries) {
            foreach (array_keys($entries) as $expression) {
                $this->assertArrayHasKey("{$view} {$expression}", $usedVariables, "VARIABLE_TARGETS の「{$view} {$expression}」は当たらない（古い分類。外す）");
            }
        }
        foreach (array_keys(self::NOT_A_PAGE) as $view) {
            $this->assertArrayHasKey($view, $views, "NOT_A_PAGE の「{$view}」が無い（古い分類。外す）");
            $this->assertNotContains($view, array_keys($inTree), "NOT_A_PAGE の「{$view}」は画面の木に入っている（古い分類。外す）");
        }
        foreach (self::NARROW_ALLOWED as $view => $entries) {
            foreach (array_keys($entries) as $name) {
                $this->assertArrayHasKey("{$view} {$name}", $usedAllowed, "NARROW_ALLOWED の「{$view} {$name}」は当たらない（古い分類。外す）");
            }
        }
    }

    // ---------- 門の読み方 ----------

    public function test_samples_read_gates(): void
    {
        $routes = $this->app['router']->getRoutes();

        $this->assertSame(
            ['roles' => ['executive', 'manager'], 'departments' => ['housing'], 'approvalAdmin' => false, 'approvalLaunched' => false],
            self::gateOf($routes->getByName('housing.properties.create')),
        );

        // 引数の無い部署の門。部署は本文で受け取る（URL の先頭は api）
        $rank = self::gateOf($routes->getByName('api.customers.rank.update'));
        $this->assertSame(['executive', 'manager'], $rank['roles']);
        $this->assertNull($rank['departments']);

        $admin = self::gateOf($routes->getByName('approvals.admin.users.index'));
        $this->assertTrue($admin['approvalAdmin']);
        $this->assertFalse($admin['approvalLaunched']);
        $this->assertSame(self::CORE, $admin['roles']);

        // 実データの無い分かれ目
        $this->assertSame(
            ['roles' => self::CORE, 'departments' => null, 'approvalAdmin' => false, 'approvalLaunched' => false],
            self::gateOf($this->sampleRoute('x/y', [])),
            '門が無ければ基幹の 3 役割・部署は null',
        );
        $this->assertSame(['manager'], self::gateOf($this->sampleRoute('x', ['role:executive,manager', 'role:manager,staff']))['roles'], 'role: は積');
        $this->assertSame(
            ['realestate'],
            self::gateOf($this->sampleRoute('x', ['department.access:housing,realestate', 'department.access:realestate,tenant']))['departments'],
            '部署の門が 2 つなら積',
        );
        $this->assertSame(['tenant'], self::gateOf($this->sampleRoute('x/y', ['department.access'], 'tenant'))['departments'], '引数の無い門は defaults の部署');
        $this->assertSame(['realestate'], self::gateOf($this->sampleRoute('realestate/foo', ['department.access']))['departments'], '引数の無い門は URL の先頭の部署');
        $this->assertNull(self::gateOf($this->sampleRoute('api/foo', ['department.access']))['departments'], '部署が決まらなければ null');
        $this->assertSame(
            ['housing'],
            self::gateOf($this->sampleRoute('api/foo', ['department.access:housing', 'department.access']))['departments'],
            '決まらない引数の無い門は、ほかの部署の門を消さない',
        );
        $this->assertTrue(self::gateOf($this->sampleRoute('x', ['approval.launched']))['approvalLaunched']);
        $this->assertSame(['housing'], self::gateOf($this->sampleRoute('housing/x', ['department.access'], 'nope'))['departments'], 'defaults が部署でなければ URL の先頭');
        $this->assertSame(
            ['roles' => ['executive', 'manager'], 'departments' => ['housing', 'realestate'], 'approvalAdmin' => false, 'approvalLaunched' => false],
            self::gateOf($this->sampleRoute('x', ['role:executive, manager', 'department.access:housing, realestate'])),
            '区切りの空白は落とす',
        );
        $closure = $this->sampleRoute('x', ['role:manager']);
        $closure->action['middleware'][] = fn () => null;
        $this->assertSame(['manager'], self::gateOf($closure)['roles'], '文字でない門（クロージャ）は飛ばす');
    }

    // ---------- 狭さ ----------

    public function test_samples_judge_narrowness(): void
    {
        $housing = $this->gate(self::CORE, ['housing']);

        $this->assertSame(['role'], self::narrowness($housing, $this->gate(['executive', 'manager'], ['housing'])), '役割だけ');
        $this->assertSame(['department'], self::narrowness($housing, $this->gate(self::CORE, ['realestate'])), '部署だけ');
        $this->assertSame(['role', 'department'], self::narrowness($housing, $this->gate(['executive', 'manager'], ['realestate'])), '両方');
        $this->assertSame(['approval'], self::narrowness($housing, $this->gate(self::CORE, ['housing'], admin: true)), '決裁の管理者');
        $this->assertSame(['approval'], self::narrowness($housing, $this->gate(self::CORE, ['housing'], launched: true)), '使い始め');
        $this->assertSame([], self::narrowness($housing, $housing), '画面と同じ門は狭くない');
        $this->assertSame([], self::narrowness($this->gate(self::CORE, null, admin: true), $this->gate(self::CORE, null, admin: true)), '画面にも決裁の門がある');

        $this->assertSame([], self::narrowness($this->gate(['executive'], null), $this->gate(self::CORE, ['realestate'])), '経営層だけの画面から部署の門は狭くない');
        $this->assertSame(['role'], self::narrowness($this->gate(self::CORE, null), $this->gate(['executive'], ['housing'])), '両方で通る経営層でない役割が無ければ部署は見ない');
        $this->assertSame(['department'], self::narrowness($this->gate(self::CORE, null), $this->gate(self::CORE, ['housing'])), '部署の門の無い画面は全部署の人が開ける');
        $this->assertSame([], self::narrowness($housing, $this->gate(self::CORE, ['housing', 'realestate'])), '画面の部署が送り先の部署に入る');
        $this->assertSame([], self::narrowness($housing, $this->gate(self::CORE, null)), '送り先に部署の門が無い');
    }

    // ---------- 送り先と印 ----------

    #[DataProvider('targetSamples')]
    public function test_samples_read_targets(string $blade, ?string $department, array $targets, array $unreadableLines): void
    {
        $read = self::targetsIn($blade, $department);

        $this->assertSame($targets, $read['targets']);
        $this->assertSame($unreadableLines, array_column($read['unreadable'], 'line'), json_encode($read['unreadable'], JSON_UNESCAPED_UNICODE));
    }

    public static function targetSamples(): array
    {
        return [
            '役割の @if' => [
                "@if(auth()->user()->isManagerOrAbove())\n<a href=\"{{ route('a.b') }}\">x</a>\n@endif",
                null,
                [self::t('a.b', 2, ['role'])],
                [],
            ],
            '@unless・@else の枝・入れ子の和' => [
                implode("\n", [
                    '@unless(auth()->user()->isApprovalAdmin())',
                    "<a href=\"{{ route('c1.x') }}\">",
                    '@else',
                    "<a href=\"{{ route('c2.x') }}\">",
                    '@endunless',
                    '@if($user->isExecutive())',
                    "  @if(\$user->canAccessDepartment('x'))",
                    "    <a href=\"{{ route('c3.x') }}\">",
                    '  @endif',
                    '@elseif($canFoo)',
                    "  <a href=\"{{ route('c4.x') }}\">",
                    '@else',
                    "  <a href=\"{{ route('c5.x') }}\">",
                    '@endif',
                    "<a href=\"{{ route('c6.x') }}\">",
                ]),
                null,
                [
                    self::t('c1.x', 2, ['approval']),
                    self::t('c2.x', 4, ['approval']),
                    self::t('c3.x', 8, ['role', 'executive', 'department']),
                    self::t('c4.x', 11, ['role', 'department', 'approval']),
                    self::t('c5.x', 13, ['role', 'department', 'approval']),
                    self::t('c6.x', 15),
                ],
                [],
            ],
            '@php の印の変数（2 段・後ろで代入・部署の判定に入る isExecutive）' => [
                implode("\n", [
                    '@php',
                    '    $user = Auth::user();',
                    '    $isExecutive = $user->role->isExecutive();',
                    "    \$hasX = \$isExecutive || \$user->belongsToDepartment('x');",
                    '    $approvalPending = \App\Support\Approval\ApprovalMenu::pendingCount($user);',
                    '    $approvalsOpen = $approvalPending !== null;',
                    '    $deep = $isExecutive || $dep;',
                    '    $dep = $other;',
                    "    \$other = \$user->belongsToDepartment('z');",
                    '@endphp',
                    '@if($hasX)',
                    "<a href=\"{{ route('d1.x') }}\">",
                    '@endif',
                    '@if($approvalsOpen)',
                    "<a href=\"{{ route('d2.x') }}\">",
                    '@endif',
                    '@if($isExecutive)',
                    "<a href=\"{{ route('d3.x') }}\">",
                    '@endif',
                    '@if($candidate)',
                    "<a href=\"{{ route('d4.x') }}\">",
                    '@endif',
                    '@if($deep)',
                    "<a href=\"{{ route('d5.x') }}\">",
                    '@endif',
                    '@if($user->isExecutive() && $user->belongsToDepartment(\'x\'))',
                    "<a href=\"{{ route('d6.x') }}\">",
                    '@endif',
                    '@if(\App\Support\Approval\LaunchState::opensFor($user))',
                    "<a href=\"{{ route('d7.x') }}\">",
                    '@endif',
                    '@php $unreadNotices = \App\Support\Approval\ApprovalMenu::unreadNotices($user); @endphp',
                    '@if($unreadNotices !== null)',
                    "<a href=\"{{ route('d8.x') }}\">",
                    '@endif',
                ]),
                null,
                [
                    self::t('d1.x', 12, ['department']),
                    self::t('d2.x', 15, ['approval']),
                    self::t('d3.x', 18, ['role', 'executive']),
                    self::t('d4.x', 21),
                    self::t('d5.x', 24, ['department']),
                    self::t('d6.x', 27, ['role', 'executive', 'department']),
                    self::t('d7.x', 30, ['approval']),
                    self::t('d8.x', 34, ['approval']),
                ],
                [],
            ],
            '経営層だけの印（@if の最初の枝・&& だけ）と、役割の印にとどめる形' => [
                implode("\n", [
                    '@if(auth()->user()->role->isExecutive() && $x)',
                    "<a href=\"{{ route('e1.x') }}\">",
                    '@endif',
                    '@if($user->isExecutive() || $user->isManagerOrAbove())',
                    "<a href=\"{{ route('e2.x') }}\">",
                    '@endif',
                    '@if(! $user->isExecutive())',
                    "<a href=\"{{ route('e3.x') }}\">",
                    '@endif',
                    '@unless($user->isExecutive())',
                    "<a href=\"{{ route('e4.x') }}\">",
                    '@endunless',
                    '@if($user->isExecutive())',
                    '@else',
                    "<a href=\"{{ route('e5.x') }}\">",
                    '@endif',
                    '@if($user->isExecutive() ? $a : $b)',
                    "<a href=\"{{ route('e6.x') }}\">",
                    '@endif',
                    '@php $notExecutive = ! $user->isExecutive(); $either = $user->isExecutive() or $x; @endphp',
                    '@if($notExecutive)',
                    "<a href=\"{{ route('e7.x') }}\">",
                    '@endif',
                    '@if($either)',
                    "<a href=\"{{ route('e8.x') }}\">",
                    '@endif',
                    '@if($user->isManagerOrAbove())',
                    "<a href=\"{{ route('e9.x') }}\">",
                    '@endif',
                    '@if($user->isExecutive() > 0)',
                    "<a href=\"{{ route('e10.x') }}\">",
                    '@endif',
                    '@if($user->isExecutive() < 1)',
                    "<a href=\"{{ route('e11.x') }}\">",
                    '@endif',
                    '@if($user->isExecutive() XOR $x)',
                    "<a href=\"{{ route('e12.x') }}\">",
                    '@endif',
                    // 同じ名前への代入のどれかが経営層だけでなければ役割の印にとどめる。すべてなら経営層だけのまま
                    '@php $show = $user->isExecutive(); $show = $show || $user->isManagerOrAbove(); @endphp',
                    '@php $maybe = $user->isExecutive(); if ($x) { $maybe = true; } @endphp',
                    '@php $only = $user->isExecutive(); $only = auth()->user()->role->isExecutive(); @endphp',
                    '@if($show)',
                    "<a href=\"{{ route('e13.x') }}\">",
                    '@endif',
                    '@if($maybe)',
                    "<a href=\"{{ route('e14.x') }}\">",
                    '@endif',
                    '@if($only)',
                    "<a href=\"{{ route('e15.x') }}\">",
                    '@endif',
                ]),
                null,
                [
                    self::t('e1.x', 2, ['role', 'executive']),
                    self::t('e2.x', 5, ['role']),
                    self::t('e3.x', 8, ['role']),
                    self::t('e4.x', 11, ['role']),
                    self::t('e5.x', 15, ['role']),
                    self::t('e6.x', 18, ['role']),
                    self::t('e7.x', 22, ['role']),
                    self::t('e8.x', 25, ['role']),
                    self::t('e9.x', 28, ['role']),
                    self::t('e10.x', 31, ['role']),
                    self::t('e11.x', 34, ['role']),
                    self::t('e12.x', 37, ['role']),
                    self::t('e13.x', 43, ['role']),
                    self::t('e14.x', 46, ['role']),
                    self::t('e15.x', 49, ['role', 'executive']),
                ],
                [],
            ],
            'コメント・<script>・JS の属性・@{{ ・地の文は拾わない' => [
                implode("\n", [
                    "{{-- route('c.d') --}}",
                    "<script>fetch(\"{{ route('e.f') }}\")</script>",
                    "<div x-data=\"f('{{ route('g.h') }}')\" @click=\"go('{{ route('i.j') }}')\" x-on:change=\"h('{{ route('i2.j') }}')\" onclick=\"location.href='{{ route('i3.j') }}'\" :class=\"'{{ route('i4.j') }}'\"></div>",
                    "<x-foo x-data=\"{ u: '{{ route('i5.j') }}' }\" ::href=\"'{{ route('i6.j') }}'\" @click=\"go('{{ route('i9.j') }}')\"></x-foo>",
                    "@{{ route('i7.j') }}",
                    "<p>route('i8.j')</p>",
                    "<script>\n@json(route('ia.j'))\n</script>",
                    "<div x-data=\"{{ '>' }}\" @click=\"go('{{ route('ib.j') }}')\"></div>",
                    "<script>var s = '<a href=\"{{ \$url }}\">';</script>",
                    "<p>{{ \$request->route('id') }} {{ \\URL::url('/z') }} {{ myurl('/z') }} {{ \$route('n') }}</p>",
                    // echo の中の引用符・directive の引数の中の > でタグの読み取りが崩れない（伏せてから読む）
                    "<div x-data=\"{{ '\"' }}\" @click=\"go('{{ route('ic.j') }}')\"></div>",
                    "<option @selected(\$a > 1) @click=\"go('{{ route('id.j') }}')\"></option>",
                    // 単引用符の属性
                    "<div x-data='{ u: \"{{ route(\"ie.j\") }}\" }'></div>",
                ]),
                null,
                [],
                [],
            ],
            '@php の中は数え、PHP の if は印にしない' => [
                implode("\n", [
                    "@php \$u = route('k.l'); @endphp",
                    '@if(auth()->user()->isManagerOrAbove())',
                    "@php \$v = route('k.m'); @endphp",
                    '@endif',
                    '@php',
                    "    // route('k.c') はコメントなので数えない",
                    "    if (\$user->isManagerOrAbove()) { \$w = route('k.n'); }",
                    '@endphp',
                    "@php(\$z = url('/k/o'))",
                ]),
                null,
                [
                    self::t('k.l', 1),
                    self::t('k.m', 3, ['role']),
                    self::t('k.n', 7),
                    self::t(null, 9, url: '/k/o'),
                ],
                [],
            ],
            // Blade と同じく @@php は PHP のかたまりでない（地の文字）。⚠ @php(…) のあとに @endphp があると、Blade も読み手も
            // そこまでを 1 つのかたまりにする（BladeCompiler::storePhpBlocks と同じ正規表現）
            '@@php は PHP のかたまりでない' => [
                "@@php \$y = route('k.z'); @@endphp\n<a href=\"{{ route('k.y') }}\">",
                null,
                [self::t('k.y', 2)],
                [],
            ],
            '名前を部署で組む' => [
                implode("\n", [
                    "<a href=\"{{ route(\"{\$department}.m.n\") }}\">",
                    "<a href=\"{{ route(\$department . '.m.o', \$x) }}\">",
                    "<a href=\"{{ route(\$department.'.m.p') }}\">",
                    "<a href=\"{{ url(\$department . '/customers') }}\">",
                    "<a href=\"{{ route(\"plain.double\") }}\">",
                ]),
                'realestate',
                [
                    self::t('realestate.m.n', 1),
                    self::t('realestate.m.o', 2),
                    self::t('realestate.m.p', 3),
                    self::t(null, 4, url: '/realestate/customers'),
                    self::t('plain.double', 5),
                ],
                [],
            ],
            '名前を部署で組むのに部署が決まらない' => [
                "<a href=\"{{ route(\"{\$department}.m.n\") }}\">\n<a href=\"{{ route(\$department . '.m.o') }}\">",
                null,
                [],
                [1, 2],
            ],
            '<x-department-link>' => [
                implode("\n", [
                    "<x-department-link department=\"housing,realestate\" :href=\"route('o.p')\">x</x-department-link>",
                    "<x-department-link department=\"realestate\" href=\"{{ route('o.q') }}\">y</x-department-link>",
                    "<x-department-link :department=\"\$item['department']\" :href=\"\$item['url']\">z</x-department-link>",
                    "<x-department-link :department=\"\$item['department']\" :href=\"route('o.r')\">w</x-department-link>",
                    "<a href=\"{{ route('o.s') }}\">plain</a>",
                    "<x-department-link href=\"{{ route('o.t') }}\">v</x-department-link>",
                    '<x-department-link department="realestate" :href="$url">u</x-department-link>',
                ]),
                null,
                [
                    self::t('o.p', 1, link: ['housing', 'realestate']),
                    self::t('o.q', 2, link: ['realestate']),
                    self::t(null, 3, link: [":\$item['department']"], expression: "\$item['url']"),
                    self::t('o.r', 4, link: [":\$item['department']"]),
                    self::t('o.s', 5),
                    self::t('o.t', 6),
                    self::t(null, 7, link: ['realestate'], expression: '$url'),
                ],
                [4, 6],
            ],
            '変数の送り先・部品の属性・Alpine の :href' => [
                implode("\n", [
                    "<a href=\"{{ \$item['url'] }}\">a</a>",
                    '<form action="{{ $action }}" method="POST">',
                    '<a href="{!! $raw !!}">',
                    '<a href="{{ url()->previous() }}">',
                    '<a href="mailto:{{ $email }}">',
                    "<a href=\"{{ \$canEdit ? route('v.w') : '#' }}\">",
                    "<x-form-actions :cancel-url=\"route('v.x')\" />",
                    '<x-delete-confirm-modal :action="$deleteUrl" />',
                    '<x-foo :href="someHelper()" />',
                    '<a :href="drawing.file_path"></a>',
                    "<a :href=\"'{{ route('v.y') }}/' + id\"></a>",
                    "<a x-bind:href=\"'{{ route('v.z') }}?d=' + d\"></a>",
                    "@include('a.b', ['u' => route('v.u')])",
                    '<a href="{{ route($name) }}">',
                    "<a href=\"{!! route('v.r') !!}\">",
                    "<form :action=\"'{{ url('/f/a') }}/' + id\"></form>",
                    "<form x-bind:action=\"'{{ route('f.b') }}'\"></form>",
                    "<a href='{{ \$single }}'>",
                ]),
                null,
                [
                    self::t(null, 1, expression: "\$item['url']"),
                    self::t(null, 2, expression: '$action'),
                    self::t(null, 3, expression: '$raw'),
                    self::t(null, 4, expression: 'url()->previous()'),
                    self::t('v.w', 6),
                    self::t('v.x', 7),
                    self::t(null, 8, expression: '$deleteUrl'),
                    self::t('v.y', 11),
                    self::t('v.z', 12),
                    self::t('v.u', 13),
                    self::t('v.r', 15),
                    self::t(null, 16, url: '/f/a'),
                    self::t('f.b', 17),
                    self::t(null, 18, expression: '$single'),
                ],
                [9, 14],
            ],
            // 地の文字で書いた自社のパス（`/` で始まる・地の文字のあとに `{{`）は読めない書き方として落とす（黙って見落とさない）。
            // ページの中（`#`）・mailto:・tel:・javascript:・ほかのサイト（http(s)://・//）・空は送り先でないので見ない
            '地の文字の送り先' => [
                implode("\n", [
                    '<a href="/admin/users">a</a>',
                    '<a href="/x/{{ $id }}">b</a>',
                    '<form action="/f/{{ $id }}/edit" method="POST">',
                    '<a href="x/{{ $id }}">c</a>',
                    "<a href='/y'>d</a>",
                    '<x-foo href="/z" />',
                    '<a href="#lot-{{ $id }}">e</a>',
                    '<a href="mailto:{{ $m }}">f</a>',
                    '<a href="tel:{{ $t }}">g</a>',
                    '<a href="https://example.com">h</a>',
                    '<a href="http://example.com/{{ $p }}">i</a>',
                    '<a href="javascript:void(0)">j</a>',
                    '<a href="#">k</a>',
                    '<a href="">l</a>',
                    '<form action="" method="GET">',
                    '<a href="//cdn.example.com/x">m</a>',
                    "<a :href=\"'/x/' + id\">n</a>",
                ]),
                null,
                [],
                [1, 2, 3, 4, 5, 6],
            ],
            '@else の相手になるほかの条件の directive' => [
                implode("\n", [
                    '@if(auth()->user()->isManagerOrAbove())',
                    '  @auth',
                    '  x',
                    '  @endauth',
                    "  @error('f') <span>{{ \$message }}</span> @enderror",
                    '  @forelse($a as $b) {{ $b }} @empty none @endforelse',
                    "  @hasSection('t') t @endif",
                    "  @isset(\$canShow) y @else <a href=\"{{ route('s.a') }}\">a</a> @endisset",
                    "  <a href=\"{{ route('s.b') }}\">b</a>",
                    '@endif',
                    "<a href=\"{{ route('s.c') }}\">c</a>",
                ]),
                null,
                [
                    self::t('s.a', 8, ['role']),
                    self::t('s.b', 9, ['role']),
                    self::t('s.c', 11),
                ],
                [],
            ],
            '条件の directive の開きと閉じ（どれも 1 つずつ組になる）・@@if・@php の中の文字' => [
                implode("\n", [
                    '@if(auth()->user()->isManagerOrAbove())',
                    '@isset($a) @endisset',
                    '@empty($a) @endempty',
                    '@auth @endauth',
                    '@guest @endguest',
                    "@can('x') @endcan",
                    "@cannot('x') @endcannot",
                    "@canany(['x']) @endcanany",
                    "@env('local') @endenv",
                    '@production @endproduction',
                    "@error('f') @enderror",
                    "@session('k') @endsession",
                    "@hasSection('t') @endif",
                    "@sectionMissing('t') @endif",
                    "@@if(\$canX) {{ '@endif' }}",
                    "@php \$s = '@if(\$canX)'; @endphp",
                    "<a href=\"{{ route('z.a') }}\">",
                    '@endif',
                    "<a href=\"{{ route('z.b') }}\">",
                ]),
                null,
                [
                    self::t('z.a', 17, ['role']),
                    self::t('z.b', 19),
                ],
                [],
            ],
            '閉じる相手の無い・閉じていない @if・相手の無い @elseif' => [
                implode("\n", [
                    '@endif',
                    '@elseif($canStray)',
                    "<a href=\"{{ route('u.z') }}\">",
                    '@if($x)',
                    "<a href=\"{{ route('u.a') }}\">",
                    '@if($y)',
                ]),
                null,
                [self::t('u.z', 3), self::t('u.a', 5)],
                [1, 2, 4, 6],
            ],
            '閉じていない呼び出し' => [
                implode("\n", [
                    "<a href=\"{{ route('x.y' }}\">",
                    "<a href=\"{{ url('/p' }}\">",
                    "<a href=\"{{ route(\"{\$prefix}.x\") }}\">",
                    "@include('a', ['x' => 1]",
                ]),
                'realestate',
                [],
                [1, 2, 3, 4],
            ],
            'url の形' => [
                implode("\n", [
                    "<a href=\"{{ url('admin/users') }}\">",
                    "<a href=\"{{ url('/zeal/x?y=1') }}\">",
                    "<a href=\"{{ url('https://example.com/') }}\">",
                    "<a href=\"{{ url(\$base . '/x') }}\">",
                    "<a href=\"{{ url('//cdn.example.com/x') }}\">",
                    "<a href=\"{{ url('/a\\'b') }}\">",
                    "<a href=\"{{ route(\"m.\\x6e\") }}\">",
                    "<a href=\"{{ url('/a,b)c', ['q' => 1]) }}\">",
                ]),
                null,
                [
                    self::t(null, 1, url: '/admin/users'),
                    self::t(null, 2, url: '/zeal/x?y=1'),
                    self::t(null, 8, url: '/a,b)c'),
                ],
                [3, 4, 5, 6, 7],
            ],
        ];
    }

    public function test_samples_read_marker_variables(): void
    {
        $vars = self::markerVariables(implode("\n", [
            '@php',
            '    $user = Auth::user();',
            '    $isExecutive = $user->role->isExecutive();',
            "    \$hasX = \$isExecutive || \$user->belongsToDepartment('x');",
            '    $mixed = $hasX && $user->isManagerOrAbove();',
            '    $fromCan = $canEdit;',
            '    // $commented = $user->isApprovalAdmin();',
            '    $same = $a == $user->isExecutive();',
            '    foreach ($list as $key => $canDo) {}',
            '    $closure = function () { $a = 1; return auth()->user()->isExecutive(); };',
            '    \App\Foo::$static = $user->isExecutive();',
            '    $this->$dyn = $user->isExecutive();',
            '    $fake = helperisExecutive();',
            "    \$quoted = 'a;b' . \$user->isExecutive();",
            '    $doc = 1; /** $doc = $user->isApprovalAdmin(); */',
            '@endphp',
            '@php($short = $user->isApprovalAdmin())',
        ]));

        $this->assertSame([
            'closure'     => ['role', 'executive'],
            'fromCan'     => ['role', 'department', 'approval'],
            'hasX'        => ['department'],
            'isExecutive' => ['role', 'executive'],
            'mixed'       => ['role', 'department'],
            'quoted'      => ['role', 'executive'],
            'same'        => ['role'],
            'short'       => ['approval'],
        ], $vars);

        // 実際のサイドバー（設計メモ 6.3 の 2・計画で決めたこと 6 の例）
        $sidebar = self::markerVariables(file_get_contents(resource_path('views/layouts/partials/sidebar.blade.php')));
        $this->assertSame(['role', 'executive'], $sidebar['isExecutive']);
        $this->assertSame(['role'], $sidebar['isManagerOrAbove']);
        $this->assertSame(['department'], $sidebar['hasZealAccess']);
        $this->assertSame(['approval'], $sidebar['isApprovalAdmin']);
        $this->assertSame(['approval'], $sidebar['approvalPending']);
        $this->assertSame(['approval'], $sidebar['approvalsOpen']);
        $this->assertArrayNotHasKey('user', $sidebar);
    }

    // ---------- 狭い送り先に要る印（Task 10 の判定） ----------

    public function test_samples_require_markers(): void
    {
        $realestate = $this->gate(self::CORE, ['realestate']);

        $this->assertSame(['role'], self::missingMarkers(['role'], self::t('x', 1, ['department']), $realestate), '役割で狭いのに部署の印だけ');
        $this->assertSame(['department'], self::missingMarkers(['department'], self::t('x', 1, link: ['housing']), $realestate), '部署で狭いのに部品の部署が違う');
        $this->assertSame([], self::missingMarkers(['department'], self::t('x', 1, link: ['realestate']), $realestate), '部品の部署が送り先と同じ');
        $this->assertSame([], self::missingMarkers(['department'], self::t('x', 1, ['department']), $realestate), '部署の印');
        $this->assertSame([], self::missingMarkers(['department'], self::t('x', 1, ['role', 'executive']), $realestate), '経営層だけの印は部署の狭さも満たす（CheckDepartmentAccess が経営層を通す）');
        $this->assertSame(['department'], self::missingMarkers(['role', 'department'], self::t('x', 1, ['role']), $realestate), '経営層だけでない役割の印は部署の狭さを満たさない');
        $this->assertSame(['approval'], self::missingMarkers(['approval'], self::t('x', 1, ['role', 'executive']), $realestate), '経営層だけの印は決裁の狭さを満たさない');
        $this->assertSame(['department'], self::missingMarkers(['department'], self::t('x', 1, ['role', 'executive'], link: ['housing']), $realestate), '部品の部署が違えば経営層だけの印でも落とす');
        $this->assertSame([], self::missingMarkers(['role', 'department'], self::t('x', 1, ['role'], link: ['realestate']), $realestate), '役割の印と部品');
        $this->assertSame(['role'], self::missingMarkers(['role', 'department'], self::t('x', 1, link: ['realestate']), $realestate), '部品は役割の印にならない');
        $this->assertSame([], self::missingMarkers(['approval'], self::t('x', 1, ['approval']), $realestate), '決裁の印');
        $this->assertSame(['approval'], self::missingMarkers(['approval'], self::t('x', 1, ['role', 'department']), $realestate), '決裁で狭いのに役割と部署の印だけ');
        $this->assertSame(['department'], self::missingMarkers([], self::t('x', 1, link: ['housing']), $realestate), '狭くなくても部品の部署が違えば落とす（設計メモ 6.3 の 3）');
        $this->assertSame(['department'], self::missingMarkers([], self::t('x', 1, link: ['realestate']), $this->gate(self::CORE, null)), '部署の門の無い送り先を部品で包む');
        $this->assertSame(['department'], self::missingMarkers([], self::t('x', 1, link: []), $this->gate(self::CORE, null)), '部品の部署が空（department=""）なら、部署の門の無い送り先とも一致しない');
        $this->assertSame(
            [],
            self::missingMarkers(['department'], self::t('x', 1, link: ['realestate', 'housing', 'realestate']), $this->gate(self::CORE, ['housing', 'realestate'])),
            '部品の部署は集合として比べる（並びと重なりを問わない）',
        );
    }

    // ---------- 読み込み（画面の木） ----------

    public function test_samples_read_includes(): void
    {
        $read = self::includesIn(implode("\n", [
            "@include('a.one')",                                                                  // 1
            "@include('a.two', ['x' => route('ignored.here')])",                                  // 2
            "@include(Auth::user()->isApprovalOnly() ? 'a.left' : 'a.right')",                    // 3
            '@if(auth()->user()->role->isManagerOrAbove())',                                       // 4
            "    @include('a.inner')",                                                             // 5
            '    <x-pager :paginator="$p" />',                                                     // 6
            '@endif',                                                                              // 7
            "{{-- @include('a.comment') --}}",                                                     // 8
            "@@include('a.escaped')",                                                              // 9
            '@include($name)',                                                                     // 10
            "@includeIf('a.maybe')",                                                               // 11
            '<x-dynamic-component :component="$c" />',                                             // 12
            "@include(request()->is('x') ? 'a.q' : 'a.r')",                                        // 13
            "@include(\"a.double\")",                                                              // 14
            '@php $canSee = $user->isExecutive(); @endphp',                                        // 15
            '@if($canSee)',                                                                        // 16
            "    @include('a.can')",                                                               // 17
            '@endif',                                                                              // 18
            "@each('a.item', \$items, 'item')",                                                    // 19
        ]));

        $this->assertSame([
            ['view' => 'a/one.blade.php', 'line' => 1, 'markers' => []],
            ['view' => 'a/two.blade.php', 'line' => 2, 'markers' => []],
            ['view' => 'a/left.blade.php', 'line' => 3, 'markers' => []],
            ['view' => 'a/right.blade.php', 'line' => 3, 'markers' => []],
            ['view' => 'a/inner.blade.php', 'line' => 5, 'markers' => ['role']],
            ['view' => 'components/pager.blade.php', 'line' => 6, 'markers' => ['role']],
            ['view' => 'a/double.blade.php', 'line' => 14, 'markers' => []],
            ['view' => 'a/can.blade.php', 'line' => 17, 'markers' => ['role', 'executive', 'department', 'approval']],
        ], $read['includes'], '3 行目の三項演算は両方・4〜7 行目は @if の印・17 行目は @php の印の変数');
        $this->assertSame([10, 11, 12, 13, 19], array_column($read['unreadable'], 'line'), json_encode($read['unreadable'], JSON_UNESCAPED_UNICODE));
    }

    public function test_samples_walk_trees_with_inherited_markers(): void
    {
        $includes = [
            'page.blade.php'  => [
                ['view' => 'child.blade.php', 'line' => 1, 'markers' => []],
                ['view' => 'child.blade.php', 'line' => 5, 'markers' => ['role']],
            ],
            'child.blade.php' => [
                ['view' => 'leaf.blade.php', 'line' => 2, 'markers' => ['department']],
                ['view' => 'page.blade.php', 'line' => 3, 'markers' => []],
            ],
        ];

        $this->assertSame([
            ['page.blade.php', []],
            ['child.blade.php', []],
            ['child.blade.php', ['role']],
            ['leaf.blade.php', ['department']],
            ['leaf.blade.php', ['department', 'role']],
            ['page.blade.php', ['role']],
        ], self::treeViews('page.blade.php', $includes), '同じビューでも、たどってきた印が違えば別に見る（輪になっても止まる）');
    }

    // ---------- 画面（ルートが描くビュー） ----------

    public function test_samples_read_rendered_views(): void
    {
        $body = implode("\n", [
            "return view('a.list', compact('x'));",
            "return view(\"{\$department}.b\");",
            "return view(\$department . '.c');",
            "return response()->view('a.response');",
            "// return view('a.comment');",
            '/** view(\'a.doc\') */',
            '$this->preview($request);',
            'return view($name);',
            'return view();',
        ]);

        $this->assertSame(
            ['views' => ['a/list.blade.php', 'housing/b.blade.php', 'housing/c.blade.php', 'a/response.blade.php'], 'unreadable' => ['描くビューを読めない: view($name)', '描くビューを読めない: view()']],
            self::viewsRenderedBy($body, 'housing'),
        );
        $this->assertSame(
            ['views' => ['a/list.blade.php', 'a/response.blade.php'], 'unreadable' => ['描くビューを読めない: view("{$department}.b")', "描くビューを読めない: view(\$department . '.c')", '描くビューを読めない: view($name)', '描くビューを読めない: view()']],
            self::viewsRenderedBy($body, null),
            '部署が決まらなければ、部署で組む名前は読めない',
        );
    }

    public function test_samples_match_pages_and_paths(): void
    {
        $routes = $this->app['router']->getRoutes();

        $this->assertSame('login', self::routeForPath($routes, '/login?next=1#top')?->getName(), 'クエリ文字列と # から後ろは落として当てる');
        $this->assertSame('housing.properties.show', self::routeForPath($routes, '/housing/properties/1')?->getName());
        $this->assertNull(self::routeForPath($routes, '/no-such-page'), '当たるルートが無ければ null');

        $this->assertSame('housing', self::pageDepartment($routes->getByName('housing.properties.index')), 'URL の先頭の部署');
        $this->assertNull(self::pageDepartment($routes->getByName('admin.users.index')), '先頭が部署でなければ null');
        $this->assertSame('tenant', self::pageDepartment($this->sampleRoute('api/x', [], 'tenant')), '先頭が部署でなければ defaults の department');
        $this->assertSame('housing', self::pageDepartment($this->sampleRoute('housing/x', [], 'tenant')), 'URL の先頭が先');
    }

    public function test_samples_read_route_pages(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('tenant.area-buildings.index');

        $read = self::routePages($route, ['tenant/area-buildings/index.blade.php' => '']);
        $this->assertSame([], $read['unreadable']);
        $this->assertSame([['tenant.area-buildings.index', 'tenant/area-buildings/index.blade.php', 'tenant']], array_map(
            fn (array $page) => [$page['name'], $page['view'], $page['department']],
            $read['pages'],
        ), 'コントローラのメソッドが描くビューが画面になる');

        $missing = self::routePages($route, []);
        $this->assertSame([], $missing['pages']);
        $this->assertCount(1, $missing['unreadable']);
        $this->assertStringContainsString('描くビュー tenant/area-buildings/index.blade.php が無い', $missing['unreadable'][0]);

        $renders = (new Route(['GET'], 'probe/renders', fn () => view('a.b')))->name('probe.renders');
        $this->assertSame(['pages' => [], 'unreadable' => ['probe.renders: view( を持つクロージャのルート']], self::routePages($renders, ['a/b.blade.php' => '']));

        $plain = (new Route(['GET'], 'probe/plain', fn () => redirect('/')))->name('probe.plain');
        $this->assertSame(['pages' => [], 'unreadable' => []], self::routePages($plain, []), 'view( の無いクロージャは画面でも読めない書き方でもない');

        $array = (new Route(['GET'], 'probe/array', fn () => null))->name('probe.array')->setAction(['uses' => ['Foo', 'bar'], 'as' => 'probe.array']);
        $this->assertSame(['pages' => [], 'unreadable' => ['probe.array: アクションを読めない']], self::routePages($array, []));
    }

    // ---------- 見本の組み立て ----------

    /** @return array{route: ?string, url: ?string, expression: ?string, line: int, markers: list<string>, departmentLink: ?list<string>} */
    private static function t(?string $route, int $line, array $markers = [], ?array $link = null, ?string $url = null, ?string $expression = null): array
    {
        return ['route' => $route, 'url' => $url, 'expression' => $expression, 'line' => $line, 'markers' => $markers, 'departmentLink' => $link];
    }

    private function gate(array $roles, ?array $departments, bool $admin = false, bool $launched = false): array
    {
        return ['roles' => $roles, 'departments' => $departments, 'approvalAdmin' => $admin, 'approvalLaunched' => $launched];
    }

    private function sampleRoute(string $uri, array $middleware, ?string $department = null): Route
    {
        $route = (new Route(['GET'], $uri, fn () => null))->middleware($middleware);
        if ($department !== null) {
            $route->defaults('department', $department);
        }

        return $route;
    }

    // ---------- 本体の部品 ----------

    /** @return array<string, string> views からの相対パス => 中身（`approvals/` と SKIPPED_VIEWS を除く） */
    private static function scannedViews(): array
    {
        $root = resource_path('views') . '/';
        $views = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $view = substr($file->getPathname(), strlen($root));
            if (str_ends_with($view, '.blade.php') && ! str_starts_with($view, 'approvals/') && ! in_array($view, self::SKIPPED_VIEWS, true)) {
                $views[$view] = file_get_contents($file->getPathname());
            }
        }
        ksort($views);

        return $views;
    }

    /**
     * ルートが描く画面（ルートのアクションのメソッドの本体の view(）。`approvals/` のビューは外す。描くビューが無い・アクションを
     * 読めない・view( を持つクロージャは unreadable（クロージャは部署も門も読み手に読ませないので推測しない）。
     * ⚠ ルートのアクションでない手助けのメソッドが描くビューは画面に数えない（今は ScheduleStepController@ganttHtml だけ。
     *   そのビューはほかの画面の木に入る）。
     *
     * @param  array<string, string>  $views  scannedViews()
     * @return array{pages: list<array{name: string, view: string, gate: array, department: ?string}>, unreadable: list<string>}
     */
    private static function routePages(Route $route, array $views): array
    {
        $label = $route->getName() ?? implode('|', $route->methods()) . ' ' . $route->uri();
        $uses = $route->getAction('uses');
        if ($uses instanceof \Closure) {
            $function = new \ReflectionFunction($uses);
            $read = self::viewsRenderedBy(self::linesOf($function->getFileName(), $function->getStartLine(), $function->getEndLine()), null);

            return ['pages' => [], 'unreadable' => $read['views'] !== [] || $read['unreadable'] !== [] ? ["{$label}: view( を持つクロージャのルート"] : []];
        }
        if (! is_string($uses) || ! str_contains($uses, '@')) {
            return ['pages' => [], 'unreadable' => ["{$label}: アクションを読めない"]];
        }
        [$class, $method] = explode('@', $uses, 2);
        $reflection = new \ReflectionMethod($class, $method);
        $department = self::pageDepartment($route);
        $read = self::viewsRenderedBy(self::linesOf($reflection->getFileName(), $reflection->getStartLine(), $reflection->getEndLine()), $department);
        $pages = [];
        $unreadable = [];
        foreach ($read['unreadable'] as $problem) {
            $unreadable[] = "{$label}（{$uses}）: {$problem}";
        }
        foreach ($read['views'] as $view) {
            if (str_starts_with($view, 'approvals/')) {
                continue;
            }
            if (! isset($views[$view])) {
                $unreadable[] = "{$label}（{$uses}）: 描くビュー {$view} が無い";

                continue;
            }
            $pages[] = ['name' => $label, 'view' => $view, 'gate' => self::gateOf($route), 'department' => $department];
        }

        return ['pages' => $pages, 'unreadable' => $unreadable];
    }

    /**
     * メソッド（クロージャ）の本体から描くビュー。`view('a.b')`・`view("{$department}.b")`・`view($department . '.b')`・
     * `response()->view('a.b')`。PHP のコメントは読まない。名前を読めない書き方は unreadable。
     *
     * @return array{views: list<string>, unreadable: list<string>}
     */
    private static function viewsRenderedBy(string $body, ?string $department): array
    {
        $code = '';
        foreach (\PhpToken::tokenize('<?php ' . $body) as $token) {
            $code .= in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? preg_replace('/[^\n]/', ' ', $token->text) : $token->text;
        }
        $views = [];
        $unreadable = [];
        preg_match_all('/(?<![\w$:])view\s*\(/', $code, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$hit, $at]) {
            $argument = self::visibleFirstArgument($code, $at + strlen($hit) - 1);
            $name = $argument === null || trim($argument) === '' ? null : self::visibleResolve($argument, $department);
            if ($name === null) {
                $unreadable[] = '描くビューを読めない: view(' . trim((string) $argument) . ')';

                continue;
            }
            $views[] = str_replace('.', '/', $name) . '.blade.php';
        }

        return ['views' => array_values(array_unique($views)), 'unreadable' => $unreadable];
    }

    private static function linesOf(string $file, int $start, int $end): string
    {
        return implode('', array_slice(file($file), $start - 1, $end - $start + 1));
    }

    /** 画面のルートの部署（URL の先頭。resolveDepartment() と同じ。無ければ defaults の department） */
    private static function pageDepartment(Route $route): ?string
    {
        foreach ([explode('/', trim($route->uri(), '/'))[0], $route->defaults['department'] ?? null] as $code) {
            if (is_string($code) && in_array($code, self::VISIBLE_DEPARTMENTS, true)) {
                return $code;
            }
        }

        return null;
    }

    /** url('/パス') の送り先の GET のルート（クエリ文字列と `#` から後ろは落とす） */
    private static function routeForPath(\Illuminate\Routing\RouteCollectionInterface $routes, string $path): ?Route
    {
        try {
            return $routes->match(\Illuminate\Http\Request::create(preg_replace('/[?#].*$/s', '', $path), 'GET'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 画面の木のビューと、そこまでの読み込む場所を囲む印の和（`@include`・`<x-…>` でたどる。いちばん上を含む）。
     * 同じビューでも、たどってきた印が違えば別に返す。
     *
     * @param  array<string, list<array{view: string, line: int, markers: list<string>}>>  $includes
     * @return list<array{0: string, 1: list<string>}>
     */
    private static function treeViews(string $page, array $includes): array
    {
        $out = [];
        $queue = [[$page, []]];
        while ($queue !== []) {
            [$view, $markers] = array_shift($queue);
            sort($markers);
            $key = $view . '|' . implode(',', $markers);
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = [$view, $markers];
            foreach ($includes[$view] ?? [] as $include) {
                $queue[] = [$include['view'], array_values(array_unique(array_merge($markers, $include['markers'])))];
            }
        }

        return array_values($out);
    }
}
