<?php

namespace Tests\Feature\RealEstate\Screens;

use App\Enums\UserRole;
use App\Models\HsContract;
use App\Models\HsCustomOrder;
use App\Models\HsProperty;
use App\Models\ReContract;
use App\Models\ReProcurement;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksVisibleTargets;

/**
 * 仕入れ案件の詳細の「建売・注文住宅」のカード
 * （設計書 2026-12-06-procurement-housing-links-design）。
 *
 * この案件を土地元にしている建売・注文住宅を、種別・番号と名前・区画・ステータス・契約日で並べ、
 * 区画の無い案件が取られているときは、ほかの登録画面で選べない理由を 1 行で出す。
 */
class ProcurementHousingLinksTest extends RealEstateScreenTestCase
{
    use ChecksVisibleTargets;

    private const NOT_SELECTABLE = 'ほかの契約・建売・注文住宅の登録画面では選べません';

    private const NOTE = '※ 建売物件（契約の前から）と「契約」以降の注文住宅は、この仕入れ案件を使います（区画のある土地は、選んだ区画を使います）。見積り以前の注文住宅は使いません。';

    private function show(ReProcurement $procurement): string
    {
        return $this->actingAs($this->user)
            ->get(route('realestate.procurements.show', $procurement))
            ->assertOk()
            ->getContent();
    }

    /** `id="housing-links"` を持つ要素（無ければ null） */
    private function card(string $html): ?string
    {
        $at = strpos($html, 'id="housing-links"');
        if ($at === false) {
            return null;
        }
        $start = strrpos(substr($html, 0, $at), '<');
        preg_match('/^<(\w+)/', substr($html, $start), $m);

        return $this->balancedElement($html, $start, $m[1]);
    }

    /** @return list<list<string>> `<tbody>` の各行の各セルの文字 */
    private function rows(string $card): array
    {
        $this->assertSame(1, preg_match('/<tbody\b[^>]*>(.*?)<\/tbody>/s', $card, $body), '表の <tbody> が無い');
        preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/s', $body[1], $trs);

        return array_map(function (string $tr): array {
            preg_match_all('/<td\b[^>]*>(.*?)<\/td>/s', $tr, $tds);

            return array_map(fn (string $td) => trim(preg_replace('/\s+/u', ' ', strip_tags($td))), $tds[1]);
        }, $trs[1]);
    }

    private function buildingOn(ReProcurement $procurement, array $overrides = []): HsProperty
    {
        return HsProperty::create(array_merge([
            'property_code' => 'HS-001', 'property_name' => '勝山の建売', 'status' => 'construction',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町2-2', 'created_by' => $this->user->id,
        ], $overrides));
    }

    private function orderOn(ReProcurement $procurement, string $status, array $overrides = []): HsCustomOrder
    {
        return HsCustomOrder::create(array_merge([
            'order_code' => 'CO-001', 'order_name' => '大西邸', 'status' => $status, 'customer_name' => '大西 花子',
            'land_source_type' => 'procurement', 're_procurement_id' => $procurement->id, 're_procurement_lot_id' => null,
            'address' => '愛媛県松山市勝山町3-3', 'created_by' => $this->user->id,
        ], $overrides));
    }

    private function contractOn(ReProcurement $procurement): ReContract
    {
        return ReContract::create([
            'department' => 'realestate', 'contract_type' => 'procurement_house', 'status' => 'contracted', 'contract_date' => '2026-09-01',
            'property_name' => $procurement->property_name, 'address' => $procurement->address,
            'procurement_id' => $procurement->id, 'procurement_lot_id' => null, 'buyer_id' => $this->buyer()->id,
            'contract_amount_land' => 20000000, 'cost_amount' => 15000000, 'created_by' => $this->user->id,
        ]);
    }

    private function buildingContract(HsProperty $property, string $date = '2026-09-01'): HsContract
    {
        return HsContract::create([
            'property_id' => $property->id, 'customer_name' => '平井 一郎',
            'selling_price_land' => 10000000, 'selling_price_building' => 15000000,
            'contract_date' => $date, 'created_by' => $this->user->id,
        ]);
    }

    public function test_the_card_is_hidden_without_housing_on_the_land(): void
    {
        $this->assertNull($this->card($this->show($this->procurement())));

        $sold = $this->procurement(['procurement_code' => 'RE-PRC-002']);
        $this->contractOn($sold);
        $this->assertNull($this->card($this->show($sold)));
    }

