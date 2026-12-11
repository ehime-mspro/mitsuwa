<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Models\HsProperty;
use App\Models\ReProcurement;
use App\Models\ReProcurementLot;
use App\Models\ReProject;
use App\Models\ReProjectLot;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ExpectsSaveFailure;
use Tests\Concerns\FailsImportWrites;

/**
 * 案件（仕入れ案件・分譲地）のステータスを手で変えたら、区画のステータスも同じトランザクションで変わる（2026-12-09 の決まり）。
 *
 * 4 つの経路（仕入れ案件・分譲地 × 一覧の小窓・編集画面）を、描いた画面から送る。
 * 一覧の小窓は画面の JS が組んだ要求をそのまま送り、編集画面は描いたフォームを送る。
 */
class CaseStatusLotScreensTest extends RealEstateScreenTestCase
{
    use ExpectsSaveFailure;
    use FailsImportWrites;

    /** 仕入れ案件の一覧の小窓で $to を選んで送る */
    private function procurementList(ReProcurement $procurement, string $from, string $to)
    {
        $html = $this->htmlOf(route('realestate.procurements.index', ['status' => $from]));
        $steps = 'data.select(data.options.find(function (o) { return o.value === ' . json_encode($to) . '; }));';
        $run = $this->driveAlpine($html, 'realestateStatusCell', $this->xData($html, 'realestateStatusCell'), $steps);

        return $this->sendCaptured($run['requests'][0]);
    }

    /** 分譲地の一覧の小窓で $to を選んで送る */
    private function projectList(ReProject $project, string $from, string $to)
    {
        $html = $this->htmlOf(route('realestate.projects.index', ['status' => $from]));
        $steps = 'data.select(data.options.find(function (o) { return o.value === ' . json_encode($to) . '; }));';
        $run = $this->driveAlpine($html, 'projectStatusCell', $this->xData($html, 'projectStatusCell'), $steps);

        return $this->sendCaptured($run['requests'][0]);
    }

    /** 仕入れ案件の編集画面を $values で書き換えて送る */
    private function procurementEdit(ReProcurement $procurement, array $values)
    {
        $url = route('realestate.procurements.edit', $procurement);
        $form = $this->browserForm($this->htmlOf($url), 'action="' . route('realestate.procurements.update', $procurement) . '"', 'procurementForm', '', [], null, ['function supplierPicker(']);

        return $this->submit($this->fill($form, $values), $url);
    }

    /** 分譲地の編集画面を $values で書き換えて送る */
    private function projectEdit(ReProject $project, array $values)
    {
        $url = route('realestate.projects.edit', $project);
        $form = $this->parseForm($this->htmlOf($url), 'action="' . route('realestate.projects.update', $project) . '"');

        return $this->submit($this->fill($form, $values), $url);
    }

    private function procurementProperty(ReProcurement $procurement, ReProcurementLot $lot, string $code = 'HS-001'): HsProperty
    {
        return HsProperty::create([
            'property_code' => $code, 'property_name' => '勝山の建売', 'status' => 'design',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => $lot->id,
            'address' => '愛媛県松山市勝山町2-2', 'created_by' => $this->user->id,
        ]);
    }

    private function projectProperty(ReProjectLot $lot, string $code = 'HS-001'): HsProperty
    {
        return HsProperty::create([
            'property_code' => $code, 'property_name' => '平井の建売', 'status' => 'design',
            'land_source_type' => 'project_lot', 're_project_lot_id' => $lot->id,
            'address' => '愛媛県松山市平井町2-2', 'created_by' => $this->user->id,
        ]);
    }

    public function test_setting_selling_from_the_procurement_list_puts_unsold_lots_on_sale(): void
    {
        $procurement = $this->landProcurement(['status' => 'settled']);
        $unsold = $this->procurementLot($procurement, ['lot_number' => 1, 'status' => 'unsold']);
        $negotiating = $this->procurementLot($procurement, ['lot_number' => 2, 'status' => 'negotiating']);

        $response = $this->procurementList($procurement, 'settled', 'selling');

        $response->assertOk();
        $this->assertTrue($response->json('success'));
        $this->assertSame('selling', $response->json('status.value'));
        $this->assertSame('selling', $procurement->fresh()->status->value);
        $this->assertSame('on_sale', $unsold->fresh()->status->value);
        $this->assertSame('negotiating', $negotiating->fresh()->status->value);
    }

    public function test_turning_back_from_the_procurement_edit_frees_untaken_lots(): void
    {
        $procurement = $this->landProcurement(['status' => 'selling']);
        $free = $this->procurementLot($procurement, ['lot_number' => 1, 'status' => 'on_sale']);
        $taken = $this->procurementLot($procurement, ['lot_number' => 2, 'status' => 'on_sale']);
        $this->procurementProperty($procurement, $taken);

        $html = $this->landed($this->procurementEdit($procurement, ['status' => 'settled']));

        $this->assertFlash($html, 'success', '仕入れ案件「RE-PRC-001」を更新しました。');
        $this->assertSame('settled', $procurement->fresh()->status->value);
        $this->assertSame('unsold', $free->fresh()->status->value);
        $this->assertSame('on_sale', $taken->fresh()->status->value);
    }

