{{--
    部署をまたぐリンク。その部署に入れる人（経営層・所属する人）にだけリンクにし、
    入れない人には文字だけを出す（見える情報は隠さない）。ルートの門（department.access）と同じ判定。

    department: 部署コード。カンマ区切りで複数（どれかに入れればリンク）。
    href: 行き先。ほかの属性（class・target・rel など）は <a> のときだけ付ける。
    入れない人の <span> には呼び出し側の属性を付けない（青い下線の押せない文字にしないため）。
--}}
@props(['department', 'href'])
@php
    $codes = array_values(array_filter(array_map('trim', explode(',', (string) $department)), fn ($c) => $c !== ''));
@endphp
@if(auth()->user()?->canAccessDepartment(...$codes))
<a href="{{ $href }}" {{ $attributes }}>{{ $slot }}</a>
@else
<span>{{ $slot }}</span>
@endif
