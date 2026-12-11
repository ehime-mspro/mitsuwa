<?php

namespace Tests\Feature\RealEstate;

use App\Enums\ProcurementStatus;
use App\Enums\ProjectStatus;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Models\ReProject;
use App\Models\ReProjectLot;
use App\Support\LotStatusAutomation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\RealEstate\Screens\RealEstateScreenTestCase;

/**
 * 案件（仕入れ案件・分譲地）のステータスが変わったときの区画の書き換え。
 * 保存のあとに afterCaseStatusChange($案件, 保存前のステータス) を呼ぶ形（呼ぶ所は別の作業）。
 */
class CaseStatusLotAutomationTest extends RealEstateScreenTestCase
{
    private int $seq = 0;

    /** 案件の種類ごとの言葉。分譲地の「販売済」は sold_out */
    private function sold(string $kind): string
    {
        return $kind === 'project' ? 'sold_out' : 'sold';
    }

    private function enumOf(string $kind, ?string $value): ProcurementStatus|ProjectStatus|null
    {
        if ($value === null) {
            return null;
        }

        return $kind === 'project' ? ProjectStatus::from($value) : ProcurementStatus::from($value);
    }

    private function makeCase(string $kind, string $status): ReProcurement|ReProject
    {
        return $kind === 'project'
            ? $this->project(['status' => $status])
            : $this->landProcurement(['status' => $status]);
    }

    private function makeLot(ReProcurement|ReProject $case, string $status): ReProcurementLot|ReProjectLot
    {
        $this->seq++;
        if ($case instanceof ReProject) {
            return $this->lot($case, $this->seq, 10_000_000 + $this->seq, $status);
        }

        return $this->procurementLot($case, ['lot_number' => $this->seq, 'status' => $status]);
    }

    private function contractOn(ReProcurement|ReProject $case, ReProcurementLot|ReProjectLot $lot): void
    {
        $common = [
            'department' => 'realestate', 'status' => 'contracted', 'property_name' => '契約の区画',
            'buyer_id' => $this->buyer()->id, 'created_by' => $this->user->id,
        ];
        ReContract::create($case instanceof ReProject
            ? $common + ['contract_type' => 'subdivision_lot', 'project_id' => $case->id, 'lot_id' => $lot->id]
            : $common + ['contract_type' => 'procurement_land', 'procurement_id' => $case->id, 'procurement_lot_id' => $lot->id]);
    }

