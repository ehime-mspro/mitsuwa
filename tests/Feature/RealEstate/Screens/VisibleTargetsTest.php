<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Enums\UserRole;
use App\Models\BuyerSurvey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksVisibleTargets;

/**
 * 不動産の画面で、押しても断られるボタン・リンクを出さない
 * （設計メモ 2026-11-27-button-audit）。
 */
class VisibleTargetsTest extends RealEstateScreenTestCase
{
    use ChecksVisibleTargets;

    /** アンケートの削除は role:executive。管理者には削除のボタンを出さない（共用の画面を不動産の URL で開く） */
    #[DataProvider('surveyEditRoles')]
    public function test_survey_edit_shows_delete_only_to_executives(UserRole $role, bool $sees): void
    {
        $buyer = $this->buyer();
        $survey = BuyerSurvey::create(['buyer_id' => $buyer->id, 'department' => 'realestate', 'survey_date' => '2026-10-01']);
        $user = $this->userWith($role, 'realestate');
        $html = $this->actingAs($user)->get(route('realestate.customers.surveys.edit', [$buyer, $survey]))->assertOk()->getContent();

        $this->assertEveryTargetOpensFor($html, $user);
        $destroy = route('realestate.customers.surveys.destroy', [$buyer, $survey]);
        $sees
            ? $this->assertTargetShown($html, 'DELETE', $destroy)
            : $this->assertTargetNotShown($html, 'DELETE', $destroy);
    }

    /** @return array<string, array{UserRole, bool}> */
    public static function surveyEditRoles(): array
    {
        return ['経営層' => [UserRole::Executive, true], '管理者' => [UserRole::Manager, false]];
    }
}
