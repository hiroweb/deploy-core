# deploy-core

Deployer 8.0.5、Git、SSH、rsync を使う直接配置用 Recipe です。案件ごとに `deploy-core/` の Git Submodule と `deploy.yaml` を持ち、共通 CLI `dp` から実行します。WordPressのテーマ・プラグイン、静的サイト、Laravelアプリケーションなどを管理できます。

## 案件への導入と更新

実行側は Linux または WSL を想定しています。Bash、Git、OpenSSH、rsync、PHP 8.3 以上（curl 拡張を含む）、Composer、GNU tar/coreutils、util-linux の `flock` が必要です。案件のビルドや検査に応じて Node/npm、Docker などを用意します。サーバー側の SSH 接続ユーザーには rsync、Bash、GNU tar/coreutils/findutils、`findmnt` と、事前に作成した配置先への権限が必要です。

以下は新規案件での例です。既存のクローンでは Submodule の初期化から始めます。

```bash
git submodule add https://github.com/hiroweb/deploy-core.git deploy-core
git -C deploy-core checkout --detach <レビュー済みの固定SHA>
cp deploy-core/examples/deploy.yaml deploy.yaml
# SSH接続先、環境、配置範囲を案件に合わせて編集する
git add .gitmodules deploy-core deploy.yaml
git commit -m 'Pin deploy-core'
git submodule update --init -- deploy-core
composer install --working-dir=deploy-core
./deploy-core/bin/dp --version
```

更新時は `git -C deploy-core fetch origin` の後、対象 SHA を checkout して gitlink をコミットし、固定版で Composer install を再実行します。固定版を戻すには更新コミットを revert し、`git submodule update --init -- deploy-core` と Composer install を実行します。各案件の HEAD の gitlink がバージョンを決めます。

PATH へ入れる場合は、まず `command -v dp` で既存コマンドがないことを確認します。任意のディレクトリで使う入口はコピーし、案件に固定された実装はその場で読み込みます。

```bash
mkdir -p "$HOME/.local/bin"
if ! command -v dp >/dev/null && [[ ! -e "$HOME/.local/bin/dp" && ! -L "$HOME/.local/bin/dp" ]]; then
    install -m 755 deploy-core/bin/dp "$HOME/.local/bin/dp"
fi
export PATH="$HOME/.local/bin:$PATH"
```

PATH を永続化する場合は利用中のシェルの起動設定に追加します。ディスパッチャーを更新する場合は自分が配置したコピーを確認してから置き換えます。削除は自分で配置した `$HOME/.local/bin/dp` を対象にします。フルパスの `/path/to/project/deploy-core/bin/dp` でも案件を選べます。Gitルートに固定版がない、未初期化、HEADとgitlinkが不一致、追跡ファイルに変更がある、依存関係が未導入または lockfile と異なる場合や、設定が欠けている場合はエラーになります。

## 操作

```bash
dp --help
dp --version
dp staging dry-run
dp staging apply --branch=feature/issue-123
dp qa apply --commit=<完全SHA>
dp production dry-run
dp production apply
dp history production
dp rollback production --commit=<完全SHA> --restore-delete
```

`dry-run` は転送と同じフィルターで rsync の実差分を出し、検査を実行します。Deployer の `--plan` はタスク実行順を表示します。`apply` は取得、ビルド、差分表示、検査、環境別の確認、転送、再照合を一度の実行で行います。承認後は確定済み SHA と成果物を再利用します。確認 `yes` では `y` または `yes`（大文字小文字を区別しない）、`phrase` では `deploy ENV SHA` または `rollback ENV SHA` を空白も含めて完全一致で入力します。

`rollback` は現在も許可された origin ブランチから到達できる SHA のうち、同じ設定・成果物で成功したものをビルドし直します。いずれかのマッピングで削除が有効なら、`--restore-delete` と完全一致確認が必須です。削除しないマッピングがあれば履歴は `rollback-overlay` となり、その範囲に残った追加ファイルは保持されます。

## deploy.yaml

[設定サンプル](examples/deploy.yaml)をコピーして使います。設定ファイルは実行した案件の作業ツリーから読み込みます。配置するファイルは origin の確定コミットに由来します。信頼できる設定と、ローカルで実行してよいコミットを選んでください。これは意図的に配置対象の Git ref と運用設定を分ける設計です。未コミットの deploy.yaml の変更も有効になるため、共有・本番運用ではレビュー済みの設定をコミットし、実行前に `git diff HEAD -- deploy.yaml` と `git status --short -- deploy.yaml` を確認してください。ブランチ切替や rollback で設定が自動的に過去版に戻るわけではありません。

