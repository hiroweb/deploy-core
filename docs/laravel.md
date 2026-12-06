# Laravel の導入・運用手順

[Laravel 設定例](../examples/deploy.laravel.yaml) は `src/` にアプリがある案件向けです。[導入・更新手順](../README.md) に従って `deploy-core/` を Submodule として固定し、案件ルートに `deploy.yaml` を置きます。

## ビルドと配置範囲

| 対象 | 扱い |
| --- | --- |
| `artisan`、Composer ファイル、アプリコード、公開ファイル | `src/` から専用アプリルートへ配置。Web サーバーは `public/` のみ公開 |
| `vendor/` | 固定コミットの `composer.lock` で隔離領域に本番用依存と autoload を生成し、コードと同じ実行で配置 |
| `public/build/` | 固定コミットの `package-lock.json` で `npm ci` を実行し、Vite の成果物と manifest を配置 |
| `data/`、`.env*`、`storage/`、`public/storage`、`bootstrap/cache/`、SQLite、`public/.well-known/` | rsync の配置・削除対象から外して稼働側で管理。実際の永続データやマウントが他にあれば `protect_paths` に追加 |
| `public/hot` | rsync の対象外。既存ファイルがあれば運用側で処理し、開発サーバーを参照していないことを確認 |
| MySQL、マイグレーション、seed、ユーザー、APP_KEY | 別運用。通常の dry-run / apply はこれらを変更しない |

サンプルの `data_scope: root` は、専用ルート直下の `data/` を保護しながら、`app/` や `vendor/` 内のライブラリデータを配置します。既存の basename 保護と明示した `protect_paths` は優先されます。たとえば依存パッケージに含まれる `.env` も除外されます。

削除はサンプルが明示的に指定する `vendor/` と `public/build/` のみに適用します。廃止パッケージや古いハッシュ付きアセットも確認画面に削除予定として表示します。他のパスで Git から削除したファイルはサーバーに残るため、別途確認します。

実行側には対象と互換の PHP CLI、Composer 2、案件指定の Node/npm が必要です。対象案件の lockfile と実行環境に合わせてバージョンを選択します。`composer check-platform-reqs --no-dev` で実行側を、配置先の PHP CLI と Web サーバー側でも対応する要件を確認します。PHP バージョン、アプリの DB ドライバー（例：`pdo_mysql`）、`gd` を照合してください。

## サーバーの事前確認

実機の権限確認が済むまで apply は保留してください。非 root 接続を推奨します。サーバーがすでに許可している root 接続を利用する場合、転送ファイル、履歴、キャッシュが root 所有になることがあります。Apache や PHP の実行ユーザーに必要なアクセス権限と、接続ユーザーを変更する場合の履歴の読み取り・追記権限を確認してください。

1. 利用する SSH ユーザーとホスト鍵を確認します。SSH で `id`、`command -v bash rsync tar sha256sum stat realpath find findmnt php`、対象の `realpath -e`、`findmnt --target`、`namei -l`、必要なら `getfacl` を確認します。管理領域で読み取り・探索・書き込みが可能で、新規配置ファイルも Apache が読めるようにグループ・umask・既定 ACL を確認します。配置後コマンドを実行するユーザーに必要な `bootstrap/cache/` と `storage/framework/views/` の権限も確認します。
2. 管理者が `apachectl -t`、`apachectl -S`、`apachectl -M` と PHP の実行方式・拡張を確認します。`php -v`、`php --ini`、`php -m` は CLI の確認です。mod_php または FPM の設定、`public/` の DocumentRoot、OPcache の再検証、アップロード用拡張も照合します。
3. `public/storage` のリンク先、ランタイムディレクトリ、ACME、マウント、永続データの実際の場所を確認します。とくに従来保護されていたネストした業務用 `data/` は、コードやパッケージの同名ディレクトリと区別して `protect_paths` に列挙します。初回配置前に、アプリルート、runtime ディレクトリ、`.env`、DB を別途用意します。
4. 既存スクリプトと `dp` は排他を共有しません。切替中は既存スクリプトを止め、前回の成功 SHA、アプリと依存・アセット、必要な DB のバックアップを確保します。

## 案件への組み込み

サンプルの `production.root` を `/var/www/html/example-laravel` にし、`ssh.host` と `ssh.user` を利用する接続先の設定に置き換えます。`post_deploy` は SSH 接続ユーザーとして開始します。root 接続で Artisan を別の既存ユーザーとして実行する場合は、案件の `post_deploy` に `runuser -u www-data -- php artisan package:discover --ansi` のように指定できます。承認後、GitHub の main から取得できる40桁の SHA を指定します。

```bash
dp production dry-run --commit="$sha"
dp production apply --commit="$sha"
dp history production
```

- dry-run は Composer と Vite を隔離領域で実行し、転送・削除予定とローカル検査結果を表示します。apply は同じ SHA から再度ビルドするので、提示された差分を確認して `deploy production SHA` を入力します。
- 直接配置中は旧コードと新しい依存が一時的に混在し得ます。メンテナンス時間を確保してアプリへのリクエストを停止し、必要に応じて該当アプリのワーカーを停止します。初回は検証が終わってから HTTP を公開します。
- 転送の再照合後に `post_deploy` が設定・ルート・イベント・ビューのキャッシュをクリアし、`package:discover` を実行します。既存の PHP やプロセス管理に応じた追加作業はレビューしてから設定します。apply の成功後、HTTPS の `/up`、`/login`、静的アセット、既存アカウントでのログインと主要画面、ログアウト、同居サイトの疎通を確認します。

## 復旧

転送・再照合・配置後処理に失敗した場合は、メンテナンスを維持し、履歴の `partial-or-unknown` と実行ログを確認します。同じ SHA の再適用で復旧できるか、前回の成功 SHA に戻す必要があるかを判断します。

```bash
dp rollback production --commit="$previous_sha" --restore-delete
```

rollback は以前の成功履歴と同じ設定・成果物を照合し、対象 SHA の完全な依存ツリーとビルド出力を再生成します。`--restore-delete` は生成ディレクトリ内の削除を有効にし、確認フレーズを要求します。対象 SHA と異なるパッケージやアセットを削除し、同じ配置後処理を実行します。生成ディレクトリ以外の残留ファイルも元通りにするには、バックアップと照合して別作業で復元します。DB 復元はコードとは別に判断し、スキーマ互換性やバックアップ後のユーザーデータへの影響を確認します。

実機の所有者・権限、PHP/Web サーバー構成、配置差分、HTTP・ログインは案件ごとに検証してください。
