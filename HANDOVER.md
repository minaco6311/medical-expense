# 医療費集計ノート 引き継ぎ書

## 保存地点

家族全員の医療費・交通費を1アカウントで管理し、領収書OCRで入力を補助して、確定申告に使う国税庁の医療費集計フォームを作るアプリです。利用者の判断でローカル版を完成とし、開発を一時終了しました。実装14工程とA01〜A15の記録は [note.md](note.md) にあります。A15の手動確認には残項目があります。

| 項目 | 保存先・状態 |
| --- | --- |
| プロジェクト | `~/Documents/ai-auto/projects/medical-expense/` |
| ブランチ | `main` |
| 最新のアプリコミット | `551d471e0b9df7b79f8bafa4ff435cdf2e0ea81d` |
| 終了文書を含む最新コミット | 保存時点の `main` の先頭。iTermで `git log -1 --oneline` を実行すると確認できる |
| ローカル環境 | `medical-expense-local`。最新のOCR確認UIは未反映（次回 `docker compose up -d --build --wait` で反映） |
| 本番環境 | https://medical.suparutalesson.com（下記「AWS本番環境」） |
| ブラウザ確認 | [医療費集計ノート](http://localhost:18724/) · [ヘルスチェック](http://localhost:18724/up) |

## AWS本番環境（2026-12-06 構築）

| 項目 | 値 |
| --- | --- |
| 本番URL | https://medical.suparutalesson.com |
| リージョン | ap-northeast-1（東京） |
| EC2 | `medical-prod-ec2`（i-03203ef1fff970789）t4g.medium、AL2023 arm64、CPUクレジットstandard、IMDSv2必須（hop limit 2） |
| EBS | gp3 30GB、暗号化あり（DeleteOnTermination） |
| Elastic IP | 52.192.34.96（`medical-prod-eip`） |
| ネットワーク | VPC `medical-prod-vpc` 10.30.0.0/16、サブネット `medical-prod-public-1a`、IGW、SG `medical-prod-sg`（443・80のみ。SSHなし） |
| S3 | `medical-expense-prod-564208780959`。Block Public Access 4項目、SSE-S3（バケットキー）、バージョニングなし、TLS必須・医療用ロールと管理ユーザー以外を拒否するポリシー、未完了アップロードの破棄 |
| IAMロール | `medical-expense-prod-ec2-role`。インラインポリシー `medical-expense-s3-private`（`private/*` のGet・Put・Delete、同じプレフィックスのList）と `AmazonSSMManagedInstanceCore` |
| DNS | Route 53 `suparutalesson.com` に `medical` のAレコード（TTL 300） |
| サーバー上の配置 | `/opt/medical-expense/app`（Git作業ツリーと `.env`、権限600）、`/opt/medical-expense/shared/iryouhi_form_v3.1.xlsx`（読み取り専用、SHA-256照合済み） |
| 定期処理 | systemd `medical-expense-purge.timer`（1時間ごとに削除待ち画像を再試行） |
| 管理 | AWSコンソール → EC2 → `medical-prod-ec2` → 接続 → Session Manager。操作は `sudo -i` の後に `cd /opt/medical-expense/app` |

本番DBは空の状態から開始しました。ローカルの領収書・医療費データは移行していません。`APP_KEY` とDBパスワードはEC2上で乱数生成し、Google OAuthの値は利用者がSession Managerから入力しました。秘密の値はGitやこの文書に書きません。

### 更新のデプロイ

EC2（t4g.medium、CPUクレジットstandard）でイメージをビルドするとCPUクレジットを使い切り、直後のOCRが遅くなります。2026-12-06以降は、Mac（Apple Silicon、arm64）でビルドしたイメージを転送します。

1. Macで `main` にcommitしてGitHubにpushし、本番用イメージをビルドして保存します（ビルド用のダミー値は秘密情報ではありません）。
   ```sh
   cd ~/Documents/ai-auto/projects/medical-expense
   SITE_ADDRESS=build APP_URL=https://build APP_KEY=build DB_PASSWORD=build AWS_BUCKET=build \
     docker compose -f compose.production.yaml build php web
   docker save medical-expense-prod-php medical-expense-prod-web | gzip > /tmp/medical-images.tar.gz
   aws s3 cp /tmp/medical-images.tar.gz s3://medical-expense-prod-564208780959/deploy/ --profile room404-login
   ```
2. EC2ロールに `deploy/*` の読み取りを一時的に付けます（`medical-expense-deploy-read-temporary`）。Session Managerで以下を実行し、終わったら一時ポリシーとS3の `deploy/` を削除します（`deploy/` はライフサイクルで1日後にも消えます）。
   ```sh
   sudo -i
   cd /opt/medical-expense/app
   git pull --ff-only
   aws s3 cp s3://medical-expense-prod-564208780959/deploy/medical-images.tar.gz - | gunzip | docker load
   docker compose -f compose.production.yaml up -d --no-build --wait
   docker compose -f compose.production.yaml exec -T php php artisan migrate --force
   ```

EC2上でビルドする場合は `docker compose -f compose.production.yaml up -d --build --wait` でも反映できます（CPUクレジットが回復するまでOCRが遅くなります）。

起動時に `APP_KEY` の有無、デバッグ無効、合成ログイン無効を確認し、条件を満たさない場合は起動しません。ビューと設定のキャッシュは起動のたびに作り直します。

### 停止・再開

- 停止：AWSコンソール → EC2 → `medical-prod-ec2` → インスタンスの状態 → 停止。MySQL・Storage・証明書はEBSに残ります。
- 再開：同じ画面から開始します。DockerとComposeのコンテナ（`restart: unless-stopped`）が自動で起動し、Elastic IPとDNSはそのままです。1〜2分後に https://medical.suparutalesson.com/up が `{"status":"ok"}` を返すことを確認します。
- 起動直後のCPUクレジットは少ないため、最初のOCRは遅くなることがあります（standardモードでは使っていない間に1時間あたり24クレジット貯まり、最大は576）。

### バックアップと復元

1. アプリの「バックアップと復元」から、利用者ごとの暗号化ZIP（全年度の記録と画像）をダウンロードします。ZIPのパスワードは別の場所で管理します。
2. 別の環境へ復元するには、作成時と同じ `APP_KEY` が必要です。Session Managerで `grep ^APP_KEY= /opt/medical-expense/app/.env` を表示し、パスワード管理ツールに保管します（画面共有・AI・Gitに出さない）。
3. 長期停止の前に、EBSのスナップショットを手動で作成すると、サーバー全体をそのまま戻せます（EC2 → ボリューム → `medical-prod-root` → スナップショットを作成）。
4. 復元は、新しい環境を同じ手順で起動 → 同じ `APP_KEY` を `.env` に設定 → 同じGoogleアカウントでログイン → 「バックアップと復元」からZIPとパスワードを入力、の順に行います。

### 翌年の再利用と固定費の削減

| 方法 | 停止中の固定費（東京、税抜） | 再開の手間 |
| --- | --- | --- |
| A. EC2を停止したまま保持 | EBS 30GB $2.88 + Elastic IP $3.65 ≈ $6.5/月 | 開始するだけ |
| B. 停止＋Elastic IPを解放 | EBS $2.88/月 | 開始後に新しいパブリックIPを付け、Route 53のAレコードを更新 |
| C. スナップショットだけ残してEC2・EBS・EIPを削除 | スナップショットの使用量 × $0.05/GB・月（数GBなら$0.5未満） | スナップショットからAMIを作って起動し、EIPとDNSを設定 |
| D. 暗号化ZIPと `APP_KEY` だけ保管し、全リソースを削除 | S3に保管する場合は約$0.025/GB・月 | GitHubから同じ手順で再構築し、ZIPから復元 |

年に1週間程度の利用なら、C か D が最も安く済みます。削除は利用者の指示があるまで行いません。

### 料金の見込み（2026-12、AWS Pricing APIの公式単価、税抜）

| 項目 | 単価 | 稼働中の月額 | 1週間（168時間）稼働 |
| --- | --- | --- | --- |
| EC2 t4g.medium | $0.0432/時 | $31.54 | $7.26 |
| EBS gp3 30GB | $0.096/GB・月 | $2.88 | $0.66 |
| パブリックIPv4（EIP） | $0.005/時（未使用時も課金） | $3.65 | $0.84 |
| S3 Standard | $0.025/GB・月、PUT $0.0047/1,000件、GET $0.0037/10,000件 | 数セント | 数セント |
| Route 53 | 既存ゾーンにレコードを追加（ゾーン代$0.50は既存） | $0 | $0 |
| 合計 | | 約$38/月 | 約$9 |

インターネットへの転送は月100GBまで無料です。CPUクレジットはstandardモードのため、超過分の課金はありません。日本の消費税が別途かかります。

技術構成はLaravel 13、PHP 8.4、MySQL 8.4、Nginx 1.28、Docker Compose、Blade、Tailwind CSS、Node.js 22、Vite 7です。画像処理にImageMagick、日本語OCRにTesseract 5.3.0、テストにPHPUnit 12とPlaywrightを使用しています。国税庁の参考原本はプロジェクト内の `references/input-01.xlsx` を読み取り専用でマウントします。正式仕様書と原本は `~/Documents/ai-auto/input/` にあります。

## 実装済みの機能とデザイン

- Google OAuthとアカウント単位の所有者分離、家族・医療機関のマスター、名称候補、保管、家族色ラベル。
- 医療費・交通費の登録、編集、削除、検索と絞り込み、控除対象外、補填と配賦、年度の締め、ゴミ箱と復元。
- 撮影・画像取り込み、複数画像の下書き、日本語OCR、確認と修正、拡大、再読取、差替え、画像のみの削除、下書きの一括ゴミ箱移動。
- 年間・月間・家族別・医療機関別の集計とグラフ、Excel出力前チェック、まとめ・明細、出力履歴、AES-256暗号化バックアップと復元。
- ライト表示、日本語のレスポンシブUI、PWA。ホームの撮影・手入力・交通費はスマートフォンでも横一列。Excel出力はナビゲーション、ホーム、集計から開ける。

| 用途 | 色 |
| --- | --- |
| メイン・背景・サブ・濃紺 | `#50759E` · `#F0F4FA` · `#DEE7F3` · `#344C6B` |
| Excel | `#217346` |
| 本人・家族A・家族B・家族C | `#FF72C6` · `#A4F51B` · `#00E5F5` · `#CB9CFF` |
| OCRで確認が必要な項目 | 淡いピンク。結果の「要確認」から入力欄に移動できる |

## OCRの精度とテスト結果

標準モデルの読み取りに、`tessdata_best` の日本語LSTMモデルと英語モデル、高精度モデルを読めるPHP-FPM権限、影や罫線の補正、セルの座標を使った文字列の結合、領域別の再認識を組み合わせました。和暦の日付と支払額の見出しを解析し、氏名は家族の表示名・Excel用名称と照合します。金額の候補が1つなら自動入力し、根拠が弱い候補は確認対象として示します。候補が競合するときは選択が必要です。

| 検証 | 結果 |
| --- | --- |
| 合成領収書24枚の比較 | 医療機関名20→24枚、氏名8→24枚、支払日17→24枚、支払額11→24枚、区分0→24枚が一致。必須4項目がそろった画像は6→24枚。平均0.63→3.97秒。8系統の合成書式を3条件で測定 |
| 実領収書のWebユーザー相当の比較 | 保存済みの1枚をローカルで照合し、標準モデルは2/5項目・6.30秒、高精度モデルは5/5項目・24.63秒。利用者も画面で5項目の抽出を確認。金額は要確認表示あり。実画像全般の正解率は未測定 |
| PHPUnit | 最新のアプリで488件・4,727アサーション成功 |
| Playwright | 1440px・375pxで最新のOCR確認UIと自動入力が成功。別の新規隔離環境で医療費の操作、実OCR、集計、Excel、バックアップと復元の既存シナリオが成功。過去に320〜1440pxの6幅とPWAを確認 |
| MySQL・Excel | 実MySQLで並行配賦が成功。Excel原本のSHA-256とシート、書式、数式、入力規則などの保持を照合。995行上限とLibreOfficeでの再計算を確認 |

2026年の確認用合成データは家族4人、医療機関6件、確定済み医療費10件です。支払総額と差引対象医療費は各23,000円、補填は0円です。まとめ・明細とも10行で、別の合成データでは同一の家族と医療機関の3件がまとめ1行・明細3行になりました。利用者はChromeから実際にExcelをダウンロードし、家族名・医療機関名・金額・合計を確認済みです。

## ローカル起動・停止・次回再開

1. iTermで対象プロジェクトに移動し、Gitの保存地点と実行中のComposeを確認する。

   ```sh
   cd ~/Documents/ai-auto/projects/medical-expense
   git status --short --branch
   git log -1 --oneline
   docker compose ps
   ```

2. 停止中の既存構成をそのまま使う場合は `docker compose start`。次回、最新コミットを反映するときは既存の `.env` を保持して以下を実行する。合成ログインを使う場合は `.env` の `MEDICAL_DEMO_AUTH=true` を確認する。初回セットアップやマイグレーションは [README.md](README.md) を参照。

   ```sh
   docker compose up -d --build --wait
   docker compose exec -T php php artisan view:clear
   ```

3. Chromeで [ローカルURL](http://localhost:18724/) を開く。領収書の下書きで支払額の自動入力と淡いピンクの欄を確認する。既に候補が保存されていれば開き直すだけで確認できる。写真から再認識するときは「読み取り直し」を使う。
4. 開発を再開するときはこの文書と [note.md](note.md) の末尾をCodexで参照する。テストの書き込みは合成データだけの別Composeに限定し、実行手順は [README.md](README.md) に従う。

作業を終えるときはCodexの処理とコミットが終わったことを確認してセッションを閉じる。ブラウザを閉じてもDocker Desktopが稼働中ならアプリは使える。後日アプリを一時停止する場合は、対象プロジェクトで `docker compose stop` を実行する。MySQLと非公開Storageのボリュームは保持される。`docker compose down -v` や `migrate:fresh` は利用用環境で実行しない。

## 未確認事項と本番移行の残作業

- **Googleログイン**。アプリ実装、OAuthのHTTPモック、許可リスト、所有者分離は確認済み。終了時のローカルComposeは合成ログインが有効で、Google OAuthの必須設定が揃っていない。利用者がGoogle CloudでOAuthクライアントを設定し、iTermから既存の `.env` に設定を入れ、Chromeで実ログインを確認する。稼働先ごとに正確なリダイレクトURIを登録する。
- **実スマートフォン**。端末が信頼するHTTPSで接続し、カメラから直接取り込む。ピント・傾き・影の異なる領収書で候補の精度と処理時間を確認し、ホーム画面への追加とPWA起動を試す。ブラウザの画面幅を変えたテストは実機撮影とは条件が異なる。
- **電子申告**。対象年度の原本を確認し、確定申告書等作成コーナーで実際の読み込みを確認する。
- **AWS本番**。2026-12-06に構築し、本番での検証結果は [note.md](note.md) の同日の記録にあります。予算アラート（現在の月額$35）の見直しは別途提案します。memoアプリのEC2（`memo-prod-public-ec2`）は停止済みで、関連リソースの削除は別途指示を受けてから行います。

## 個人情報と秘密情報

- 実際の領収書、OCR原文、氏名・患者番号、認証情報はAIプロンプト、ログ、Git、共有資料、外部OCRに含めない。画像は所有者確認付きの非公開Storageで扱い、原本Excelは読み取り専用にする。検証には原則として合成データを使う。
- `.env`、Google OAuthシークレット、本番の秘密情報、暗号化ZIP、アプリの `APP_KEY` は安全な保管先で管理する。復元に必要な `APP_KEY`、ZIPのパスワード、ZIP本体は別の場所に保管する。秘密の設定値は引き継ぎ文書に記載しない。
