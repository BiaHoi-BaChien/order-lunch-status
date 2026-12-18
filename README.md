# お弁当注文状況 Gmail解析バッチ

Gmailから松屋、RAMEN KIMURA、おむすび屋KORORIのお弁当注文メールを検索し、Notionの「お弁当注文状況」データソースと「お弁当購入チケット管理」データソースを更新するPHP CLIバッチです。

## 動作環境

バッチ（cronを含む）、Gmail認証、メール設定画面には **PHP 8.5 以上** が必要です。CLIとWebサーバーの両方で使用するPHPのバージョンを確認してください。

バッチはOpenSSL拡張とDNSのTXTレコード照会を使用します。Sodiumが無効でもバッチは実行できます。Hostingerへのデプロイ時はGitHub Actionsが依存ライブラリを `src/vendor` に配置するため、cronでSodiumを読み込む設定は不要です。

## 実行

ローカルでは初回と `composer.lock` 更新時に `composer install --no-dev` を実行してください。`dachs/mail-auth` はSodium拡張を必須と宣言しているため、Sodiumがない環境で直接インストールする場合は `composer install --no-dev --ignore-platform-req=ext-sodium` を使用します。

```powershell
Copy-Item .env.example .env
php batch_lunch_order.php
```

`.env` に `NOTION_API_KEY`、`NOTION_ORDER_DATA_SOURCE_ID`、`NOTION_TICKET_DATA_SOURCE_ID` を設定し、Gmail OAuth用のクライアントJSONを `credentials/gmail_credentials.json` に配置してください。

初回のみ、以下でGmail OAuthトークンを作成します。

```powershell
php gmail_auth.php
```

表示されたURLをブラウザで開き、Gmailアクセスを許可してください。認可が完了すると `credentials/gmail_token.json` が作成されます。このバッチは処理済みメールへGmailラベルを付けるため、OAuthスコープは `gmail.modify` を使用します。

`gmail_token.json` には `refresh_token` が含まれます。バッチ実行時に `access_token` が期限切れの場合は自動更新します。

ローカル実行で `unable to get local issuer certificate` が出る場合は、PHP/cURL がCA証明書バンドルを見つけられていません。Git for Windowsなどに含まれる `ca-bundle.crt` のパスを `.env` に設定してください。

```env
CURL_CA_BUNDLE=D:\Program Files\Git\mingw64\etc\ssl\certs\ca-bundle.crt
```


## Notion設定

Notion APIは `Notion-Version: 2026-03-11` を使用します。このバージョンではDB行の検索・ページ作成はデータベースIDではなくデータソースIDを指定します。

```env
NOTION_ORDER_DATA_SOURCE_ID=
NOTION_TICKET_DATA_SOURCE_ID=
```

既存の `NOTION_ORDER_DB_ID` / `NOTION_TICKET_DB_ID` は使用しません。
## 処理内容

