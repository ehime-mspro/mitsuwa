<?php

namespace Tests\Feature\RealEstate;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProject;
use App\Models\ReProjectLot;
use App\Support\ProjectLotClaims;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase;

/**
 * 分譲地の区画が「取られている」かの判定。
 *
 * ⚠ 取られているかは紐付けで決め、区画のステータスでは決めない（区画 5 は成約のステータスだけで、紐付けは無い）。
 * ⚠ 取るもの: 不動産の契約・建売（契約の前から）・契約以降の注文住宅。見積り以前の注文住宅は数えない。
 */
class ProjectLotClaimsTest extends RealEstateScreenTestCase
{
    private ReProject $p;

    /** @var array<int, ReProjectLot> 号地 => 区画 */
    private array $lots = [];

    private ReContract $contract;

    private HsProperty $property;

    private HsCustomOrder $estimate;

    private HsCustomOrder $contracted;

    protected function setUp(): void
    {
        parent::setUp();

        // 区画 1: 契約 ／ 2: 建売 ／ 3: 見積りの注文住宅 ／ 4: 契約の注文住宅 ／ 5: 成約のステータスだけ ／ 6: 空き
        $this->p = $this->project();
        foreach ([1, 2, 3, 4, 6] as $n) {
            $this->lots[$n] = $this->lot($this->p, $n, 10_000_000 + $n);
        }
        $this->lots[5] = $this->lot($this->p, 5, 10_000_005, 'sold');

        $this->contract = $this->contractOn($this->lots[1], $this->p, '平井の区画');
        $this->property = $this->propertyOn($this->lots[2]);
        $this->estimate = $this->orderOn($this->lots[3], 'estimation', 'CO-001', '平井の見積り');
        $this->contracted = $this->orderOn($this->lots[4], 'contracted', 'CO-002', '平井の注文住宅');

        // ほかの分譲地 Q の区画 1 に契約
        $q = $this->project(['project_code' => 'RE-PRJ-002', 'project_name' => '別の分譲地']);
        $this->contractOn($this->lot($q, 1, 9_000_000), $q, '別の分譲地の区画');
    }

    private function contractOn(ReProjectLot $lot, ReProject $project, string $name): ReContract
    {
        return ReContract::create([
            'department' => 'realestate',
            'contract_type' => 'subdivision_lot',
            'status' => 'contracted',
            'property_name' => $name,
            'project_id' => $project->id,
            'lot_id' => $lot->id,
            'buyer_id' => $this->buyer()->id,
            'created_by' => $this->user->id,
        ]);
    }

    private function propertyOn(?ReProjectLot $lot, string $code = 'HS-001', string $name = '平井の建売'): HsProperty
    {
        return HsProperty::create([
            'property_code' => $code,
            'property_name' => $name,
            'status' => 'design',
            'land_source_type' => 'project_lot',
            're_project_lot_id' => $lot?->id,
            'address' => '愛媛県松山市平井町2-2',
            'created_by' => $this->user->id,
        ]);
    }

    private function orderOn(?ReProjectLot $lot, string $status, string $code, string $name): HsCustomOrder
    {
        return HsCustomOrder::create([
            'order_code' => $code,
            'order_name' => $name,
            'status' => $status,
            'customer_name' => '大西 花子',
            'land_source_type' => 'project_lot',
            're_project_lot_id' => $lot?->id,
            'address' => '愛媛県松山市平井町3-3',
            'created_by' => $this->user->id,
        ]);
    }

    /** @return array<int, int> 区画の id */
    private function ids(int ...$numbers): array
    {
        return array_map(fn (int $n) => $this->lots[$n]->id, $numbers);
    }

    private function taken(int $number, string $taker): string
    {
        return "この区画（{$number}号地）は{$taker}に紐づいています。ほかの区画を選んでください。";
    }

