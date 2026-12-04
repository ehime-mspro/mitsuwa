<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Ajax の送信の鍵（CSRF トークン）は、送るときにメタ（`<meta name="csrf-token">`）から読む（docs/RULES.md Bug #137 の追記）。
 *
 * 419 の画面で「前の画面に戻る」を押すと、ブラウザは前の画面を読み直さずに出す。部品 `_partials/_fresh_csrf_token` は
 * その画面のメタと hidden の `_token` を新しい鍵に差し替えるが、鍵を ①Blade で JS に直に書く（`'{{ csrf_token() }}'`）か、
 * ②画面を開いた時・コンポーネントを作る時にメタを読んで覚えると、差し替えたあとも古い鍵を送り、もう一度 419 になる
 * （①は「戻る」で出した画面でいつも・②はブラウザが画面をまるごと記憶から戻したとき〈bfcache〉）。
 *
 * 全件分類（Top trap #13）。`resources/views` の Blade を全部読み（`approvals/` と部品 `_partials/_fresh_csrf_token` は除く。
 * 決裁の画面は「社内決裁申請」の会話の担当）、Blade コメントを同じ長さの空白にしてから:
 *   1. `csrf_token()` を書いてよいのは `<meta name="csrf-token" content="{{ csrf_token() }}">` だけ（フォームは `@csrf`）。
 *   2. 実行されるインライン `<script>`（`src=` と JS でない `type` は除く）の中の `csrf-token` は、どれも
 *      `document.querySelector('meta[name="csrf-token"]')` の読み取りであること（ほかの書き方は推測せずに落とす）。
 *   3. その読み取りを 1 つずつ、内側から外へたどって分類する。送るときに読むもの（即時実行でない関数の中）だけを通し、
 *      (a) 関数の外（読み込み時。即時実行の関数の中もここ）
 *      (b) `return {` で返すオブジェクトの中（コンポーネントを作る時）
 *      (c) いちばん近い関数が x-data の工場の関数（どこかの画面の `x-data="名前(` の名前）か、`init`
 *      を落とす。波括弧が釣り合わない script は「解析できない」として落とす。
 *
 * ⚠ 死角（振る舞いのテストと画面ごとの確認で補う）:
 *   - 送るときに読む関数を、読み込み時に呼ぶ形（`var t = getToken();` を関数の外に書く）
 *   - 工場の関数が読んだ値を `var data = { … }; return data;` の形で閉じ込める形（`return {` しか見ない）
 *   - `resources/js` の外部の JS・属性（`x-on:click="…"` など）の中の読み取り（属性の `csrf_token()` は 1 が落とす）
 *   - `session()->token()` など `csrf_token()` でない書き方
 *   - 正規表現リテラルは解釈しない（中に引用符や `//` があると写し方がずれる。たいていは波括弧が釣り合わず
 *     「解析できない」で落ちる。正規表現の引用符は `\x22` `\x27` で書く＝周辺ビル調査の地図・Bug #119 と同じ）
 */
class CsrfTokenReadAtSendScanTest extends TestCase
{
    /** 走査しないビュー（views からの相対パスの先頭） */
    private const EXCLUDED = ['approvals/', '_partials/_fresh_csrf_token.blade.php'];

    /** メタの読み取り（`code` の写し＝コメントだけ空白にしたもので探す） */
    private const READ = '/document\.querySelector\(\s*([\'"])meta\[name=([\'"]?)csrf-token\2\]\1\s*\)/';

    /** `csrf_token()` を書いてよい唯一の形 */
    private const META_TAG = '/<meta\s+name="csrf-token"\s+content="\{\{\s*csrf_token\(\)\s*\}\}"\s*\/?>/';

    /** 空振りの下限（2026-12-04 に直したあとの実測より少し下: Blade 266 本・読み取りのある script 27 個・読み取り 39 か所。直す前は 22 個・30 か所） */
    private const MIN = ['views' => 250, 'scripts' => 25, 'reads' => 36, 'metaTags' => 2];