- 起動日から30日後までのNotion初期レコードを日付キーで確認し、不足分だけ作成します。
- 土日は `利用しない`、平日は `未注文` にします。
- 過去7日分の注文メールを解析し、注文日付・チケット番号・品名・サイズ・備考を抽出します。
- 正常に反映できた注文確認メール・注文受付メール、またはNotion側の状態から既に処理済みと判定できたメールにはGmailの処理済みラベルを付け、次回以降の検索ではそのラベル付きメールを除外します。
- チケット番号はフォーム回答欄に記載された値をそのまま使用します。`B13495` と数字4桁の `1234` の両方に対応します。
- 松屋は「【松屋フーズ】お弁当ご注文受付完了のお知らせ」メール1通で注文内容・チケットを登録し、直接 `受付済` に更新します。同じメールのURLを `注文確認メール` と `受付確認メール` に記録します。同一メールで受付済まで反映済みならスキップし、別の注文が同日に登録済みの場合は上書きせずエラーにします。従来の別送の注文受付メールは検索・処理しません。
- RAMEN KIMURAは「ご注文を承りました」メール1通で、日付・店舗・品名・合計金額を登録し、直接 `受付済` に更新します。同じメールのURLを `注文確認メール` と `受付確認メール` に記録します。QR画像があればページ本文へ追加し、なくても注文更新は継続します。別の注文が同日に登録済みの場合は上書きせずエラーにします。
- おむすび屋KORORIは「おむすびランチ ご注文・お支払いのご案内」メールから、お渡し希望日・店舗・品名・注文番号・合計金額を登録し、`注文済` に更新します。メールURLは `注文確認メール` に記録し、QR画像があればページ本文へ追加します。その後「おむすびランチ お支払い確認のお知らせ」メールを処理すると、日付・店舗・備考の注文番号が一致する `注文済` の注文を `受付済` に更新し、`受付確認メール` に確認メールのURLを記録します。品名・備考・注文確認メールは保持します。注文が見つからない場合や注文番号が異なる場合は更新せずエラーにします。同一メールの再処理はスキップし、既に `受付済` の注文は戻しません。別の注文が同日に登録済みの場合は上書きせずエラーにします。
- 松屋とおむすび屋KORORIの注文メールの処理件数は注文確認メール、RAMEN KIMURAとKORORIの支払い確認メールの処理件数は注文受付メールに集計します。処理枠は3店舗で等分し、余りの枠は順番に割り当てます（上限1件・2件の場合も全店舗に順番が回ります）。KORORIの枠は注文と支払い確認で分け、注文メールを先に処理し、注文枠が余れば支払い確認に回します。KORORIの枠が1件のときは注文と支払い確認を交互に検索します。枠を使い切った場合は次回以降に処理します。
- 1件のメールでエラーが出ても、他のメール処理は継続します。
- 1回の起動で注文処理に使う枠は `GMAIL_MAX_MESSAGES_PER_RUN`（既定100件）、認証前に調べる候補は `GMAIL_MAX_CANDIDATES_PER_RUN`（既定は処理上限の10倍、最大10,000件）までに制限します。
- 同じ設置先でバッチが重複起動した場合、後から起動した処理は安全にスキップします。

## メール解析設定

Gmail検索条件は `.env` で変更できます。松屋の注文確認メールは、新フォーマットの `[YYYY-MM-DD]`、`お弁当券ナンバー`、`メニュー`、`サイズ`、`カスタマイズ`、`その他の要望` を解析します。

松屋の備考は `その他の要望: なし、カスタマイズ: ネギ抜き, つゆ多め` のように項目名を付けて保存し、ログ・Slack通知にも同じ内容を表示します。空欄の項目は省略します。この表記は新たに取り込む注文に適用され、登録済みの備考は自動変更しません。

RAMEN KIMURAの「ご注文を承りました」メールは、事前チャージ払いの `YYYY-MM-DD 氏名`・`商品名 × 数量 金額 VND`・`お支払い` 形式に対応します。同じ注文に複数の商品がある場合は、品名を `チャーシュー丼、餃子（3個）` のように `、` で連結して登録します。品名に日付・数量・価格を含めず、支払額を備考へ記録します。数量が2以上の場合は備考に数量も記録し、複数商品では `数量: 餃子（3個） × 2` のように商品名を添えます。1通に複数の日付・異なる注文内容がある場合や、テキスト本文とHTML本文の商品名・数量・支払額が異なる場合は、誤登録を避けるためエラーにします。本文の `注文日`・`メニュー`・`合計金額` 形式の解析も引き続き利用できます。

おむすび屋KORORIは `注文番号：M261114-0005`・`お渡し希望日：11月18日（水）`・`・商品名 × 数量個（単価：金額 VND）`・`合計金額` 形式と、HTMLの商品表に対応します。年のない希望日は受信日から補完し、12月受信の1月注文は翌年、1月受信の12月注文は前年として扱います。複数商品の品名は `、` で連結し、注文番号・合計金額と2個以上の商品の数量を備考に記録します。複数の異なる注文や、テキスト版とHTML版の注文内容の相違はエラーにします。

KORORIの支払い確認メールは、件名 `おむすびランチ お支払い確認のお知らせ`、本文の `お支払いを確認いたしました。`・`注文番号`・`お渡し希望日`・`お支払い金額` 形式に対応します。送信元は注文メールと同じ `MAIL_KORORI_ORDER_FROM` を検索・認証に使用し、追加設定は不要です。テキスト版とHTML版の注文番号・希望日・支払額が異なる場合や、日付・金額が不正な場合は更新しません。更新に失敗したメールには処理済みラベルを付けず、次回以降に再試行します。

