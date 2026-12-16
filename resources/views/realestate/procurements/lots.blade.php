@extends('layouts.app')

@section('title', $procurement->procurement_code . ' 区画管理')

@section('breadcrumb')
    <span class="mx-1.5">›</span>
    <span>不動産管理</span>
    <span class="mx-1.5">›</span>
    <a href="{{ route('realestate.procurements.index') }}" class="hover:text-emerald-600 transition-colors">仕入れ案件一覧</a>
    <span class="mx-1.5">›</span>
    <span class="text-gray-600">{{ $procurement->procurement_code }} 区画管理</span>
@endsection

{{-- 土地の区画管理の画面（分譲地の区画管理と同じ見た目。値はサーバーが作る。Ajax は使わず、フォームは詳細画面の区画の欄と同じ普通の POST）。
     ⚠ 区画の追加・編集のフォームの id・hidden の lot_form・二度押し止めは、区画の欄の旧実装（詳細画面の _lot_section）と同じ。
     ⚠ 入力エラーで戻ったら「操作ボタン表示」を開き、送ったフォームだけを前の入力で描く（lot_form が区画の id か new）。
     ⚠ 操作の列は x-show で最初は隠す（:style と一緒に使わない）。表は横スクロールの枠の中（MobileLayoutTest）。
     ⚠ 区画の追加・編集・分譲地に変えるは経営層と管理者、削除は経営層。一般担当は表だけ。 --}}
@php
    $canEditLot = auth()->user()->isManagerOrAbove();
    $canDeleteLot = auth()->user()->isExecutive();
    $lotKeys = ['lot_form', 'lot_number', 'area_sqm', 'selling_price', 'status', 'notes', 'lot_link', 'lot_link_candidates'];
    $lotErrors = collect($lotKeys)->filter(fn ($key) => $errors->has($key))->flatMap(fn ($key) => $errors->get($key))->all();
    $lotFormOld = old('lot_form');
    $lotFormOld = is_string($lotFormOld) ? $lotFormOld : null;
    $createOld = $lotFormOld === 'new';
    $createStatus = $createOld && is_string(old('status')) ? old('status') : $lotCreateDefaults['status'];
    $createLink = $createOld && is_string(old('lot_link')) ? old('lot_link') : null;
    $lotInputStyle = 'height: 38px; border: 1px solid #d1d5db; border-radius: 6px; padding: 7px 12px; font-size: 14px;';
    $lotLabelClass = 'block text-sm font-semibold text-gray-700 mb-1';
    $thClass = 'py-2.5 text-xs font-semibold text-gray-600 bg-gray-50 border-b-2 border-gray-200 whitespace-nowrap';
    $money = fn (?int $v) => $v === null ? '—' : number_format($v) . '円';
    $totals = $table['totals'];
    $actionsOpen = $canEditLot && $errors->any();
    $addOpen = $canEditLot && ($errors->any() || $lots->isEmpty());
    $cardStyle = 'flex: 1 1 140px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px 8px; text-align: center; min-height: 78px; display: flex; flex-direction: column; align-items: center; justify-content: center;';
    $profitColor = ($totals['profit'] ?? 0) >= 0 ? '#059669' : '#dc2626';
    $cards = [
        ['区画数', (string) $totals['count'], '#111827', 20],
        ['面積合計', number_format($totals['areaSqm'], 2) . ' ㎡', '#111827', 18],
        ['販売価格合計', $money($totals['sellingPrice']), '#111827', 18],
        ['原価合計', $money($totals['cost']), '#111827', 18],
        ['粗利合計', $money($totals['profit']), $totals['profit'] === null ? '#111827' : $profitColor, 18],
        ['粗利率', $totals['profitRate'] === null ? '—' : $totals['profitRate'] . '%', $totals['profitRate'] === null ? '#111827' : $profitColor, 20],
    ];
@endphp