    public function test_every_csrf_token_read_happens_when_sending(): void
    {
        $factories = $this->xDataFactories();
        $violations = [];
        $counts = ['views' => 0, 'scripts' => 0, 'reads' => 0, 'metaTags' => 0];

        foreach ($this->views() as $view => $source) {
            $counts['views']++;
            $counts['metaTags'] += preg_match_all(self::META_TAG, $source);
            foreach ($this->csrfTokenCalls($source) as $line) {
                $violations[] = "{$view}:{$line} csrf_token() を JS・属性・hidden に直に書いている（メタの外。送るときにメタから読む）";
            }
            foreach ($this->executedScripts($source) as [$offset, $body]) {
                $js = $this->scan($body);
                if (! str_contains($js['code'], 'csrf-token')) {
                    continue;
                }
                $counts['scripts']++;
                $found = $this->classify($body, $factories);
                $counts['reads'] += $found['reads'];
                foreach ($found['violations'] as [$at, $reason]) {
                    $violations[] = $view . ':' . $this->lineOf($source, $offset + $at) . ' ' . $reason;
                }
            }
        }

        foreach (self::MIN as $key => $min) {
            $this->assertGreaterThanOrEqual($min, $counts[$key], "走査が機能していない（{$key} が {$counts[$key]}。下限 {$min}）");
        }
        $this->assertSame([], $violations, "鍵を送るときにメタから読んでいない所:\n" . implode("\n", $violations));
    }

    // ============================================================
    // 分かれ目ごとの見本（実データが通らない枝は消しても緑になるので、見本で固定する）
    // ============================================================

    private const Q = "document.querySelector('meta[name=\"csrf-token\"]').getAttribute('content')";