| 設定 | 内容 |
| --- | --- |
| `mappings` | 名前ごとの `source`（案件相対ディレクトリ）、`destination`（`{{root}}`、`{{root}}/...` または対応する絶対パス）、任意の `include` / `exclude` / `enabled` / `delete` / `delete_paths`。ルート自身への配置には `include` が必須で、削除を有効にする場合は `delete_paths` も必須です。 |
| `environments.<名前>.root` | サーバー上の専用ディレクトリ。同一環境の重複・親子パスを拒否するため、ルートに配置する場合は有効なマッピングは1つです。同一 SSH ホスト名の環境ルートも分離します。環境名には英数字、ハイフン、アンダースコアを使用でき、history と rollback は操作名として予約されます。 |
| `environments.<名前>.ssh` | 必須の `host` と任意の `user`、`port`、`config_file`、`identity_file`、`known_hosts`。OpenSSH の Host alias を利用できます。ファイル指定は空白を含まない絶対パスです。鍵は Git の外に保管し、事前登録済みのホスト鍵を使います。 |
| `environments.<名前>.branch` / `allow_branch` / `allow_commit` / `commit_scope` | 既定は `main`、追加指定不可、`branch`。コミットは40桁の完全SHAで、`branch` では既定ブランチ、`all` では取得した origin の全ブランチのどれかから到達可能である必要があります。 |
| `environments.<名前>.confirmation` / `rollback` / `delete` | 確認は `none`（既定）、`yes`、`phrase`。rollback と削除は既定無効です。削除には環境と個別マッピングの両方で `delete: true` が必要です。 |
| `environments.<名前>.mappings` | 共通マッピングを名前単位で項目上書きします。`enabled: false` で除外します。include/exclude は配列全体を置換します。 |
| `mappings.<名前>.delete_paths` | 削除を許可する転送先相対ディレクトリのリスト（ワイルドカードなし）。各パスの `パス/**` を `include` に列挙し、対応する転送元ディレクトリを用意します。環境とマッピングの両方で `delete: true` の場合に効きます。除外・保護ルールは優先されます。 |
| `submodules` | 必要なトップレベルの gitlink パスの一覧（既定は空）。列挙した Submodule とその入れ子を記録された SHA で取得します。環境で上書きできます。Git の認証とプロトコル設定を使用します。 |
| `build` / `check` | 隔離領域を作業ディレクトリとする任意のシェルコマンド。ビルド後、差分を出してから検査します。環境で上書きし、`null` で無効化できます。 |
| `post_deploy` | 転送と最初の再照合後に配置ルートで実行する任意の SSH コマンド。apply と rollback で実行し、dry-run では実行しません。環境で上書きでき、`null` で無効にできます。コマンドの失敗や実行後の差分があれば配置は失敗として記録されます。 |
| `php_lint` | `local`、Docker イメージ名、または `null`（既定）。rsync が送信予定の変更 PHP ファイルを検査します。Docker はネットワークなし・読み取り専用で実行します。 |
| `protect` | 既定保護に足す、すべての階層に適用する basename パターン（`*` と `?` 可）。 |
| `protect_paths` | 環境の `root` 相対で保護するファイルまたはディレクトリ。正確なパスの一覧を指定し、先頭・末尾のスラッシュ、`.` / `..`、ワイルドカードは使えません。ディレクトリの配下も保護し、その内側へのマッピングを拒否します。 |
| `data_scope` | `basename`（既定）は全階層の `data` を保護します。`root` はこの既定ルールだけを環境ルート直下の `data` に限定します。既存のネストした業務データは、切替前に `protect_paths` へ列挙してください。`protect: [data]` があれば引き続き全階層で保護されます。 |

SSH 接続ユーザーは案件側で選択します。権限を必要最小限に絞れる非 root ユーザーを推奨します。サーバーがすでに許可している root 接続も利用でき、リモートの実効 UID が `0` の場合は CLI に警告を表示します。転送や `post_deploy` は SSH 接続ユーザーの権限で動き、新規ファイルや配置後に生成したキャッシュは root 所有になり得ます。`.direct-history` は新規作成時に `umask 077` が適用されるため、接続ユーザーを切り替える前に配置先の更新権限と履歴の読み取り・追記権限を確認してください。サーバーの SSH 設定やアカウントの管理は案件側で行います。

include/exclude はマッピングのルート相対で、`*` と `?` は同一階層、`**/` はゼロ階層以上に一致します。allowlist は通過用ディレクトリを保持します。除外を優先します。既定で保護される名前は `uploads`、`data`、`nfs`、`.git*`、`.env*`、`deploy-core`、`deploy.yaml`、`node_modules`、`wp-config.php`、`*.sql`、`*.sql.gz`、`*.pem`、`*.key`、`authorized_keys`、`.ssh`、Recipe の履歴とロックです。業務データ、DB ダンプ、認証情報、NFS の実際の保管先は配置範囲から外すか追加保護で明示します。名前・パスによる保護は加算され、include や削除許可より優先されます。転送・削除・成果物の指紋・サーバーのスナップショットと再照合に適用されます。管理範囲の symlink、特殊ファイル、サーバー側 hardlink、保護されていないマウントと NFS 上の転送先を拒否します。

