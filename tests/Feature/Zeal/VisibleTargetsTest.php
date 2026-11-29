<?php

namespace Tests\Feature\Zeal;

use App\Enums\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesZealSimulationSchema;
use Tests\Concerns\ChecksVisibleTargets;

/**
 * ZEAL の会員の詳細と経営試算表の一覧で、使えない人に押せないボタン・リンクを出さない
 * （押せないボタン・リンクを出さない。設計メモ 2026-11-27-button-audit の #5・#7）。
 */
class VisibleTargetsTest extends MemberScreenTestCase
{
    use ChecksVisibleTargets;
    use CreatesZealSimulationSchema;

    /** @return array<string, array{UserRole}> */
    public static function roles(): array
    {
        return [
            'executive' => [UserRole::Executive],
            'manager' => [UserRole::Manager],
            'staff' => [UserRole::Staff],
        ];
    }

    #[DataProvider('roles')]
    public function test_member_show_buttons_follow_the_role(UserRole $role): void
    {
        $user = $this->userWith($role, 'zeal');
        $html = $this->actingAs($user)->get(route('zeal.members.show', $this->member))->assertOk()->getContent();

        $this->assertEveryTargetOpensFor($html, $user);

        $targets = [
            ['GET', route('zeal.members.edit', $this->member)],
            ['POST', route('zeal.members.change-plan', $this->member)],
            ['POST', route('zeal.members.withdraw', $this->member)],
        ];
        foreach ($targets as [$method, $url]) {
            $role === UserRole::Staff
                ? $this->assertTargetNotShown($html, $method, $url)
                : $this->assertTargetShown($html, $method, $url);
        }
        foreach (['プラン変更', '退会処理'] as $label) {
            // ボタンの文字だけを見る（スクリプトのコメントにも同じ語がある）
            $pattern = '/<button[^>]*>\s*(?:<svg.*?<\/svg>\s*)?' . $label . '\s*<\/button>/us';
            $role === UserRole::Staff
                ? $this->assertDoesNotMatchRegularExpression($pattern, $html)
                : $this->assertMatchesRegularExpression($pattern, $html);
        }
    }

    public function test_simulation_index_links_the_item_master_only_for_executives(): void
    {
        $this->createZealSimulationSchema();
        $master = route('admin.master.zeal-simulation-categories.index');

        $executive = $this->userWith(UserRole::Executive, 'zeal');
        $html = $this->actingAs($executive)->get(route('zeal.simulations.index'))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $executive);
        $this->assertTargetShown($html, 'GET', $master);

        $manager = $this->userWith(UserRole::Manager, 'zeal');
        $html = $this->actingAs($manager)->get(route('zeal.simulations.index'))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $manager);
        $this->assertTargetNotShown($html, 'GET', $master);
        $this->assertStringContainsString('項目の追加・編集は、経営層が「項目マスター」から行います', $html);
    }
}