    public function test_taken_lots_follow_links_not_status(): void
    {
        // 土地の区画の列は読まない: 区画 6 と同じ番号を土地の区画の列に入れた契約・注文住宅があっても結果は同じ
        ReContract::create([
            'department' => 'realestate',
            'contract_type' => 'procurement_land',
            'status' => 'contracted',
            'property_name' => '土地の契約',
            'procurement_lot_id' => $this->lots[6]->id,
            'buyer_id' => $this->buyer()->id,
            'created_by' => $this->user->id,
        ]);
        HsCustomOrder::create([
            'order_code' => 'CO-009',
            'order_name' => '土地の注文住宅',
            'status' => 'contracted',
            'customer_name' => '大西 花子',
            'land_source_type' => 'procurement',
            're_procurement_lot_id' => $this->lots[6]->id,
            'address' => '愛媛県松山市勝山町3-3',
            'created_by' => $this->user->id,
        ]);

        $this->assertSame($this->ids(1, 2, 4), ProjectLotClaims::takenLotIds([$this->p->id]));
        $this->assertSame([], ProjectLotClaims::takenLotIds([]));
        $this->assertSame([], ProjectLotClaims::takenLotIds(['abc']));
    }

    public function test_the_record_itself_is_not_counted(): void
    {
        $this->assertSame($this->ids(1, 4), ProjectLotClaims::takenLotIds([$this->p->id], $this->property));
        $this->assertSame($this->ids(2, 4), ProjectLotClaims::takenLotIds([$this->p->id], $this->contract));
        $this->assertSame($this->ids(1, 2), ProjectLotClaims::takenLotIds([$this->p->id], $this->contracted));
    }

    public function test_the_taker_is_named_like_the_deletion_blockers(): void
    {
        $this->assertSame('契約「平井の区画（山田 太郎 様）」', ProjectLotClaims::takerLabel($this->lots[1]->id));
        $this->assertSame('建売物件「HS-001 平井の建売」', ProjectLotClaims::takerLabel($this->lots[2]->id));
        $this->assertSame('注文住宅「CO-002 平井の注文住宅」', ProjectLotClaims::takerLabel($this->lots[4]->id));
        foreach ([3, 5, 6] as $n) {
            $this->assertNull(ProjectLotClaims::takerLabel($this->lots[$n]->id));
        }
        $this->assertNull(ProjectLotClaims::takerLabel($this->lots[2]->id, $this->property));
    }

    public function test_excluded_lots_keep_the_lot_the_record_holds(): void
    {
        $this->assertSame($this->ids(1, 2, 4), ProjectLotClaims::excludedLotIds([$this->p->id], null));
        $this->assertSame($this->ids(1, 2, 4), ProjectLotClaims::excludedLotIds([$this->p->id], $this->estimate));

        // 建売 HS-002 を区画 2 にも付けた食い違い: 今の区画 2 は残す
        $this->propertyOn($this->lots[2], 'HS-002', '二つ目の建売');
        $this->assertSame($this->ids(1, 4), ProjectLotClaims::excludedLotIds([$this->p->id], $this->property));
    }

    public function test_a_new_pick_of_a_taken_lot_is_refused(): void
    {
        $this->assertSame(
            $this->taken(2, '建売物件「HS-001 平井の建売」'),
            ProjectLotClaims::refusal($this->lots[2]->id, null, false),
        );
        $this->assertNull(ProjectLotClaims::refusal($this->lots[6]->id, null, false));
        $this->assertNull(ProjectLotClaims::refusal($this->lots[3]->id, null, false));
        // 未保存の建売を渡しても「新しく選ぶ」と同じ
        $this->assertSame(
            $this->taken(2, '建売物件「HS-001 平井の建売」'),
            ProjectLotClaims::refusal($this->lots[2]->id, new HsProperty, false),
        );
    }

    public function test_a_plus_signed_lot_id_is_read_like_the_integer_rule_does(): void
    {
        $sentence = $this->taken(2, '建売物件「HS-001 平井の建売」');
        $id = $this->lots[2]->id;

        $this->assertSame($sentence, ProjectLotClaims::refusal('+' . $id, null, false), '+ 付きの id（integer の規則は通す）で確認が飛ばされた');
        $this->assertSame($sentence, ProjectLotClaims::refusal(' ' . $id . ' ', null, false));
        // 「3.0」は integer の規則が断る（ここでは読まない）
        $this->assertNull(ProjectLotClaims::refusal($id . '.0', null, false));
    }

