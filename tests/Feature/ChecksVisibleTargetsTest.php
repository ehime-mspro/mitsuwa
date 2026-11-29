<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Concerns\ChecksVisibleTargets;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * 描いた送り先をその人でルートの門に当てる部品（ChecksVisibleTargets）の自己テスト。
 * 本物のルートを使う。
 */
class ChecksVisibleTargetsTest extends TestCase
{
    use ChecksVisibleTargets;
    use RefreshDatabase;

    public function test_a_role_gated_link_is_reported(): void
    {
        $staff = $this->userWith(UserRole::Staff, 'housing');
        $html = '<a href="' . route('housing.properties.create') . '">新規登録</a>';

        try {
            $this->assertEveryTargetOpensFor($html, $staff);
            $this->fail('断られる送り先が報告されなかった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('housing.properties.create', $e->getMessage());
            $this->assertStringContainsString('role:executive,manager', $e->getMessage());
            $this->assertStringContainsString('GET /housing/properties/create', $e->getMessage());
        }
    }

    public function test_a_department_gated_link_is_reported(): void
    {
        $manager = $this->userWith(UserRole::Manager, 'housing');
        $html = '<a href="' . route('realestate.procurements.index') . '">仕入れ案件</a>';

        try {
            $this->assertEveryTargetOpensFor($html, $manager);
            $this->fail('断られる送り先が報告されなかった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('department.access:realestate', $e->getMessage());
            $this->assertStringContainsString('部署 housing', $e->getMessage());
        }
    }

    public function test_executives_pass_department_gates(): void
    {
        $executive = $this->userWith(UserRole::Executive);
        $html = '<a href="' . route('realestate.procurements.index') . '">仕入れ案件</a>';

        $this->assertEveryTargetOpensFor($html, $executive);
        $this->assertSame([], $this->refusalsFor(
            $this->visibleRoute($html),
            $executive
        ));
    }

    public function test_members_of_the_department_pass(): void
    {
        $manager = $this->userWith(UserRole::Manager, 'housing', 'realestate');
        $html = '<a href="' . route('realestate.procurements.index') . '">仕入れ案件</a>';

        $this->assertEveryTargetOpensFor($html, $manager);
    }

    public function test_form_method_override_is_matched(): void
    {
        $url = route('housing.customers.surveys.destroy', [1, 1]);
        $html = '<form method="POST" action="' . $url . '"><input type="hidden" name="_method" value="DELETE"></form>';

        $targets = $this->visibleTargets($html);
        $this->assertCount(1, $targets);
        $this->assertSame('DELETE', $targets[0]['method']);
        $this->assertSame('housing.customers.surveys.destroy', $targets[0]['route']);
        $this->assertSame('/housing/customers/1/surveys/1', $targets[0]['path']);
        $this->assertSame('form', $targets[0]['kind']);

        $manager = $this->userWith(UserRole::Manager, 'housing');
        try {
            $this->assertEveryTargetOpensFor($html, $manager);
            $this->fail('断られる送り先が報告されなかった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('role:executive', $e->getMessage());
            $this->assertStringContainsString('DELETE', $e->getMessage());
        }
    }

    public function test_a_link_without_any_route_is_reported(): void
    {
        $executive = $this->userWith(UserRole::Executive);

        try {
            $this->assertEveryTargetOpensFor('<a href="/admin/settings">設定</a>', $executive);
            $this->fail('ルートの無い送り先が報告されなかった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('GET /admin/settings', $e->getMessage());
            $this->assertStringContainsString('ルートが無い', $e->getMessage());
        }
    }

    public function test_a_get_link_to_a_post_only_route_is_reported(): void
    {
        $executive = $this->userWith(UserRole::Executive);
        $html = '<a href="' . route('logout') . '">ログアウト</a>';

        try {
            $this->assertEveryTargetOpensFor($html, $executive);
            $this->fail('方式の合わない送り先が報告されなかった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('GET /logout', $e->getMessage());
            $this->assertStringContainsString('ルートが無い', $e->getMessage());
        }
    }

    public function test_a_post_form_to_a_post_route_passes(): void
    {
        $user = $this->userWith(UserRole::Staff, 'housing');
        $html = '<form method="POST" action="' . route('logout') . '"></form>';

        $this->assertEveryTargetOpensFor($html, $user);
    }

    public function test_script_urls_are_not_targets(): void
    {
        $html = '<script>var u = "' . route('housing.properties.create') . '";</script>';

        $this->assertSame([], $this->visibleTargets($html));
    }

    public function test_external_and_anchor_links_are_ignored(): void
    {
        $html = '<a href="https://example.com/x">外</a><a href="#top">先頭</a><a href="mailto:a@b.c">m</a>'
            . '<a href="' . route('housing.properties.index') . '?page=2#x">次</a>';

        $targets = $this->visibleTargets($html);
        $this->assertCount(1, $targets);
        $this->assertSame('/housing/properties?page=2', $targets[0]['path']);
    }

    public function test_shown_compares_the_whole_path(): void
    {
        $html = '<a href="' . route('housing.customers.edit', 1) . '">編集</a>';
        $show = route('housing.customers.show', 1);

        try {
            $this->assertTargetShown($html, 'GET', $show);
            $this->fail('出ていない送り先が通った');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('/housing/customers/1', $e->getMessage());
        }

        $this->assertTargetNotShown($html, 'GET', $show);
        $this->assertTargetShown($html, 'GET', route('housing.customers.edit', 1));

        try {
            $this->assertTargetNotShown($html, 'GET', route('housing.customers.edit', 1));
            $this->fail('出ている送り先が出ていないことになった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('/housing/customers/1/edit', $e->getMessage());
        }
    }

    public function test_approval_only_users_are_refused_outside_approvals(): void
    {
        $user = $this->userWith(UserRole::ApprovalOnly);
        $html = '<a href="' . route('housing.properties.index') . '">一覧</a>';

        try {
            $this->assertEveryTargetOpensFor($html, $user);
            $this->fail('断られる送り先が報告されなかった');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('approval_only', $e->getMessage());
        }

        $this->assertEveryTargetOpensFor('<a href="' . route('approvals.home') . '">ホーム</a>', $user);
    }

    public function test_approval_gates_are_judged(): void
    {
        $user = $this->userWith(UserRole::Staff, 'housing');
        $route = $this->visibleRoute('<a href="' . route('approvals.admin.users.index') . '">x</a>');

        $this->assertContains('approval.admin', $this->refusalsFor($route, $user));
    }

    public function test_user_with_creates_department_rows_and_no_forced_password_change(): void
    {
        $a = $this->userWith(UserRole::Manager, 'housing', 'realestate');
        $b = $this->userWith(UserRole::Staff, 'housing');

        $this->assertSame(['housing', 'realestate'], $a->departments()->pluck('code')->sort()->values()->all());
        $this->assertSame(['housing'], $b->departments()->pluck('code')->all());
        $this->assertFalse((bool) $a->fresh()->must_change_password);
        $this->assertSame(UserRole::Manager, $a->role);
    }

    private function visibleRoute(string $html): \Illuminate\Routing\Route
    {
        $path = $this->visibleTargets($html)[0]['path'];

        return app('router')->getRoutes()->match(\Illuminate\Http\Request::create($path, 'GET'));
    }
}
