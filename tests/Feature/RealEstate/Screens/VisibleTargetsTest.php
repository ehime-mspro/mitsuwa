<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Enums\UserRole;
use App\Models\BuyerSurvey;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Support\DeletionBlockers;
use Illuminate\Database\Eloquent\Collection;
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

    public function test_blocker_items_carry_their_department(): void
    {
        $contract = ReContract::create([
            'department' => 'realestate', 'contract_type' => 'brokerage', 'status' => 'listing', 'property_name' => '勝山の土地',
            'created_by' => $this->user->id,
        ]);
        $property = HsProperty::create(['property_code' => 'HS-001', 'property_name' => '建売', 'status' => 'design', 'address' => '松山市', 'created_by' => $this->user->id]);
        $order = HsCustomOrder::create(['order_code' => 'CO-001', 'order_name' => '注文', 'status' => 'contracted', 'customer_name' => '山田', 'address' => '松山市', 'created_by' => $this->user->id]);

        $groups = DeletionBlockers::assemble(new Collection([$contract]), new Collection([$property]), new Collection([$order]));

        $this->assertSame(['realestate', 'housing', 'housing'], array_map(fn (array $g) => $g['items'][0]['department'], $groups));
    }

    /** 土地の区画に付いた建売・注文住宅へのリンクは、住宅事業に入れる人にだけ出す（文字は残す） */
    #[DataProvider('housingLinkUsers')]
    public function test_lot_owners_link_to_housing_only_for_housing_members(UserRole $role, array $departments, bool $links): void
    {
        $procurement = $this->landProcurement();
        $lot1 = $this->procurementLot($procurement);
        $lot2 = $this->procurementLot($procurement, ['lot_number' => 2]);
        $property = HsProperty::create([
            'property_code' => 'HS-001', 'property_name' => '勝山の建売', 'status' => 'construction',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => $lot1->id,
            'address' => '松山市', 'created_by' => $this->user->id,
        ]);
        $order = HsCustomOrder::create([
            'order_code' => 'CO-001', 'order_name' => '大西邸', 'status' => 'contracted', 'customer_name' => '大西',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => $lot2->id,
            'address' => '松山市', 'created_by' => $this->user->id,
        ]);

        $user = $this->userWith($role, ...$departments);
        $html = $this->actingAs($user)->get(route('realestate.procurements.show', $procurement))->assertOk()->getContent();

        $this->assertEveryTargetOpensFor($html, $user);
        $this->assertStringContainsString('HS-001 勝山の建売', $html);
        $this->assertStringContainsString('CO-001 大西邸', $html);
        foreach ([route('housing.properties.show', $property), route('housing.custom-orders.show', $order)] as $url) {
            $links ? $this->assertTargetShown($html, 'GET', $url) : $this->assertTargetNotShown($html, 'GET', $url);
        }
    }

    /** @return array<string, array{UserRole, list<string>, bool}> */
    public static function housingLinkUsers(): array
    {
        return [
            '不動産だけの管理者' => [UserRole::Manager, ['realestate'], false],
            '不動産と住宅事業の管理者' => [UserRole::Manager, ['realestate', 'housing'], true],
            '部署の行の無い経営層' => [UserRole::Executive, [], true],
        ];
    }

    /** 同じ区画の見積りの注文住宅 2 件は「、」でつなぎ、リンクでも文字でも「、」の前に空白を入れない */
    #[DataProvider('joinedOwnerUsers')]
    public function test_lot_owners_are_joined_without_a_space(array $departments, string $tag): void
    {
        $procurement = $this->landProcurement();
        $lot = $this->procurementLot($procurement);
        foreach (['CO-001' => '大西邸', 'CO-002' => '石井邸'] as $code => $name) {
            HsCustomOrder::create([
                'order_code' => $code, 'order_name' => $name, 'status' => 'estimation', 'customer_name' => $name,
                'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => $lot->id,
                'address' => '松山市', 'created_by' => $this->user->id,
            ]);
        }

        $user = $this->userWith(UserRole::Manager, ...$departments);
        $html = $this->actingAs($user)->get(route('realestate.procurements.show', $procurement))->assertOk()->getContent();

        $this->assertSame(1, preg_match('#CO-00[12] (?:大西邸|石井邸)</(a|span)>(\s*)、#u', $html, $m), '「、」でつないだ所が見つからない');
        $this->assertSame($tag, $m[1]);
        $this->assertSame('', $m[2], '「、」の前に空白がある');
        $this->assertSame(0, preg_match_all('#</(?:a|span)>\s+、#u', $html), '「、」の前に空白がある所がほかにもある');
    }

    /** @return array<string, array{list<string>, string}> */
    public static function joinedOwnerUsers(): array
    {
        return [
            '不動産と住宅事業の管理者（リンク）' => [['realestate', 'housing'], 'a'],
            '不動産だけの管理者（文字）' => [['realestate'], 'span'],
        ];
    }

    public function test_project_blockers_link_to_housing_only_for_housing_members(): void
    {
        $project = $this->project();
        $lot = $this->lot($project, 1, 20000000);
        $property = HsProperty::create([
            'property_code' => 'HS-001', 'property_name' => '平井の建売', 'status' => 'construction',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id,
            'address' => '松山市', 'created_by' => $this->user->id,
        ]);
        $url = route('housing.properties.show', $property);

        $only = $this->userWith(UserRole::Manager, 'realestate');
        $html = $this->actingAs($only)->get(route('realestate.projects.show', $project))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $only);
        $this->assertStringContainsString('HS-001 平井の建売', $html);
        $this->assertTargetNotShown($html, 'GET', $url);

        $both = $this->userWith(UserRole::Manager, 'realestate', 'housing');
        $html = $this->actingAs($both)->get(route('realestate.projects.show', $project))->assertOk()->getContent();
        $this->assertTargetShown($html, 'GET', $url);
    }

    public function test_contract_close_modal_is_not_rendered_for_staff(): void
    {
        $contract = ReContract::create([
            'department' => 'realestate', 'contract_type' => 'brokerage', 'status' => 'listing', 'property_name' => '勝山の土地',
            'brokerage_fee' => 100000, 'created_by' => $this->user->id,
        ]);
        $close = route('realestate.contracts.close', $contract);

        $staff = $this->userWith(UserRole::Staff, 'realestate');
        $html = $this->actingAs($staff)->get(route('realestate.contracts.show', $contract))->assertOk()->getContent();
        $this->assertEveryTargetOpensFor($html, $staff);
        $this->assertTargetNotShown($html, 'PATCH', $close);

        $manager = $this->userWith(UserRole::Manager, 'realestate');
        $html = $this->actingAs($manager)->get(route('realestate.contracts.show', $contract))->assertOk()->getContent();
        $this->assertTargetShown($html, 'PATCH', $close);
    }
}
