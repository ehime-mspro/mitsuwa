# Architecture — ミツワ都市開発 経営管理システム

## Directory Structure

```
manage/
├── app/
│   ├── Enums/
│   │   ├── ProcurementStatus.php    # 仕入れ案件ステータス (8種)
│   │   ├── ProjectStatus.php        # 分譲地PJステータス (8種)
│   │   ├── LotStatus.php            # 区画ステータス (4種: unsold/on_sale/negotiating/sold)
│   │   ├── ReContractType.php       # 契約種別 (5種: 仕入れ土地/中古MS/中古戸建/分譲地/仲介)
│   │   ├── ReContractStatus.php     # 契約ステータス (4種: contracted/listing/closed/lost)
│   │   ├── HousingPropertyStatus.php
│   │   ├── CustomOrderStatus.php
│   │   ├── BuyerRank.php, BuyerDepartment.php
│   │   ├── SupplierType.php
│   │   ├── RealEstatePropertyType.php, RealEstateTransactionType.php
│   │   ├── ScheduleStepCategory.php      # 工程の分類 (5種: permit/work/survey/sale/other)
│   │   └── InquiryStatus.php, InitialMonthType.php, SurveyQuestionType.php
│   ├── Http/Controllers/
│   │   ├── Admin/                   # UserController, UsageTypeController, ReCostItemController, SurveyQuestionController, CustomerImportController
│   │   ├── Approval/                # HomeController, UserController, UserImportController (CSV), OrganizationController, TypeController, RequestController, RequestActionController, RequestAttachmentController, RelatedNumberController, AdminRequestController
│   │   ├── Housing/                 # PropertyController (建売), ContractController (建売契約), CustomOrderController (注文住宅)
│   │   ├── RealEstate/              # ProcurementController (仕入れ), ProjectController (分譲地PJ), SupplierController (仕入れ先), ReContractController (契約)
│   │   ├── Tenant/                  # PropertyController, ContractController, CustomerController, InvestmentController, RepairController, InquiryController, UnitController
│   │   ├── CustomerController.php   # 買主マスタ (部署横断)
│   │   ├── CustomerSurveyController.php
│   │   ├── ScheduleStepController.php # 工程表 CRUD (4親共通, Ajax)
│   │   └── AttachmentController.php # ファイル添付 (ポリモーフィック)
│   └── Models/
│       ├── ReContract.php           # 不動産契約
│       ├── ReProcurement.php        # 仕入れ案件
│       ├── ReProcurementLot.php     # 土地の仕入れ案件の区画（1 案件に 1 つ）
│       ├── ReProject.php            # 分譲地PJ
│       ├── ReProjectLot.php         # 分譲地区画
│       ├── ReProjectCost.php        # 分譲地原価
│       ├── ReProcurementCost.php    # 仕入れ原価
│       ├── ReSupplier.php           # 仕入れ先
│       ├── ReCostItem.php           # 原価項目マスタ
│       ├── HsProperty.php           # 建売物件
│       ├── HsContract.php           # 建売契約
│       ├── HsCustomOrder.php        # 注文住宅
│       ├── Buyer.php                # 買主マスタ (SoftDeletes)
│       ├── BuyerSurvey.php, BuyerSurveyAnswer.php
│       ├── Customer.php             # テナント顧客
│       ├── ScheduleStep.php         # 工程表の1行 (ポリモーフィック, 4親)
│       ├── Attachment.php           # 添付ファイル (ポリモーフィック, SoftDeletes)
│       └── ... (Property, Unit, Contract, Investment, Repair, Inquiry, etc.)
├── resources/views/
│   ├── layouts/
│   │   ├── app.blade.php            # メインレイアウト
│   │   └── partials/sidebar.blade.php
│   ├── realestate/
│   │   ├── contracts/               # 契約管理 (index/create/show/edit)
│   │   ├── procurements/            # 仕入れ案件 (index/create/show/edit/_form)
│   │   ├── projects/                # 分譲地PJ (index/create/show/edit/_form/lots)
│   │   └── suppliers/               # 仕入れ先
│   ├── housing/
│   │   ├── properties/              # 建売物件
│   │   ├── contracts/               # 建売契約
│   │   └── custom-orders/           # 注文住宅
│   ├── buyers/                      # 買主マスタ
│   ├── tenant/                      # テナント管理 (properties/contracts/customers/investments/repairs/inquiries)
│   └── components/                  # attachment-section, attachment-upload
├── routes/
│   ├── web.php                      # 全ルート定義 (末尾で approval.php を require)
│   ├── approval.php                 # 決裁申請 段階1・2a・2b・3a・3b (50 ルート。管理系は approval.admin、申請を回す画面とお知らせは approval.launched、進行中の申請の管理は両方)
│   └── console.php                  # 定期実行の予定 (schedule:run が読む。夜間バックアップ 3:00・決裁の催促 9:00・キュー処理 5 分おき)
└── database/sql/                    # 直接実行用SQL
```

