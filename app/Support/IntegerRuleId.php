<?php

namespace App\Support;

/**
 * 入力チェックの 'integer' の規則が通す値を、id として同じに読む（土地・分譲地の区画の「1 区画 1 件」と「区画が必須」の確かめが使う）。
 *
 * 'integer' の規則は、あらゆる値に filter_var の FILTER_VALIDATE_INT を当てるので、数字だけの文字のほかに
 * 「+3」・前後の空白つき・JSON の本文が送る 3.0（float）や true（1）も整数として通す。'exists' も DB が数として比べて通す。
 * 確かめの側が数字だけの文字しか読まないと、入力チェックを通った値が確かめをすり抜ける（docs/RULES.md Bug #153・#154）。
 * ⚠ 数字だけの文字でしか読まない形（ctype_digit）に戻さない。
 */
final class IntegerRuleId
{
    /**
     * 配列・オブジェクトと、整数として読めない値（「3.0」の文字・3.5・空・数字でない文字・null）は null（integer の規則が断る）。
     */
    public static function read(mixed $value): ?int
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false ? null : $id;
    }
}