    private function buildingOn(ReProcurement|ReProject $case, ReProcurementLot|ReProjectLot $lot): void
    {
        $this->seq++;
        $common = [
            'property_code' => 'HS-' . $this->seq, 'property_name' => '建売', 'status' => 'design',
            'address' => '愛媛県松山市平井町2-2', 'created_by' => $this->user->id,
        ];
        HsProperty::create($case instanceof ReProject
            ? $common + ['land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id]
            : $common + ['land_source_type' => 'procurement', 're_procurement_id' => $case->id, 're_procurement_lot_id' => $lot->id]);
    }

    private function estimateOn(ReProcurement|ReProject $case, ReProcurementLot|ReProjectLot $lot): void
    {
        $this->seq++;
        $common = [
            'order_code' => 'CO-' . $this->seq, 'order_name' => '見積りの注文住宅', 'status' => 'estimation',
            'customer_name' => '大西 花子', 'address' => '愛媛県松山市平井町3-3', 'created_by' => $this->user->id,
        ];
        HsCustomOrder::create($case instanceof ReProject
            ? $common + ['land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id]
            : $common + ['land_source_type' => 'procurement', 're_procurement_id' => $case->id, 're_procurement_lot_id' => $lot->id]);
    }

    /**
     * 案件を $beforeStatus（null のときは前のステータスを渡さないだけで、案件は settled で作る）で作り、
     * $after に保存してから afterCaseStatusChange() を呼ぶ。
     */
    private function change(string $kind, ?string $before, string $after, ReProcurement|ReProject $case): void
    {
        $case->update(['status' => $after]);
        LotStatusAutomation::afterCaseStatusChange($case->fresh(), $this->enumOf($kind, $before));
    }

    /** @param array<int, ReProcurementLot|ReProjectLot> $lots */
    private function statuses(array $lots): array
    {
        return array_map(fn ($lot) => $lot->fresh()->status->value, $lots);
    }

    public static function kinds(): array
    {
        return ['procurement' => ['procurement'], 'project' => ['project']];
    }

    /** 販売中より前・終わり・販売済・前のステータスなし（null）から販売中にする。前のステータスの値は種類ごとに作る */
    public static function sellingFrom(): array
    {
        $rows = [];
        foreach (['procurement', 'project'] as $kind) {
            foreach (['settled', 'info_obtained', 'lost', 'sold', null] as $before) {
                $rows["{$kind} " . ($before ?? 'null')] = [$kind, $before];
            }
        }

        return $rows;
    }

    #[DataProvider('sellingFrom')]
    public function test_setting_selling_puts_every_unsold_lot_on_sale(string $kind, ?string $before): void
    {
        if ($before === 'sold') {
            $before = $this->sold($kind);
        }
        $case = $this->makeCase($kind, $before ?? 'settled');
        $free = $this->makeLot($case, 'unsold');
        $taken = $this->makeLot($case, 'unsold');
        $this->contractOn($case, $taken);
        $negotiating = $this->makeLot($case, 'negotiating');
        $sold = $this->makeLot($case, 'sold');
        $onSale = $this->makeLot($case, 'on_sale');

        $this->change($kind, $before, 'selling', $case);

        $this->assertSame(
            ['on_sale', 'on_sale', 'negotiating', 'sold', 'on_sale'],
            $this->statuses([$free, $taken, $negotiating, $sold, $onSale]),
        );
    }

    #[DataProvider('kinds')]
    public function test_saving_selling_again_keeps_unsold_lots(string $kind): void
    {
        $case = $this->makeCase($kind, 'selling');
        $lot = $this->makeLot($case, 'unsold');

        $this->change($kind, 'selling', 'selling', $case);

        $this->assertSame(['unsold'], $this->statuses([$lot]));
    }

    public static function turningBack(): array
    {
        $rows = [];
        foreach (['procurement', 'project'] as $kind) {
            foreach (['selling', 'sold'] as $before) {
                foreach (['settled', 'info_obtained'] as $after) {
                    $rows["{$kind} {$before} to {$after}"] = [$kind, $before, $after];
                }
            }
        }

        return $rows;
    }

    #[DataProvider('turningBack')]
    public function test_turning_back_frees_only_untaken_on_sale_lots(string $kind, string $before, string $after): void
    {
        if ($before === 'sold') {
            $before = $this->sold($kind);
        }
        $case = $this->makeCase($kind, $before);
        $free = $this->makeLot($case, 'on_sale');
        $contracted = $this->makeLot($case, 'on_sale');
        $this->contractOn($case, $contracted);
        $building = $this->makeLot($case, 'on_sale');
        $this->buildingOn($case, $building);
        $estimate = $this->makeLot($case, 'on_sale');
        $this->estimateOn($case, $estimate);
        $negotiating = $this->makeLot($case, 'negotiating');
        $sold = $this->makeLot($case, 'sold');

        $this->change($kind, $before, $after, $case);

        $this->assertSame(
            ['unsold', 'on_sale', 'on_sale', 'unsold', 'negotiating', 'sold'],
            $this->statuses([$free, $contracted, $building, $estimate, $negotiating, $sold]),
        );
    }

    #[DataProvider('kinds')]
    public function test_moving_to_lost_changes_nothing(string $kind): void
    {
        $case = $this->makeCase($kind, 'selling');
        $onSale = $this->makeLot($case, 'on_sale');
        $unsold = $this->makeLot($case, 'unsold');

        $this->change($kind, 'selling', 'lost', $case);

        $this->assertSame(['on_sale', 'unsold'], $this->statuses([$onSale, $unsold]));
    }

    public static function withinBeforeSelling(): array
    {
        $rows = [];
        foreach (['procurement', 'project'] as $kind) {
            $rows["{$kind} settled to contracted"] = [$kind, 'settled', 'contracted'];
            $rows["{$kind} info_obtained to settled"] = [$kind, 'info_obtained', 'settled'];
        }

        return $rows;
    }

    #[DataProvider('withinBeforeSelling')]
    public function test_moves_within_before_selling_change_nothing(string $kind, string $before, string $after): void
    {
        $case = $this->makeCase($kind, $before);
        $unsold = $this->makeLot($case, 'unsold');
        $onSale = $this->makeLot($case, 'on_sale');

        $this->change($kind, $before, $after, $case);

        $this->assertSame(['unsold', 'on_sale'], $this->statuses([$unsold, $onSale]));
    }

    #[DataProvider('kinds')]
    public function test_moving_from_before_selling_to_sold_changes_nothing(string $kind): void
    {
        $case = $this->makeCase($kind, 'settled');
        $unsold = $this->makeLot($case, 'unsold');

        $this->change($kind, 'settled', $this->sold($kind), $case);

        $this->assertSame(['unsold'], $this->statuses([$unsold]));
    }

    #[DataProvider('kinds')]
    public function test_lots_of_another_case_are_untouched(string $kind): void
    {
        $case = $this->makeCase($kind, 'settled');
        $this->makeLot($case, 'unsold');
        $other = $kind === 'project'
            ? $this->project(['project_code' => 'RE-PRJ-002', 'project_name' => '別の分譲地', 'status' => 'settled'])
            : $this->landProcurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '別の土地', 'status' => 'settled']);
        $otherLot = $this->makeLot($other, 'unsold');

        $this->change($kind, 'settled', 'selling', $case);

        $this->assertSame(['unsold'], $this->statuses([$otherLot]));
    }
}