## Completed Modules (~185 routes)

| Module | Routes | Key Features |
|--------|--------|-------------|
| STEP 1-11 テナント管理 | ~80 | 物件/区画/契約/投資/修繕/問合せ/顧客/収支/ダッシュボード |
| 不動産 仕入れ管理 | 15 | Google Maps, Ajax原価管理, 添付ファイル |
| 不動産 分譲地PJ | 22 | 区画管理, 図面管理, 収支シミュレーション |
| 不動産 仕入れ先管理 | 7 | SoftDeletes, Ajax検索 |
| 住宅事業 建売管理 | 16 | 建売契約, ファイルカテゴリ管理 |
| 住宅事業 注文住宅管理 | 10 | ファイルカテゴリ管理 |
| 顧客管理(買主マスタ) | ~29 | 部署横断, アンケート, CSVインポート, 郵便番号逆引き |
| 不動産 契約管理 | 12 | 5種別統合, 仲介ライフサイクル, 原価自動参照 |

## Key Database Tables

| Table | Purpose |
|-------|---------|
| `re_contracts` | 不動産契約 (5種別統合, department列で住宅事業にも拡張可能。`procurement_lot_id` ＝ 土地の区画への紐付け・一意・→ `re_procurement_lots.id`) |
| `re_procurements` | 仕入れ案件 |
| `re_procurement_costs` | 仕入れ原価明細 |
| `re_procurement_lots` | 土地の仕入れ案件の区画（1 案件に何区画でも。号地番号は同じ土地の中で重ならない（入力チェック）・案件を消すと区画も消える。坪数・坪単価は保存しない。区画に付けられるのは契約・建売・契約以降の注文住宅のうち 1 件で、紐づいている区画は消せない。区画のステータスはその区画の契約・建売の契約・注文住宅の「契約」で動き、案件のステータスにも合わせて動く（販売中にすると未販売の区画が販売中に・販売中より前へ戻すと取られていない販売中の区画が未販売に。`LotStatusAutomation`）。区画のある土地の仕入れ案件のステータスは区画から集約する。区画を足すとき、区画を選んでいない契約・建売・契約以降の注文住宅があれば 1 つをその区画につなぐ（`ProcurementLotLinks`）。区画の登録・編集・削除は区画管理の画面（`realestate.procurements.lots`）。詳細は区画管理のカードだけ） |
| `re_projects` | 分譲地PJ（`source_procurement_code` ＝ 土地から変えた分譲地の元の仕入れ案件番号。直接登録した分譲地は空） |
| `re_project_costs` | 分譲地原価明細 |
| `re_project_lots` | 分譲地区画（付けられるのは契約・建売・契約以降の注文住宅のうち 1 件（`ProjectLotClaims`）。区画のステータスは案件のステータスにも合わせて動く（`LotStatusAutomation`）） |
| `re_project_drawings` | 区画図面 |
| `re_suppliers` | 仕入れ先 |
| `re_cost_items` | 原価項目マスタ |
| `hs_properties` | 建売物件（`re_procurement_lot_id` ＝ 土地元の区画・→ `re_procurement_lots.id`） |
| `hs_contracts` | 建売契約 |
| `hs_custom_orders` | 注文住宅（`re_procurement_lot_id` ＝ 土地元の区画・→ `re_procurement_lots.id`） |
| `schedule_steps` | 工程表（ポリモーフィック。仕入れ案件 / 分譲地PJ / 建売物件 / 注文住宅 の 4 親）|
| `buyers` | 買主マスタ (SoftDeletes) |
| `buyer_departments` | 買主×部署紐付け（ランク・取得日。UNIQUE(buyer_id, department)）|
| `buyer_surveys` / `buyer_survey_answers` | アンケート |
| `properties` | テナント物件 |
| `units` | テナント区画 (floor + room_number → display_name自動生成) |
| `contracts` | テナント契約 |
| `users` | ユーザー (role: executive/manager/staff/approval_only、SoftDeletes) |
| `settings` | システム設定 (消費税率等) |
| `approval_companies` | 決裁: 会社（期の始まりの月）|
| `approval_departments` | 決裁: 部門（略称・英大文字 1〜3 文字のコード。申請番号に使う）・部門長（`head_user_id`）|
| `approval_department_user` | 決裁: 所属部門（兼務可。複合主キー）|
| `approval_members` | 決裁: 利用者ごとの印（`is_admin` = 決裁の管理者 / `can_view_all` = 全件閲覧者）|
| `approval_settings` | 決裁: 社長の指定（1 行）・使い始めた日時（`launched_at`。空のあいだは準備中）・決裁のメールが最後に送れた／送れなかった日時と宛先（`mail_last_*`。書くのは `MailDelivery` だけ）|
| `approval_mail_domains` | 決裁: 許可するメールドメイン |
| `approval_setting_logs` | 決裁: 設定の変更の記録（**追記のみ**。`updated_at` を持たない）|
| `approval_types` | 決裁: 申請の種類（5W2H の見出し・審査部門・利用中/停止）|
| `approval_reviewers` | 決裁: 審査部門の審査担当者（複合主キー）|
| `approval_requests` | 決裁: 申請（状態は VARCHAR ＋ PHP の enum・`lock_version` で同時操作を見張る・決裁No）|
| `approval_steps` | 決裁: 回る段階（提出ごとに部門長・審査・社長の 3 行）|
| `approval_revisions` | 決裁: 提出ごとの中身の控え（**追記のみ**）|
| `approval_histories` | 決裁: 操作の記録（**追記のみ**）|
| `approval_attachments` | 決裁: 添付（`local` ディスク＝非公開。上書きしない）|
| `approval_download_logs` | 決裁: 添付を開いた記録（**追記のみ**）|
| `approval_number_sequences` | 決裁: 部門・年度ごとの連番（行をロックして採る）|
| `notifications` | 決裁: お知らせ（Laravel 標準の形 ＋ `approval_request_id`。1 人 1 行・消さない。作るのは `Notifier` だけ・引くときは `ApprovalNotice::ownedBy()`）|
| `approval_holidays` | 決裁: 催促を送らない日（期間・毎年繰り返すか・説明。毎年は月と日だけで比べる。土日と祝日は登録しない）|
| `approval_reminder_runs` | 決裁: 催促を送った日（1 日 1 行・`sent_on` が一意＝同じ日に 2 回送らない。書くのは `approvals:remind` だけ）|

