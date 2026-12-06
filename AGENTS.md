# 作業方針

- deploy-core は案件の `deploy-core/` に固定する Submodule。公開入口は `bin/dp`、案件設定は案件ルートの `deploy.yaml`。導入・更新と設定項目は [README](README.md) を参照する。
- Deployer の Host、Task、Hook、SSH、rsync を優先して利用する。PHP 8.3 以上を対象に、Deployer と依存関係は `composer.lock` で固定する。
- 設計と運用の文書は `docs/`、実装と実測結果は Recipe、テスト、README または PR に記録する。実案件の秘密情報や内部環境情報を公開リポジトリへ登録しない。変更は Issue と PR で管理する。
- 削除は既定で無効とし、保護データを転送・削除・上書きの対象から外す。
- 検証は `bash tests/docker.sh` 等で隔離した疑似サーバーに対して行う。実機や既存案件への接続・変更は別途承認を得る。中断、部分配置、残留ロックは [README の障害対応](README.md#ログ障害対応制約) を参照する。
