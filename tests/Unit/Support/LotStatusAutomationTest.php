<?php

namespace Tests\Unit\Support;

use App\Enums\ProcurementStatus;
use App\Enums\ProjectStatus;
use App\Support\LotStatusAutomation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LotStatusAutomationTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_unsold_lot_status(ProcurementStatus|ProjectStatus|null $status, string $expected): void
    {
        $this->assertSame($expected, LotStatusAutomation::unsoldLotStatus($status)->value);
    }

    public static function cases(): array
    {
        return [
            'procurement info_obtained' => [ProcurementStatus::InfoObtained, 'unsold'],
            'procurement site_survey' => [ProcurementStatus::SiteSurvey, 'unsold'],
            'procurement assessment' => [ProcurementStatus::Assessment, 'unsold'],
            'procurement negotiating' => [ProcurementStatus::Negotiating, 'unsold'],
            'procurement contracted' => [ProcurementStatus::Contracted, 'unsold'],
            'procurement settled' => [ProcurementStatus::Settled, 'unsold'],
            'procurement selling' => [ProcurementStatus::Selling, 'on_sale'],
            'procurement sold' => [ProcurementStatus::Sold, 'on_sale'],
            'procurement lost' => [ProcurementStatus::Lost, 'unsold'],
            'project info_obtained' => [ProjectStatus::InfoObtained, 'unsold'],
            'project assessment' => [ProjectStatus::Assessment, 'unsold'],
            'project negotiating' => [ProjectStatus::Negotiating, 'unsold'],
            'project contracted' => [ProjectStatus::Contracted, 'unsold'],
            'project settled' => [ProjectStatus::Settled, 'unsold'],
            'project selling' => [ProjectStatus::Selling, 'on_sale'],
            'project sold_out' => [ProjectStatus::SoldOut, 'on_sale'],
            'project lost' => [ProjectStatus::Lost, 'unsold'],
            'null' => [null, 'unsold'],
        ];
    }

    public function test_every_status_is_listed(): void
    {
        $this->assertSame(
            count(ProcurementStatus::cases()) + count(ProjectStatus::cases()) + 1,
            count(self::cases()),
        );
    }
}
