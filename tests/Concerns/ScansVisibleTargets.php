<?php

namespace Tests\Concerns;

use Illuminate\Routing\Route;
use PhpToken;

/**
 * ビューの送り先（リンク・フォーム）と、それを包む「出し分けの印」を Blade のソースから読む
 * （VisibleTargetGateScanTest が使う。設計メモ 2026-11-27-visible-targets 6 章・計画で決めたこと 2・6・7）。
 *
 * - 門: gateOf() がルートの gatherMiddleware()（グループとルートを合わせた最後の門）を読む。routes/*.php を文字で読まない
 * - 狭さ: narrowness() が「画面を開ける人のうち、送り先の門で断られる人がいるか」を役割・部署・決裁の 3 種で答える
 * - 送り先: targetsIn() が `route('名前'`・`route("{$department}.…"`・`route($department . '.…'`・`url('/パス'` と、
 *   変数の送り先（`href="{{ $x }}"`・`action="{{ $x }}"`・部品の `:href="$x"`・`:action="$x"`）を拾う。
 *   数えるのは PHP として動く所（`{{ }}`・`{!! !!}`・`@php`・directive の引数・部品の `:属性`）だけで、`<script>` の中と
 *   JS の属性（`x-*`・`@*`・`on*`・HTML の要素の `:*`。`:href`・`:action`・`x-bind:href`・`x-bind:action` を除く・部品の `::*`）の中は数えない
 * - 印: 囲む `@if`・`@elseif`・`@else`・`@unless` の条件の印の種類の和（`@php` の中の PHP の `if` は読まない）。
 *   `@else` の相手は、`@isset`・`@auth`・`@error` などほかの条件の directive も数えて決める
 *
 * ⚠ 位置はバイトで数え、Blade のコメントと `@php` の中の PHP のコメントは位置を保って空白にするので、行は元のビューの行と一致する。
 * ⚠ 部品の `:属性`（`:cancel-url="route(…)"` など）は PHP の式なので数える（Blade の部品の属性。Alpine の束縛は `::属性`）。
 * ⚠ `$isExecutive || …belongsToDepartment(…)` は部署の判定（canAccessDepartment と同じ形。設計メモ 6.3 の 4）なので、
 *   同じ式の中で部署の印と `||` で並ぶ isExecutive は役割の印に数えない（`&&` なら数える）。
 * ⚠ 経営層だけの印（executive）: `@if` の最初の枝の条件が isExecutive（`&&` でほかの条件と並ぶのも可）なら、役割の印に加えて
 *   executive を返す。経営層はどの部署の門も通る（CheckDepartmentAccess）ので、部署の狭さも満たす（missingMarkers）。
 *   式に `||`・`or`・`xor`・`!`・比較（`==`・`<`・`>`）・`?` があるとき、`@unless`・`@elseif`・`@else` の枝、同じ名前の変数への
 *   代入のどれかが経営層だけでないとき（`$show = $show || …`・`if ($x) { $show = true; }`）は役割の印にとどめる（経営層だけとは限らない）。
 *   isManagerOrAbove と `$can…` の変数は経営層だけの印にならない（`$can…` は名前で全種類に数えるが、executive は代入の式から来たときだけ）。
 *   ⚠ 死角: 関数で包んだ否定（`empty($user->isExecutive())`・`in_array(…)` の中など）は見分けず、経営層だけの印のまま数える。
 *   ⚠ 死角: ビットの演算子 `|`・`^`（`isExecutive() | $x`）は VISIBLE_NOT_ONLY_EXECUTIVE が見ないので、経営層だけの印のまま数える（今の実物は 0 件）。
 *   ⚠ `<x-department-link :department="式">` の部署は読めないので、その中の送り先は部署でいつも落ちる（安全側。変数の href は分類表で扱う）。
 * ⚠ `@php … @endphp` のかたまりは Blade と同じ正規表現（BladeCompiler::storePhpBlocks）で読む。Blade と同じく、`@php(…)` の
 *   あとに `@endphp` があると、そこまでを 1 つのかたまりにする。
 * ⚠ 読めない書き方は推測せず unreadable として返す（呼ぶ側が落とす。全件分類。Top trap #13）。
 */
trait ScansVisibleTargets
{
    use BindsOldInputToPages;

    /** role: の門が無い画面を開ける役割（基幹の 3 役割） */
    private const VISIBLE_CORE_ROLES = ['executive', 'manager', 'staff'];

    /** 部署のコード（DepartmentSeeder と同じ）。部署の門の無い画面は全部署の人が開ける */
    private const VISIBLE_DEPARTMENTS = ['tenant', 'mansion', 'housing', 'realestate', 'welfare', 'dad', 'zeal'];

    /** 狭さの種類（narrowness・missingMarkers の順） */
    private const VISIBLE_KINDS = ['role', 'department', 'approval'];

    /** 返す印の種類の順。executive は「経営層だけ」の印（役割の印に加えて返す。部署の狭さも満たす） */
    private const VISIBLE_MARKER_KINDS = ['role', 'executive', 'department', 'approval'];