    public function test_rows_show_kind_name_lot_status_and_contract_date(): void
    {
        $procurement = $this->procurement();
        // 注文住宅を先に作っても、建売が先に並ぶ
        $this->orderOn($procurement, 'estimation');
        $this->buildingContract($this->buildingOn($procurement));

        $card = $this->card($this->show($procurement));

        $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
        $this->assertStringContainsString('建売・注文住宅', $card);
        $this->assertStringContainsString(self::NOTE, $card);
        $this->assertSame([
            ['建売物件', 'HS-001 勝山の建売', '—', '建築中', '2026/09/01'],
            ['注文住宅', 'CO-001 大西邸', '—', '見積り', '—'],
        ], $this->rows($card));
    }

    public function test_a_lot_number_is_shown_for_land_with_lots(): void
    {
        $procurement = $this->landProcurement();
        $lot = $this->procurementLot($procurement, ['lot_number' => 2]);
        $this->buildingOn($procurement, ['re_procurement_lot_id' => $lot->id]);

        $html = $this->show($procurement);
        $card = $this->card($html);

        $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
        $this->assertSame('2号地', $this->rows($card)[0][2]);
        $this->assertStringNotContainsString(self::NOT_SELECTABLE, $html);
    }

    /** 注文住宅の行も、区画と契約日を注文住宅自身から出す（建売の行だけ見ると注文住宅側を空にしても緑） */
    public function test_an_order_row_shows_its_lot_and_contract_date(): void
    {
        $procurement = $this->landProcurement();
        $lot = $this->procurementLot($procurement, ['lot_number' => 3]);
        $this->orderOn($procurement, 'contracted', ['re_procurement_lot_id' => $lot->id, 'contract_date' => '2026-10-15']);

        $card = $this->card($this->show($procurement));

        $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
        $this->assertSame([
            ['注文住宅', 'CO-001 大西邸', '3号地', '契約', '2026/10/15'],
        ], $this->rows($card));
    }

    public function test_only_housing_using_this_procurement_as_land_source_is_listed(): void
    {
        $procurement = $this->procurement();
        $other = $this->procurement(['procurement_code' => 'RE-PRC-002', 'property_name' => '道後の家']);
        $this->buildingOn($procurement);
        $this->buildingOn($other, ['property_code' => 'HS-002']);
        // 土地元をお客様の土地に替えたのに、仕入れ案件の番号が残った古い行
        $this->buildingOn($procurement, ['property_code' => 'HS-003', 'land_source_type' => 'customer_land']);
        $this->orderOn($procurement, 'estimation', ['order_code' => 'CO-003', 'land_source_type' => 'customer_land']);
        $this->orderOn($other, 'estimation', ['order_code' => 'CO-009']);

        $card = $this->card($this->show($procurement));

        $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
        $this->assertSame(['HS-001 勝山の建売'], array_column($this->rows($card), 1));
    }

    #[DataProvider('takers')]
    public function test_the_in_use_sentence_names_the_taker(string $setup, ?string $sentence): void
    {
        $procurement = $this->procurement();
        match ($setup) {
            'building' => $this->buildingOn($procurement),
            'contracted_order' => $this->orderOn($procurement, 'contracted'),
            'contract_and_estimate' => [$this->contractOn($procurement), $this->orderOn($procurement, 'estimation')],
            'estimate_only' => $this->orderOn($procurement, 'estimation'),
        };

        $html = $this->show($procurement);

        $this->assertNotNull($this->card($html), 'カード「建売・注文住宅」が無い');
        if ($sentence === null) {
            $this->assertStringNotContainsString(self::NOT_SELECTABLE, $html);
        } else {
            $this->assertStringContainsString($sentence, $this->card($html));
        }
    }

    /** @return array<string, array{string, ?string}> */
    public static function takers(): array
    {
        $tail = 'に紐づいているため、ほかの契約・建売・注文住宅の登録画面では選べません。';

        return [
            '建売だけ' => ['building', 'この仕入れ案件は建売物件「HS-001 勝山の建売」' . $tail],
            '契約の注文住宅' => ['contracted_order', 'この仕入れ案件は注文住宅「CO-001 大西邸」' . $tail],
            '不動産の契約と見積りの注文住宅' => ['contract_and_estimate', 'この仕入れ案件は契約「勝山の家（山田 太郎 様）」' . $tail],
            '見積りの注文住宅だけ' => ['estimate_only', null],
        ];
    }

