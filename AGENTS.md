# CourseHub 開発ルール

## プロジェクト概要と構成

- CourseHubはオンライン学習プラットフォーム。コーチがコースを作成し、受講生が受講・レッスン完了・クイズ回答・学習進捗の確認を行う。
- ロールは`admin`（管理者）、`coach`（コーチ）、`student`（受講生）。`routes/web.php`に学習画面、コーチ向けコース管理、管理者向けユーザー・コース・カテゴリ管理のルートがある。
- モデルは`app/Models/`、Blade画面は`resources/views/`、DB定義は`database/migrations/`に配置されている。

## 技術スタック

- PHP: `composer.json`の要件は`^8.1`。`compose.yaml`のSail実行環境はPHP 8.2。
- Laravel: `composer.json`の`laravel/framework`は`^10.10`（Laravel 10）。認証関連にFortifyとSanctumを使用する。
- 開発環境: Laravel Sail（Docker Compose）。`compose.yaml`には`laravel.test`、MySQL 8.0（`mysql:8.0`）、phpMyAdminが定義されている。
- フロントエンド: Blade、Tailwind CSS 3、Vite 5、Alpine.js（`resources/views/`、`package.json`を参照）。

## Course・Chapter・Lesson・Quizの関係

- `Course::chapters()`は`hasMany`、`Chapter::course()`は`belongsTo`。Chapterは`course_id`でCourseに属する。
- `Chapter::lessons()`は`hasMany`、`Lesson::chapter()`は`belongsTo`。Lessonは`chapter_id`でChapterに属する。
- `Lesson::quiz()`は`hasOne`、`Quiz::lesson()`は`belongsTo`。Quizは`lesson_id`でLessonに属する。
- 階層は`Course → Chapter → Lesson → Quiz`。Quizの所属コースはLessonとChapterを経由して確認する。
- Quizは`questions()`と`submissions()`を`hasMany`で持つ。上記は`app/Models/`のリレーション定義に基づく。

## Sailによる開発環境の操作

- プロジェクトルートで実行する。Dockerと依存関係（`vendor/`）、`.env`の準備が必要。
- 起動: `./vendor/bin/sail up -d`
- 停止・コンテナ削除: `./vendor/bin/sail down`
- マイグレーション: `./vendor/bin/sail artisan migrate`
- マイグレーションとシーディング: `./vendor/bin/sail artisan migrate --seed`
- テストコマンドは本ファイルの「テスト」を参照する。
- 開発環境のポート設定は`.env`を参照する。`compose.yaml`で使用する変数は`APP_PORT`（アプリ）、`VITE_PORT`（Vite）、`FORWARD_DB_PORT`（MySQLのホスト公開ポート）、`FORWARD_PHPMYADMIN_PORT`（phpMyAdmin）。
- `DB_PORT`はDB接続先のポートであり、MySQLのホスト公開ポートとは区別する。アクセス先を固定値で判断しない。

## 適用範囲と参照先

- このファイルはプロジェクト全体に適用する。
- README.mdの「コーディング規約」と「設計方針」を基準とし、詳細な規約はREADME.mdを参照する。
- 認可方法、テストコマンド、Git運用は本ファイルの補足方針に従う。
- 新規コードから規約を適用し、既存コードの規約違反を新規実装の前例にしない。
- 既存コードの規約違反は、修正を依頼されない限り変更せず、必要に応じて報告する。
- 依頼範囲外の修正・リファクタリングは行わない。

## バリデーション

- Controllerで扱う外部入力の検証にはForm Requestを使用する。
- Form Requestは`app/Http/Requests/`に配置し、後続処理には検証済みの値を使用する。

## ControllerとService

- Controllerは薄く保ち、認可、Serviceの呼び出し、レスポンスの組み立てを中心とする。
- 複雑なビジネスロジックと複数モデルにまたがる業務処理はServiceに集約する。
- Serviceは`app/Services/`に配置する。

## リソース認可

- リソースのアクセス制御はPolicyで実装する。
- Policyの適用には`$this->authorize()`、`Gate::authorize()`、`can`ミドルウェアなど、Laravelの適切な認可方法を使用する。
- ロールによる制限だけでリソース認可を済ませない。
- ネストしたリソースでは、対象リソースの認可に加えて親子関係の確認を必須とする。

## モデルとイベント

- モデルのリレーションは明示的に定義する。
- 重要なドメインイベントはEvent/Listenerパターンで実装する。

## 命名とエラーハンドリング

- 変数名・通常のメソッド名はcamelCaseとする。
- テーブル名・カラム名はsnake_caseとする。
- Controller名は単数形＋Controllerとする。
- Blade画面の入力・業務エラーはリダイレクトで返す。
- 結果は画面に表示されるフラッシュメッセージで通知する。

## テスト

- 新機能には`tests/Feature/`へFeatureテストを追加する。
- テストメソッド名は`test_`プレフィックスを使用する。
- 正常系に加え、入力エラーと認可拒否を確認する。
- ローカルのテストコマンドは`./vendor/bin/sail artisan test`とする。GitHub Actionsではランナー上で`php artisan test`を実行する。
- テスト実行前に、テスト環境の`APP_ENV`、`DB_DATABASE`、実接続先の`SELECT DATABASE()`がすべて`testing`であることを確認する。不一致の場合は停止し、認証情報は出力しない。
- 調査のみ、テスト実行禁止などの依頼条件を守り、未実行の場合はその旨を報告する。

## PR作成前の自己レビュー

- baseブランチとの差分を確認し、正しさ・品質・安全性をレビューする。
- 認可、入力検証、モデルの所属関係、回帰テスト、秘密情報の混入を確認する。
- `git diff --check`を実行し、未検証事項と残存課題をPR本文に明記する。

## AI生成コードの説明責任

- 提出者は、AI生成コードを含む変更内容、設計理由、検証結果、影響範囲を説明できること。
- AIレビューやCI成功だけを根拠に承認しない。

## Review guidelines

- 認可、データ破損、競合、回帰を優先して確認する。
- 指摘には再現条件、影響、ファイル位置を明記し、既存問題と今回の変更による問題を区別する。
- レビューコメントは日本語で記述する。

## Git運用

- コミットメッセージは英語を基本とする。
- 作業ブランチ名は`feature/xxx`、`fix/xxx`、`refactor/xxx`、`docs/xxx`、`chore/xxx`の形式とする。
- `main`などの基本ブランチは作業ブランチの命名規則の対象外とする。
- 規約への適合を目的とした過去コミットの書き換えは行わない。
- Git操作前に対象ブランチとremoteを確認し、コミット前にステージング内容を確認する。
- pushが拒否された場合は停止して報告し、権限や設定を自動変更しない。

## 安全な操作と承認方針

- 現在のCodexのSandbox・Approval設定を無断で緩和しない。
- Docker・Sailの実行にSandbox外の権限が必要な場合は、承認を求める。
- DockerやSailの全コマンドを無条件に許可する設定を追加しない。
- マイグレーションやDB操作の前に、対象環境と接続先DBを確認する。
- `git reset --hard`、`git clean -fd`、強制pushなどの破壊的操作を無断で実行しない。
- Gitコミット・プッシュは、ユーザーから明示的な依頼がある場合のみ実行する。
- 調査のみの依頼では、ファイル変更やテスト実行を行わない。