    public function test_typed_values_of_a_json_body_are_read_like_the_integer_rule_does(): void
    {
        $sentence = $this->taken(2, '建売物件「HS-001 平井の建売」');
        $id = $this->lots[2]->id;

        $this->assertSame($sentence, ProjectLotClaims::refusal((float) $id, null, false), 'float の id（integer の規則は通す）で確認が飛ばされた');
        $this->assertSame(
            ProjectLotClaims::refusal(1, null, false),
            ProjectLotClaims::refusal(true, null, false),
            'true は integer の規則で 1 と読まれる',
        );
        $this->assertNull(ProjectLotClaims::refusal($id + 0.5, null, false));
        $this->assertNull(ProjectLotClaims::refusal([$id], null, false));
        $this->assertNull(ProjectLotClaims::refusal(null, null, false));
    }

    public function test_keeping_the_held_lot_is_not_refused_even_if_taken_elsewhere(): void
    {
        $other = $this->propertyOn($this->lots[1], 'HS-002', '二つ目の建売');
        $this->assertNull(ProjectLotClaims::refusal($this->lots[1]->id, $other, false));
    }

    public function test_changing_to_a_taken_lot_is_refused(): void
    {
        $this->assertSame(
            $this->taken(4, '注文住宅「CO-002 平井の注文住宅」'),
            ProjectLotClaims::refusal($this->lots[4]->id, $this->property, false),
        );
    }

    public function test_taking_the_held_lot_in_this_save_is_refused_if_taken_elsewhere(): void
    {
        $this->propertyOn($this->lots[3], 'HS-003', '三つ目の建売');
        $this->assertSame(
            $this->taken(3, '建売物件「HS-003 三つ目の建売」'),
            ProjectLotClaims::refusal($this->lots[3]->id, $this->estimate, true),
        );
        $this->assertNull(ProjectLotClaims::refusal($this->lots[3]->id, $this->estimate, false));
    }

    public function test_the_held_lot_is_read_from_the_saved_value(): void
    {
        $this->property->re_project_lot_id = $this->lots[4]->id; // 保存しない
        $this->assertNull(ProjectLotClaims::refusal($this->lots[2]->id, $this->property, false));
        $this->assertNotNull(ProjectLotClaims::refusal($this->lots[4]->id, $this->property, false));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unreadableLotIds(): array
    {
        return ['abc' => ['abc'], '空文字' => [''], 'null' => [null], '配列' => [['2']], '無い id' => [999999]];
    }

    #[DataProvider('unreadableLotIds')]
    public function test_unreadable_or_missing_lots_are_left_to_validation(mixed $lotId): void
    {
        $this->assertNull(ProjectLotClaims::refusal($lotId, null, false));
    }

    public function test_the_housing_selection(): void
    {
        $selection = ProjectLotClaims::housingSelection($this->lots[6]->id, null);
        $this->assertSame($this->p->id, $selection['projectId']);
        $this->assertSame($this->ids(3, 5, 6), array_column($selection['lots'], 'id'));
        $this->assertSame($this->lots[6]->id, $selection['lotId']);

        $taken = ProjectLotClaims::housingSelection($this->lots[2]->id, null);
        $this->assertNull($taken['lotId']);
        $this->assertNotContains($this->lots[2]->id, array_column($taken['lots'], 'id'));

        $held = ProjectLotClaims::housingSelection($this->lots[2]->id, $this->property);
        $this->assertSame($this->lots[2]->id, $held['lotId']);

        $empty = ['projectId' => null, 'lots' => [], 'lotId' => null];
        $this->assertSame($empty, ProjectLotClaims::housingSelection('abc', null));
        $this->assertSame($empty, ProjectLotClaims::housingSelection(999999, null));
    }
}