    /**
     * 出し分けの印の語（計画で決めたこと 6）。isExecutive は内部で executive として持ち、部署の判定に入る形と、経営層だけとは
     * 限らない形（式の演算子・枝・代入。冒頭の ⚠。関数で包んだ否定は見分けない）を見分けてから、executive のまま残すか role にする。
     * ApprovalMenu::unreadNotices は pendingCount と同じく LaunchState::opensFor で決まる（使えない人には null）
     */
    private const VISIBLE_MARKER_WORDS = [
        'isExecutive'                 => 'executive',
        'isManagerOrAbove'            => 'role',
        'canAccessDepartment'         => 'department',
        'belongsToDepartment'         => 'department',
        'isApprovalAdmin'             => 'approval',
        'LaunchState::opensFor'       => 'approval',
        'ApprovalMenu::pendingCount'  => 'approval',
        'ApprovalMenu::unreadNotices' => 'approval',
    ];

    /** `@else` の相手になる条件の directive（印を持つのは if と unless だけ。`@empty` は引数のあるときだけ） */
    private const VISIBLE_OPENERS = [
        'if', 'unless', 'isset', 'empty', 'auth', 'guest', 'can', 'cannot', 'canany', 'env', 'production',
        'error', 'session', 'hassection', 'sectionmissing',
    ];

    /** 条件の directive を閉じるもの（どれも Blade は `endif;` にするので、相手の種類を問わず 1 つ閉じる） */
    private const VISIBLE_CLOSERS = [
        'endif', 'endunless', 'endisset', 'endempty', 'endauth', 'endguest', 'endcan', 'endcannot', 'endcanany',
        'endenv', 'endproduction', 'enderror', 'endsession',
    ];

    /** JS の名前の形でも送り先として数える属性（値の中の `{{ }}` だけが PHP） */
    private const VISIBLE_TARGET_ATTRIBUTES = [':href', ':action', 'x-bind:href', 'x-bind:action'];

    /** JS として読まれる属性の名前（ScansBladeJsEchoes と同じ形） */
    private const VISIBLE_JS_ATTRIBUTE = '/^(?:x-[\w:.-]+|:[\w:.-]+|@[\w:.-]+|on[a-z]+)$/i';

    /** `route(` と `url(` の呼び出し（`->url(`・`::url(`・`$x->route(` のようなメソッドは除く） */
    private const VISIBLE_CALL = '/(?<![\w>$:])(route|url)\s*\(/';

    // ---------- 門 ----------

    /**
     * ルートの門。roles は role: の積（無ければ基幹の 3 役割）。departments は department.access の部署の積
     * （引数の無い門はルートの部署＝defaults の department か URL の先頭。決まらなければその門は見ない。門が無ければ null）。
     *
     * @return array{roles: list<string>, departments: ?list<string>, approvalAdmin: bool, approvalLaunched: bool}
     */
    protected static function gateOf(Route $route): array
    {
        $roles = self::VISIBLE_CORE_ROLES;
        $departments = null;
        $approvalAdmin = false;
        $approvalLaunched = false;
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if (str_starts_with($middleware, 'role:')) {
                $roles = array_values(array_intersect($roles, array_map('trim', explode(',', substr($middleware, 5)))));
            } elseif ($middleware === 'department.access' || str_starts_with($middleware, 'department.access:')) {
                $codes = str_contains($middleware, ':')
                    ? array_map('trim', explode(',', explode(':', $middleware, 2)[1]))
                    : self::visibleRouteDepartment($route);
                if ($codes !== null) {
                    $departments = $departments === null ? $codes : array_values(array_intersect($departments, $codes));
                }
            } elseif ($middleware === 'approval.admin') {
                $approvalAdmin = true;
            } elseif ($middleware === 'approval.launched') {
                $approvalLaunched = true;
            }
        }