    /** @return array<string, array{0: string, 1: list<string>}> [script, 期待する落ちる理由の頭（空なら通る）] */
    public static function samples(): array
    {
        $q = self::Q;

        return [
            '関数の外（読み込み時）' => ["var t = {$q};", ['関数の外']],
            '即時実行の関数の中' => ["(function () { var t = {$q}; })();", ['関数の外']],
            '即時実行の関数の中（括弧の内側で呼ぶ）' => ["(function () { var t = {$q}; }());", ['関数の外']],
            '工場が返すオブジェクトのプロパティ' => ["function f() { return { token: {$q} }; }", ['工場の関数が返す']],
            '工場が返すオブジェクトの入れ子のプロパティ' => ["function f() { return { opts: { csrf: {$q} } }; }", ['工場の関数が返す']],
            'x-data の工場の本体' => ["function detailFactory() { var t = {$q}; return {}; }", ['x-data の工場']],
            'x-data の工場の中で呼ぶ部品へ渡す' => ["function detailFactory() { var a = sub({ csrf: {$q} }); return a; }", ['x-data の工場']],
            'init の中' => ["function f() { return { init: function () { this.t = {$q}; } }; }", ['init']],
            'init の短縮記法の中' => ["function f() { return { init() { this.t = {$q}; } }; }", ['init']],
            '送る関数の中' => ["function send() { fetch(u, { headers: { 'X-CSRF-TOKEN': {$q} } }); }", []],
            '送るメソッドの中（function）' => ["function f() { return { save: function () { fetch(u, { headers: { 'X-CSRF-TOKEN': {$q} } }); } }; }", []],
            '送るメソッドの中（短縮記法）' => ["function f() { return { save() { fetch(u, { headers: { 'X-CSRF-TOKEN': {$q} } }); } }; }", []],
            '送るアロー関数の中' => ["var send = (u) => { fetch(u, { headers: { 'X-CSRF-TOKEN': {$q} } }); };", []],
            '送る関数の中の if' => ["function send() { if (ok) { var t = {$q}; } }", []],
            '即時実行の中で定めた送る関数' => ["(function () { function send() { var t = {$q}; } })();", []],
            'メタが無いときを見る小さな関数' => ["function token() { var m = document.querySelector('meta[name=\"csrf-token\"]'); return m ? m.getAttribute('content') : ''; }", []],
            'コメントの中のセレクタ' => ["// var t = {$q};\n/* {$q} */ var x = 1;", []],
            '文字列の中のセレクタ（読み取りでない）' => ["var s = \"meta[name='csrf-token']\";", ['読めない書き方']],
            'ほかの書き方（getElementsByName）' => ["function send() { var t = document.getElementsByName('csrf-token')[0].content; }", ['読めない書き方']],
            '波括弧が釣り合わない' => ["function send() { var t = {$q};", ['解析できない']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('samples')]
    public function test_the_classification_of_each_kind_of_read(string $script, array $expected): void
    {
        $found = $this->classify($script, ['detailFactory' => true]);

        $this->assertSame(count($expected), count($found['violations']), '落ちる数が違う: ' . json_encode($found['violations'], JSON_UNESCAPED_UNICODE));
        foreach ($expected as $i => $head) {
            $this->assertStringContainsString($head, $found['violations'][$i][1]);
        }
    }

    /** csrf_token() はメタの 1 か所だけ（Blade コメントの中は数えない・script の中・属性・hidden は落とす） */
    public function test_csrf_token_calls_outside_the_meta_tag_are_caught(): void
    {
        $source = "<head>\n<meta name=\"csrf-token\" content=\"{{ csrf_token() }}\">\n{{-- '{{ csrf_token() }}' --}}\n"
            . "<script>var t = '{{ csrf_token() }}';</script>\n<div x-data=\"f('{{ csrf_token() }}')\"></div>\n"
            . "<input type=\"hidden\" name=\"_token\" value=\"{{ csrf_token() }}\">\n";

        $this->assertSame([4, 5, 6], $this->csrfTokenCalls($this->blankBladeComments($source)));
    }

    /** 実行されない script（src・JS でない type）は見ない。実行される script（type なし・module・text/javascript）は見る */
    public function test_only_executed_scripts_are_read(): void
    {
        $source = '<script src="a.js"></script><script type="text/template">x</script><script type="application/json">{}</script>'
            . '<script>a</script><script type="module">b</script><script type="text/javascript">c</script>';

        $this->assertSame(['a', 'b', 'c'], array_column($this->executedScripts($source), 1));
    }

    /** x-data の工場の名前を、属性の頭から集める（引数の無い呼び出しも・空白も） */
    public function test_x_data_factory_names_are_collected(): void
    {
        $this->assertSame(['lotManager' => true, 'zealSync' => true], $this->factoryNamesIn(
            '<div x-data="lotManager()"></div><div x-data=" zealSync(1, \'a\')"></div><div x-data="{ open: false }"></div>'
        ));
    }

    // ============================================================
    // 走査の部品
    // ============================================================

    /** @return array<string, string> [views からの相対パス => Blade コメントを空白にした本文]（除くビューを除く） */
    private function views(): array
    {
        $root = resource_path('views') . '/';
        $views = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $view = str_replace($root, '', $file->getPathname());
            foreach (self::EXCLUDED as $prefix) {
                if (str_starts_with($view, $prefix)) {
                    continue 2;
                }
            }
            $views[$view] = $this->blankBladeComments(file_get_contents($file->getPathname()));
        }
        ksort($views);

        return $views;
    }

    /** Blade コメントを、同じ長さ・同じ改行の空白にする（行番号を保つ） */
    private function blankBladeComments(string $source): string
    {
        return preg_replace_callback('/\{\{--.*?--\}\}/s', fn ($m) => preg_replace('/[^\n]/', ' ', $m[0]), $source);
    }

    /** @return list<int> メタの外の `csrf_token(` の行番号 */
    private function csrfTokenCalls(string $source): array
    {
        $allowed = preg_replace_callback(self::META_TAG, fn ($m) => str_repeat(' ', strlen($m[0])), $source);
        preg_match_all('/\bcsrf_token\s*\(/', $allowed, $matches, PREG_OFFSET_CAPTURE);

        return array_map(fn ($m) => $this->lineOf($source, $m[1]), $matches[0]);
    }

    /** @return list<array{0: int, 1: string}> [本文の位置, 本文]（実行されるインラインの script だけ） */
    private function executedScripts(string $source): array
    {
        preg_match_all('#<script\b([^>]*)>(.*?)</script>#s', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $scripts = [];
        foreach ($matches as $match) {
            $attributes = $match[1][0];
            if (preg_match('/\bsrc\s*=/', $attributes) === 1) {
                continue;
            }
            // 実行されない script（text/template・application/json など）は数えない（LayoutMeasuringScriptTest と同じ決まり）
            if (preg_match('/\btype\s*=\s*["\']?(?!(?:text|application)\/javascript\b|module\b)[\w\/+-]+/i', $attributes) === 1) {
                continue;
            }
            $scripts[] = [$match[2][1], $match[2][0]];
        }

        return $scripts;
    }

    /** @return array<string, true> どこかの画面の `x-data="名前(` の名前（決裁の画面も含めて集める） */
    private function xDataFactories(): array
    {
        $names = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $names += $this->factoryNamesIn(file_get_contents($file->getPathname()));
            }
        }

        return $names;
    }

