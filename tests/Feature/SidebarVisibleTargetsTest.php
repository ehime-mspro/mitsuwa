<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ChecksVisibleTargets;
use Tests\TestCase;

/**
 * サイドバーに、使えない人へのリンクと、行き先の無いリンクを出さない
 * （押せないボタン・リンクを出さない。設計メモ 2026-11-27-button-audit の #6・#12）。
 * サイドバーを描く画面は password.change（だれでも開けて準備が要らない）。
 */
class SidebarVisibleTargetsTest extends TestCase
{
    use ChecksVisibleTargets;
    use RefreshDatabase;

    private function sidebarHtml($user): string
    {
        return $this->actingAs($user)->get(route('password.change'))->assertOk()->getContent();
    }

    public function test_simulation_link_follows_the_role(): void
    {
        $simulations = url('/zeal/simulations');

        $staff = $this->userWith(UserRole::Staff, 'zeal');
        $html = $this->sidebarHtml($staff);
        $this->assertTargetNotShown($html, 'GET', $simulations);
        $this->assertEveryTargetOpensFor($html, $staff);

        $manager = $this->userWith(UserRole::Manager, 'zeal');
        $html = $this->sidebarHtml($manager);
        $this->assertTargetShown($html, 'GET', $simulations);
        // 展開と引き出しの 2 か所
        $this->assertSame(2, preg_match_all('/<a\s+href="' . preg_quote($simulations, '/') . '"/u', $html));
    }

    public function test_there_is_no_master_settings_link(): void
    {
        $executive = $this->userWith(UserRole::Executive);
        $html = $this->sidebarHtml($executive);

        $this->assertSame(0, substr_count($html, '/admin/settings'));
        $this->assertStringNotContainsString('マスター設定', $html);
    }
}
