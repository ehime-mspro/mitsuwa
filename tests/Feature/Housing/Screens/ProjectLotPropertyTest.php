<?php

namespace Tests\Feature\Housing\Screens;

use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProject;
use App\Models\ReProjectCost;
use App\Models\ReProjectLot;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 建売の登録・編集と住宅事業の区画の API で、ほかに取られた分譲地の区画を選ばせない（1 区画 1 件）。
 * 区画の一覧（API・登録画面）・保存の断り・断られて戻った画面を、描いた画面から送る往復で見る。
 */
class ProjectLotPropertyTest extends HousingScreenTestCase
{
    private ReProject $project;

    /** @var array<int, ReProjectLot> 号地番号 => 区画 */
    private array $lots = [];

    private HsProperty $property;

    private HsCustomOrder $contractedOrder;

    private HsCustomOrder $estimateOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->project();
        ReProjectCost::create(['project_id' => $this->project->id, 'cost_item_id' => $this->costItem()->id, 'estimated_amount' => 24000000]);
        foreach ([2, 3, 4, 5] as $number) {
            $this->lots[$number] = $this->lot($this->project, $number, 10000000 + $number * 1000000);
        }

        // 区画 2: 建売（契約の前から区画を取る）／ 3: 契約の注文住宅 ／ 4: 見積りの注文住宅（取らない）／ 5: 空き
        $this->property = $this->property(['land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[2]->id]);
        $this->contractedOrder = $this->customOrder([
            'order_code' => 'CO-001', 'order_name' => '山田邸 新築工事', 'status' => 'contracted',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[3]->id,
        ]);
        $this->estimateOrder = $this->customOrder([
            'order_code' => 'CO-002', 'order_name' => '佐藤邸 新築工事', 'status' => 'estimation',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[4]->id,
        ]);
    }

    /** @return array<int, int> */
    private function ids(int ...$numbers): array
    {
        return array_map(fn (int $n) => $this->lots[$n]->id, $numbers);
    }

    private function lotsOf(array $response): array
    {
        return array_map(fn ($row) => $row['id'], $response['body']['lots']);
    }

    private function storeNeedle(): string
    {
        return 'action="' . route('housing.properties.store') . '"';
    }

    /** 登録画面で分譲地区画を選ぶ（区画の一覧は JS が API から取る。その応答をそのまま返す） */
    private function registrationForm(ReProjectLot $lot): array
    {
        $responses = [$this->apiResponse(route('api.housing.project-lots', ['project_id' => $this->project->id]))];

        return $this->browserForm($this->htmlOf(route('housing.properties.create')), $this->storeNeedle(), 'housingPropertyForm',
            'data.landSourceType = "project_lot"; data.onSourceTypeChange(); data.selectedProjectId = "' . $this->project->id . '"; data.onProjectChange();
             setImmediate(function () { data.selectedLotId = "' . $lot->id . '"; data.onLotChange(); });', $responses);
    }

    public function test_the_api_hides_lots_held_by_any_taker(): void
    {
        $response = $this->apiResponse(route('api.housing.project-lots', ['project_id' => $this->project->id]));

        $this->assertSame($this->ids(4, 5), $this->lotsOf($response));
    }

    public function test_the_api_keeps_the_current_owners_lot(): void
    {
        $base = ['project_id' => $this->project->id];

        $this->assertSame($this->ids(2, 4, 5), $this->lotsOf($this->apiResponse(route('api.housing.project-lots', $base + ['current_property_id' => $this->property->id]))));
        $this->assertSame($this->ids(3, 4, 5), $this->lotsOf($this->apiResponse(route('api.housing.project-lots', $base + ['current_custom_order_id' => $this->contractedOrder->id]))));
    }

    /** @return array<string, array{0: string}> */
    public static function malformedOwners(): array
    {
        return [
            'not a number' => ['&current_property_id=abc'],
            'an array' => ['&current_custom_order_id[]=1'],
            'no such owner' => ['&current_property_id=999999'],
        ];
    }

    #[DataProvider('malformedOwners')]
    public function test_a_malformed_owner_is_treated_as_none(string $query): void
    {
        $response = $this->actingAs($this->user)->getJson(route('api.housing.project-lots', ['project_id' => $this->project->id]) . $query);

        $response->assertOk();
        $this->assertSame($this->ids(4, 5), array_map(fn ($row) => $row['id'], $response->json('lots')));
    }

    public function test_the_registration_screen_offers_only_free_lots(): void
    {
        $form = $this->registrationForm($this->lots[5]);

        $this->assertSame($this->ids(4, 5), array_map(fn ($row) => $row['id'], $form['run']['state']['lots']));
        $this->assertSame([route('api.housing.project-lots', ['project_id' => $this->project->id])], array_column($form['run']['requests'], 'url'));
    }

    public function test_registering_on_a_lot_taken_after_the_screen_opened_is_refused(): void
    {
        $url = route('housing.properties.create');
        $form = $this->registrationForm($this->lots[5]);
        $this->assertSame((string) $this->lots[5]->id, $form['fields']['re_project_lot_id']);

        ReContract::create([
            'department' => 'realestate', 'contract_type' => 'subdivision_lot', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => '平井の区画', 'project_id' => $this->project->id, 'lot_id' => $this->lots[5]->id, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 10000000, 'cost_amount' => 8000000, 'created_by' => $this->user->id,
        ]);
        $before = HsProperty::count();
        $form = $this->fill($form, ['property_name' => '平井 建売 9']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, 'この区画（5号地）は契約「平井の区画（山田 太郎 様）」に紐づいています。ほかの区画を選んでください。');
        $this->assertSame($before, HsProperty::count());

        $again = $this->browserForm($html, $this->storeNeedle(), 'housingPropertyForm');
        $this->assertSame('', $again['fields']['re_project_lot_id'] ?? '', '取られた区画が選ばれたまま戻っている');
        $this->assertNull($again['run']['state']['computedLandCost'], '取られた区画から土地原価を計算している');
    }

    public function test_saving_the_edit_screen_keeps_the_lot_even_if_taken_elsewhere(): void
    {
        // 食い違ったデータ: HS-002 も同じ区画 2 を持っている
        $this->property(['property_code' => 'HS-002', 'property_name' => '平井 建売 2', 'land_source_type' => 'project_lot', 're_project_lot_id' => $this->lots[2]->id]);
        $url = route('housing.properties.edit', $this->property);

        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $this->property) . '"', 'housingPropertyForm');
        $this->assertSame((string) $this->lots[2]->id, $form['fields']['re_project_lot_id']);

        $html = $this->landed($this->submit($form, $url));

        $this->assertFlash($html, 'success', '建売物件「HS-001」を更新しました。');
        $this->assertSame($this->lots[2]->id, $this->property->fresh()->re_project_lot_id);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function takenLotSpellings(): array
    {
        return [
            'a plus sign' => ['+%d', 'taken'],
            'a decimal' => ['%d.0', 'integer'],
        ];
    }

    #[DataProvider('takenLotSpellings')]
    public function test_a_hand_made_update_with_a_spelling_trick_does_not_slip_through(string $format, string $expected): void
    {
        $url = route('housing.properties.edit', $this->property);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $this->property) . '"', 'housingPropertyForm');
        $form = $this->fill($form, ['re_project_lot_id' => sprintf($format, $this->lots[3]->id)]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, $expected === 'taken'
            ? 'この区画（3号地）は注文住宅「CO-001 山田邸 新築工事」に紐づいています。ほかの区画を選んでください。'
            : trans('validation.integer', ['attribute' => '区画']));
        $this->assertSame($this->lots[2]->id, $this->property->fresh()->re_project_lot_id);
    }

    public function test_a_hand_made_update_to_a_taken_lot_is_refused(): void
    {
        $url = route('housing.properties.edit', $this->property);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('housing.properties.update', $this->property) . '"', 'housingPropertyForm');
        $form = $this->fill($form, ['re_project_lot_id' => (string) $this->lots[3]->id]);

        $html = $this->landed($this->submit($form, $url));

        $this->assertErrorItem($html, 'この区画（3号地）は注文住宅「CO-001 山田邸 新築工事」に紐づいています。ほかの区画を選んでください。');
        $this->assertSame($this->lots[2]->id, $this->property->fresh()->re_project_lot_id);
    }
}
