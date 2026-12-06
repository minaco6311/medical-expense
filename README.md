# 医療費集計ノート（医療費控除用）

家族の医療費を暦年ごとに管理し、確定申告の準備に使うアプリです。ローカルのDockerとAWS（EC2・S3）で動きます。領収書を撮影・取り込み、日本語OCRで入力を補助します。医療費・交通費と補填を集計し、国税庁の医療費集計フォームに出力できます。

## ローカル版の完成と再開

利用者の確認を受け、ローカル版として開発を一時終了しました。検証済みのアプリは `551d471` に保存しています。利用用Dockerは起動中の構成で維持しており、OCR候補の自動入力と淡いピンクの確認表示を反映する手順は引き継ぎ書にあります。Google実認証、実スマートフォン、申告サイトでの読込、本番環境の確認も引き継ぎ書に記載しています。[引き継ぎ書](HANDOVER.md)

## ローカル起動

Docker DesktopとDocker Composeを使用します。プロジェクトのディレクトリで、初回のみ `cp .env.example .env` を実行します。国税庁の参考原本 Ver.3.1 は `references/input-01.xlsx` に置きます。保管場所が違う場合は `.env` の `TAX_TEMPLATE_HOST` で指定できます。

```sh
docker compose up -d --build --wait
docker compose exec -T php php artisan migrate --force
```