```env
MAIL_MATSUYA_ORDER_FROM=matsuyavanphong@gmail.com
MAIL_MATSUYA_ORDER_SUBJECT=【松屋フーズ】お弁当ご注文受付完了のお知らせ
MAIL_RAMEN_KIMURA_ORDER_FROM=tobe.kimura@gmail.com
MAIL_RAMEN_KIMURA_ORDER_SUBJECT=ご注文を承りました
MAIL_KORORI_ORDER_FROM=createone.vn@gmail.com
MAIL_KORORI_ORDER_SUBJECT=おむすびランチ ご注文・お支払いのご案内
GMAIL_PROCESSED_LABEL_NAME=order-lunch-status-processed
GMAIL_REJECTED_LABEL_NAME=order-lunch-status-rejected
MAIL_SETTINGS_PASSWORD_HASH=
MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_JSON=[]
MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_PATH=
```

各FROM設定には、店舗の許可済み送信元アドレスを `|` または `｜` 区切りで指定します。注文メールの解析前に、Gmail APIの同じメッセージIDから取得した原文のDKIM署名を検証します。単一のFromが許可リストと一致し、そのドメインの署名が件名、本文全体、および存在する日付・MIME解釈用ヘッダーをカバーしていることが必要です。メールに書かれた認証結果やSPFの成功だけでは注文を処理しません。

RSA署名はOpenSSLで検証します。Ed25519署名はSodiumの検証関数が使えればSodiumで、使えなければEd25519対応のOpenSSLで検証します。どちらでもEd25519を検証できない場合は、同じメールの別の署名を試します。検証機能の不足で有効な署名を確認できなかったメールは注文に反映せず、処理済み・拒否のどちらのラベルも付けずに次回以降の検索で再試行します。

`GMAIL_PROCESSED_LABEL_NAME` は処理済みメールへ付けるGmailラベル名です。空にすると処理済みラベルの付与と検索除外を無効化します。送信元や署名の検証で拒否したメールには `GMAIL_REJECTED_LABEL_NAME` を付け、以後の通常検索から除外します。拒否ラベルは処理済みラベルと異なる名前が必要です。本文解析、Gmail APIやNotion更新の一時的なエラーは次回以降に再試行します。

送信サービスを切り替えた際は、実際に使う各店舗の注文・支払い確認メールで署名と許可済みFromを確認してください。別ドメインでの署名、期限切れの署名、公開鍵の変更、本文の一部だけに対する署名では検証に失敗します。DNS照会などの一時障害は次回の実行で再試行します。

松屋の送信元は既存の `MAIL_MATSUYA_ORDER_FROM` を引き継ぎ、未設定の場合は `matsuyavanphong@gmail.com` を使用します。旧送信元を設定している場合はメール設定画面で変更してください。`MAIL_MATSUYA_ORDER_SUBJECT` が未設定・空、または旧既定値 `フォームにご記入いただきありがとうございます` の場合は、新件名 `【松屋フーズ】お弁当ご注文受付完了のお知らせ` を使用します。件名の前後の空白は除去し、それ以外の独自設定は保持します。旧 `MAIL_MATSUYA_RECEIPT_FROM` / `MAIL_MATSUYA_RECEIPT_SUBJECT` は使用しません。

RAMEN KIMURAの送信元は既存の `MAIL_RAMEN_KIMURA_ORDER_FROM` を引き継ぎます。`MAIL_RAMEN_KIMURA_ORDER_SUBJECT` が未設定・空、または旧既定値 `【お弁当注文確認】` の場合は、新件名 `ご注文を承りました` を使用します。それ以外の独自設定は保持するため、必要に応じてメール設定画面で新件名へ変更してください。件名の前後の空白は除去します。旧 `MAIL_RAMEN_KIMURA_RECEIPT_FROM` / `MAIL_RAMEN_KIMURA_RECEIPT_SUBJECT` は使用しません。

既に処理済みラベルが付いたメールは自動では再検索しません。旧処理で `注文済` になった松屋・RAMEN KIMURAの単一メールを再処理する場合は、そのメールだけ処理済みラベルを外し、`LOOKBACK_DAYS` の検索期間内でバッチを実行してください。同じメールURLなら `受付済` まで更新し、QR画像を重複追加しません。