    /** @return array<string, true> */
    private function factoryNamesIn(string $source): array
    {
        preg_match_all('/\bx-data\s*=\s*["\']\s*([A-Za-z_$][\w$]*)\s*\(/', $source, $matches);

        return array_fill_keys($matches[1], true);
    }

    /**
     * script の中のメタの読み取りを数えて分類する。
     *
     * @param  array<string, true>  $factories
     * @return array{reads: int, violations: list<array{0: int, 1: string}>} [読み取りの数, [script の中の位置, 理由]]
     */
    private function classify(string $script, array $factories): array
    {
        $js = $this->scan($script);
        $blocks = $this->blocks($js);
        if ($blocks === null) {
            return ['reads' => 0, 'violations' => [[0, '波括弧が釣り合わない（この script は解析できない）']]];
        }

        preg_match_all(self::READ, $js['code'], $reads, PREG_OFFSET_CAPTURE);
        $violations = [];

        // csrf-token が読み取りの外にある（ほかの書き方）
        preg_match_all('/csrf-token/', $js['code'], $mentions, PREG_OFFSET_CAPTURE);
        foreach ($mentions[0] as [, $at]) {
            $inside = false;
            foreach ($reads[0] as [$text, $start]) {
                if ($start <= $at && $at < $start + strlen($text)) {
                    $inside = true;
                }
            }
            if (! $inside) {
                $violations[] = [$at, '読めない書き方（document.querySelector(\'meta[name="csrf-token"]\') の形で読む）: ' . $this->excerpt($script, $at)];
            }
        }

        foreach ($reads[0] as [, $at]) {
            $reason = $this->whyNotAtSend($at, $js, $blocks, $factories);
            if ($reason !== null) {
                $violations[] = [$at, $reason . ': ' . $this->excerpt($script, $at)];
            }
        }
        usort($violations, fn ($a, $b) => $a[0] <=> $b[0]);

        return ['reads' => count($reads[0]), 'violations' => $violations];
    }

    /**
     * 送るときに読むなら null。そうでなければ理由。読み取りから外へ、波括弧を内側から順にたどる。
     *
     * @param  array{code: string, shape: string}  $js
     * @param  list<array{open: int, close: int, function: bool, iife: bool, start: int, name: ?string}>  $blocks
     * @param  array<string, true>  $factories
     */
    private function whyNotAtSend(int $at, array $js, array $blocks, array $factories): ?string
    {
        $enclosing = array_values(array_filter($blocks, fn ($b) => $b['open'] < $at && $at < $b['close']));
        usort($enclosing, fn ($a, $b) => $b['open'] <=> $a['open']);

        foreach ($enclosing as $block) {
            if (! $block['function']) {
                // 返すオブジェクト（コンポーネントを作る時に読む）。fetch のオプション（`, {`）や if の本体はたどり続ける
                if (preg_match('/\breturn\s*$/', substr($js['shape'], 0, $block['open'])) === 1) {
                    return '工場の関数が返すオブジェクトの中で読んでいる（コンポーネントを作る時の鍵を覚える。送る関数の中で読む）';
                }

                continue;
            }
            if ($block['iife']) {
                continue;
            }
            if ($block['name'] === 'init') {
                return 'init の中で読んでいる（コンポーネントを作る時の鍵を覚える。送る関数の中で読む）';
            }
            if ($block['name'] !== null && isset($factories[$block['name']])) {
                return "x-data の工場の関数 {$block['name']}() の中で読んでいる（コンポーネントを作る時の鍵を覚える。送る関数の中で読む）";
            }

            return null;
        }

        return '関数の外で読んでいる（画面を読み込んだ時の鍵を覚える。送る関数の中で読む）';
    }

