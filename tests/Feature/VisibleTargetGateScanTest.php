<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ScansVisibleTargets;
use Tests\TestCase;

/**
 * 使えない人に送り先（リンク・フォーム）を出していないかを、全ビューの Blade で走査する（設計メモ 2026-11-27-visible-targets 6 章）。
 *
 * この Task（9）では、走査の読み手（ScansVisibleTargets）の分かれ目を見本で固定する。実データが通らない枝は、
 * 消しても全件が緑のままになる（Bug #61 ③）ので、枝ごとに見本を置く。
 */
class VisibleTargetGateScanTest extends TestCase
{
    use ScansVisibleTargets;

    private const CORE = ['executive', 'manager', 'staff'];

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
                    self::t('c3.x', 8, ['role', 'department']),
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
                ]),
                null,
                [
                    self::t('d1.x', 12, ['department']),
                    self::t('d2.x', 15, ['approval']),
                    self::t('d3.x', 18, ['role']),
                    self::t('d4.x', 21),
                    self::t('d5.x', 24, ['department']),
                    self::t('d6.x', 27, ['role', 'department']),
                    self::t('d7.x', 30, ['approval']),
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
                    self::t(null, 3, expression: "\$item['url']"),
                    self::t('o.r', 4),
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
            'closure'     => ['role'],
            'fromCan'     => ['role', 'department', 'approval'],
            'hasX'        => ['department'],
            'isExecutive' => ['role'],
            'mixed'       => ['role', 'department'],
            'quoted'      => ['role'],
            'same'        => ['role'],
            'short'       => ['approval'],
        ], $vars);

        // 実際のサイドバー（設計メモ 6.3 の 2・計画で決めたこと 6 の例）
        $sidebar = self::markerVariables(file_get_contents(resource_path('views/layouts/partials/sidebar.blade.php')));
        $this->assertSame(['role'], $sidebar['isExecutive']);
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
}