@section('content')
<div x-data="{ showActions: {{ \Illuminate\Support\Js::from($actionsOpen) }}, showAdd: {{ \Illuminate\Support\Js::from($addOpen) }} }">

    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px;">
        <div>
            <h1 class="text-lg font-bold text-gray-900">{{ $procurement->procurement_code }} 区画管理</h1>
            <div class="text-sm text-gray-500 wrap-anywhere" style="margin-top: 4px;">{{ $procurement->property_name }} — {{ $procurement->address }}</div>
        </div>
        <a href="{{ route('realestate.procurements.show', $procurement) }}"
           class="px-3.5 py-1.5 bg-white border-2 border-gray-400 text-gray-700 text-sm font-semibold rounded-md hover:bg-gray-50 transition-colors"
           style="font-size: 13px;">← 仕入れ案件の詳細に戻る</a>
    </div>

    @if(session('lot_notice'))
    <div id="lot-notice" role="status" class="mb-4 flex items-center gap-2 px-4 py-3 rounded-lg bg-emerald-50 border border-emerald-200">
        <span class="text-sm text-emerald-800 wrap-anywhere">{{ session('lot_notice') }}</span>
    </div>
    @endif
    @if(session('lot_error'))
    <div id="lot-notice" role="alert" class="mb-4 flex items-center gap-2 px-4 py-3 rounded-lg bg-red-50 border border-red-200">
        <span class="text-sm text-red-800 wrap-anywhere">{{ session('lot_error') }}</span>
    </div>
    @endif
    @if($lotErrors !== [])
    <div class="mb-4 p-3 bg-red-50 border border-red-200 rounded-md">
        <ul class="list-disc pl-5 text-sm text-red-800">
            @foreach($lotErrors as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    @if($lotUnselectableNote)
    <p id="lot-unselectable-note" class="mb-4 px-4 py-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-900">{{ $lotUnselectableNote }}</p>
    @endif

    <div id="lot" class="bg-white border border-gray-200 rounded-lg p-5 mb-5">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px;">
            <div class="flex items-center gap-2">
                <span class="w-1 h-5 bg-emerald-600 rounded-sm"></span>
                <h2 class="text-base font-bold text-gray-900">区画一覧</h2>
            </div>
            @if($canEditLot)
            <div style="display: flex; gap: 8px;">
                <button type="button" @click="showActions = !showActions"
                        class="px-3 py-1.5 border border-gray-300 text-gray-600 text-xs font-semibold rounded-md hover:bg-gray-50 cursor-pointer whitespace-nowrap">
                    <span x-text="showActions ? '操作ボタン非表示' : '操作ボタン表示'">操作ボタン表示</span>
                </button>
                <button type="button" @click="showAdd = true" x-show="!showAdd" @if($addOpen) style="display: none;" @endif
                        class="px-3.5 py-1.5 bg-emerald-600 text-white text-[13px] font-semibold rounded-md hover:bg-emerald-700 transition-colors cursor-pointer">＋ 区画追加</button>
            </div>
            @endif
        </div>

        @if($canEditLot)
        <div x-show="showAdd" @unless($addOpen) style="display: none;" @endunless class="mb-4 p-4 bg-emerald-50 border border-emerald-200 rounded-lg">
            @if($lots->isEmpty())
            <p class="text-sm text-gray-600 mb-3">この土地の区画を登録します。面積と販売価格は、土地面積と想定販売価格（土地）を入れてあります。</p>
            @else
            <h3 class="text-sm font-bold text-gray-900 mb-1">区画を追加する</h3>
            <p class="text-sm text-gray-600 mb-3">号地番号は、いちばん大きい号地の次の番号を入れてあります。</p>
            @endif
            @include('_partials._submit_once')
            <form id="lot-create-form" method="POST" action="{{ route('realestate.procurements.lots.store', $procurement) }}"
                  x-data="submitOnce()" x-on:submit="onSubmit($event)" x-on:pageshow.window="onPageShow($event)">
                @csrf
                <input type="hidden" name="lot_form" value="new">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="lot-new-lot-number" class="{{ $lotLabelClass }}">号地番号<span class="text-red-600 ml-0.5">*</span></label>
                        <input id="lot-new-lot-number" type="number" name="lot_number" min="1" required
                               value="{{ $createOld ? old('lot_number') : $lotCreateDefaults['lot_number'] }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                    </div>
                    <div>
                        <label for="lot-new-area-sqm" class="{{ $lotLabelClass }}">面積（㎡）<span class="text-red-600 ml-0.5">*</span></label>
                        <input id="lot-new-area-sqm" type="number" name="area_sqm" step="0.01" min="0.01" required
                               value="{{ $createOld ? old('area_sqm') : $lotCreateDefaults['area_sqm'] }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                    </div>
                    <div>
                        <label for="lot-new-selling-price" class="{{ $lotLabelClass }}">販売価格（円）</label>
                        <input id="lot-new-selling-price" type="number" name="selling_price" min="0"
                               value="{{ $createOld ? old('selling_price') : $lotCreateDefaults['selling_price'] }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                    </div>
                    <input type="hidden" name="lot_link_candidates" value="{{ $lotLinkFingerprint }}">
                    @if(count($lotLinks) === 1)
                    <div class="sm:col-span-2">
                        <input type="hidden" name="lot_link" value="{{ $lotLinks[0]['key'] }}">
                        <p id="lot-link-notice" class="text-sm text-gray-700 wrap-anywhere">この区画は{{ $lotLinks[0]['label'] }}に紐づけます（区画のステータスは「{{ $lotLinks[0]['status']->label() }}」になります）。</p>
                    </div>
                    @elseif(count($lotLinks) > 1)
                    <div class="sm:col-span-2">
                        <label for="lot-new-link" class="{{ $lotLabelClass }}">この区画に紐づけるもの<span class="text-red-600 ml-0.5">*</span></label>
                        <select id="lot-new-link" name="lot_link" required class="form-input w-full" style="{{ $lotInputStyle }}">
                            <option value="">— 選んでください —</option>
                            @foreach($lotLinks as $link)
                                <option value="{{ $link['key'] }}" @selected($createLink === $link['key'])>{{ $link['label'] }}（区画は{{ $link['status']->label() }}）</option>
                            @endforeach
                        </select>
                        <p id="lot-link-notice" class="mt-1 text-xs text-gray-600 wrap-anywhere">区画を選んでいない契約・建売物件・注文住宅が {{ count($lotLinks) }} 件あります。この区画に紐づけるものを選んでください（区画を足すたびに 1 つずつ紐づけます。区画のステータスは、紐づけるものに合わせて決まります）。</p>
                    </div>
                    @else
                    <div>
                        <label for="lot-new-status" class="{{ $lotLabelClass }}">ステータス<span class="text-red-600 ml-0.5">*</span></label>
                        <select id="lot-new-status" name="status" class="form-input w-full" style="{{ $lotInputStyle }}">
                            @foreach(\App\Enums\LotStatus::cases() as $s)
                                <option value="{{ $s->value }}" @selected($createStatus === $s->value)>{{ $s->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="sm:col-span-2">
                        <label for="lot-new-notes" class="{{ $lotLabelClass }}">備考</label>
                        <input id="lot-new-notes" type="text" name="notes" value="{{ $createOld ? old('notes') : '' }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                    </div>
                </div>
                <div class="mt-3">
                    <button type="submit" :disabled="submitting" class="px-4 py-2 bg-emerald-600 text-white text-sm font-semibold rounded-md hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">区画を登録する</button>
                    <span role="status" x-text="submitting ? '登録しています…' : ''" style="display: inline-block; margin-left: 12px; font-size: 13px; color: #374151;"></span>
                </div>
            </form>
        </div>
        @endif

        <div class="border border-gray-200 rounded-md overflow-x-auto" style="margin-bottom: 16px;">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr>
                        <th class="px-3 text-center {{ $thClass }}">号地</th>
                        <th class="{{ $thClass }}" style="text-align: right; padding-right: 25px;">面積</th>
                        <th class="{{ $thClass }}" style="text-align: right; padding-right: 25px;">坪数</th>
                        <th class="{{ $thClass }}" style="text-align: right; padding-right: 25px;">販売坪単価</th>
                        <th class="{{ $thClass }}" style="text-align: right; padding-right: 25px;">販売価格</th>
                        <th class="{{ $thClass }}" style="text-align: right; padding-right: 25px;">原価額</th>
                        <th class="{{ $thClass }}" style="text-align: right; padding-right: 25px;">粗利額</th>
                        <th class="px-3 text-center {{ $thClass }}">ステータス</th>
                        <th class="px-3 text-left {{ $thClass }}">紐づいているもの</th>
                        @if($canEditLot)
                        <th x-show="showActions" @unless($actionsOpen) style="display: none;" @endunless class="px-3 text-center {{ $thClass }}">操作</th>
                        @endif
                    </tr>
                </thead>
                @forelse($table['rows'] as $row)
                @php
                    $lot = $row['lot'];
                    $editOld = $lotFormOld === (string) $lot->id;
                    $editStatus = $editOld ? old('status') : $lot->status->value;
                @endphp
                <tbody id="lot-body-{{ $lot->id }}" x-data="{ editing: {{ $editOld ? 'true' : 'false' }} }">
                    <tr id="lot-row-{{ $lot->id }}" class="hover:bg-gray-50 border-t border-gray-100 align-top">
                        <td class="px-3 py-3 text-center font-semibold whitespace-nowrap">{{ $lot->lot_number }}号地</td>
                        <td class="py-3 whitespace-nowrap" style="text-align: right; padding-right: 16px;">{{ number_format((float) $lot->area_sqm, 2) }} ㎡</td>
                        <td class="py-3 whitespace-nowrap" style="text-align: right; padding-right: 16px;">{{ number_format($row['tsubo'], 2) }} 坪</td>
                        <td class="py-3 whitespace-nowrap" style="text-align: right; padding-right: 16px;">{{ $row['perTsuboLabel'] ? $row['perTsuboLabel'] . '万円' : '—' }}</td>
                        <td class="py-3 whitespace-nowrap font-semibold" style="text-align: right; padding-right: 16px;">{{ $lot->selling_price ? number_format($lot->selling_price) . '円' : '—' }}</td>
                        <td data-cell="cost" class="py-3 whitespace-nowrap" style="text-align: right; padding-right: 16px;">{{ $money($row['cost']) }}</td>
                        <td data-cell="profit" class="py-3 whitespace-nowrap" style="text-align: right; padding-right: 16px;">
                            @if($row['profit'] !== null)
                                <span style="color: #059669; font-weight: 600;">{{ number_format($row['profit']) }}円</span>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-3 text-center whitespace-nowrap"><span class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold {{ $lot->status->badgeClass() }}">{{ $lot->status->label() }}</span></td>
                        <td class="px-3 py-3 text-gray-900">
                            @forelse($lotBlockers[$lot->id] ?? [] as $group)
                                <div>
                                    <span class="text-xs text-gray-500">{{ $group['label'] }}</span>
                                    @foreach($group['items'] as $item)
                                        <x-department-link :department="$item['department']" :href="$item['url']" class="text-emerald-700 hover:underline">{{ $item['name'] }}</x-department-link>@if(! $loop->last)、@endif
                                    @endforeach
                                </div>
                            @empty
                                <span class="text-gray-400">—</span>
                            @endforelse
                        </td>
                        @if($canEditLot)
                        <td id="lot-actions-{{ $lot->id }}" x-show="showActions" @unless($actionsOpen) style="display: none;" @endunless class="px-3 py-3 text-center whitespace-nowrap">
                            <div class="flex items-center justify-center gap-2">
                                <button type="button" x-on:click="editing = ! editing" :aria-expanded="editing ? 'true' : 'false'" aria-controls="lot-edit-row-{{ $lot->id }}"
                                        class="px-3 py-1.5 border border-gray-300 text-gray-700 text-sm rounded-md hover:bg-gray-50">編集</button>
                                @if($canDeleteLot)
                                <form id="lot-delete-form-{{ $lot->id }}" method="POST" action="{{ route('realestate.procurements.lots.destroy', [$procurement, $lot]) }}"
                                      onsubmit="return confirm('区画を削除しますか？ 登録した面積・販売価格などが消えます。')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="px-3 py-1.5 border border-red-300 text-red-700 text-sm rounded-md hover:bg-red-50">削除</button>
                                </form>
                                @endif
                            </div>
                        </td>
                        @endif
                    </tr>
                    @if($canEditLot)
                    <tr id="lot-edit-row-{{ $lot->id }}" x-show="editing" @unless($editOld) x-cloak @endunless>
                        <td colspan="{{ $canEditLot ? 10 : 9 }}" class="px-3 py-3 bg-gray-50 border-t border-gray-200">
                        @include('_partials._submit_once')
                        <form id="lot-edit-form-{{ $lot->id }}" method="POST" action="{{ route('realestate.procurements.lots.update', [$procurement, $lot]) }}"
                              x-data="submitOnce()" x-on:submit="onSubmit($event)" x-on:pageshow.window="onPageShow($event)">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="lot_form" value="{{ $lot->id }}">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label for="lot-{{ $lot->id }}-lot-number" class="{{ $lotLabelClass }}">号地番号<span class="text-red-600 ml-0.5">*</span></label>
                                    <input id="lot-{{ $lot->id }}-lot-number" type="number" name="lot_number" min="1" required
                                           value="{{ $editOld ? old('lot_number') : $lot->lot_number }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                                </div>
                                <div>
                                    <label for="lot-{{ $lot->id }}-area-sqm" class="{{ $lotLabelClass }}">面積（㎡）<span class="text-red-600 ml-0.5">*</span></label>
                                    <input id="lot-{{ $lot->id }}-area-sqm" type="number" name="area_sqm" step="0.01" min="0.01" required
                                           value="{{ $editOld ? old('area_sqm') : $lot->area_sqm }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                                </div>
                                <div>
                                    <label for="lot-{{ $lot->id }}-selling-price" class="{{ $lotLabelClass }}">販売価格（円）</label>
                                    <input id="lot-{{ $lot->id }}-selling-price" type="number" name="selling_price" min="0"
                                           value="{{ $editOld ? old('selling_price') : $lot->selling_price }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                                </div>
                                <div>
                                    <label for="lot-{{ $lot->id }}-status" class="{{ $lotLabelClass }}">ステータス<span class="text-red-600 ml-0.5">*</span></label>
                                    <select id="lot-{{ $lot->id }}-status" name="status" class="form-input w-full" style="{{ $lotInputStyle }}">
                                        @foreach(\App\Enums\LotStatus::cases() as $s)
                                            <option value="{{ $s->value }}" @selected($editStatus === $s->value)>{{ $s->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="sm:col-span-2">
                                    <label for="lot-{{ $lot->id }}-notes" class="{{ $lotLabelClass }}">備考</label>
                                    <input id="lot-{{ $lot->id }}-notes" type="text" name="notes" value="{{ $editOld ? old('notes') : $lot->notes }}" class="form-input w-full" style="{{ $lotInputStyle }}">
                                </div>
                            </div>
                            <div class="mt-3">
                                <button type="submit" :disabled="submitting" class="px-4 py-2 bg-emerald-600 text-white text-sm font-semibold rounded-md hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">区画を更新する</button>
                                <span role="status" x-text="submitting ? '更新しています…' : ''" style="display: inline-block; margin-left: 12px; font-size: 13px; color: #374151;"></span>
                            </div>
                        </form>
                        </td>
                    </tr>
                    @endif
                </tbody>
                @empty
                <tbody>
                    <tr><td colspan="10" class="px-4 py-6 text-center text-sm text-gray-400">区画がありません。{{ $canEditLot ? '「＋ 区画追加」から追加してください。' : '' }}</td></tr>
                </tbody>
                @endforelse
            </table>
        </div>

        @if($lots->isNotEmpty())
        <div>
            <div style="display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px;">
                @foreach($cards as [$label, $value, $color, $size])
                <div style="{{ $cardStyle }}">
                    <div style="font-size: 11px; color: #6b7280; margin-bottom: 4px;">{{ $label }}</div>
                    <div style="font-size: {{ $size }}px; font-weight: 700; color: {{ $color }};">{{ $value }}</div>
                </div>
                @endforeach
            </div>
            <div style="margin-top: 8px; font-size: 11px; color: #9ca3af;">※ 原価按分: 区画が 1 つなら原価の全額、2 つ以上なら全区画の販売価格が入力済みのときに販売価格比率で按分します。</div>
        </div>
        @endif
    </div>

    @if($canEditLot)
    <div class="bg-white border border-gray-200 rounded-lg p-5 mb-5">
        <h3 class="text-sm font-bold text-gray-900 mb-1">分譲地に変える</h3>
        <p class="text-sm text-gray-600 mb-3">この土地を分譲地にします。原価・区画・工程・添付は分譲地へ移り、元の仕入れ案件は消えます。</p>
        @if($conversionRefusal !== null)
            <span title="{{ $conversionRefusal }}" style="display: inline-flex;">
                <button type="button" disabled aria-describedby="convert-refusal"
                        class="px-4 py-2 bg-gray-200 text-gray-500 text-sm font-semibold rounded-md cursor-not-allowed">分譲地に変える</button>
            </span>
            <p id="convert-refusal" class="mt-2 text-sm text-gray-600 wrap-anywhere">{{ $conversionRefusal }}</p>
        @else
            @include('_partials._submit_once')
            <form id="convert-form" method="POST" action="{{ route('realestate.procurements.convert', $procurement) }}"
                  x-data="submitOnce()" x-on:submit="$event.defaultPrevented || onSubmit($event)" x-on:pageshow.window="onPageShow($event)"
                  onsubmit="return confirm('分譲地に変えます。案件番号は分譲地の番号（RE-PRJ-…）に変わり、元の仕入れ案件は消えます（原価・区画・工程・添付は分譲地へ移ります）。元には戻せません。よろしいですか？')">
                @csrf
                <button type="submit" :disabled="submitting" class="px-4 py-2 bg-emerald-600 text-white text-sm font-semibold rounded-md hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">分譲地に変える</button>
                <span role="status" x-text="submitting ? '変えています…' : ''" style="display: inline-block; margin-left: 12px; font-size: 13px; color: #374151;"></span>
            </form>
        @endif
    </div>
    @endif
</div>
@endsection