`GMAIL_PROCESSED_LABEL_NAME` と `GMAIL_REJECTED_LABEL_NAME` のラベルがGmailに存在しない場合は、初回のラベル付与時に自動作成します。既存の `gmail.readonly` トークンではラベル付与できないため、古い `credentials/gmail_token.json` を削除し、`php gmail_auth.php` を再実行して `gmail.modify` の権限でトークンを作り直してください。

松屋の新しい注文確認メールに含まれる追加項目をNotionプロパティへ反映する場合は、`MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_JSON` または `MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_PATH` でJSON配列を指定します。既存の注文更新payloadは固定のまま維持し、ここで指定した追加プロパティだけを更新に加えます。既存payloadと同じNotionプロパティ名を指定した場合は既存payloadを優先します。

```json
[
  {
    "key": "customization",
    "mail_labels": ["カスタマイズ"],
    "notion_property": "カスタマイズ",
    "notion_type": "select"
  }
]
```

`notion_type` は `rich_text`, `select`, `title`, `url`, `number`, `checkbox` を指定できます。未指定時は `rich_text` です。

### メール解析設定のWeb編集

`mail_settings.php` をブラウザで開くと、メールの送信元と件名を松屋、RAMEN KIMURA、おむすび屋KORORIの店舗別に編集できます。その他の `.env` 項目は保持します。

送信元はメールアドレスごとに入力欄を分けて表示します。「メールアドレスを追加」で入力欄を増やし、各欄の「削除」で取り除けます。保存時は空欄を除き、自動的に `|` 区切りで `.env` に保存します。画面で区切り文字を入力する必要はありません。

`mail_settings.php` を使用する場合は、必ず `.env` に `MAIL_SETTINGS_PASSWORD_HASH` を設定してください。未設定の場合はlocalhostを含むすべてのアクセスを拒否します。

このプロジェクトをWebサーバーのDocumentRoot配下に設置する場合は、検索エンジンやAIクローラーに発見されにくくするため、同梱の `.htaccess` と `robots.txt` も配置してください。`.htaccess` は `X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex` を返し、`robots.txt` は全クローラーに全パスのクロール拒否を通知します。これは公開URLを知っている利用者のアクセス制御ではないため、`mail_settings.php` には必ずパスワードを設定してください。

パスワードハッシュは以下のように生成できます。入力したパスワードそのものは `.env` に保存せず、出力されたハッシュ値だけを `MAIL_SETTINGS_PASSWORD_HASH` に設定します。

```powershell
php -r "fwrite(STDERR, 'Password: '); echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT), PHP_EOL;"
```

```bash
php -r 'fwrite(STDERR, "Password: "); $p = trim(fgets(STDIN)); echo password_hash($p, PASSWORD_DEFAULT), PHP_EOL;'
```

### ログイン試行状態の保存先

ログイン回数制限は、既定で `credentials/mail-settings-login-limiter/state.json` に保存します。別のアプリケーション専用領域を使う場合は、`.env` の `MAIL_SETTINGS_LOGIN_LIMITER_PATH` にプロジェクト基準の相対パスまたは絶対パスを設定してください。システム共用の一時ディレクトリは指定しないでください。

保存先の親ディレクトリは信頼できる実ディレクトリである必要があります。POSIXではグループ・その他ユーザーから書き込めないこと、専用の `mail-settings-login-limiter` ディレクトリは実際のPHPワーカーが利用できる `0700`、状態ファイルは `0600` であることが必須です。親はデプロイユーザーまたは管理者の所有でも構いません。PHPのPOSIX拡張が有効なら実効UIDも照合し、無効な環境でも専用ディレクトリと状態ファイルの所有者、モード、書き込み可否を照合します。不一致時のログインは `503` で閉じます。

HostingerなどのPOSIX環境では、公開の診断PHPを置かず、コントロールパネルのPHPワーカー設定またはホスティング事業者から実際のワーカーのユーザー/グループを確認します。管理できる環境では、プロジェクトルートで新しい専用ディレクトリだけを準備します。`credentials` 全体の所有者や権限は変更せず、`0777` にもしないでください。次の例は保存先がまだ存在しない場合だけ作成し、既存のディレクトリ、ファイル、リンクには `chown` や `chmod` を実行しません。

