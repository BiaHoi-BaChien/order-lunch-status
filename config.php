<?php

declare(strict_types=1);

function loadEnvFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        $value = trim($value, "\"'");

        if ($key !== '' && getenv($key) === false) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }
    }
}

function envValue(string $key, ?string $default = null): string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        if ($default !== null) {
            return $default;
        }

        throw new RuntimeException("環境変数 {$key} が未設定です");
    }

    return $value;
}

function envString(string $key, string $default): string
{
    $value = getenv($key);
    if ($value === false) {
        return $default;
    }

    return $value;
}

function envGmailRejectedLabelName(string $processedLabelName): string
{
    $label = trim(envString('GMAIL_REJECTED_LABEL_NAME', ''));
    if ($label === '') {
        $label = 'order-lunch-status-rejected';
    }

    if (preg_match('/\A' . preg_quote($processedLabelName, '/') . '\z/iu', $label) === 1) {
        throw new RuntimeException('GMAIL_REJECTED_LABEL_NAME は GMAIL_PROCESSED_LABEL_NAME と異なる名前を指定してください');
    }

    return $label;
}

function envBool(string $key, bool $default = false): bool
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
}

function envPositiveInt(string $key, int $default, int $max): int
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    if (preg_match('/^[1-9]\d*$/', $value) !== 1) {
        throw new RuntimeException("環境変数 {$key} は 1 以上 {$max} 以下の整数を指定してください");
    }

    $intValue = (int) $value;
    if ($intValue > $max) {
        throw new RuntimeException("環境変数 {$key} は 1 以上 {$max} 以下の整数を指定してください");
    }

    return $intValue;
}

/**
 * @return list<string>
 */
function envList(string $key, array $default): array
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return array_values($default);
    }

    $items = array_values(array_filter(
        array_map('trim', explode('|', $value)),
        static fn (string $item): bool => $item !== ''
    ));

    return $items === [] ? array_values($default) : $items;
}

/**
 * @return list<array{key:string,mail_labels:list<string>,notion_property:string,notion_type:string}>
 */
function envMailNotionPropertyMappings(string $jsonKey, string $pathKey): array
{
    $json = getenv($jsonKey);
    $path = getenv($pathKey);
    if (($json === false || trim($json) === '') && $path !== false && trim($path) !== '') {
        $resolvedPath = projectPath(trim($path));
        if (!is_file($resolvedPath)) {
            throw new RuntimeException("環境変数 {$pathKey} のファイルが見つかりません: {$resolvedPath}");
        }

        $json = file_get_contents($resolvedPath);
        if ($json === false) {
            throw new RuntimeException("環境変数 {$pathKey} のファイルを読み込めません: {$resolvedPath}");
        }
    }
    if ($json === false || trim($json) === '') {
        return [];
    }

    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("環境変数 {$jsonKey} はJSON配列を指定してください");
    }

    $mappings = [];
    foreach ($decoded as $i => $mapping) {
        if (!is_array($mapping)) {
            throw new RuntimeException("{$jsonKey}[{$i}] はオブジェクトを指定してください");
        }

        $property = trim((string) ($mapping['notion_property'] ?? ''));
        $labels = $mapping['mail_labels'] ?? $mapping['mail_label'] ?? [];
        if (is_string($labels)) {
            $labels = [$labels];
        }
        if (!is_array($labels)) {
            throw new RuntimeException("{$jsonKey}[{$i}].mail_labels は文字列または文字列配列を指定してください");
        }

        $labels = array_values(array_filter(
            array_map(static fn (mixed $label): string => is_scalar($label) ? trim((string) $label) : '', $labels),
            static fn (string $label): bool => $label !== ''
        ));
        if ($property === '' || $labels === []) {
            throw new RuntimeException("{$jsonKey}[{$i}] は notion_property と mail_labels が必須です");
        }

        $key = trim((string) ($mapping['key'] ?? $property));
        $type = strtolower(trim((string) ($mapping['notion_type'] ?? 'rich_text')));
        if (!in_array($type, ['rich_text', 'select', 'title', 'url', 'number', 'checkbox'], true)) {
            throw new RuntimeException("{$jsonKey}[{$i}].notion_type は rich_text, select, title, url, number, checkbox のいずれかを指定してください");
        }

        $mappings[] = [
            'key' => $key === '' ? $property : $key,
            'mail_labels' => $labels,
            'notion_property' => $property,
            'notion_type' => $type,
        ];
    }

    return $mappings;
}

function envOptionalPath(string $key): ?string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return null;
    }

    $path = projectPath($value);
    if (!is_file($path)) {
        throw new RuntimeException("環境変数 {$key} のファイルが見つかりません: {$path}");
    }

    return $path;
}

function isAbsolutePath(string $path): bool
{
    return str_starts_with($path, '/')
        || str_starts_with($path, '\\')
        || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
}

function projectPath(string $path): string
{
    if (isAbsolutePath($path)) {
        return $path;
    }

    return __DIR__ . '/' . ltrim($path, '/\\');
}

function logFilePath(string $unit, string $timezone): string
{
    $now = new DateTimeImmutable('now', new DateTimeZone($timezone));

    return match ($unit) {
        'daily' => __DIR__ . '/logs/lunch_batch_' . $now->format('Ymd') . '.log',
        'monthly' => __DIR__ . '/logs/lunch_batch_' . $now->format('Ym') . '.log',
        'single' => __DIR__ . '/logs/lunch_batch.log',
        default => throw new RuntimeException('LOG_OUTPUT_UNIT は daily, monthly, single のいずれかを指定してください'),
    };
}

loadEnvFile(__DIR__ . '/.env');

