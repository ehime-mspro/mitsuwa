<?php

namespace Tests\Feature\Tenant\Screens;

use App\Enums\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksVisibleTargets;

/**
 * テナントダッシュボードのビルのカードと、顧客の削除の小窓で、押しても断られる送り先を出さない
 * （押せないボタン・リンクを出さない。設計メモ 2026-11-27-button-audit の #11 と顧客の削除の小窓）。
 */
class VisibleTargetsTest extends TenantScreenTestCase
{
    use ChecksVisibleTargets;

    /** @return array<string, array{UserRole, list<string>, bool}> */
    public static function dashboardUsers(): array
    {
        return [
            '住宅事業だけの一般担当' => [UserRole::Staff, ['housing'], false],
            'テナントの一般担当' => [UserRole::Staff, ['tenant'], true],
            '部署の行の無い経営層' => [UserRole::Executive, [], true],
        ];
    }

    /** @param list<string> $departments */
    #[DataProvider('dashboardUsers')]
    public function test_building_cards_link_only_for_tenant_members(UserRole $role, array $departments, bool $linked): void
    {
        $user = $this->userWith($role, ...$departments);
        $html = $this->actingAs($user)->get(route('dashboard.tenant'))->assertOk()->getContent();

        $this->assertStringContainsString('画面テストビル', $html, 'ビル名の文字が出ていない');
        $this->assertEveryTargetOpensFor($html, $user);
        $url = route('tenant.properties.show', $this->building);
        $linked
            ? $this->assertTargetShown($html, 'GET', $url)
            : $this->assertTargetNotShown($html, 'GET', $url);
    }
}