Chromeで [医療費集計ノート](http://localhost:18724) を開きます。ポートを変える場合は `MEDICAL_PORT`、`APP_URL`、`GOOGLE_REDIRECT_URI` を合わせて変更してください。

認証操作を合成データで確認する場合は、`.env` で `MEDICAL_DEMO_AUTH=true` を設定し、`docker compose up -d --wait` でPHPコンテナに反映します。合成データの投入は `docker compose exec -T php php artisan db:seed` で行います。

停止は `docker compose stop` です。MySQLと非公開Storageには専用の永続ボリュームを使います。

## 領収書画像

医療費の詳細から、JPEG・PNG・WebPを添付または差し替えできます。初期上限は1枚10 MiB・4,000万画素です。iPhoneのHEIC/HEIFは、写真を書き出すときにJPEGまたはPNGへ変換してください。

アップロード時に向きを補正し、位置情報などのメタデータを除去します。詳細画面の「原寸で開く」で判読用の画像を開けます。画像の削除処理が一時的に失敗したときは、iTermで `docker compose exec -T php php artisan receipts:purge-pending` を実行すると再試行できます。

スマートフォンからアクセスする場合は、Mac上のHTTPSリバースプロキシからComposeのループバックポートに転送し、端末が信頼する証明書を使います。プロキシは正しい `Host` を転送し、外部から届いた転送ヘッダーを除去してからHTTPSの転送ヘッダーを設定します。`.env` の `TRUSTED_PROXIES` にはアプリから見えるプロキシの接続元IPのみを指定し、`APP_URL` と `GOOGLE_REDIRECT_URI` をHTTPSのURLに変更して `SESSION_SECURE_COOKIE=true` を指定します。デスクトップのChromeでは `localhost` でもPWAを確認できます。[PWAの安全な接続条件](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Guides/Making_PWAs_installable)

### 撮影・日本語OCR

「領収書の取り込み」で背面カメラまたは写真ライブラリを選びます。一度に取り込める枚数の初期値は10枚で、画像ごとに下書きを作成します。専用Docker内のTesseractが医療機関、氏名、支払日、支払額、医療費区分の候補を抽出します。氏名は家族の表示名・Excel用名称と照合します。

「領収書の取り込み」の「背面カメラを起動」を押すと、ページ内で背面カメラが起動します（初回はカメラの許可を求められます）。撮影後に「撮り直す」か「この写真を使う」を選び、続けて撮影することもできます。カメラは閉じたときや画面を離れたときに停止します。カメラを使えない場合は「端末のカメラアプリで撮影」か写真ライブラリから選べます。

「内容を確認する」で抽出件数と要確認の項目を確認します。プレビューを開くと画像を拡大できます。家族を選び、日付・金額・区分を修正できます。支払額の候補が1つなら自動で入力されます。通貨表記から推定した額や未入力の項目は淡いピンクで表示し、「要確認」から対応する入力欄に移れます。支払額の候補が複数ある場合は、画像の領収額を確認して候補ボタンを押します。

医療機関・薬局は、登録済みなら一覧から自動で選ばれます。未登録の名前を読み取った場合は「一覧にない場合：医療機関・薬局の名前を入力」に名前が入り、「新規登録」の表示が出ます。名前を確認・修正して「確認して確定」を押すと、医療機関の登録と医療費の保存を同時に行います。読み取れなかった場合も同じ欄に手入力できます。同じ名前（空白・全角半角・法人格の違いを含む）の登録があればそれを使い、重複登録はしません。保存に失敗した場合は医療機関も登録されません。「読み取り直し」は保存済みの画像で再実行し、「画像の差し替え」は写真を撮り直したときに使います。次回に回すときは「下書きとして保存」、画像と照合できたら確認欄をチェックして「確認して確定」を押します。

取り込み後の確認画面と医療費の詳細にある「画像を削除」から、領収書の画像だけを削除できます。削除前に確認欄にチェックします。医療費の下書きや確定済みの記録、読み取り済みの候補は残ります。入力中の内容がある場合は、先に下書きとして保存してください。

OCRはグレースケール画像と影・罫線を補正した画像を比較します。登録済みの医療機関名・家族名が本文にあれば優先して候補にします。画像全体のほか、候補が欠ける場合は一部を切り出して再認識します。領収書の画像と文字認識はローカルのDockerで処理し、外部OCR APIは使用しません。

### ホーム画面への追加

対応ブラウザのインストールメニューや共有メニューから「ホーム画面に追加」を選びます。接続が切れた場合は案内を表示し、医療費の閲覧・入力は接続の復旧後に再開できます。

ブラウザとホーム画面から起動した場合は、OSの配色設定にかかわらずライト表示です。スマートフォンでは上部にナビゲーションがあり、ホームの「領収書撮影」「手入力」「交通費」が横一列に並びます。「領収書撮影」から保存済みの画像も選べます。

## 画面のボタン

操作の重要度でボタンの見た目を分けています。確定・登録・保存は濃紺、追加はスモーキーブルーに＋、編集・下書き保存・キャンセルは枠線、戻るは枠線に←、ゴミ箱へ移す・削除は赤です。Excel出力はグリーンです。スマートフォンでは主なボタンを横幅いっぱいに表示し、タップ領域は44×44px以上です。

## Excel出力

ナビゲーションの「Excel出力」、ホームの「確定申告の準備」、集計画面の上下にある「Excelに出力する」から開けます。ホームと集計からは選択中の年を引き継ぎます。申告用のExcelには対象年の確定済みで控除対象の記録全体が入り、集計画面で設定した絞り込みはその画面に適用します。

対象年と出力方式を選びます。「まとめ」は家族と支払先の組み合わせごと、「明細」は対象となる確定済みの記録ごとに行を作ります。出力行数、対象医療費、補填額、差引額と警告を読み、確認欄にチェックしてダウンロードします。年度や方式を選び直した場合は、更新された内容を再度確認してください。新しい出力履歴は表の先頭に表示されます。

名称が長い場合は家族・医療機関の「Excel用名称」を設定できます。明細が995行を超える場合はまとめ方式を選べます。未配賦の補填がある場合は給付の画面で配賦を見直してください。

原本Ver.3.1を読み取り専用で使い、入力済みのファイルを別名でダウンロードします。申告時は利用する年度のフォームと確定申告書等作成コーナーでの読み込みをChromeで確認してください。

## 暗号化バックアップと復元

「バックアップと復元」で12文字以上のパスワードを設定すると、全年度の医療費・画像・内訳・履歴をAES-256暗号化ZIPでダウンロードできます。ZIPは機密データとして扱い、パスワードは別の場所で管理してください。

Chromeで作成時と同じアカウントにログインし、ZIPとパスワードを入力します。追加・一致・競合の件数を確認してから、パスワードを再入力して復元します。完全に一致する項目はスキップし、競合があれば確認画面で知らせます。アップロード上限は256 MiBです。

別の環境へ復元する場合は、作成時と同じ `APP_KEY` が必要です。作成時の構成で `.env` に指定していた場合はその鍵を、Dockerが自動生成した場合は専用のStorageボリューム内の `/app/storage/local-app-key` を、ZIPやパスワードとは別に安全に保管してください。鍵はiTermで管理し、画面共有、AI、Git、ログへの出力を避けてください。

## Google認証

利用者がGoogle Cloudでウェブアプリ用OAuthクライアントを作り、承認済みリダイレクトURIに `http://localhost:18724/auth/google/callback` を登録します。このプロジェクトのローカルの `.env` に以下を設定して `docker compose up -d --wait` で反映します。

| 設定 | 値 |
| --- | --- |
| `GOOGLE_CLIENT_ID` | 作成したウェブアプリ用クライアントID |
| `GOOGLE_CLIENT_SECRET` | 対応するクライアントシークレット |
| `GOOGLE_REDIRECT_URI` | Google側で登録したURIと同じ値 |
| `GOOGLE_ALLOWED_EMAILS` | 利用を許可するメールアドレスのカンマ区切り |
| `MEDICAL_DEMO_AUTH` | `false` |

同意画面をテストモードにしている場合は、利用するGoogleアカウントをGoogle側のテストユーザーにも追加します。Googleログインの疎通はChromeで確認します。メール検証と許可リストの自動テストにはモックを使用します。[Googleのウェブアプリ用OAuth設定](https://developers.google.com/identity/protocols/oauth2/web-server)

## 保存先の切替（local / S3）

領収書画像とバックアップの一時ファイルは、Laravel Storage の非公開ディスク `private` を通して保存します。保存先は `.env` の `FILESYSTEM_DISK` だけで切り替えます。

| 環境 | 設定 | 保存先・表示 |
| --- | --- | --- |
| 手元 | `FILESYSTEM_DISK=local` | Dockerの非公開Storageボリューム。画像はLaravelがストリームで返す |
| 本番 | `FILESYSTEM_DISK=s3`、`AWS_BUCKET`、`AWS_DEFAULT_REGION` | 非公開S3バケットの `private/` 以下。SSE-S3で暗号化。画像はログインと所有者確認の後に `Storage::temporaryUrl()`（既定60秒）で表示 |

本番のS3へはEC2のIAMロールで接続します。`.env` に `AWS_ACCESS_KEY_ID` と `AWS_SECRET_ACCESS_KEY` は書きません。画像の差し替えでは新しい画像を保存してから記録を更新し、古い画像を削除します。画像のみの削除と完全削除ではS3からも削除し、ゴミ箱（論理削除）の間は復元できるよう画像を残します。削除に一時失敗した画像は1時間ごとのタイマーで再試行します。

## AWS本番環境

本番URLは https://medical.suparutalesson.com です。構成と運用の手順は [HANDOVER.md](HANDOVER.md) にあります。

| 項目 | 内容 |
| --- | --- |
| 実行基盤 | EC2 t4g.medium（arm64、Amazon Linux 2023、CPUクレジットstandard）、暗号化gp3 30GB、Elastic IP、専用VPCのパブリックサブネット |
| アプリ | `compose.production.yaml` のDocker Compose。Laravel・PHP-FPM・Nginx・MySQL 8.4・Caddy |
| HTTPS | Caddy と Let's Encrypt。HTTPはHTTPSへリダイレクトする |
| 画像 | 非公開S3バケット。Block Public Access、SSE-S3、TLS以外と医療用ロール・管理ユーザー以外を拒否するバケットポリシー |
| 権限 | EC2専用IAMロール。S3は `private/*` の取得・保存・削除と同じプレフィックスの一覧だけ。管理はSSM Session Manager（SSHポートは開けない） |
| 認証 | Googleログインのみ。許可リストのアカウントだけ利用でき、合成ログインは本番で無効 |

本番の `.env` の項目は [.env.production.example](.env.production.example)、IAMとバケットのポリシーは `deploy/aws/` にあります。秘密の値はEC2上の `.env`（権限600）にだけ置きます。

## 開発とテスト

Laravel 13、PHP 8.4、MySQL 8.4、Nginx 1.28、Node.js 22、Vite 7、Blade、Tailwind CSS、PHPUnit 12、PlaywrightをDocker Composeで実行します。OCRはImageMagickとTesseractの日本語・英語モデルを使います。

PHPUnitはメモリ上のSQLiteで動きます。実MySQLの同時更新とPlaywrightは、合成データだけを扱う別のComposeプロジェクトで実行できます。以下はiTermで実行します。

```sh
MEDICAL_PORT=18725 APP_URL=http://localhost:18725 MEDICAL_DEMO_AUTH=true \
  docker compose --env-file .env.example -p medical-expense-acceptance up -d --build --wait
docker compose -p medical-expense-acceptance exec -T php php artisan migrate --force --seed
docker compose -p medical-expense-acceptance exec -T php vendor/bin/phpunit
docker compose -p medical-expense-acceptance exec -T php php tests/ocr/benchmark.php
docker compose -p medical-expense-acceptance exec -T php php tests/mysql/compensation-concurrency.php
docker compose -p medical-expense-acceptance --profile acceptance run --rm --no-deps browser tests/mobile-layout.mjs
docker compose -p medical-expense-acceptance --profile acceptance run --rm --no-deps browser tests/family-preview.mjs
docker compose -p medical-expense-acceptance --profile acceptance run --rm --no-deps browser tests/excel-preview.mjs
docker compose -p medical-expense-acceptance --profile acceptance run --rm --no-deps browser
docker compose -p medical-expense-acceptance --profile acceptance run --rm --no-deps browser tests/pwa.mjs
```

Excel原本の構造と再計算は、合成データで確認できます。出力は作業用の一時ファイルです。再計算の期待値は対象7,000円と適用補填3,000円です。

```sh
sample=$(mktemp)
docker compose -p medical-expense-acceptance exec -T php php tests/excel/generate-sample.php > "$sample"
python3 app/tests/excel/verify-template.py references/input-01.xlsx "$sample"
docker compose -p medical-expense-acceptance --profile acceptance run --rm -T spreadsheet-check < "$sample"
rm "$sample"
```

受入用のComposeだけを停止するには `docker compose -p medical-expense-acceptance stop` を実行します。

出力履歴を作るPlaywrightテストは、利用用プロジェクト `medical-expense-local` では実行せず、上記の隔離環境を使います。

Playwrightを短時間に続けて実行する場合は、スクリプトの間にテスト環境のキャッシュを `docker compose -p medical-expense-acceptance exec -T php php artisan cache:clear` で消去すると、ログイン制限の試行回数を別々に検証できます。

## ブラウザ確認用の合成データ

「合成ユーザーAでログイン」すると、2026年の確認用の家族4人、医療機関6件、医療費10件を確認できます。支払額と差引額は23,000円、補填額は0円です。設定の「家族」から4色の表示と選択を確認できます。登録済みの別の表示色も編集画面で保持できます。

合成データを投入する場合は、iTermで `docker compose exec -T php php artisan db:seed --class=BrowserDemoSeeder --force` を実行します。確認用データは固定の識別子を持ち、再実行しても同じ記録を追加しません。操作テストで作るデータは上記の別の受入用Composeで扱います。

## 利用者によるChromeでの最終確認

1. Chromeで `http://localhost:18724` を開きます。合成アカウントで確かめる場合は、iTermで `MEDICAL_DEMO_AUTH=true docker compose up -d --wait` を実行します。
2. 家族と医療機関を選び、合成領収書を登録します。OCRの候補を修正してから確定し、一覧で検索と編集、集計で月・家族の絞り込みを確認します。
3. Excelをダウンロードして件数と合計を確認します。設定から、合成データで暗号化バックアップのダウンロードと復元のプレビューを操作します。OSをダークモードにしてもアプリがライト表示になることを確認します。
4. 対応端末でホーム画面に追加できることを確認します。ログアウト後、戻る操作で記録が表示されないことを確認します。

Googleの実ログインはOAuth設定後、スマートフォンでの撮影はHTTPSで接続後に確認してください。申告サイトへの読み込みは、利用する年のフォームと手順を確認したうえで利用者が行います。
