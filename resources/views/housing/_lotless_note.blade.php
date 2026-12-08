{{-- 区画を選んでいない注文住宅の土地で、区画がどれもほかに取られているときの箱（注文住宅の編集・契約一覧から開く注文住宅の契約の編集で共用）。
     区画の欄は選べる区画が無いと隠れ、その中の「区画を選ばずに保存すると…」の案内も一緒に隠れる。
     その代わりに、仕入れ案件の選択欄のすぐ下へ、選べない理由と次にすること・保存の案内を出す（Bug #159 の追記。不動産の契約の編集と同じ形）。
     引数: note（理由。コントローラが HousingProcurementLots::lotlessNote() で決める）・saveNote（その画面の保存の案内）・class（その画面の余白のクラス）。
     ⚠ 出し分けは x-show だけ（:style を足さない＝Top trap #5・Bug #32）。最初は隠して描く（Alpine の起動まで一瞬見えない）。
     ⚠ 画面の JS の showsLegacyNotice() と procurementLots を読む（2 画面とも同じ名前）。仕入れ案件を選び直すと隠れ、戻すとまた出る --}}
<div id="lotless-note" x-show="showsLegacyNotice() && procurementLots.length === 0" style="display: none;" class="{{ $class }}">
    <p class="px-4 py-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-900">{{ $note }}</p>
    <p class="text-xs text-gray-500 mt-1">{{ $saveNote }}</p>
</div>