WordPress の独自テーマや子テーマのビルドは、ロックファイルをコミットした上で、たとえば `THEME_SLUG=child-theme npm ci && THEME_SLUG=child-theme npm run build && test -f wp-content/themes/child-theme/dist/manifest.json` を指定します。Node/npm と Vite のバージョンは案件側で固定します。既製テーマを使う場合はビルドを省略し、管理する `mu-plugins` などだけをマッピングします。削除ありのマッピングは専用の個別フォルダーに限り、親テーマや共有ディレクトリは範囲から外します。

Laravel は [設定サンプル](examples/deploy.laravel.yaml) を使い、`src/` の `artisan`、固定 Composer ロックから生成した `vendor/`、Vite の成果物をアプリルートへ配置します。削除を許可するのは生成ディレクトリだけです。ルート配置でワイルドカードを含まない通常の `exclude` もサーバー側のスナップショットから除外されます。業務データや実行時ディレクトリの保護には `protect_paths` を使います。[Laravel の導入と運用手順](docs/laravel.md)

## ログ、障害対応、制約

- CLI は `${XDG_STATE_HOME:-$HOME/.local/state}/deploy-core/` 配下に実行ごとの端末ログを残し、Deployer の終了コードを返します。ログの場所は起動時に表示します。origin の URL やビルド・検査コマンドには秘密値を直接記述せず、認証ヘルパーや案件の資格情報管理を利用します。
- `dp history ENV` はリモートルートの `.direct-history` を読み取ります。各行は UTC 時刻、状態、SHA、設定と成果物のハッシュです。転送と再照合、設定済みの `post_deploy` と実行後の再照合が済んだ時点で `success` を記録します。`started` だけの試行や `partial-or-unknown` は中断または部分配置の可能性があります。過去の成功行は現在の配置状態を保証しません。
- ローカルの案件単位 flock と、同じサーバールートの `.direct-lock` が協調する実行を排他します。残留ロックは実行が終わっていることと履歴・差分を確認してから、対象ロックディレクトリを手動で解除します。SSH alias が異なると接続先の別名は設定時に判定できないため、別環境のルートが重ならないように運用します。
- rsync は内容の checksum を突き合わせます。mtime、所有者、権限の完全同期は行いません。新規ファイルの権限はコピー元の権限とサーバー側の umask・ACL 等に依存します。稼働に必要な実行権限は事前に確認してください。
- 複数パスの直接配置は非原子的です。通信断、強制終了、最終チェック後の外部書き込みには、履歴と再度の dry-run で状況を確認します。自動復元、HTTP 検査、業務データのバックアップ／復元は別運用です。
- Git や Submodule の取得失敗は origin URL、到達可能なブランチ、認証と gitlink を確認します。SSH 失敗は Host alias、ホスト鍵、鍵へのアクセス、配置先の実体と権限を確認します。アーティファクトが一致しない rollback は、元の設定と再現できるビルド環境を確認します。

## 実サーバー導入前の確認

共用サーバーへの導入は案件ごとに別途承認を得て、利用予定の SSH アカウントで次を読み取り専用で確認します。

```bash
ssh YOUR_SSH_ALIAS 'id; for c in bash rsync findmnt realpath tar find stat sha256sum mkdir rmdir; do command -v "$c" || exit 1; done; rsync --version; tar --version; findmnt --version'
```

対象の実パス、権限、ファイルシステム、保護対象、GNU コマンドの必要なオプション、SSH ホスト鍵、隔離作業領域のビルド環境を照合します。利用できないコマンドがある場合は互換性を別途検討し、既存の検証を無効化して回避しないでください。XREA 等での利用可否はまだ確認していません。まず専用の検証先で dry-run と apply を確認し、HTTP 動作は別途検証します。

## 隔離検証

```bash
bash tests/docker.sh
```

GitHub Actions は同じコマンドに加え、別ジョブでホスト側 CLI と実 Docker PHP イメージを使う構文検査を実行します。使い捨て SSH サーバーはループバックのみにポートを公開し、正常 PHP の検査と不正 PHP の配置阻止、検査前後のリモート不変性を確認します。テストごとに一時鍵と隔離ネットワークを使用し、ホストに SSH ポートを公開しません。従来の PoC、標準リリース方式の比較、案件 Submodule と CLI 経由のテスト、Laravel の Composer/Vite ビルドと HTTP 応答を検証します。国内共用サーバー固有の SSH・マウント・ACL と実稼働サイトは別途検証します。

## ライセンス

[MIT License](LICENSE)