    /** 取り手の名前は空白の無い長い値になりうる（Bug #115） */
    public function test_the_in_use_sentence_can_wrap(): void
    {
        $procurement = $this->procurement();
        $this->buildingOn($procurement);

        $card = $this->card($this->show($procurement));

        $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
        $this->assertMatchesRegularExpression('/<p\b[^>]*class="[^"]*\bwrap-anywhere\b[^"]*"[^>]*>\s*この仕入れ案件は/u', $card);
    }

    #[DataProvider('housingLinkUsers')]
    public function test_housing_links_open_only_for_housing_members(UserRole $role, array $departments, bool $links): void
    {
        $procurement = $this->procurement();
        $property = $this->buildingOn($procurement);
        $order = $this->orderOn($procurement, 'contracted');

        $user = $this->userWith($role, ...$departments);
        $html = $this->actingAs($user)->get(route('realestate.procurements.show', $procurement))->assertOk()->getContent();
        $card = $this->card($html);

        $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
        $this->assertEveryTargetOpensFor($html, $user);
        $this->assertStringContainsString('HS-001 勝山の建売', $card);
        $this->assertStringContainsString('CO-001 大西邸', $card);
        foreach ([route('housing.properties.show', $property), route('housing.custom-orders.show', $order)] as $url) {
            $links ? $this->assertTargetShown($card, 'GET', $url) : $this->assertTargetNotShown($card, 'GET', $url);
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

    /**
     * 並びは id の順を SQL で決める（テストの SQLite は指定しなくても id の順に返すので、
     * 並びを見るだけでは orderBy を外しても緑になる。Bug #70 の追記と同じ）
     */
    public function test_rows_are_queried_in_id_order(): void
    {
        $procurement = $this->procurement();
        $this->buildingOn($procurement);
        $this->orderOn($procurement, 'estimation');

        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $this->assertNotNull($this->card($this->show($procurement)), 'カード「建売・注文住宅」が無い');

        foreach (['hs_properties', 'hs_custom_orders'] as $table) {
            $rows = array_values(array_filter($sql, fn ($q) => str_contains(
                $q, "from \"{$table}\" where \"{$table}\".\"re_procurement_id\" = ? and \"{$table}\".\"re_procurement_id\" is not null and \"land_source_type\" = ?"
            )));
            $this->assertNotEmpty($rows, "{$table} を土地元の種別で引く問い合わせが無い");
            foreach ($rows as $q) {
                $this->assertStringEndsWith('order by "id" asc', $q, "{$table} の並びが id の順に決まっていない");
            }
        }
    }

    /** 建売・注文住宅が増えても、建売の契約と区画を行ごとに問い合わせない */
    public function test_rows_do_not_query_per_row(): void
    {
        $count = function (int $houses): array {
            $procurement = $this->landProcurement(['procurement_code' => 'RE-PRC-' . (100 + $houses)]);
            for ($i = 1; $i <= $houses; $i++) {
                $lot = $this->procurementLot($procurement, ['lot_number' => $i]);
                $this->buildingContract($this->buildingOn($procurement, [
                    'property_code' => sprintf('HS-%d%02d', $houses, $i), 're_procurement_lot_id' => $lot->id,
                ]));
                // 見積りの注文住宅は区画を取らないので、建売と同じ区画に付けられる
                $this->orderOn($procurement, 'estimation', [
                    'order_code' => sprintf('CO-%d%02d', $houses, $i), 're_procurement_lot_id' => $lot->id,
                ]);
            }
            $sql = [];
            DB::listen(function ($query) use (&$sql) {
                $sql[] = $query->sql;
            });
            $card = $this->card($this->show($procurement));
            DB::flushQueryLog();
            $this->assertNotNull($card, 'カード「建売・注文住宅」が無い');
            $this->assertCount($houses * 2, $this->rows($card));

            return [
                'hs_contracts' => count(array_filter($sql, fn ($q) => str_contains($q, 'from "hs_contracts"'))),
                're_procurement_lots' => count(array_filter($sql, fn ($q) => str_contains($q, 'from "re_procurement_lots"'))),
            ];
        };

        $one = $count(1);
        $three = $count(3);

        $this->assertSame($one['hs_contracts'], $three['hs_contracts'], '建売の契約を建売ごとに問い合わせている');
        $this->assertSame($one['re_procurement_lots'], $three['re_procurement_lots'], '区画を建売・注文住宅ごとに問い合わせている');
    }
}