$timezone = envValue('TIMEZONE', 'Asia/Ho_Chi_Minh');
$logOutputUnit = strtolower(envValue('LOG_OUTPUT_UNIT', 'daily'));
$slackNotificationEnabled = envBool('SLACK_NOTIFICATION_ENABLED', false);
$slackWebhookUrl = envValue('SLACK_WEBHOOK_URL', '');
$runWindowEnabled = envBool('RUN_WINDOW_ENABLED', true);
$runWindowStartHour = (int) envValue('RUN_WINDOW_START_HOUR', '9');
$runWindowEndHour = (int) envValue('RUN_WINDOW_END_HOUR', '23');
$matsuyaMailOrderFrom = envString('MAIL_MATSUYA_ORDER_FROM', 'matsuyavanphong@gmail.com');
$matsuyaMailOrderSubject = trim(envValue('MAIL_MATSUYA_ORDER_SUBJECT', '【松屋フーズ】お弁当ご注文受付完了のお知らせ'));
if (in_array($matsuyaMailOrderSubject, ['', 'フォームにご記入いただきありがとうございます'], true)) {
    $matsuyaMailOrderSubject = '【松屋フーズ】お弁当ご注文受付完了のお知らせ';
}
$ramenKimuraMailOrderFrom = envString('MAIL_RAMEN_KIMURA_ORDER_FROM', 'tobe.kimura@gmail.com');
$ramenKimuraMailOrderSubject = trim(envValue('MAIL_RAMEN_KIMURA_ORDER_SUBJECT', 'ご注文を承りました'));
// 旧既定件名が残る設置先も、1通で受付が完了する新メールへ移行する。
if (in_array($ramenKimuraMailOrderSubject, ['', '【お弁当注文確認】'], true)) {
    $ramenKimuraMailOrderSubject = 'ご注文を承りました';
}
$gmailProcessedLabelName = trim(envString('GMAIL_PROCESSED_LABEL_NAME', 'order-lunch-status-processed'));
$gmailRejectedLabelName = envGmailRejectedLabelName($gmailProcessedLabelName);
$gmailMaxMessagesPerRun = envPositiveInt('GMAIL_MAX_MESSAGES_PER_RUN', 100, 1000);
$gmailMaxCandidatesPerRun = envPositiveInt(
    'GMAIL_MAX_CANDIDATES_PER_RUN',
    min($gmailMaxMessagesPerRun * 10, 10000),
    10000
);
if ($gmailMaxCandidatesPerRun <= $gmailMaxMessagesPerRun) {
    throw new RuntimeException('GMAIL_MAX_CANDIDATES_PER_RUN は GMAIL_MAX_MESSAGES_PER_RUN より大きくしてください');
}
$mailNotionPropertyMappings = envMailNotionPropertyMappings('MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_JSON', 'MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_PATH');
if ($slackNotificationEnabled && $slackWebhookUrl === '') {
    throw new RuntimeException('SLACK_NOTIFICATION_ENABLED=true の場合は SLACK_WEBHOOK_URL を設定してください');
}

return [
    'notion_api_key' => envValue('NOTION_API_KEY', ''),
    'notion_order_data_source_id' => envValue('NOTION_ORDER_DATA_SOURCE_ID', ''),
    'notion_ticket_data_source_id' => envValue('NOTION_TICKET_DATA_SOURCE_ID', ''),
    'gmail_user_id' => envValue('GMAIL_USER_ID', 'me'),
    'timezone' => $timezone,
    'lookback_days' => envPositiveInt('LOOKBACK_DAYS', 7, 100),
    'gmail_max_messages_per_run' => $gmailMaxMessagesPerRun,
    'gmail_max_candidates_per_run' => $gmailMaxCandidatesPerRun,
    'gmail_receipt_turn_path' => __DIR__ . '/logs/gmail_receipt_turn.state',
    'initial_record_days' => envPositiveInt('INITIAL_RECORD_DAYS', 30, 100),
    'shop_name' => envValue('SHOP_NAME', '松屋'),
    'gmail_credentials_path' => projectPath(envValue('GMAIL_CREDENTIALS_PATH', 'credentials/gmail_credentials.json')),
    'gmail_token_path' => projectPath(envValue('GMAIL_TOKEN_PATH', 'credentials/gmail_token.json')),
    'curl_ca_bundle_path' => envOptionalPath('CURL_CA_BUNDLE'),
    'log_output_unit' => $logOutputUnit,
    'log_file_path' => logFilePath($logOutputUnit, $timezone),
    'slack_notification_enabled' => $slackNotificationEnabled,
    'slack_webhook_url' => $slackWebhookUrl,
    'run_window_enabled' => $runWindowEnabled,
    'run_window_start_hour' => $runWindowStartHour,
    'run_window_end_hour' => $runWindowEndHour,
    'matsuya_mail_order_from' => $matsuyaMailOrderFrom,
    'matsuya_mail_order_subject' => $matsuyaMailOrderSubject,
    'ramen_kimura_mail_order_from' => $ramenKimuraMailOrderFrom,
    'ramen_kimura_mail_order_subject' => $ramenKimuraMailOrderSubject,
    'korori_mail_order_from' => envString('MAIL_KORORI_ORDER_FROM', 'createone.vn@gmail.com'),
    'korori_mail_order_subject' => trim(envValue('MAIL_KORORI_ORDER_SUBJECT', 'おむすびランチ ご注文・お支払いのご案内')),
    'gmail_processed_label_name' => $gmailProcessedLabelName,
    'gmail_rejected_label_name' => $gmailRejectedLabelName,
    'mail_parser' => [
        'mapped_fields' => array_map(
            static fn (array $mapping): array => [
                'key' => $mapping['key'],
                'mail_labels' => $mapping['mail_labels'],
            ],
            $mailNotionPropertyMappings
        ),
    ],
    'mail_notion_property_mappings' => $mailNotionPropertyMappings,
];
