# ミツワ都市開発 経営管理システム (manage)

Laravel 12 / PHP 8.5.4 (local) + 8.3 (prod) / MySQL 8 / Blade + Alpine.js 3 + Tailwind v4 (Vite build) / SheetJS (CDN)
**Production**: https://www.mitsuwat.co.jp/system/manage — 約 200 ルート
**Repo**: main branch is `13.x`（"main" ではない）

## Quick context

- 作業は git worktree（`.claude/worktrees/<name>`）で行う
- 詳細仕様 / 過去バグ / モジュール一覧は docs/* を参照すること（必要な所だけ grep で探して読む。`@` を付けるとファイル全体が毎回の会話に読み込まれて文脈が埋まるので、文書の名前に `@` は付けない）

## 🚨 Top traps — 過去にやらかしたもの

| # | 罠 | 正解 |
|---|---|---|
| 1 | Blade で `env(...)` 直接呼び（`config:cache` 後に空文字、本番 Google Maps が無音で死ぬ）| `config/services.php` 経由 → Blade では `config('services.xxx.yyy')`。Bug #17 |
| 2 | Blade Anonymous Component 属性内 `&quot;`（本番 view:cache で 500 syntax error）| PHP 連結で組む `:cancel-url="route($dept.'.customers.index')"`。Bug #21 |
| 3 | `<option>` を `<template x-for>` で生成（x-model 同期前にレンダリングされ値ズレ）| 必ず `@foreach($items as $i)` で静的注入。Bug #16 |
| 4 | `x-data="() => ({})"` のアロー関数（`>` が HTML 終了タグとして解釈）| `x-data="myFunc()"` + 別 `<script>` で `function myFunc() { ... }` 定義 |
| 5 | 同一要素で `style=` + `:style=` 併用（Alpine が静的 style を上書き）| 全部 `:style="..."` に merge |
| 6 | `@keydown.enter="save()"` を日本語入力フィールドに置く（IME 変換確定 Enter で誤発火→未確定のまま保存）| `@keydown.enter="$event.isComposing \|\| save()"` |
| 7 | 「効かないクラス一覧」を信じて、コンパイル済みのクラスをわざわざ inline style に書き換える | **Tailwind クラスは普通に書いてよい**（`./deploy.sh` が `npm run build` するので本番は必ず最新。2026-07-15 に組み込み）。**ローカルで見た目を確認する時だけ手で `npm run build`**。旧一覧は 12/12 が誤りだった（`docs/*.md` も走査対象で、一覧に書いた事自体がそのクラスを実在させていた → 2026-07-15 に `@source not "../../docs"` で除外し解消）。測るなら main repo で `grep -oE "\.my-class[,{:>~+ ]" public/build/assets/app-*.css`（`:` `.` `[` を含むなら `grep -oF '.gap-1\.5'`）。⚠ 走査対象は `resources/` だけでない——`app/Enums/UnitStatus.php` は Tailwind クラス文字列を返すので `app/` も必要。詳細は docs/RULES.md「Vite Build」+「Tailwind 監査の落とし穴」。Bug #19 |
| 8 | Object.assign 引数順序を逆転（factory がリテラルの getter を評価して static 値に焼き付け、Alpine reactivity 死亡）| 必ず `return Object.assign({...existing with getters...}, factoryResult);` の順。getter は target 側に置く |
| 9 | JSON API を **GET** で叩く `fetch` に `X-Requested-With` を付け忘れる（セッションの直前 URL がその API で上書きされ、バリデーションエラー時の `back()` が生の JSON ページへ飛んで**入力が全消失**）| `headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }` を必ず付ける（`Accept` だけでは効かない）。⚠ **GET だけが対象**（`storeCurrentUrl()` は GET しか記録しない）。⚠ **「何も入力せず送信」では再現しない** — Ajax を一度叩いてからエラーを出すこと。走査テスト `AjaxFetchSessionGuardTest` が自動で拾う（2026-08-03 に `/api/realestate/` 限定から**自社 API 全体**へ拡張）。Bug #35 |
| 10 | `__()` を通る機能を足したのに `lang/ja/<group>.php` を作らない（`APP_LOCALE=ja` かつ fallback も ja なので **en にも落ちず生の翻訳キーが画面に出る**）| 対応する `lang/ja/*.php` を必ず追加する。⚠ **`$request->validate()` のようにフレームワーク内部から `__()` が呼ばれる経路は `grep -rn "__('"` に出ない** — 実際にエラーを出して画面で見る。⚠ **`phpunit.xml` の `APP_LOCALE=ja` / `APP_FALLBACK_LOCALE=ja` を消さない**（消すとテストが locale=en で走り、この種の欠陥を原理的に検出できなくなる）。Bug #36 |
| 11 | フォームに項目を足したのに `lang/ja/validation.php` の `attributes` に和名を書かない（エラー文に **`guarantor1 name` のような英字**が出る）| `attributes` に和名を追加する。画面ごとに語が変わるキー（`name` `address` 等）は**そのコントローラの `validate()` **第3引数**で上書き（`validate($rules, $messages, $attributes)` — **第2引数は messages**）。走査テスト `JapaneseValidationMessagesTest` が和名漏れを自動で拾う（変数で組む規則・`$this->rules()`・`Validator::make`・渡すだけの部品も読み、読めない書き方は落とす。2026-10-07 まではリテラルの `validate([...])` しか読まず、不動産の契約と DAD の原価の漏れを見逃していた）。Bug #37 / #110 |
| 12 | `disabled` なボタン自身に `title` を付けて「押せない理由」を出そうとする（**どのブラウザでも表示されない**。`disabled` な要素はホバーイベントを発火しない。HTML には `title` が出るのでテストも `view:cache` も全部通り、無音で死ぬ）| ホバーを受けられる **`<span title="…">` でボタンを包む** ＋ 画面に理由の領域があれば `aria-describedby` で紐づける（`disabled` はフォーカス不能なので tooltip だけでは届かない）。Alpine なら `:title="cond ? reason : null"`（`''` だと空の `title=""` が残る）。⚠ **検証は「HTML に出るか」では不可能** — 実ブラウザでホバーするか `document.elementFromPoint()` から祖先を辿る。Bug #43 |
| 13 | 走査テスト（ラチェット）を「直したファイルを配列に並べる」形で書く（**未修正のファイルは検査対象に入らないので永遠に緑**。実測で 19 本が野放しだった）| **対象を全件分類する**形にする — `fetch` を持つ Blade を機械的に列挙し、どのリストにも無ければ落とす（`AjaxErrorFeedbackTest::test_every_fetch_view_is_classified`）。⚠ 検査文字列に**引数名を決め打ちしない**（`(r)` 決め打ちが `(res)` を見逃した）。⚠ **単一の「正準パターン」を機械適用しない** — null 返し / エンベロープ / throw の 3 方式が併存し、どれも正当。Bug #45 |
| 14 | **view データに `'errors'` キーを渡す**（Blade の `$errors` = `ViewErrorBag` を上書きする。そのビューが `$errors->any()` を呼んだ瞬間に **`Call to a member function any() on array` で 500**）| 行エラーなど独自のエラー配列は **`rowErrors` のような別名**にする。⚠ **画面を開くだけでは分からない** — 壊れるのはそのデータを渡す経路（取込ならファイルを上げた後のプレビュー）だけ。⚠ **200 を見るだけのテストでは守れない** — ビュー側だけ `$errors` に戻すと**エラー表示が画面から消えるのに例外は出ず全テストが緑**（実測）。コントローラ側の件数と画面の表示を突き合わせること。走査テスト `ImportPreviewRenderTest` が「view に `'errors'` を渡していない」を全件分類で自動で拾う。Bug #53 |
| 15 | 日付の検証を `strtotime()` でやる（**存在しない日付を繰り上げて通す**。`2026-02-30` は 3/2 と解釈されるのに入力文字列がそのまま返り、本番 MySQL の strict mode が `Incorrect date value` で落ちて `rollBack()` ＝ **1 行の打ち間違いで数百行の取込が丸ごと消える**。逆に `strtotime('1970-01-01')` は `0` ＝ falsy で epoch だけ理由なく拒否される）| **`checkdate()` で存在を判定する**（`App\Support\CsvDate::normalize()` に集約済み）。`preg_match` は**書式**しか見ていないので存在判定の代わりにならない。⚠ **テストの SQLite は `'2026-02-30'` をそのまま格納する**ので DB には守ってもらえない。⚠ 併せて「テストが緑でも測っていない」7 通りの実測（Laravel を起動しない Unit テストは `config/app.php` でなく `php.ini` の timezone に支配される / 手組みリクエストの往復テストは手書き部分を守らない / `assertSee` は警告とエラーを区別しない 等）も同項に。Bug #54 |
| 16 | 取込の**列名自動判定**を「語の部分一致」だけで書く（実運用の見出しは `階` `空` の**1 文字**で当たらず、総階数が空・空き 0 件で入って**空室率が全棟 0%**。プレビューは警告 0 行・結果も「新規 187 件」で**完全成功に見える**）| 1 文字の見出しを `^階$` `^空$` で明示する（判定は空白除去後に当てるので `^…$` は 1 文字にだけ効く）。⚠ **取込前に列マッピングの画面を必ず読む** — 件数列が「使わない」だと台帳が 0 で埋まる。⚠ **同一年月スキップがあるので取り直しても直らない**（調査回を手で消すか編集するしかない）。⚠ **同名のビルは無音で 1 棟に畳まれる**（理由は結果メッセージに出ない）→ 流す前に重複名を数える。Bug #55 |
| 17 | 起動後は必ず表示される要素（PC 展開サイドバー）に `x-cloak` を付ける ／ ページの `<script>` で幅を測るのに、Alpine による表示の切り替えの**前後どちらか一方でしか**測らない（パース中の script は Alpine（defer）より前に走る。`x-cloak` で起動前だけサイドバーが消えて表示領域が **220px 広く**、1024px 以上のある幅でだけ「スクロールできるのにヒントが出ない」「初期スクロールが 220px 手前で止まる」。テストも `view:cache` も HTML も全部正しい）| **展開サイドバーに `x-cloak` を戻さない**（2026-09-13 に外した。折りたたみ版・ドロワー・グループの中身は残す）。横スクロールのヒントは**パース中に判定し DOMContentLoaded でも測り直す**（DCL だけだと JS が遅いとき DCL まで既定の「表示」が描かれる。300ms 遅延で実測）。サイドバーの開閉は `body` の `x-init` が `$nextTick` → `requestAnimationFrame` → `resize` を送る（⚠ `$nextTick` だけだと Alpine の x-show がまだ切り替えておらず開閉前の幅で測る）。⚠ `requestAnimationFrame` を**初回**の計測に使うのは不可（非表示のタブで止まる）。⚠ **Alpine のタイミングは画面が見えているブラウザで測る**（非表示のタブでは x-show が setTimeout 経由になり、壊れた形でも正しく動いて見えた）。⚠ **1024px 未満では再現しない**。走査テスト `LayoutMeasuringScriptTest`（全件分類・方針つき）と `LayoutSidebarCloakTest` が構造を守る（Chart.js・Alpine の `init()` の中の計測は見えない）。Bug #56 |
| 18 | 論理削除するモデル（区画・買主など）を**子から読むリレーションに `withTrashed()` を付けない** ／ 編集画面の選択肢を削除済みを除いて組む（区画を 1 つ消した瞬間に、投資の画面が 500・修繕が「共用部」と誤表示し保存で共用部に書き換わる・問合せの希望区画が黙って消え保存で中間テーブルからも消える。`exists:units,id` も論理削除を見ない）| 子から読むリレーション（belongsTo / belongsToMany）は `withTrashed()`、並べるリレーション（`Property::units` などの hasMany）には付けない。表示は `Unit::display_label`（削除済みなら「（削除済み）」・区画ページへのリンクを張らない。印は DB に保存しない）。編集画面の選択肢は `Unit::includingTrashed($今の区画)`（⚠ 列を絞る `get([...])` に `deleted_at` を入れる。忘れると印が黙って消える）。入力チェックは登録 `Rule::exists('units', 'id')->withoutTrashed()`・更新は今の区画だけ削除済みでも通す。所属チェックも `Unit::withTrashed()`。走査テスト `DeletedUnitReferenceTest::test_every_relation_to_units_is_classified` が全件分類で守る。⚠ **物件（`Property`）は別の方式** — 関連データ（区画・契約・投資・修繕・問合せ）が残る物件は削除させず（`Property::deletionBlockers()`）、保存時も削除済みの物件を拒否する（`Rule::exists('properties', 'id')->withoutTrashed()`）＝削除済みの物件は子を持たないので、子→物件のリレーションには `withTrashed()` を**付けない**（付けると `whereHas('property')` が削除済みの物件まで拾い一覧・集計の意味が変わる）。⚠ **区画の一意制約（物件＋表示名）は削除済みの行も含む** — 登録・取込の重複チェックは `Unit::withTrashed()` で引き、削除済みの同名は復元する（画面の `UnitController::store`・区画の CSV 取込。見ないと確定で一意制約に当たり取込の全行が巻き戻る）。Bug #58 / #59 / #60 |
| 19 | 保存された日時を `->format()` で直接出す ／ 「今日」「今月」「今年度」を `now()` `today()` `date('Y')` `CarbonImmutable::today()` で作る（アプリの timezone は **UTC のまま**。表示は一日中 9 時間ずれ、「今日」は**日本時間の 0:00〜8:59 だけ**前日になる ＝ 日中に画面を開いても分からない）| 保存された日時は `\App\Support\JapanTime::format($x->created_at)`、日本の今日は `JapanTime::today()`（**日本の日付の「UTC の 0:00」**。date キャストの属性・`Carbon::create()` とそのまま比べられる。日本時間の 0:00 で返すと 9 時間ずれる）。⚠ **date キャストの列（日付だけの列）には第 2 引数で `'Y/m/d'` を渡す** — 既定の書式だと UTC の 0:00 が日本時間の 9:00 になり**存在しない時刻**が出るうえ、走査は date キャストを対象から外すので**原理的に止まらない**。⚠ **TIMESTAMP 列への保存・期限・運用は `now()` のまま**（`JapanTime::today()` を使わない）。⚠ `today()` は**可変の `Carbon`** を返す（不変にすると `$x->startOfMonth()` のような戻り値を捨てる書き方が無音の no-op になる）。走査テスト `StoredTimestampDisplayScanTest`（死角は件数の下限 `MIN_FORMAT_CALLS = 26` **だけ**が捕まえる。下げる前に「消した」のか「化けた」のか確かめる）・`ClockReadScanTest`（ビューは 0 件・PHP は全件分類）・`JapanBusinessDayTest`（5 月始まりの年度の式を全件分類）が止める。Bug #61 |
| 20 | 「前月」「来月」「過去 N か月」を**今日から直接**足し引きする（`JapanTime::today()->subMonth()`。Carbon は移った先の月にその日が無いと翌月へ溢れ、3/31 の 1 か月前が 3/3 になる。**月の 29〜31 日にだけ**起き、月の途中の画面もテストも正しい）| **月初へ寄せてから**: `JapanTime::today()->startOfMonth()->subMonth()`（逆順の `subMonth()->startOfMonth()` は直らない）。並べるなら起点をループの外で 1 回作り `->copy()->subMonths($i)`。ビューへ渡す `$now` からは必ず `copy()` が先。回帰テストの「今日」は **2026-03-31**（前月・来月とも溢れる日）に固定し、その日が溢れる日であることをテスト自身が確かめる（3/15 では前月・来月とも、8/31 では前月側が、修正を戻しても緑。`MonthEndOverflowTest::assertTodayOverflows()`）。⚠ PHP（Carbon）の足し引きを新しく足したときに止める走査テストは無い。⚠ JS の `setMonth(getMonth() - 1)` も同じ形に溢れる — 日付ピッカーの「1ヶ月前」は、前月に同じ日が無ければ前月の末日で止める（`new Date(年, 月, 0).getDate()` と `Math.min`。月は JS の 0 始まり＝`getMonth()` の値）。JS はビューの `.setMonth(` を 0 件に保つラチェットがある（`DatePickerMonthAgoTest`）。Bug #62 |
| 21 | 利用者が付けたファイル名をそのまま `Storage` の `download()` / `response()` や `response()->download()` / `streamDownload()` に渡す（Laravel が作る古いブラウザ用の代わりの名前は `Str::ascii()` 頼みで、仮名・漢字・絵文字・全角の英数字を消す。「見積書」「😀」のような**拡張子の無い日本語だけの名前**で空になり、**開くのもダウンロードも 500**。保存は `mimes` が中身しか見ないので通る＝保存したあとは誰も開けない。基幹の添付と決裁の添付で別々に 2 回作った）| 添付の配信は **`App\Support\AttachmentDelivery::make()` を通す**（`Content-Disposition` を `HeaderUtils::makeDisposition()` で組んで渡し、代わりの名前を作れなければ「attachment.保存先の拡張子」。今まで開けていた名前の見出しは変えない）。新しく配信を書くときも同じ形にする。⚠ **テストで `UploadedFile::fake()` を使うと逆の結論になる** — 偽のファイルは MIME を**名前**から決めるので、拡張子の無い名前は `mimes` に 422 で断られる。本物の `UploadedFile` に本物の中身を渡す。Bug #68 |

全 159 件の詳細バグカタログ + 各種パターン: docs/RULES.md

## 🔌 利用可能なプラグイン

| プラグイン | いつ使う | 注意点・このプロジェクト固有のルール |
|---|---|---|
| **laravel-boost** | 常時（Laravel 規約 + Artisan）| **本プロジェクト最優先**。Eloquent クエリ / migration / コマンド系は boost の規約に従う |
| **commit-commands** | コミット / PR 作成時 | `/commit`（通常）、`/commit-push-pr`（ユーザー明示指示時のみ）、`/clean_gone`（マージ済 branch 掃除）。手動 `git commit` は HEREDOC 必要時のみ |
| **superpowers** | 新機能設計 / 並列タスク / 多段実装 | 機能追加前に `/brainstorming`、独立 2+ タスクは `/dispatching-parallel-agents`、複雑実装は `/writing-plans` + `/executing-plans` |
| **claude-mem** | 過去判断調査 / 計画 / PR 監視 | `/mem-search`（過去セッション横断検索）、`/make-plan` → `/do`（計画→実行）、`/babysit`（PR 監視） |
| **context7** | ライブラリ最新 API 確認 | Laravel 12 / Alpine 3 / Tailwind v4 を推測ではなく公式 doc で確認したい時 |
| **playwright** | デプロイ後の動作確認 / E2E | 本番 URL に対する Playwright 検証 |
| **code-review** | PR 提出前のセルフレビュー | `/review` で過去バグ + project conventions チェック |
| **feature-dev** | 大型機能の architect / explore / review | 軽微修正には重い。3+ ファイルにまたがる新機能や横断調査で使う |
| **frontend-design** | UI を新規作成する時 | **Tailwind は普通に使ってよい**（2026-07-15 に凍結解消＋`deploy.sh` へビルド組み込み済み。任意値 `min-w-[140px]` も可）。ローカルで確認する時だけ手で `npm run build`。⚠ かつての「効かないクラス一覧」は誤りだったので信じない。手順は docs/RULES.md「Vite Build」、Bug #19 |

## ⚙️ Workflow

### Local dev cache クリア
```bash
php artisan view:clear && php artisan route:clear && php artisan config:clear
# 必要なら storage/framework/views を直接消す:
sudo rm -f storage/framework/views/*.php && brew services restart httpd
```

### テストの流し方
dev 込みの vendor を入れた **worktree の cwd** で流す（2026-10-28 に決めた形）:
```bash
APP_KEY="base64:$(openssl rand -base64 32)" /opt/homebrew/opt/php@8.3/bin/php -d opcache.enable_cli=1 -d opcache.memory_consumption=256 vendor/bin/phpunit
```
- main repo には phpunit が無い（vendor は本番用の `--no-dev`。dev を入れると `./deploy.sh` が本番へ送る）。新しい worktree は `cp -a /Users/masanori/site/manage/vendor ./vendor && composer install --no-scripts --no-interaction` で整える
- worktree に `.env` は作らない（無いこと自体が実 DB へ届かない安全策）。`APP_KEY` は環境変数で渡す（渡さないと Feature テストが大量に `MissingAppKeyException` で落ちるのに、本数は正しく出る）
- OPcache は **php を起動するときに**渡す（`phpunit.xml` の `<ini>` や `phpunit -d` は実行中の `ini_set` なので効かない）。無いと 1 本ごとにメモリが増える（2026-10-28・4495 本: なし 4 分 07 秒・464.50 MB ／ あり 2 分 56 秒・163.50 MB）。器は既定の 128MB だと 123MB まで使っていたので 256MB に広げる
- `composer test`・`php artisan test` は使わない（`.env` を読みに行くので、`.env` の無い worktree では全部のテストに `file_get_contents(…/.env)` の警告が付く。2026-10-28 実測）。1 本だけ流すときは上のコマンドの末尾にファイルのパスか `--filter` を付ける

### コミット → 本番反映 の正しい順番

1. worktree 内で commit-commands プラグインを使用: `/commit`
2. **main repo (`/Users/masanori/site/manage`) で** `git checkout 13.x && git merge --ff-only <worktree-branch>`
3. **新規 PHP クラスを追加した場合のみ**: main repo の cwd で `composer dump-autoload`
   - ⚠ worktree から実行すると autoloader の `$baseDir` に worktree パスが焼き込まれ、main repo の Apache が worktree を参照する事故になる。必ず main repo の cwd で実行
4. `./deploy.sh`（`npm run build` → rsync → 本番で部品の名簿を作り直し → `config:cache && route:cache && view:cache`）
5. push to origin/13.x はユーザー明示指示があった時のみ
6. （オプション）Playwright で本番動作確認

### 新機能の検討フロー
1. `/brainstorming`（superpowers）で要件・設計を固める
2. `/writing-plans` または `/make-plan`（claude-mem）で詳細実装プラン作成
3. **Plan Mode** で plan ファイルに書く → `ExitPlanMode` でユーザー承認
4. `/do`（claude-mem）または直接実装
5. `/review`（code-review）でセルフレビュー
6. `/commit` → main へ FF-merge → `./deploy.sh`

### deploy.sh の動作
- **`npm run build` を実行してから** rsync する（2026-07-15 に組み込み）。ビルド失敗時は本番へ何も転送せず中断
- rsync で本番（さくらレンタル `mitsuwa-ud@www3586.sakura.ne.jp`）にアプリ + vendor + public を転送
- ssh で `umask 077` のうえ、部品の名簿（`bootstrap/cache/packages.php`・`services.php`）を消して `php artisan package:discover` で作り直してから `config:cache && route:cache && view:cache` を実行（本番の `.env` と `bootstrap/cache/config.php` は秘密入りなので 600 を保つ。PHP は本人の権限で動くので 600 で読める。2026-09-14。名簿の作り直しは 2026-09-25）
- `composer install` は走らない → 新規依存は **ローカルで `composer install` → vendor 同期で本番反映**
- `CLAUDE.md` `docs/` `.claude/` `tests/` 等は rsync 除外（開発用ファイルは本番に送らない）
- 旧バンドルの掃除: `public/build/` だけ `--delete` 付きで再同期（2026-07-15 に追加）。転送先が 2 つあるのは APP_PATH = Laravel が manifest を読む側 / WEB_PATH = ブラウザが実ファイルを取る側の両方に配るため
- ⚠ **`public/` 全体に `--delete` を付けるのは厳禁**（`public/storage` は `storage/app/public` への symlink ＝ 本番のアップロード物を消しうる）。`--delete` してよいのは Vite 出力しか入らない `public/build/` のみ
- ⚠ **`storage/` は rsync 除外**（2026-09-16 に追加）。本番の添付を手元の中身で上書きすると、「同じパス・同じ大きさなら送り直さない」判定のバックアップが変更を拾わず、控えと本番が静かに食い違う。除外は `--exclude='/storage/'` と**先頭スラッシュ付き**で書く（付けないと `public/storage` の symlink まで巻き添えになる）。以前の `storage/app/backup-work` はこれに含まれるので置き換えた
- png の除外は `.gitignore` の `/*.png` と同じ**先頭スラッシュ付き**に揃える（2026-09-16 に修正）。手元のスクリーンショットはリポジトリの一番上に置く決まりなので一番上だけ止めれば足り、以前の `*.png` は `public/images/` のロゴまで APP_PATH 側に届かなくしていた（WEB_PATH 側は [3/6] が送るので画面は壊れていなかった）
- ⚠ **`.htaccess` は rsync 除外**（deploy.sh の `--exclude='.htaccess'`）。本番の WEB_PATH の `.htaccess` は手元と違い、末尾が `RemoveHandler .php`（2026-12-17 から。サーバーの PHP 8.3 のモジュールモードで動き、`~/www/php.ini` のアップロード 512M が効く）。それまでの CGI の 2 行（`Action php83-script /php83.cgi` ／ `AddHandler php83-script .php`）の控えは `~/htaccess-backup/manage.htaccess.20261217-cgi`。同じ日に、トップの `/system/manage/`（ルートのキャッシュで 405 になる）を `index.php` へ送る `RewriteRule ^$ index.php [R=302,L]` をフロントコントローラの規則の前に足した（足す前の控えは `manage.htaccess.20261217-module`）。本番の `.htaccess` を変えるときは控えを取ってから
- ⚠ **`bootstrap/cache/` も rsync 除外**（2026-09-16 に追加）。手元で `config:cache` を打つと手元の `.env` を写した `config.php`（接続情報・暗号化キー入り）ができ、それが本番の `config.php` を上書きする。[5/6] が作り直すまでの間は本番が手元の設定で動き、[5/6] が失敗すれば残る。部品の名簿（`packages.php`・`services.php`）も送らず、**[5/6] が毎回消してから `package:discover` で作り直す**（2026-09-25）。⚠ **`packages.php` は Laravel が「無いときだけ」作る**（`PackageManifest::getManifest()`）。送らないだけでは本番の名簿が古いまま固まり（2026-09-25 に本番を読んだときも、9/13 に手元から送られた 755 のまま残っていた）、名簿に載った部品を vendor から外すと、画面も artisan も起動の時点で止まる。`package:discover` 自身も同じところで止まるので、作り直す前に消す（手元で実測）。`services.php` は部品の一覧が変わると自分で作り直すが、揃えて消す

### Server environment
- macOS Apple Silicon, zsh, Homebrew httpd（`brew services restart httpd`）
- BSD sed: `sed -i ''`（GNU 構文 NG）
- DB migration は raw SQL: `sudo mysql manage < file.sql`（Laravel migration ファイル管理ではない）

### 定期実行とバックアップ（本番）
- 定期実行: さくらの CRON（5 分おき・1 件）が `schedule:run` を起動（予定は `routes/console.php`、時刻は `config/app.php` の `schedule_timezone`=Asia/Tokyo）。キューは database で、`queue:work --stop-when-empty` を `schedule:run` の起動ごと（＝5 分おき）に回す（常駐禁止のため）。予定は「その分に一致したら実行」なので、決まった時刻の仕事は `0-4 3 * * *` のように 5 分の幅を持たせる（CRON の起動のずれで無言で飛ばないように）
- 夜間バックアップ: `ops:backup`（3:00〜3:04 の回・キュー処理より先・メンテナンス中も実行。画面の出力は `storage/logs/backup-command.log`）→ DB 全体と `storage/app/{public,private}` を AES-256-GCM で暗号化してさくらのオブジェクトストレージへ（添付は `files/<キー識別子>/` に差分だけ送る）。自分で扱った失敗は終了コード 3（`BackupCommand::HANDLED_FAILURE`）で自分で通知し、それ以外の 0 でない終了は `routes/console.php` の onFailure が、終了コードが得られない停止（kill などのシグナル）は同じファイルの ScheduledTaskFailed の listener が通知する（本番 FreeBSD の sh は予定のコマンドを sh を挟まずに直接実行するため、kill されると終了コードではなく ProcessSignaledException になり onFailure まで進まない。手元の macOS の sh＝bash では 137 になるので、テストは `exec` を付けて再現する）。本番に sodium は無い。記録の時刻は UTC。本番の `LOG_LEVEL` は `error`（2026-09-14 ユーザー判断）なので、完了（info）と注意（warning）は laravel.log に残らず `backup-command.log` にだけ出る。成否はこれと失敗メールで見る（`scheduler.log` の DONE は失敗でも出るので使わない）。手順は docs/運用_バックアップとメール.md
- ⚠ `storage/app/{public,private}` のファイルは**上書き保存しない**（新しい内容は新しい名前で保存する）。バックアップは「同じパス・同じ大きさなら送り直さない」判定のため、上書きすると変更がバックアップに入らない
- ⚠ コマンドの画面に「このコマンドを打ってください」と案内するときは、`php artisan …` と書かずに `PHP_BINARY` で組み立てる（`app/Console/Commands/Concerns/SuggestsArtisanCommands.php`）。さくらで `php` とだけ打つと動くのはさくらの既定の PHP（以前は 7.4 で、英語のエラーで止まった。2026-12-18 の実測では既定も 8.3.37。既定はさくら側で変わりうるので、この作りは残す）

## 📋 Conventions

### Form
- 項目間: `margin-bottom: 26px`
- ベース: `customers/_form.blade.php`（`form-input`, `gap-3`, `grid grid-cols-1 sm:grid-cols-2`）
- 金額 input に `value="0"` 既定値を入れない（空欄スタートが原則）
- 同一 `name` 属性 + `x-show` は片方が hidden でも送信される → hidden + Alpine var or `:disabled` で除外
- 日本語入力フィールドの Enter ハンドラには `$event.isComposing ||` を必ず挟む
- 画面の JS（`<script>`・`x-data` などの属性）に値を書くときは `{{ \Illuminate\Support\Js::from((string) old('x', …)) }}` か `@json(…)`。`'{{ old(…) }}'` と引用符で囲まない（`'` `\` で JS が止まり、属性の中ではコードとして動く。Bug #76。`old()`・`request()` は走査 `JsStringEchoScanTest` が止める。ほかの値は `JsEchoClassificationTest` の分類表に理由つきで載せないと落ちる＝DB に保存された文字は必ず `Js::from`）
- 配列の形は入力チェックが見る（`App\Support\ShapeCheckingValidator`。規則が `array`・子の規則を持たない欄に配列・持つ欄に文字が来たら、ほかの規則より先に断り、控え（`old()`）からも外す）。そのため **画面が `old('x')` で描く欄には、その画面のすべてのフォームの送り先に規則を置く**（保存しない欄は `exclude`。控えは画面全体で共有されるので、同じ画面の別のフォームの送り先にも要る）・**入力チェックを 2 回に分けない**・**入力チェックの前に `$request->input()` を文字のつもりで読まない**（どれもこの仕組みの外で 500 になる。Bug #121。`OldInputRuleCoverageTest` が画面ごとに送り先の規則と突き合わせて止める）
- Ajax の送信の鍵（CSRF トークン）は、送る関数の中で `document.querySelector('meta[name="csrf-token"]').getAttribute('content')` を読む（`'{{ csrf_token() }}'` と JS に直に書かない・画面を開いた時やコンポーネントを作った時に読んで変数やプロパティに覚えない）。419 の画面から「前の画面に戻る」で戻った画面は、レイアウトの部品がメタだけを新しい鍵に差し替えるため（Bug #137。走査 `CsrfTokenReadAtSendScanTest` が決裁を除く全ビューで止める）
- 全角数字は global listener が `input[inputmode="numeric"]` `input[type="number"]` で半角自動変換（`layouts/app.blade.php` 注入、新規フォームへ自動適用）

### Display
- 金額: 税抜、末尾「円」、`28,500,000円` 形式（`¥` 接頭辞 NG）
- 粗利: `color: #047857; font-weight: 700`
- 建蔽率 / 容積率: 整数表示（小数なし）
- 坪数: `AreaConverter::sqmToTsubo()` 経由（㎡ × 0.3025 の**切り捨て**2桁）。`÷3.30579` も float の `floor` も誤差が出る。Bug #33
- 坪単価: `TsuboPrice::perTsuboYen()` / `perTsuboManLabel()` 経由。丸めは常に**切り上げ**（分譲地は万円・小数第1位、テナントは円・整数）。**丸めは1回だけ**（円で丸めてから万円で切り上げると切り上げが破れる）。float の `ceil` も不可。Bug #34
- 消費税: **建物のみ課税**（土地は非課税）。`ConsumptionTax` 経由。⚠ **方向が 2 つある** — **税額は切り捨て**だが、**税込→税抜の逆算だけは切り上げ**（切り捨てると税込に戻したとき 1 円足りない: 12,500,000 → 11,363,636 → 12,499,999）。⚠ **逆算は画面では PHP を通らない**（税込入力欄は `name` 無しで送信されない）。実体は Alpine の `Math.ceil` が 3 箇所で、走査テスト `TaxExclusiveCeilingJsTest` が守っている。Bug #41 / #42
- ステータスバッジ: モデルの `badgeStyle()` メソッド経由（Tailwind クラス指定 NG）
- 担当者名: 苗字のみ表示（同姓重複時のみフルネーム）
- 期: 5/1 始まり（5月〜4月）。ZEAL/DAD は 6/1 始まり
- 日時: 保存された日時（TIMESTAMP 列）は `\App\Support\JapanTime::format()` で日本時間にして出す（日付だけの date キャストの列は第 2 引数で `'Y/m/d'` を渡す）。「今日」「今月」「今年度」は `JapanTime::today()`（アプリの timezone は **UTC のまま**。TIMESTAMP 列への保存・期限は `now()`）。Bug #61
- 採算表/試算表は基本「**万円単位**」（Excel取込の単位既定値も万円）
- メール・ファイル名・備考など**空白の無い長い値になりうる値**は、値を直に包む要素に `wrap-anywhere`（`overflow-wrap: anywhere`）を付ける（Chrome は `@` `.` `/` で折り返さず、狭い画面で枠から切れる）。`break-words` では `1fr` の列が広がるので足りない。列の幅を中身で決める表（既定）のセルには付けない（幅の足りない表で列が 1 文字幅に潰れる）が、**`table-layout: fixed` の表のセルには付ける**（付けないと隣の列に重なる）。部品の属性で受け取る値（削除の確認の小窓の `$target`）も同じ。走査テスト `LongUnbrokenValueWrapTest`。Bug #115
- ボタン・リンクは送り先のルートの門と同じ判定で出し分ける（役割は `isManagerOrAbove()`・`isExecutive()`、部署は `auth()->user()->canAccessDepartment(…)`・部署をまたぐリンクは `<x-department-link department="…" :href="…">`＝入れない人には文字だけ）。走査 `VisibleTargetGateScanTest` が全ビューで止める（変数の送り先は `VARIABLE_TARGETS` に理由つきで載せる・`<script>` と JS の属性の中は見ないので、画面ごとの回帰テスト `ChecksVisibleTargets` で補う）。Bug #152

### Filter bar（一覧画面）
- 即時フィルタ: `onchange="document.getElementById('filter-form').submit()"`
  - ⚠ 適用済みの条件を hidden で運ぶ一括操作（まとめて再発行など）がある画面は、`window` の `pageshow` で絞り込みのフォームを `reset()` する。ブラウザの「戻る」で変えた後の値が戻り、表示と対象が食い違う（`event.persisted` で絞らない。Bug #65）
- クリアボタン: `h-9 px-3 border border-gray-200 rounded-md text-xs text-gray-400`
- 横に並べる絞り込みの行（`flex flex-col sm:flex-row`）には `sm:flex-wrap` を付ける（select の幅は選択肢の中身で決まり、640〜1024px で `main` をはみ出す。`MobileLayoutTest` が全件で見る。Bug #116）
- ページネーション: 20 件 / page。ページ送りは部品 `<x-pager :paginator="$x" class="…" />` で描く（番号は先頭・最後・今のページの前後だけ。手で組まない・`->links()` も使わない。`PagerUsageScanTest` が全ビューで止める。Bug #24 / #117）

## Laravel-specific quirks

- Department 判定: `resolveDepartment()`（`request()->segment(1)` ベース）— `defaults()` は Laravel 12 で URL パラメータ無しだと効かない
- `User` は SoftDeletes。ログイン ID は社員番号（`employee_number`）とメールアドレスの**どちらか**（`App\Support\LoginId` で正規化）。`role` の 4 つ目は `approval_only`（決裁のみ）で、web グループの門番が決裁以外の全画面から締め出す。「ホーム」へ戻す行き先は `route($user->homeRouteName())`（`route('dashboard')` に固定しない。決裁のみ利用者は門番に跳ね返されて警告を見るうえ、2 段の転送でフラッシュが消える。Bug #63）。戻り先をビューの `url()->previous()` で決めない（リファラーが優先され、POST の応答の画面から開くと POST 専用の URL へ戻って 405。コントローラの `back()` と、try で包まない入力チェックの既定の戻り先も同じ。取込は `ImportControllerReturnPathScanTest`（戻り先の書き方）と `ImportControllerValidationRedirectScanTest`（入力チェックの包み方）が止める。Bug #64）
- `Buyer`・`Unit`（テナントの区画）は SoftDeletes → 参照する側のリレーションで常に `->withTrashed()` + edit 画面では現在の値を必ず含める（区画は `Unit::includingTrashed()`、表示は `display_label`。Bug #12 / #58）
- `Property`（テナントの物件）も SoftDeletes だが、関連データ（区画・契約・投資・修繕・問合せ）が残る物件は削除できない（`Property::deletionBlockers()`。Bug #59）＝削除済みの物件を指す子は作られない前提なので、子→物件のリレーションに `withTrashed()` を足さない。物件にリレーションを足したら `DELETION_BLOCKING_RELATIONS` / `DELETION_IGNORED_RELATIONS` のどちらかに分類する（`PropertyDeletionGuardTest` が両側から全件分類で守る）
- 決裁の PDF（mPDF）は表の 1 行をページの途中で切れない。長い文を 1 つのセルに入れると縮めて 1 ページに押し込むので、罫線の 1 行＝表の 1 行にする（`PdfSheet::bodyRows()`）。文中の `<span>` の枠は描き損なうことがあるので小さな表で組む。PDF に表や SVG を足すときの落とし穴 5 つ: ①判断の欄の小さな表を印・コメントと同じセルに入れ子にしない（セルの高さを少なく見積もって印がはみ出す。決裁の欄は 2 段）②人が打つ文字の入る表には `class="wrap"`（`overflow: wrap`。無いと空白の無い長い語で表ごと縮む）③朱の枠は `td.mark.on`（`.on` だけだと黒の枠が勝つ）④SVG は viewBox を描く大きさ（px）にして中身を `scale()` で縮める（mPDF が文字の幅を描く大きさで測るので、viewBox が違うと文字が右に寄る）⑤行が 1 つだけの表（追加の欄・定型文）は、ページの下の端で収まらないと 1.4 倍まで縮めて押し込むので `autosize="1"` を付けて次のページへ送る（段階5a）。詳しくは `resources/views/approvals/requests/pdf.blade.php` の先頭の注記と `StampSvg` の説明
- 決裁の印の文字は判断したときに `approval_steps` に控える（`Workflow::finishStep()`）。判断した印（申請の詳細・PDF）の表示は `Stamp::forStep()` を通す（今の設定から描かない）。⑦（利用者の管理）の見本だけは判断していないので `Stamp::preview()`。描くのはどれも `StampSvg`
- 決裁の PDF の同梱のフォント（`resources/fonts/ipaex`）は `.gitattributes` の `-text` で配布元のまま保存する。ライセンスの文書を消さない
- 決裁台帳（⑤）と Excel は `App\Support\Approval\Ledger` の 1 か所で問い合わせる（見られる範囲は `RequestVisibility`）。中身は申請者本人以外には最後に提出した控えで出し・当てる（`LedgerRow`・`Ledger::whereContent()`）。並びは日本の暦の日で比べるので SQL で並べない（`Ledger::sortedKeys()`）。Excel の文字の欄は `setCellValueExplicit(…, TYPE_STRING)` で入れる（式にしない）。出力の記録（添付・PDF・Excel）は `DownloadLogger` だけが書く
- 決裁の金額の明細表は申請の JSON の 1 列（`amount_table`）。形と計算は `App\Support\Approval\AmountTable` の 1 か所（画面の JS も同じ式。粗利率は整数で計算する）。申請者以外に見せる中身は最後に提出した控え（`ApprovalRequest::submittedRevision()`）から読む。MySQL は JSON のキーを並べ替えて返すので、並びに意味のあるもの（行）は配列にし、テストで JSON の列を丸ごと比べるときは `assertSameIgnoringKeyOrder()`
- 決裁の過去の紙の決裁は専用の表（`approval_paper_records`）。申請の表を読むホーム・自分の申請・⑩・お知らせ・催促には出さない（台帳・Excel・関連する決裁No・紙の決裁の詳細だけが読む）。見られる範囲は `RequestVisibility::constrainPaper()`、台帳で紙が当たる条件は `LedgerFilter::includesPapers()` の 1 か所。**本物の紙の台帳（実在の人の名字と案件）はリポジトリに入れない**。使い始める直前に利用者が行う取り込みの手順は docs/運用_過去の決裁の取り込み.md（⑪ の画面の文言や断りを変えたら、ここも直す）
- 決裁を使い始めたか・試す期間か・この人に申請を回す画面を見せるかは **`App\Support\Approval\LaunchState` から読む**（`ApprovalSetting::isLaunched()`・`launchedForMenu()`・`launched_at` を読み書きするのは `ApprovalSetting` と `LaunchState` だけ。`LaunchStateScanTest` が `app/` と `resources/views/` をコメントまで走査して止める）。試しの印（帯・メールの件名の【試し】・PDF の「試し」・Excel の「試し_」）と提出の確かめ（`TrialCoverage`）は**試す期間だけ**で効かせる（準備中と使い始めたあとは今と同じ。準備中に効かせると、使い始める前に Workflow で提出している今のテストが赤になる）。`approval_number_sequences.next_without_trials`（試しの採番だけを除いた次の番号。段階6b の片付けが使う）は **`ApprovalNumber` だけが動かす**（`setNext()`・`advancePast()` で動き、`issue()` では動かさない）。受け入れ確認の手順は docs/運用_受け入れ確認の手引き.md（⑬ の画面の文言や断りを変えたら、ここも直す）
- `re_projects` のカラムは `project_name`（`name` ではない）
- 既定都道府県: 愛媛県
- 外部 CDN: `cdn.jsdelivr.net` のみ許可（`cdnjs.cloudflare.com` は本番でブロック）

## 🏗 Completed modules（既存資産を再発明しないよう）

| 領域 | 主要 URL | Controller / Model 例 |
|---|---|---|
| テナント管理 | `/tenant/*` | `Tenant\*Controller`（約80ルート）|
| 不動産 仕入れ案件 | `/realestate/procurements` | `RealEstate\ProcurementController`（Excel取込内蔵・原価は一覧入力〈見込み額・確定額の表〉・土地の区画〈複数・区画管理の画面〉・分譲地への変更）|
| 不動産 分譲地PJ | `/realestate/projects` | `RealEstate\ProjectController`（Excel取込内蔵・原価は一覧入力〈見込み額・確定額の表〉）|
| 不動産 契約 | `/realestate/contracts` | `RealEstate\ReContractController` |
| 不動産 仕入れ先 | `/realestate/suppliers` | `RealEstate\SupplierController` |
| 住宅事業（建売/注文住宅）| `/housing/*` | `Housing\*Controller` |
| 住宅事業ダッシュボード | `/housing` | `Housing\HousingDashboardController` |
| 賃貸マンション | `/mansion/*` | `Mansion\*Controller`（`ms_*` テーブル）|
| DAD（土木）| `/dad/*` | `Dad\*Controller`（Excel取込内蔵）|
| ZEAL（フィットネス）| `/zeal/*` | `Zeal\*Controller` + 経営試算表 / 本部 Google Sheets 連携 |
| 経営ダッシュボード | `/dashboard/executive` | `DashboardController::executive`（5事業横断）|
| 買主マスタ（部署横断）| `/buyers` | `CustomerController`、SoftDeletes、CSV import |
| 添付ファイル | ポリモーフィック | `AttachmentController`（TYPE_MAP と routes/web.php の `where` 正規表現を同期。Bug #20）|
| 決裁申請 段階1〜6a | `/approvals/*` | `Approval\*Controller`（門番 3 本・CSV 一括登録・ログイン案内・申請の回覧と進行中の申請の管理・決裁台帳と Excel（⑤。問い合わせは `Ledger` だけ・出力の記録は `DownloadLogger` だけ）・申請の種類ごとの作り込み（明細表の形と計算は `AmountTable` だけ）・過去の紙の決裁の取り込み（⑪。紙は専用の表 `approval_paper_records`）・お知らせ〈ベル・⑥〉と通知メール・毎朝の催促〈`approvals:remind`〉と催促の設定〈⑫〉・使い始め（⑬。試す人と試す期間。判定は `LaunchState` だけ）。状態を変えるのは `App\Support\Approval\Workflow` だけ・知らせを出すのは `App\Support\Approval\Notifier` だけ）|

詳細構成: docs/ARCHITECTURE.md / 実装履歴・優先度: docs/BACKLOG.md

## 📚 Detailed docs

- docs/ARCHITECTURE.md — ディレクトリ構成、モデル一覧、認可マトリクス
- docs/RULES.md — Bug #1–159 + Tailwind 不可クラス/監査の落とし穴 + Excel/SheetJS + 全角→半角自動変換 + 郵便番号 API
- docs/BACKLOG.md — 完了済み機能の優先度別一覧（優先度 1〜5 全て本番稼働中）
