<?php

namespace Tests\Feature\Housing\Screens;

use App\Enums\UserRole;
use App\Models\BuyerSurvey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksVisibleTargets;

/**
 * 住宅事業の一覧・物件選択で、押しても断られる登録のボタンを一般担当に出さない
 * （押せないボタン・リンクを出さない。設計メモ 2026-11-27-button-audit の #1〜#4）。
 */
class VisibleTargetsTest extends HousingScreenTestCase
{
    use ChecksVisibleTargets;

    /** @return array<string, array{string, UserRole, list<string>}> */
    public static function listScreens(): array
    {
        $screens = [
            'housing.properties.index' => ['housing.properties.create'],
            'housing.custom-orders.index' => ['housing.custom-orders.create'],
            'housing.contracts.index' => ['housing.custom-orders.create', 'housing.contracts.select-building-property'],
        ];
        $cases = [];
        foreach ($screens as $route => $buttons) {
            foreach ([UserRole::Executive, UserRole::Manager, UserRole::Staff] as $role) {
                $cases["{$route} / {$role->value}"] = [$route, $role, $buttons];
            }
        }

        return $cases;
    }

    /** @param list<string> $buttons */
    #[DataProvider('listScreens')]
    public function test_list_create_buttons_follow_the_role(string $route, UserRole $role, array $buttons): void
    {
        $this->member(UserRole::Staff); // 種を流す（userWith() の前に 1 回）
        $user = $this->userWith($role, 'housing');
        $html = $this->actingAs($user)->get(route($route))->assertOk()->getContent();

        $this->assertEveryTargetOpensFor($html, $user);
        foreach ($buttons as $button) {
            $role === UserRole::Staff
                ? $this->assertTargetNotShown($html, 'GET', route($button))
                : $this->assertTargetShown($html, 'GET', route($button));
        }
    }

    public function test_building_picker_hides_the_contract_button_from_staff(): void
    {
        $property = $this->property();
        $this->member(UserRole::Staff);
        $contractUrl = route('housing.contracts.create', $property);

        $staff = $this->userWith(UserRole::Staff, 'housing');
        $html = $this->actingAs($staff)->get(route('housing.contracts.select-building-property'))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $staff);
        $this->assertTargetNotShown($html, 'GET', $contractUrl);
        $this->assertMatchesRegularExpression('/<td[^>]*>\s*<span class="text-gray-400">—<\/span>\s*<\/td>\s*<\/tr>/u', $html);

        $manager = $this->userWith(UserRole::Manager, 'housing');
        $html = $this->actingAs($manager)->get(route('housing.contracts.select-building-property'))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $manager);
        $this->assertTargetShown($html, 'GET', $contractUrl);
    }

    public function test_empty_building_picker_hides_the_create_button_from_staff(): void
    {
        $this->member(UserRole::Staff);
        $createUrl = route('housing.properties.create');

        $staff = $this->userWith(UserRole::Staff, 'housing');
        $html = $this->actingAs($staff)->get(route('housing.contracts.select-building-property'))->assertOk()->getContent();
        $this->assertStringContainsString('未契約の建売物件がありません', $html);
        $this->assertEveryTargetOpensFor($html, $staff);
        $this->assertTargetNotShown($html, 'GET', $createUrl);

        $manager = $this->userWith(UserRole::Manager, 'housing');
        $html = $this->actingAs($manager)->get(route('housing.contracts.select-building-property'))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $manager);
        $this->assertTargetShown($html, 'GET', $createUrl);
    }

    /** アンケートの削除は role:executive。管理者には削除のボタンを出さない（共用の画面を住宅事業の URL で開く） */
    #[DataProvider('surveyEditRoles')]
    public function test_survey_edit_shows_delete_only_to_executives(UserRole $role, bool $sees): void
    {
        $buyer = $this->buyer();
        $survey = BuyerSurvey::create(['buyer_id' => $buyer->id, 'department' => 'housing', 'survey_date' => '2026-10-01']);
        $this->member(UserRole::Staff); // 種を流す（userWith() の前に 1 回）
        $user = $this->userWith($role, 'housing');
        $html = $this->actingAs($user)->get(route('housing.customers.surveys.edit', [$buyer, $survey]))->assertOk()->getContent();

        $this->assertEveryTargetOpensFor($html, $user);
        $destroy = route('housing.customers.surveys.destroy', [$buyer, $survey]);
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