    public function test_setting_selling_from_the_project_list_puts_unsold_lots_on_sale(): void
    {
        $project = $this->project(['status' => 'settled']);
        $unsold = $this->lot($project, 1, 10000000, 'unsold');
        $sold = $this->lot($project, 2, 11000000, 'sold');

        $response = $this->projectList($project, 'settled', 'selling');

        $response->assertOk();
        $this->assertSame('selling', $project->fresh()->status->value);
        $this->assertSame('on_sale', $unsold->fresh()->status->value);
        $this->assertSame('sold', $sold->fresh()->status->value);
    }

    public function test_turning_back_from_the_project_edit_frees_untaken_lots(): void
    {
        $project = $this->project(['status' => 'selling']);
        $free = $this->lot($project, 1, 10000000, 'on_sale');
        $taken = $this->lot($project, 2, 11000000, 'on_sale');
        $this->projectProperty($taken);

        $html = $this->landed($this->projectEdit($project, ['status' => 'settled']));

        $this->assertFlash($html, 'success', '分譲地「RE-PRJ-001」を更新しました。');
        $this->assertSame('settled', $project->fresh()->status->value);
        $this->assertSame('unsold', $free->fresh()->status->value);
        $this->assertSame('on_sale', $taken->fresh()->status->value);
    }

    /** 販売中のまま保存し直しても、手で未販売にした区画はそのまま（きっかけは「販売中でなかった → 販売中」だけ） */
    public static function savingKinds(): array
    {
        return ['土地' => ['procurement'], '分譲地' => ['project']];
    }

    #[DataProvider('savingKinds')]
    public function test_saving_the_edit_as_selling_again_keeps_unsold_lots(string $kind): void
    {
        if ($kind === 'procurement') {
            $case = $this->landProcurement(['status' => 'selling']);
            $lot = $this->procurementLot($case, ['lot_number' => 1, 'status' => 'unsold']);
            $html = $this->landed($this->procurementEdit($case, ['property_name' => '勝山の土地（改）']));
        } else {
            $case = $this->project(['status' => 'selling']);
            $lot = $this->lot($case, 1, 10000000, 'unsold');
            $html = $this->landed($this->projectEdit($case, ['project_name' => '平井分譲地（改）']));
        }

        $this->assertStringContainsString('を更新しました。', $html);
        $this->assertSame('selling', $case->fresh()->status->value);
        $this->assertSame('unsold', $lot->fresh()->status->value);
    }

    public function test_moving_to_lost_from_the_list_keeps_lots(): void
    {
        $procurement = $this->landProcurement(['status' => 'selling']);
        $onSale = $this->procurementLot($procurement, ['lot_number' => 1, 'status' => 'on_sale']);
        $unsold = $this->procurementLot($procurement, ['lot_number' => 2, 'status' => 'unsold']);

        $this->procurementList($procurement, 'selling', 'lost')->assertOk();

        $this->assertSame('lost', $procurement->fresh()->status->value);
        $this->assertSame('on_sale', $onSale->fresh()->status->value);
        $this->assertSame('unsold', $unsold->fresh()->status->value);
    }

    public static function failingRoutes(): array
    {
        return ['仕入れ案件の小窓' => ['procurement-list'], '仕入れ案件の編集' => ['procurement-edit'], '分譲地の小窓' => ['project-list'], '分譲地の編集' => ['project-edit']];
    }

    /** 区画の書き込みで落ちたら、案件も区画も変わらない（画面は今どおり 500） */
    #[DataProvider('failingRoutes')]
    public function test_a_failed_lot_write_rolls_back_the_case(string $route): void
    {
        if (str_starts_with($route, 'procurement')) {
            $case = $this->landProcurement(['status' => 'settled']);
            $lot = $this->procurementLot($case, ['lot_number' => 1, 'status' => 'unsold']);
            $send = $route === 'procurement-list'
                ? fn () => $this->procurementList($case, 'settled', 'selling')
                : fn () => $this->procurementEdit($case, ['status' => 'selling']);
            $pattern = '/^update "re_procurement_lots" /i';
        } else {
            $case = $this->project(['status' => 'settled']);
            $lot = $this->lot($case, 1, 10000000, 'unsold');
            $send = $route === 'project-list'
                ? fn () => $this->projectList($case, 'settled', 'selling')
                : fn () => $this->projectEdit($case, ['status' => 'selling']);
            $pattern = '/^update "re_project_lots" /i';
        }
        // 画面を描いたあと（要求を組むとき）ではなく、送る直前に落とす
        $this->failQuery($pattern);

        $this->assertSaveFails($send);

        $this->assertSame('settled', $case->fresh()->status->value, '区画の書き込みで落ちたのに案件が変わった');
        $this->assertSame('unsold', $lot->fresh()->status->value);
    }
}