        return ['roles' => $roles, 'departments' => $departments, 'approvalAdmin' => $approvalAdmin, 'approvalLaunched' => $approvalLaunched];
    }

    /**
     * 送り先が画面より狭い種類。role = 画面を開ける役割のどれかが送り先で断られる。department = 経営層でない役割が両方で通り、
     * 画面を開ける部署（部署の門が無ければ全部署）のどれかが送り先の部署に入らない。approval = 送り先にだけ決裁の門がある。
     *
     * @return list<string>
     */
    protected static function narrowness(array $pageGate, array $targetGate): array
    {
        $out = [];
        if (array_diff($pageGate['roles'], $targetGate['roles']) !== []) {
            $out[] = 'role';
        }
        if ($targetGate['departments'] !== null) {
            $nonExecutive = array_diff(array_intersect($pageGate['roles'], $targetGate['roles']), ['executive']);
            $pageDepartments = $pageGate['departments'] ?? self::VISIBLE_DEPARTMENTS;
            if ($nonExecutive !== [] && array_diff($pageDepartments, $targetGate['departments']) !== []) {
                $out[] = 'department';
            }
        }
        if (($targetGate['approvalAdmin'] && ! $pageGate['approvalAdmin'])
            || ($targetGate['approvalLaunched'] && ! $pageGate['approvalLaunched'])) {
            $out[] = 'approval';
        }

        return $out;
    }

    /**
     * 狭い種類のうち印の無いもの（Task 10 の判定）。department は部署の印か、経営層だけの印（executive）か、
     * `<x-department-link>` の部署が送り先の部署の集合と一致すれば足りる。
     * 部品の部署が送り先の部署と違えば、狭くなくても department を返す（違う部署で判定しているのを止める。設計メモ 6.3 の 3）。
     *
     * @param  list<string>  $narrow  narrowness() の答え
     * @param  array{markers: list<string>, departmentLink: ?list<string>}  $target  targetsIn() の送り先
     * @return list<string>
     */
    protected static function missingMarkers(array $narrow, array $target, array $targetGate): array
    {
        $linkMatches = null;
        if ($target['departmentLink'] !== null) {
            $link = array_values(array_unique($target['departmentLink']));
            $gate = array_values(array_unique($targetGate['departments'] ?? []));
            sort($link);
            sort($gate);
            $linkMatches = $targetGate['departments'] !== null && $link === $gate;
        }

        $missing = [];
        foreach (self::VISIBLE_KINDS as $kind) {
            $needed = in_array($kind, $narrow, true);
            if ($kind === 'department' && $linkMatches === false) {
                $missing[] = $kind;

                continue;
            }
            // 経営層だけの印はどの部署の門も通る（CheckDepartmentAccess）
            $executiveOnly = $kind === 'department' && in_array('executive', $target['markers'], true);
            if ($needed && ! in_array($kind, $target['markers'], true) && ! ($kind === 'department' && $linkMatches === true) && ! $executiveOnly) {
                $missing[] = $kind;
            }
        }

        return $missing;
    }

    // ---------- 印の変数 ----------

    /**
     * 同じビューの `@php`（`@php … @endphp` と `@php(…)`）で、印の語か印の変数を含む式から代入した変数 → 印の種類（たどれるだけたどる）。
     *
     * @return array<string, list<string>>
     */
    protected static function markerVariables(string $source): array
    {
        $prepared = self::visiblePrepare($source);
        $out = [];
        foreach (self::visibleMarkerVariableKinds($prepared['scan'], $prepared['code']) as $name => $kinds) {
            $public = self::visiblePublicKinds(array_fill_keys($kinds, true));
            if ($public !== []) {
                $out[$name] = $public;
            }
        }

        return $out; // 名前の順（visibleMarkerVariableKinds が並べてある）
    }

    // ---------- 送り先 ----------

    /**
     * ビューの送り先と、それを包む出し分けの印。line は元のビューの行。route は名前（`{$department}` を置き換えたもの）、
     * url は `/` で始まるパス、expression は変数の送り先の式。departmentLink は `<x-department-link>` の href のときの部署の集合。
     *
     * @return array{targets: list<array{route: ?string, url: ?string, expression: ?string, line: int, markers: list<string>, departmentLink: ?list<string>}>, unreadable: list<array{line: int, text: string}>}
     */
    protected static function targetsIn(string $source, ?string $department): array
    {
        $prepared = self::visiblePrepare($source);
        $scan = $prepared['scan'];
        $variables = self::visibleMarkerVariableKinds($scan, $prepared['code']);
        $structure = self::visibleReadStructure($scan, $prepared, $source);
        $tags = self::visibleReadTags($structure['struct'], $scan, $source);
        $php = array_merge($structure['php'], $tags['php']);
        $unreadable = array_merge($structure['unreadable'], $tags['unreadable']);

        // 送り先: PHP として動く所にある route( と url(（JS の場所は除く）
        $found = [];
        foreach (self::visibleCalls($scan) as [$at, $function, $open]) {
            if (! self::visibleIn($at, $php) || self::visibleIn($at, $tags['excluded'])) {
                continue;
            }
            $line = self::lineAt($source, $at);
            $argument = self::visibleFirstArgument($scan, $open);
            if ($argument === null) {
                $unreadable[] = ['line' => $line, 'text' => "閉じていない {$function}("];

                continue;
            }
            if (trim($argument) === '') {
                continue; // url()->previous() など。送り先の名前もパスも持たない
            }
            $resolved = self::visibleResolve($argument, $department);
            $text = $function . '(' . self::visibleCollapse($argument) . ')';
            if ($resolved === null || ($function === 'url' && preg_match('#^(?:[a-z][\w+.-]*:|//)#i', $resolved))) {
                $unreadable[] = ['line' => $line, 'text' => "送り先を読めない: {$text}"];

                continue;
            }
            $link = self::visibleLinkAt($at, $tags['links']);
            if ($link !== null && $link['codes'] === null) {
                $unreadable[] = ['line' => $line, 'text' => "<x-department-link> の department を読めない: {$text}"];
            }
            $found[] = [$at, $function === 'route' ? $resolved : null, $function === 'url' ? '/' . ltrim($resolved, '/') : null, null];
        }
        foreach ($tags['variables'] as [$at, $expression]) {
            $found[] = [$at, null, null, $expression];
        }

        usort($found, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $targets = [];
        foreach ($found as [$at, $route, $url, $expression]) {
            $targets[] = [
                'route' => $route,
                'url' => $url,
                'expression' => $expression,
                'line' => self::lineAt($source, $at),
                'markers' => self::visibleMarkersAt($structure['events'], $at, $variables),
                'departmentLink' => self::visibleLinkDepartments(self::visibleLinkAt($at, $tags['links'])),
            ];
        }
        usort($unreadable, fn (array $a, array $b) => $a['line'] <=> $b['line']);

        return ['targets' => $targets, 'unreadable' => $unreadable];
    }

    /**
     * 読み込む部品と、読み込む場所を囲む出し分けの印（親の `@if` の印は、子の送り先にも効く）。
     * 読む形: `@include('a.b')`・`@include('a.b', […])`・`@include(条件 ? 'a.b' : 'c.d')`（両方。条件は印に数えない）・`<x-a.b …>`。
     * ほかの書き方の `@include(`・`@includeIf` などの読み込み・`<x-dynamic-component>` は unreadable。
     * view は views からの相対パス（`a/b.blade.php`。部品は `components/…`。あるかどうかは呼ぶ側が見る）。
     *
     * @return array{includes: list<array{view: string, line: int, markers: list<string>}>, unreadable: list<array{line: int, text: string}>}
     */
    protected static function includesIn(string $source): array
    {
        $prepared = self::visiblePrepare($source);
        $scan = $prepared['scan'];
        $variables = self::visibleMarkerVariableKinds($scan, $prepared['code']);
        $structure = self::visibleReadStructure($scan, $prepared, $source);
        $includes = [];
        $unreadable = [];

        preg_match_all('/(?<![\w@])@(include\w*|each)\s*\(/i', $scan, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($m as $hit) {
            $at = $hit[0][1];
            $line = self::lineAt($source, $at);
            if (strtolower($hit[1][0]) !== 'include') {
                $unreadable[] = ['line' => $line, 'text' => "読まない読み込み @{$hit[1][0]}("];

                continue;
            }
            $argument = self::visibleFirstArgument($scan, $at + strlen($hit[0][0]) - 1);
            $names = $argument === null ? null : self::visibleIncludeNames($argument);
            if ($names === null) {
                $unreadable[] = ['line' => $line, 'text' => '読み込むビューを読めない: @include(' . self::visibleCollapse((string) $argument) . ')'];

                continue;
            }
            $markers = self::visibleMarkersAt($structure['events'], $at, $variables);
            foreach ($names as $name) {
                $includes[] = ['view' => str_replace('.', '/', $name) . '.blade.php', 'line' => $line, 'markers' => $markers];
            }
        }

        preg_match_all('/<x-([\w.\-]+)/', $structure['struct'], $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($m as $hit) {
            $at = $hit[0][1];
            if ($hit[1][0] === 'dynamic-component') {
                $unreadable[] = ['line' => self::lineAt($source, $at), 'text' => '読み込む部品を読めない: <x-dynamic-component>'];

                continue;
            }
            $includes[] = [
                'view' => 'components/' . str_replace('.', '/', $hit[1][0]) . '.blade.php',
                'line' => self::lineAt($source, $at),
                'markers' => self::visibleMarkersAt($structure['events'], $at, $variables),
            ];
        }
        usort($includes, fn (array $a, array $b) => [$a['line'], $a['view']] <=> [$b['line'], $b['view']]);
        usort($unreadable, fn (array $a, array $b) => $a['line'] <=> $b['line']);

        return ['includes' => $includes, 'unreadable' => $unreadable];
    }

    /** @return ?list<string> `@include` の最初の引数のビューの名前（`'a.b'`・`条件 ? 'a.b' : 'c.d'`。読めなければ null） */
    private static function visibleIncludeNames(string $argument): ?array
    {
        $name = '[\'"]([\w.\-]+)[\'"]';
        if (preg_match('/^\s*' . $name . '\s*$/', $argument, $one) === 1) {
            return [$one[1]];
        }
        if (preg_match('/^[^\'"]*\?\s*' . $name . '\s*:\s*' . $name . '\s*$/s', $argument, $two) === 1) {
            return [$two[1], $two[2]];
        }

        return null;
    }

    /**
     * 構造を読む写し（`@php` のかたまりを空白に、`{{ }}` の中身を `_` で伏せ、引数のある directive を空白にする。位置は保つ）と、
     * PHP として動く所（`@php` の中・`{{ }}` の中・directive の引数）と、条件の directive の並び。
     *
     * @return array{struct: string, php: list<array{0: int, 1: int}>, events: list<array{pos: int, type: string, name: string, cond: ?string}>, unreadable: list<array{line: int, text: string}>}
     */
    private static function visibleReadStructure(string $scan, array $prepared, string $source): array
    {
        $struct = $scan;
        foreach ($prepared['wholes'] as [$from, $to]) {
            $struct = self::visibleBlank($struct, $from, $to, ' ');
        }
        $php = $prepared['code'];
        preg_match_all('/(?<!@)\{\{(.*?)\}\}|(?<!@)\{!!(.*?)!!\}/s', $struct, $echoes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($echoes as $m) {
            $inner = ($m[1][1] ?? -1) >= 0 ? $m[1] : $m[2];
            $php[] = [$inner[1], $inner[1] + strlen($inner[0])];
            $struct = self::visibleBlank($struct, $inner[1], $inner[1] + strlen($inner[0]), '_');
        }

        $events = [];
        $unreadable = [];
        $offset = 0;
        while (preg_match('/(?<![\w@])@(\w+)/', $struct, $d, PREG_OFFSET_CAPTURE, $offset)) {
            $at = $d[0][1];
            $name = strtolower($d[1][0]);
            $end = $at + strlen($d[0][0]);
            $args = null;
            if (preg_match('/\G[ \t]*\(/', $struct, $p, 0, $end)) {
                $close = self::visibleClose($struct, $end + strlen($p[0]) - 1);
                if ($close === null) {
                    $unreadable[] = ['line' => self::lineAt($source, $at), 'text' => "閉じていない @{$name}("];
                    $offset = $end;

                    continue;
                }
                $args = [$end + strlen($p[0]), $close];
                $php[] = $args;
                $end = $close + 1;
            }
            $condition = $args === null ? null : substr($scan, $args[0], $args[1] - $args[0]);
            if (in_array($name, self::VISIBLE_OPENERS, true) && ! ($name === 'empty' && $args === null)) {
                $events[] = ['pos' => $at, 'type' => 'open', 'name' => $name, 'cond' => in_array($name, ['if', 'unless'], true) ? $condition : null];
            } elseif ($name === 'elseif' || $name === 'else') {
                $events[] = ['pos' => $at, 'type' => $name, 'name' => $name, 'cond' => $condition];
            } elseif (in_array($name, self::VISIBLE_CLOSERS, true)) {
                $events[] = ['pos' => $at, 'type' => 'close', 'name' => $name, 'cond' => null];
            }
            if ($args !== null) {
                $struct = self::visibleBlank($struct, $at, $end, ' ');
            }
            $offset = $end;
        }

        return [
            'struct' => $struct,
            'php' => $php,
            'events' => $events,
            'unreadable' => array_merge($unreadable, self::visibleStructureProblems($events, $source)),
        ];
    }

    /**
     * タグを読む: JS の場所（`<script>` の中と JS の属性の値）・部品の `:属性`（PHP）・変数の送り先・`<x-department-link>` の href と部署。
     *
     * @return array{php: list<array{0: int, 1: int}>, excluded: list<array{0: int, 1: int}>, variables: list<array{0: int, 1: string}>, links: list<array{href: array{0: int, 1: int}, codes: ?list<string>}>, unreadable: list<array{line: int, text: string}>}
     */
    private static function visibleReadTags(string $struct, string $scan, string $source): array
    {
        $out = ['php' => [], 'excluded' => [], 'variables' => [], 'links' => [], 'unreadable' => []];
        preg_match_all('#<script\b[^>]*>(.*?)</script\s*>#is', $struct, $scripts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($scripts as $s) {
            $out['excluded'][] = [$s[1][1], $s[1][1] + strlen($s[1][0])];
            $struct = self::visibleBlank($struct, $s[1][1], $s[1][1] + strlen($s[1][0]), ' ');
        }

        preg_match_all('/<([a-zA-Z][\w.:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/s', $struct, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            $component = str_starts_with(strtolower($tag[1][0]), 'x-');
            $link = strtolower($tag[1][0]) === 'x-department-link' ? ['href' => null, 'codes' => null, 'dynamic' => null] : null;
            preg_match_all('/(?<=\s)([^\s=>"\'\/]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/s', $tag[2][0], $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($attributes as $a) {
                $attribute = strtolower($a[1][0]);
                $value = ($a[2][1] ?? -1) >= 0 ? $a[2] : $a[3];
                $from = $tag[2][1] + $value[1];
                $to = $from + strlen($value[0]);
                $raw = substr($scan, $from, $to - $from);
                $start = $from + strlen($raw) - strlen(ltrim($raw));
                $componentPhp = $component && str_starts_with($attribute, ':') && ! str_starts_with($attribute, '::');

                if ($componentPhp) {
                    $out['php'][] = [$from, $to];
                } elseif (preg_match(self::VISIBLE_JS_ATTRIBUTE, $attribute) === 1 && ! in_array($attribute, self::VISIBLE_TARGET_ATTRIBUTES, true)) {
                    $out['excluded'][] = [$from, $to];
                }

                if ($componentPhp && in_array($attribute, [':href', ':action'], true) && ! self::visibleHasCall($raw)) {
                    if (str_starts_with(ltrim($raw), '$')) {
                        $out['variables'][] = [$start, self::visibleCollapse($raw)];
                    } else {
                        $out['unreadable'][] = ['line' => self::lineAt($source, $from), 'text' => "部品の {$attribute} を読めない: " . self::visibleCollapse($raw)];
                    }
                }
                if (in_array($attribute, ['href', 'action'], true)
                    && preg_match('/^\s*(?:\{\{(.*?)\}\}|\{!!(.*?)!!\})/s', $raw, $echo)
                    && ! self::visibleHasCall($echo[2] ?? $echo[1])) {
                    $out['variables'][] = [$start, self::visibleCollapse($echo[2] ?? $echo[1])];
                }
                if (in_array($attribute, ['href', 'action'], true) && self::visiblePlainLocalTarget($raw)) {
                    $out['unreadable'][] = ['line' => self::lineAt($source, $from), 'text' => "地の文字の送り先を読めない: {$attribute}=\"" . self::visibleCollapse($raw) . '"'];
                }
                // 部署は地の文字の department だけ読む（`:department` は式なので codes は null のまま＝部署を読めない。式は dynamic に控える）
                if ($link !== null && $attribute === 'department') {
                    $link['codes'] = array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $code) => $code !== ''));
                } elseif ($link !== null && $attribute === ':department') {
                    $link['dynamic'] = self::visibleCollapse($raw);
                } elseif ($link !== null && ($attribute === 'href' || $attribute === ':href')) {
                    $link['href'] = [$from, $to];
                }
            }
            if ($link !== null && $link['href'] !== null) {
                $out['links'][] = $link;
            }
        }

        return $out;
    }

    /**
     * 地の文字で書いた自社の送り先（`href="/admin/users"`・`href="/x/{{ $id }}"`・`href="x/{{ $id }}"`）。読み手は route()・url() と
     * `{{`・`{!!` で始まる値しか送り先として読まないので、黙って見落とさないよう読めない書き方として返す。
     * 見ないもの: 空・`{{`・`{!!` で始まる（変数・呼び出しとして読む）・`#` で始まる（ページの中）・`mailto:`・`tel:`・`javascript:`・
     * `http(s)://`・`//`（ほかのサイト）。⚠ `/` で始まらず `{{` も無い相対のパス（`href="users/1"`・`href="?sort=x"`）は見ない
     */
    private static function visiblePlainLocalTarget(string $raw): bool
    {
        $value = trim($raw);
        if ($value === '' || str_starts_with($value, '{{') || str_starts_with($value, '{!!') || str_starts_with($value, '#')) {
            return false;
        }
        if (preg_match('#^(?:mailto:|tel:|javascript:|https?://|//)#i', $value) === 1) {
            return false;
        }

        return str_starts_with($value, '/') || str_contains($value, '{{') || str_contains($value, '{!!');
    }

    // ---------- 下ごしらえ ----------

    /**
     * Blade のコメントを空白にし、`@php` の中の PHP のコメントも空白にする（位置は保つ）。
     * code = PHP のコードの範囲（`@php … @endphp` の中身と `@php(…)` の引数）、wholes = `@php … @endphp` のかたまり全体。
     *
     * 閉じていない `@php(` は飛ばす（directive として targetsIn が unreadable にする）。
     *
     * @return array{scan: string, code: list<array{0: int, 1: int}>, wholes: list<array{0: int, 1: int}>}
     */
    private static function visiblePrepare(string $source): array
    {
        $text = self::blankBladeComments($source);
        $code = [];
        $wholes = [];
        // Blade と同じ形（BladeCompiler::storePhpBlocks）
        preg_match_all('/(?<!@)@php(.*?)@endphp/s', $text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($blocks as $b) {
            $wholes[] = [$b[0][1], $b[0][1] + strlen($b[0][0])];
            $code[] = [$b[1][1], $b[1][1] + strlen($b[1][0])];
        }
        preg_match_all('/(?<![\w@])@php[ \t]*\(/', $text, $shorts, PREG_OFFSET_CAPTURE);
        foreach ($shorts[0] as [$hit, $at]) {
            $close = self::visibleClose($text, $at + strlen($hit) - 1);
            if ($close !== null) {
                $code[] = [$at + strlen($hit), $close];
            }
        }
        foreach ($code as [$from, $to]) {
            $text = substr_replace($text, self::visibleBlankPhpComments(substr($text, $from, $to - $from)), $from, $to - $from);
        }

        return ['scan' => $text, 'code' => $code, 'wholes' => $wholes];
    }

    private static function visibleBlankPhpComments(string $code): string
    {
        $out = '';
        foreach (PhpToken::tokenize('<?php ' . $code) as $token) {
            $out .= in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? preg_replace('/[^\n]/', ' ', $token->text) : $token->text;
        }

        return substr($out, 6);
    }

    /**
     * 印の変数 → 内部の種類（executive を含む）。代入をすべて集め、前の回の答えから毎回まるごと計算し直して止まるまで回す
     * （部署の判定に入る isExecutive は種類を減らすので、和を積み上げると読む順で答えが変わる）。
     *
     * @param  list<array{0: int, 1: int}>  $code
     * @return array<string, list<string>>
     */
    private static function visibleMarkerVariableKinds(string $scan, array $code): array
    {
        $assignments = [];
        foreach ($code as [$from, $to]) {
            $chunk = substr($scan, $from, $to - $from);
            preg_match_all('/(?<![\w$>:\\\\])\$(\w+)\s*=(?![=>])/', $chunk, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $hit) {
                $start = $hit[0][1] + strlen($hit[0][0]);
                $assignments[] = [$hit[1][0], substr($chunk, $start, self::visibleStatementEnd($chunk, $start) - $start)];
            }
        }

        $variables = [];
        for ($round = 0; $round < 50; $round++) {
            $next = [];
            $everyExecutive = [];
            foreach ($assignments as [$name, $expression]) {
                $found = self::visibleExpressionKinds($expression, $variables);
                $next[$name] = ($next[$name] ?? []) + $found;
                $everyExecutive[$name] = ($everyExecutive[$name] ?? true) && isset($found['executive']);
            }
            // 経営層だけの印は、その名前へのすべての代入が経営層だけのときに残す（ほかの種類は和で数える）。
            // `$show = $user->isExecutive(); $show = $show || …;` や `if ($x) { $show = true; }` は経営層だけとは限らない
            foreach ($next as $name => $kinds) {
                if (! $everyExecutive[$name]) {
                    $next[$name] = self::visibleNotOnlyExecutive($kinds);
                }
            }
            $next = array_map(function (array $kinds) {
                $kinds = array_keys($kinds);
                sort($kinds);

                return $kinds;
            }, array_filter($next));
            ksort($next);
            if ($next === $variables) {
                break;
            }
            $variables = $next;
        }

        return $variables;
    }

    /**
     * 式の印の種類（内部。キー => true）。語・`$can…` の変数（どの種類にも数える）・印の変数。
     *
     * @param  array<string, list<string>>  $variables
     * @return array<string, true>
     */
    private static function visibleExpressionKinds(string $expression, array $variables): array
    {
        $kinds = [];
        foreach (self::VISIBLE_MARKER_WORDS as $word => $kind) {
            if (preg_match('/(?<![\w$])' . preg_quote($word, '/') . '\s*\(/', $expression) === 1) {
                $kinds[$kind] = true;
            }
        }
        preg_match_all('/\$(\w+)/', $expression, $names);
        foreach ($names[1] as $name) {
            if (preg_match('/^can[A-Z]/', $name) === 1) {
                $kinds += array_fill_keys(self::VISIBLE_KINDS, true);
            }
            foreach ($variables[$name] ?? [] as $kind) {
                $kinds[$kind] = true;
            }
        }
        if (isset($kinds['executive'], $kinds['department']) && str_contains($expression, '||')) {
            unset($kinds['executive']);
        }
        if (isset($kinds['executive']) && preg_match(self::VISIBLE_NOT_ONLY_EXECUTIVE, $expression) === 1) {
            $kinds = self::visibleNotOnlyExecutive($kinds);
        }

        return $kinds;
    }

    /**
     * 経営層だけとは限らない式（`||`・`or`・`xor`・`!`・`==`・`<`・`>`（`->` を除く）・`?`）。
     * `&&` でほかの条件と並ぶだけなら経営層だけのまま
     */
    private const VISIBLE_NOT_ONLY_EXECUTIVE = '/\|\||\?|!|==|<|(?<!-)>|\b(?:x?or)\b/i';

    /** @return array<string, true> executive を役割の印にとどめる */
    private static function visibleNotOnlyExecutive(array $kinds): array
    {
        if (isset($kinds['executive'])) {
            unset($kinds['executive']);
            $kinds['role'] = true;
        }

        return $kinds;
    }

    /** @return list<string> 内部の種類を返す形に（executive は role と executive） */
    private static function visiblePublicKinds(array $kinds): array
    {
        if (isset($kinds['executive'])) {
            $kinds['role'] = true;
        }

        return array_values(array_filter(self::VISIBLE_MARKER_KINDS, fn (string $kind) => isset($kinds[$kind])));
    }

    // ---------- 印 ----------

    /**
     * その位置を囲む条件の印の種類の和。経営層だけの印（executive）は `@if` の最初の枝の中でだけ残す
     * （`@unless`・`@elseif`・`@else` の枝は、経営層でない人も入りうるので役割の印にとどめる）。
     *
     * @return list<string>
     */
    private static function visibleMarkersAt(array $events, int $position, array $variables): array
    {
        $stack = [];
        foreach ($events as $event) {
            if ($event['pos'] >= $position) {
                break;
            }
            if ($event['type'] === 'open') {
                $stack[] = ['conditions' => $event['cond'] === null ? [] : [$event['cond']], 'first' => $event['name'] === 'if'];
            } elseif (($event['type'] === 'elseif' || $event['type'] === 'else') && $stack !== []) {
                $last = array_key_last($stack);
                if ($event['type'] === 'elseif') {
                    $stack[$last]['conditions'][] = $event['cond'] ?? '';
                }
                $stack[$last]['first'] = false;
            } elseif ($event['type'] === 'close') {
                array_pop($stack);
            }
        }
        $kinds = [];
        foreach ($stack as $entry) {
            foreach ($entry['conditions'] as $condition) {
                $found = self::visibleExpressionKinds($condition, $variables);
                $kinds += $entry['first'] ? $found : self::visibleNotOnlyExecutive($found);
            }
        }

        return self::visiblePublicKinds($kinds);
    }

    /** @return list<array{line: int, text: string}> 閉じる相手の無い・閉じていない条件の directive */
    private static function visibleStructureProblems(array $events, string $source): array
    {
        $problems = [];
        $stack = [];
        foreach ($events as $event) {
            if ($event['type'] === 'open') {
                $stack[] = $event;
            } elseif ($stack === []) {
                $problems[] = ['line' => self::lineAt($source, $event['pos']), 'text' => "相手の無い @{$event['name']}"];
            } elseif ($event['type'] === 'close') {
                array_pop($stack);
            }
        }
        foreach ($stack as $event) {
            $problems[] = ['line' => self::lineAt($source, $event['pos']), 'text' => "閉じていない @{$event['name']}"];
        }

        return $problems;
    }

    // ---------- 呼び出し ----------

    /** @return list<array{0: int, 1: string, 2: int}> [位置, route|url, 開き括弧の位置] */
    private static function visibleCalls(string $text): array
    {
        preg_match_all(self::VISIBLE_CALL, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(fn (array $hit) => [$hit[0][1], $hit[1][0], $hit[0][1] + strlen($hit[0][0]) - 1], $m);
    }

    /** 送り先になる呼び出しを含むか（引数の無い `url()` は今の URL を返すだけなので数えない） */
    private static function visibleHasCall(string $expression): bool
    {
        foreach (self::visibleCalls($expression) as [, $function, $open]) {
            $argument = self::visibleFirstArgument($expression, $open);
            if ($function === 'route' || $argument === null || trim($argument) !== '') {
                return true;
            }
        }

        return false;
    }

    /** 開き括弧の次から、深さ 0 の `,` か `)` までの文字（閉じていなければ null） */
    private static function visibleFirstArgument(string $text, int $open): ?string
    {
        $depth = 0;
        $quote = null;
        for ($i = $open + 1, $n = strlen($text); $i < $n; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    return $c === ')' ? substr($text, $open + 1, $i - $open - 1) : null;
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                return substr($text, $open + 1, $i - $open - 1);
            }
        }

        return null;
    }

    /**
     * 最初の引数の文字（名前・パス）。読める形: 引用符の文字（`\` を含まないもの）・`"{$department}.…"`・`$department . '.…'` の連結。
     * `$department` が決まらない・ほかの変数を使う形は null。
     */
    private static function visibleResolve(string $argument, ?string $department): ?string
    {
        $out = '';
        foreach (self::visibleSplitConcatenation(trim($argument)) as $part) {
            $part = trim($part);
            if (preg_match("/^'([^'\\\\]*)'$/", $part, $m) === 1) {
                $out .= $m[1];
            } elseif (preg_match('/^"([^"\\\\]*)"$/', $part, $m) === 1) {
                $value = preg_replace('/\{\$department\}|\$department\b/', "\0", $m[1]);
                if (str_contains($value, '$') || (str_contains($value, "\0") && $department === null)) {
                    return null;
                }
                $out .= str_replace("\0", (string) $department, $value);
            } elseif ($part === '$department' && $department !== null) {
                $out .= $department;
            } else {
                return null;
            }
        }

        return $out;
    }

    /** @return list<string> 引用符の外の `.` で分けた連結の部分（括弧の中の `.` で分けても、その部分は読めない形になるので答えは同じ） */
    private static function visibleSplitConcatenation(string $expression): array
    {
        $parts = [];
        $quote = null;
        $start = 0;
        for ($i = 0, $n = strlen($expression); $i < $n; $i++) {
            $c = $expression[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '.') {
                $parts[] = substr($expression, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($expression, $start);

        return $parts;
    }

    // ---------- 字句 ----------

    /** $s[$open] の `(` に対応する `)`（引用符の中は数えない） */
    private static function visibleClose(string $s, int $open): ?int
    {
        return self::matchingClose($s, $open);
    }

    /** $start から深さ 0 の `;` まで（無ければ終わりまで） */
    private static function visibleStatementEnd(string $code, int $start): int
    {
        $depth = 0;
        $quote = null;
        for ($i = $start, $n = strlen($code); $i < $n; $i++) {
            $c = $code[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ';' && $depth === 0) {
                return $i;
            }
        }

        return strlen($code);
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function visibleIn(int $position, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($position >= $from && $position < $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * targetsIn() の departmentLink。地の文字の department なら部署の集合、`:department="式"` なら `[':' . 式]`（部署を読めない。
     * 変数の送り先がどの部品の中にあるかを呼ぶ側が分類するため）、部品の外か department の無い部品なら null。
     *
     * @return ?list<string>
     */
    private static function visibleLinkDepartments(?array $link): ?array
    {
        if ($link === null) {
            return null;
        }

        return $link['codes'] ?? ($link['dynamic'] !== null ? [':' . $link['dynamic']] : null);
    }

    /** @return ?array{href: array{0: int, 1: int}, codes: ?list<string>, dynamic: ?string} 位置を href に持つ <x-department-link>（部署を地の文字で書いていなければ codes は null） */
    private static function visibleLinkAt(int $position, array $links): ?array
    {
        foreach ($links as $link) {
            if (self::visibleIn($position, [$link['href']])) {
                return $link;
            }
        }

        return null;
    }

    /** [$from, $to) を $fill にする（改行は残す。バイトの数は変えない） */
    private static function visibleBlank(string $text, int $from, int $to, string $fill): string
    {
        return substr_replace($text, preg_replace('/[^\n]/', $fill, substr($text, $from, $to - $from)), $from, $to - $from);
    }

    private static function visibleCollapse(string $expression): string
    {
        return preg_replace('/\s+/', ' ', trim($expression));
    }

    private static function visibleRouteDepartment(Route $route): ?array
    {
        foreach ([$route->defaults['department'] ?? null, explode('/', trim($route->uri(), '/'))[0]] as $code) {
            if (is_string($code) && in_array($code, self::VISIBLE_DEPARTMENTS, true)) {
                return [$code];
            }
        }

        return null;
    }
}
