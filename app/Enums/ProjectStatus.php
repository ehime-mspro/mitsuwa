<?php

namespace App\Enums;

enum ProjectStatus: string
{
    case InfoObtained = 'info_obtained';
    case Assessment   = 'assessment';
    case Negotiating  = 'negotiating';
    case Contracted   = 'contracted';
    case Settled      = 'settled';
    case Selling      = 'selling';
    case SoldOut      = 'sold_out';
    case Lost         = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::InfoObtained => '情報入手',
            self::Assessment   => '検討',
            self::Negotiating  => '交渉中',
            self::Contracted   => '契約',
            self::Settled      => '決済完了',
            self::Selling      => '販売中',
            self::SoldOut      => '販売済',
            self::Lost         => '不成立',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::InfoObtained => 'badge-prj-info',
            self::Assessment   => 'badge-prj-assess',
            self::Negotiating  => 'badge-prj-negotiate',
            self::Contracted   => 'badge-prj-contracted',
            self::Settled      => 'badge-prj-settled',
            self::Selling      => 'badge-prj-selling',
            self::SoldOut      => 'badge-prj-soldout',
            self::Lost         => 'badge-prj-lost',
        };
    }

    /**
     * 終了状態か（不成立）
     */
    public function isClosed(): bool
    {
        return $this === self::Lost;
    }

    /**
     * 販売中以降か（販売中・販売済）。不成約・不成立と販売前は含まない。
     * default を書かない: case を足したらここで落ちる。
     */
    public function isSellingOrSold(): bool
    {
        return match ($this) {
            self::Selling, self::SoldOut => true,
            self::InfoObtained, self::Assessment, self::Negotiating,
            self::Contracted, self::Settled, self::Lost => false,
        };
    }

    /**
     * 販売前か（情報入手から決済完了まで）。不成約・不成立は含まない。
     */
    public function isBeforeSelling(): bool
    {
        return match ($this) {
            self::InfoObtained, self::Assessment, self::Negotiating,
            self::Contracted, self::Settled => true,
            self::Selling, self::SoldOut, self::Lost => false,
        };
    }
}
