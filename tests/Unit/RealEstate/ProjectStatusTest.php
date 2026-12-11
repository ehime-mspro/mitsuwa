<?php

namespace Tests\Unit\RealEstate;

use App\Enums\ProjectStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 分譲地ステータスの「販売中以降か・販売前か」の判定を固定する（DB 非依存）。
 */
class ProjectStatusTest extends TestCase
{
    #[DataProvider('statuses')]
    public function test_selling_and_before_selling(string $value, bool $sellingOrSold, bool $beforeSelling): void
    {
        $status = ProjectStatus::from($value);
        $this->assertSame($sellingOrSold, $status->isSellingOrSold());
        $this->assertSame($beforeSelling, $status->isBeforeSelling());
    }

    public static function statuses(): array
    {
        return [
            'info_obtained' => ['info_obtained', false, true],
            'assessment' => ['assessment', false, true],
            'negotiating' => ['negotiating', false, true],
            'contracted' => ['contracted', false, true],
            'settled' => ['settled', false, true],
            'selling' => ['selling', true, false],
            'sold_out' => ['sold_out', true, false],
            'lost' => ['lost', false, false],
        ];
    }

    public function test_every_status_is_listed(): void
    {
        $this->assertSame(count(ProjectStatus::cases()), count(self::statuses()));
    }
}