    /**
     * JS を元と同じ長さ・同じ位置のまま 2 通りに写す（LayoutMeasuringScriptTest::scan() と同じ作り）。
     *   code  … コメントを空白にしたもの（文字列はそのまま。セレクタを見るため）
     *   shape … コメントと文字列の中身を空白にしたもの（波括弧の対応を見る）
     *
     * @return array{code: string, shape: string}
     */
    private function scan(string $source): array
    {
        $code = '';
        $shape = '';
        $n = strlen($source);
        for ($i = 0; $i < $n; $i++) {
            $c = $source[$i];
            $next = $source[$i + 1] ?? '';

            if ($c === '/' && ($next === '/' || $next === '*')) {
                $end = $next === '/'
                    ? (($p = strpos($source, "\n", $i)) === false ? $n : $p)
                    : (($p = strpos($source, '*/', $i + 2)) === false ? $n : $p + 2);
                $blank = preg_replace('/[^\n]/', ' ', substr($source, $i, $end - $i));
                $code .= $blank;
                $shape .= $blank;
                $i = $end - 1;

                continue;
            }

            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while ($j < $n && $source[$j] !== $c) {
                    $j += $source[$j] === '\\' ? 2 : 1;
                }
                $end = min($j, $n - 1);
                $literal = substr($source, $i, $end - $i + 1);
                $code .= $literal;
                $shape .= strlen($literal) < 2
                    ? $literal
                    : $c . preg_replace('/[^\n]/', ' ', substr($literal, 1, -1)) . substr($literal, -1);
                $i = $end;

                continue;
            }

            $code .= $c;
            $shape .= $c;
        }

        return ['code' => $code, 'shape' => $shape];
    }

    /**
     * 波括弧を対応づけ、関数の本体か（即時実行か・名前）を決める。釣り合わなければ null。
     *
     * @param  array{code: string, shape: string}  $js
     * @return list<array{open: int, close: int, function: bool, iife: bool, start: int, name: ?string}>|null
     */
    private function blocks(array $js): ?array
    {
        $stack = [];
        $blocks = [];
        for ($i = 0, $n = strlen($js['shape']); $i < $n; $i++) {
            if ($js['shape'][$i] === '{') {
                $stack[] = $i;
            } elseif ($js['shape'][$i] === '}') {
                if ($stack === []) {
                    return null;
                }
                $blocks[] = $this->describeBlock($js['shape'], array_pop($stack), $i);
            }
        }

        return $stack === [] ? $blocks : null;
    }

    /** @return array{open: int, close: int, function: bool, iife: bool, start: int, name: ?string} */
    private function describeBlock(string $shape, int $open, int $close): array
    {
        $before = substr($shape, 0, $open);
        $patterns = [
            '/\bfunction\b\s*([\w$]*)\s*\([^()]*\)\s*$/',                                              // function 名(…) { ／ function (…) {
            '/(?:\([^()]*\)|[\w$]+)\s*=>\s*$/',                                                        // (…) => { ／ x => {
            '/(?<![\w$.])(?!(?:if|for|while|switch|catch|with|function)\b)([\w$]+)\s*\([^()]*\)\s*$/', // 名前(…) {（メソッドの短縮記法）
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $before, $m, PREG_OFFSET_CAPTURE) === 1) {
                $start = $m[0][1];
                $head = substr($shape, 0, $start);
                $name = ($m[1][0] ?? '') !== '' ? $m[1][0] : null;
                // 名前の無い関数は、置かれた所の名前（`名前: function` ／ `名前 = function`）で呼ぶ
                if ($name === null && preg_match('/([\w$]+)\s*[:=]\s*$/', $head, $named) === 1) {
                    $name = $named[1];
                }

                return [
                    'open' => $open,
                    'close' => $close,
                    'function' => true,
                    // (function () { … })() ／ (function () { … }()) ／ (() => { … })()
                    'iife' => preg_match('/\(\s*$/', $head) === 1
                        && preg_match('/^\s*(?:\)\s*\(|\(\s*\))/', substr($shape, $close + 1)) === 1,
                    'start' => $start,
                    'name' => $name,
                ];
            }
        }

        return ['open' => $open, 'close' => $close, 'function' => false, 'iife' => false, 'start' => $open, 'name' => null];
    }

    private function lineOf(string $source, int $offset): int
    {
        return substr_count(substr($source, 0, $offset), "\n") + 1;
    }

    private function excerpt(string $script, int $offset): string
    {
        $lineStart = strrpos(substr($script, 0, $offset), "\n");

        return trim(strtok(substr($script, $lineStart === false ? 0 : $lineStart + 1, 160), "\n"));
    }
}
