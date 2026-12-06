{{--
    この仕入れ案件を土地元にしている建売・注文住宅（設計書 2026-12-06-procurement-housing-links-design）。
    - $housingLinks: ProcurementController::housingLinkRows() の行（1 件も無ければカードごと出さない）
    - $procurementInUse: 区画の無い案件が取られているときの 1 行（ProcurementLotClaims::procurementInUseMessage()。無ければ null）
    番号と名前は住宅事業の詳細へのリンク。住宅事業に入れない人には文字だけ（<x-department-link>。Bug #152）。
--}}
@if($housingLinks)
<div id="housing-links" class="bg-white border border-gray-200 rounded-lg p-5 mb-5">
    <div class="flex items-center gap-2 mb-4">
        <span class="w-1 h-5 bg-emerald-600 rounded-sm"></span>
        <h2 class="text-base font-bold text-gray-900">建売・注文住宅</h2>
    </div>
    @if($procurementInUse)
    <p class="text-sm text-gray-700 mb-3 wrap-anywhere">{{ $procurementInUse }}</p>
    @endif
    <div class="border border-gray-200 rounded-md overflow-hidden" style="overflow-x: auto;">
        <table class="w-full" style="border-collapse: collapse;">
            <thead>
                <tr class="bg-gray-50">
                    <th class="px-4 py-3 border-b border-gray-200 text-sm text-gray-600 font-medium text-left whitespace-nowrap">種別</th>
                    <th class="px-4 py-3 border-b border-gray-200 text-sm text-gray-600 font-medium text-left whitespace-nowrap">番号と名前</th>
                    <th class="px-4 py-3 border-b border-gray-200 text-sm text-gray-600 font-medium text-left whitespace-nowrap">区画</th>
                    <th class="px-4 py-3 border-b border-gray-200 text-sm text-gray-600 font-medium text-left whitespace-nowrap">ステータス</th>
                    <th class="px-4 py-3 border-b border-gray-200 text-sm text-gray-600 font-medium text-left whitespace-nowrap">契約日</th>
                </tr>
            </thead>
            <tbody>
                @foreach($housingLinks as $row)
                <tr>
                    <td class="px-4 py-3 border-b border-gray-200 text-sm text-gray-900 whitespace-nowrap">{{ $row['kind'] }}</td>
                    <td class="px-4 py-3 border-b border-gray-200 text-sm text-gray-900 whitespace-nowrap">
                        <x-department-link department="housing" :href="$row['url']" class="font-medium text-emerald-700 hover:text-emerald-800">{{ $row['name'] }}</x-department-link>
                    </td>
                    <td class="px-4 py-3 border-b border-gray-200 text-sm text-gray-900 whitespace-nowrap">{{ $row['lot'] ?? '—' }}</td>
                    <td class="px-4 py-3 border-b border-gray-200 whitespace-nowrap">
                        <span class="badge" style="{{ $row['status_style'] }}">{{ $row['status_label'] }}</span>
                    </td>
                    <td class="px-4 py-3 border-b border-gray-200 text-sm text-gray-900 whitespace-nowrap">{{ $row['contract_date'] ?? '—' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="text-xs text-gray-500 mt-3">※ 建売物件（契約の前から）と「契約」以降の注文住宅は、この仕入れ案件を使います（区画のある土地は、選んだ区画を使います）。見積り以前の注文住宅は使いません。</p>
</div>
@endif