```bash
PHP_WORKER_USER=www-data
PHP_WORKER_GROUP=www-data
LIMITER_STATE_DIRECTORY=credentials/mail-settings-login-limiter
if [ -e "$LIMITER_STATE_DIRECTORY" ] || [ -L "$LIMITER_STATE_DIRECTORY" ]; then
  echo "保存先が既に存在します。変更せず、種類・所有者・権限を確認してください。" >&2
  exit 1
fi
install -d -m 0700 -o "$PHP_WORKER_USER" -g "$PHP_WORKER_GROUP" -- "$LIMITER_STATE_DIRECTORY"
```

既存の保存先を引き継ぐ場合は、リンクではない実ディレクトリであること、所有者がPHPワーカーであること、モードが `0700` であることを管理者が先に確認し、下記の事前確認を実行してください。不一致なら既存パスを権限変更せず、新しい名前の専用ディレクトリを作成して `MAIL_SETTINGS_LOGIN_LIMITER_PATH` を切り替えます。共有ホスティングで新規ディレクトリの所有者を指定できない場合は、同じPHPワーカーで実行されるコントロールパネルの一回限りのタスクで作るか、事業者が提供するPHPワーカー専用領域を指定してください。どちらも利用できなければ、事業者へ専用領域の作成を依頼し、準備が完了するまで公開しません。

WindowsではUnixの数値モードをACLの代用にしません。PHPは有効なNTFS ACLを証明できないため、管理者が信頼済みの親ディレクトリを確認し、他のユーザーが専用ディレクトリを作成、削除、置換できないACLにしておく必要があります。その親の下に新しい専用ディレクトリを作り、継承を外してPHPワーカー、SYSTEM、Administratorsだけに権限を付けます。次はIISアプリケーションプールを使う例です。Apacheや共有ホスティングでは、`$PhpWorker` を実際のサービスアカウントへ置き換えてください。既存パスには実行せず、ACLを確認してから新しい名前へ切り替えてください。

```powershell
$TrustedParent = Join-Path $PWD 'credentials'
$StateDir = Join-Path $TrustedParent 'mail-settings-login-limiter'
$PhpWorker = 'IIS APPPOOL\OrderLunchStatus'
if ((Get-Item -LiteralPath $TrustedParent -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw '信頼済みの親に再解析ポイントは使用できません'
}
if (Get-Item -LiteralPath $StateDir -Force -ErrorAction SilentlyContinue) {
    throw '保存先が既に存在します。変更せず、種類とACLを確認してください'
}
New-Item -ItemType Directory -Path $StateDir | Out-Null
icacls $StateDir /grant:r "${PhpWorker}:(OI)(CI)M" '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F'
icacls $StateDir /inheritance:r
icacls $StateDir /remove:g '*S-1-1-0' '*S-1-5-11' '*S-1-5-32-545'
icacls $TrustedParent
icacls $StateDir
if (((Get-Item $StateDir).Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw '再解析ポイントは使用できません' }
```

親の `icacls` に `Everyone`、`Authenticated Users`、`Users`などが子の作成・削除・置換に使える権限を持つ場合、または専用ディレクトリにそれらの書き込み権限が残る場合は公開を止めます。共有ホスティングでACLを変更・確認できない場合は、事業者にアプリケーション専用領域を依頼してください。Windows側のコードは専用ディレクトリ、状態ファイル、直近の親がシンボリックリンクやジャンクションで別の場所へ解決される場合を拒否しますが、有効なACLそのものは判定できません。

公開前に、必ず実際のPHPワーカーと同じアカウントのCLI・一回限りのスケジュールタスク・ホスティング事業者指定の実行手段で次の事前確認を行います。デプロイ用シェルのユーザーがPHPワーカーと異なる場合、そのシェルから実行した結果では代用できません。`LIMITER_STATE_PATH` は実際の設定値の絶対パスに置き換えます。

```bash
LIMITER_STATE_PATH="$PWD/credentials/mail-settings-login-limiter/state.json" \
php -r 'require "src/MailSettingsLoginLimiter.php"; (new MailSettingsLoginLimiter(getenv("LIMITER_STATE_PATH")))->preflight(); echo "preflight OK\n";'
```

```powershell
$env:LIMITER_STATE_PATH = Join-Path $PWD 'credentials\mail-settings-login-limiter\state.json'
php -r 'require "src/MailSettingsLoginLimiter.php"; (new MailSettingsLoginLimiter(getenv("LIMITER_STATE_PATH")))->preflight(); echo "preflight OK\n";'
```

