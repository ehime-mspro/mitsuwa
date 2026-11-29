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

    /** @return array<string, array{string, string, string}> 画面・土地元の形・見る人 */
    public static function landLinkCases(): array
    {
        $screens = [
            'housing.properties.show' => ['project_lot', 'procurement'],
            'housing.properties.edit' => ['project_lot', 'procurement'],
            'housing.custom-orders.show' => ['project_lot', 'procurement'],
            'housing.custom-orders.edit' => ['project_lot', 'procurement', 'free'],
            'housing.contracts.show-custom-order' => ['project_lot', 'procurement'],
            'housing.contracts.edit-custom-order' => ['project_lot', 'procurement', 'free'],
        ];
        $cases = [];
        foreach ($screens as $route => $shapes) {
            foreach ($shapes as $shape) {
                foreach (['housing-only', 'housing+realestate', 'executive'] as $who) {
                    $cases["{$route} / {$shape} / {$who}"] = [$route, $shape, $who];
                }
            }
        }

        return $cases;
    }

    /** 土地元の画面の見る人（Review Focus 1・2）。住宅事業だけの管理者は不動産に入れない */
    private function landViewer(string $who): \App\Models\User
    {
        $this->member(UserRole::Staff); // 種を流す（userWith() の前に 1 回）

        return match ($who) {
            'housing-only' => $this->userWith(UserRole::Manager, 'housing'),
            'housing+realestate' => $this->userWith(UserRole::Manager, 'housing', 'realestate'),
            'executive' => $this->userWith(UserRole::Executive),
        };
    }

    /** 土地元が分譲地の区画のもの・仕入れ案件のもの・土地を選べる契約前のもの。対象の画面の URL と、出るはずのリンクと文字を返す */
    private function landScreen(string $route, string $shape): array
    {
        if ($shape === 'procurement') {
            $source = $this->procurement(['property_type' => 'brokerage_land']);
            $attrs = ['land_source_type' => 'procurement', 're_procurement_id' => $source->id];
            $link = route('realestate.procurements.show', $source);
            $text = '勝山の土地';
        } else {
            [$project, $lot] = $this->pricedProject();
            $attrs = $shape === 'free' ? ['land_source_type' => 'customer_land'] : ['land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id];
            $link = route('realestate.projects.show', $project);
            $text = '平井分譲地';
        }

        if (str_starts_with($route, 'housing.properties.')) {
            $url = route($route, $this->property($attrs));
        } else {
            $order = $this->customOrder($attrs + ['status' => $shape === 'free' ? 'consultation' : 'contracted']);
            $url = route($route, $order);
        }

        return [$url, $link, $text];
    }

    /** 土地元の不動産へのリンクは、不動産に入れる人（経営層・不動産の所属）にだけ。入れない人には文字だけ */
    #[DataProvider('landLinkCases')]
    public function test_land_links_open_only_for_realestate_members(string $route, string $shape, string $who): void
    {
        [$url, $link, $text] = $this->landScreen($route, $shape);
        $user = $this->landViewer($who);
        $html = $this->actingAs($user)->get($url)->assertOk()->getContent();

        $this->assertEveryTargetOpensFor($html, $user);
        if ($shape === 'free') {
            return; // 土地を選ぶ画面。リンクは JS が組む（下のテスト）
        }
        $this->assertStringContainsString($text, $html);
        $who === 'housing-only'
            ? $this->assertTargetNotShown($html, 'GET', $link)
            : $this->assertTargetShown($html, 'GET', $link);
    }

    /** 契約の編集の JS の URL の対応表（`<script>` の中なので走査は見ない）。入れない人には空 */
    public function test_contract_edit_has_no_land_urls_for_outsiders(): void
    {
        $procurement = $this->procurement(['property_type' => 'brokerage_land']);
        [$project] = $this->pricedProject();
        $order = $this->customOrder(['land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 'status' => 'consultation']);
        $url = route('housing.contracts.edit-custom-order', $order);
        $this->member(UserRole::Staff);

        $outsider = $this->userWith(UserRole::Manager, 'housing');
        $html = $this->actingAs($outsider)->get($url)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/procurementUrls:\s*\[\]/', $html);
        $this->assertMatchesRegularExpression('/projectLotUrls:\s*\[\]/', $html);
        $this->assertStringNotContainsString('realestate\/procurements\/' . $procurement->id, $html);

        $member = $this->userWith(UserRole::Manager, 'housing', 'realestate');
        $html = $this->actingAs($member)->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('realestate\/procurements\/' . $procurement->id, $html);
    }
}