## Authentication & Authorization

- Roles: `executive` (経営層), `manager` (管理者), `staff` (一般担当), `approval_only` (決裁のみ)
- Middleware: `role:executive`, `role:executive,manager`
- 決裁: `approval_only` は `RestrictApprovalOnlyUsers` が決裁以外の全画面から締め出す（web グループ・`SubstituteBindings` より前）。決裁の管理系は 2 段目の `approval.admin`（`EnsureApprovalAdmin`）が守る。**ロールとは独立**で、基幹を使う人（executive / manager / staff）も `approval_members.is_admin` で決裁の管理者になれる
- 決裁（段階2）: 申請を回す画面は 3 段目の `approval.launched`（`EnsureApprovalLaunched`）が守る。`approval_settings.launched_at` が空のあいだは、画面を開く GET を決裁のホーム（準備中）へ送り、それ以外を 404 にする（`EnsureApprovalAdmin` の後・`SubstituteBindings` の前）。見られる範囲は `RequestVisibility`、操作できるかは `RequestPermissions` の 1 か所ずつ。進行中の申請の管理（⑩ `approvals.admin.requests.*`）は `approval.admin` と `approval.launched` の両方の門番の内側。付け替え・押し間違いの取り消し・代理の取り下げも `Workflow` が行う
- 決裁（段階3）: 知らせを出すのは `App\Support\Approval\Notifier` だけで、呼ぶ側（`Workflow`・部門の管理・社長の指定）のトランザクションの中で呼ぶ（お知らせの行もメールの `jobs` の行も操作と一緒に巻き戻る。`QUEUE_CONNECTION=database` が前提）。宛先・文・リンクは操作の時点で決めてメールに持たせる（キューの中で `route()` を呼ばない）。メールは土台 `App\Mail\ApprovalMailable`（送り直し 3 回・送れた／送れなかったの記録）の上に作る。お知らせ一覧（⑥ `approvals.notices.*`）は `approval.launched` の内側。毎朝の催促は `approvals:remind`（9:00〜9:04 の 1 回・キュー処理より前）が、使い始める前・送らない日（`ReminderCalendar`。祝日は部品 Yasumi）・今日の分を送ったあとは何もせず、今日の行とまとめメールを 1 つのトランザクションで積む。載せる申請は `PendingWork::everyone()`（全員について `for()` と同じ）。催促の設定（⑫ `approvals.admin.holidays.*`）は `approval.admin` だけ（使い始める前から開く）
- Department access: `$user->belongsToDepartment('realestate')` / `('housing')` / `('tenant')`