事前確認は、既存の `state.json` があれば排他ロック下で種類、所有者、モード、同一ファイルへの再オープンを確認します。内容は読み書きせず、稼働中の回数制限を変更しません。さらに同じ専用ディレクトリ内に推測困難な一時ファイルを排他的に作成し、再オープンして削除することで初回書き込みも確認します。例外、終了コード非ゼロ、`preflight OK` の欠落があれば公開を止めます。未検証の既存パスをその場で権限変更せず、上記の手順で安全性を確認した新しい保存先へ切り替えてください。

同梱の `credentials/.htaccess` は専用ディレクトリにも適用されるため削除しないでください。Apache以外では、Webサーバー側でも `credentials` 全体へのHTTPアクセスを拒否してください。状態ディレクトリはGit管理対象外です。


## ログ

ログの出力単位は `.env` の `LOG_OUTPUT_UNIT` で制御できます。既定値は `daily` です。

```text
LOG_OUTPUT_UNIT=daily    # logs/lunch_batch_YYYYMMDD.log
LOG_OUTPUT_UNIT=monthly  # logs/lunch_batch_YYYYMM.log
LOG_OUTPUT_UNIT=single   # logs/lunch_batch.log
```

処理件数、スキップ件数、エラー件数、各エラー詳細を記録します。

## 実行時間制御

Hostinger側のcronは毎時起動にし、PHP側で実行してよい時間帯を制御します。既定では `TIMEZONE` の時刻で9時から23時までだけ本処理を実行し、それ以外の時間帯はログを出して正常終了します。

```env
RUN_WINDOW_ENABLED=true
RUN_WINDOW_START_HOUR=9
RUN_WINDOW_END_HOUR=23
```

1回あたりのGmail処理件数は次で制限できます（1〜1000件）。認証前の候補検索上限には、処理上限より大きく10,000件以下の値を指定します。省略時は処理上限の10倍です。送信元認証で拒否したメールは処理枠を消費しません。Gmailの取得エラーなどで認証を完了できなかったメールは1件分を使用し、次回以降に再試行します。候補上限まで正規メールが見つからない場合も、その回に拒否ラベルを付けたメールは次回の検索から外れます。

拒否ラベルが未設定、空文字、空白のみの場合は `order-lunch-status-rejected` を使用します。処理済みラベルと大文字・小文字だけが異なる名前も設定エラーになります。設定を直して隔離済みのメールを再処理する場合は、そのメールの拒否ラベルを外し、検索期間内に再実行してください。

```env
GMAIL_MAX_MESSAGES_PER_RUN=100
GMAIL_MAX_CANDIDATES_PER_RUN=1000
```

## Slack通知

処理結果をSlack Incoming Webhookに通知できます。既定では無効です。

送信元認証の拒否は件数をまとめて通知します。拒否ラベルを付与できなかった場合は最初の失敗理由も通知し、次回以降に再試行します。個別のメールIDと拒否・失敗理由はバッチログで確認できます。注文処理のエラーは従来どおり個別に通知します。

```env
SLACK_NOTIFICATION_ENABLED=false
SLACK_WEBHOOK_URL=
```

通知する場合は `SLACK_NOTIFICATION_ENABLED=true` に変更し、`SLACK_WEBHOOK_URL` にIncoming Webhook URLを設定してください。

通知メッセージの先頭行には、アプリケーション名として `[お弁当注文状況確認システム]` を付けます。

直近の注文状況では、RAMEN KIMURAの備考から `合計金額: 80,000 VND` などの金額部分を省略し、数量などの備考は表示します。Notionに保存済みの金額は保持し、登録済みの注文にも通知時にこの表示を適用します。

## cron例

cronと同じPHPで `php tests/OrderMailDkimVerifierTest.php` を実行すると、GmailやNotionに接続せずに署名検証を確認できます。成功時に `(RSA only)` と表示される場合、そのPHPではRSA署名のみ検証できます。

`/usr/bin/php` は、設置先のPHP 8.5 以上の実行ファイルのパスに置き換えてください。

```cron
0 * * * * cd /path/to/project && /usr/bin/php batch_lunch_order.php
```
