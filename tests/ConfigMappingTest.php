<?php

declare(strict_types=1);

putenv('MAIL_MATSUYA_NOTION_PROPERTY_MAPPINGS_JSON=[{"key":"customization","mail_labels":["カスタマイズ"],"notion_property":"カスタマイズ","notion_type":"select"}]');
putenv('GMAIL_PROCESSED_LABEL_NAME= orders/processed ');
putenv('GMAIL_REJECTED_LABEL_NAME= orders/rejected ');
putenv('MAIL_MATSUYA_RECEIPT_FROM=receipts@example.com');
putenv('MAIL_MATSUYA_RECEIPT_SUBJECT=旧受付確認');
putenv('MAIL_MATSUYA_ORDER_FROM=matsuya@example.com');
putenv('MAIL_MATSUYA_ORDER_SUBJECT= フォームにご記入いただきありがとうございます ');
putenv('MAIL_RAMEN_KIMURA_ORDER_FROM=kimura@example.com');
putenv('MAIL_RAMEN_KIMURA_ORDER_SUBJECT=KIMURA注文確認');
putenv('MAIL_KORORI_ORDER_FROM=korori@example.com');
putenv('MAIL_KORORI_ORDER_SUBJECT= KORORI注文メール ');
putenv('MAIL_RAMEN_KIMURA_RECEIPT_FROM=receipt-a@example.com|receipt-b@example.com');
putenv('MAIL_RAMEN_KIMURA_RECEIPT_SUBJECT=KIMURA受付確認');
putenv('GMAIL_MAX_MESSAGES_PER_RUN=75');
putenv('GMAIL_MAX_CANDIDATES_PER_RUN=750');
putenv('CURL_CA_BUNDLE=');

$config = require __DIR__ . '/../config.php';
$mapping = $config['mail_notion_property_mappings'][0] ?? null;

assertSame('customization', $mapping['key'] ?? null);
assertSame(['カスタマイズ'], $mapping['mail_labels'] ?? null);
assertSame('カスタマイズ', $mapping['notion_property'] ?? null);
assertSame('select', $mapping['notion_type'] ?? null);
assertSame('customization', $config['mail_parser']['mapped_fields'][0]['key'] ?? null);
assertSame('orders/processed', $config['gmail_processed_label_name'] ?? null);
assertSame('orders/rejected', $config['gmail_rejected_label_name'] ?? null);
assertSame('matsuya@example.com', $config['matsuya_mail_order_from'] ?? null);
assertSame('【松屋フーズ】お弁当ご注文受付完了のお知らせ', $config['matsuya_mail_order_subject'] ?? null);
assertSame(false, array_key_exists('matsuya_mail_receipt_from', $config));
assertSame(false, array_key_exists('matsuya_mail_receipt_subject', $config));
assertSame('kimura@example.com', $config['ramen_kimura_mail_order_from'] ?? null);
assertSame('KIMURA注文確認', $config['ramen_kimura_mail_order_subject'] ?? null);
assertSame('korori@example.com', $config['korori_mail_order_from'] ?? null);
assertSame('KORORI注文メール', $config['korori_mail_order_subject'] ?? null);
assertSame(false, array_key_exists('korori_mail_receipt_subject', $config));
assertSame(false, array_key_exists('ramen_kimura_mail_receipt_from', $config));
assertSame(false, array_key_exists('ramen_kimura_mail_receipt_subject', $config));
assertSame(75, $config['gmail_max_messages_per_run'] ?? null);
assertSame(750, $config['gmail_max_candidates_per_run'] ?? null);

// The rejection label stays enabled when the processed label is disabled.
foreach (['GMAIL_REJECTED_LABEL_NAME', 'GMAIL_REJECTED_LABEL_NAME=', 'GMAIL_REJECTED_LABEL_NAME=   '] as $setting) {
    putenv($setting);
    assertSame('order-lunch-status-rejected', envGmailRejectedLabelName(''));
}

putenv('GMAIL_REJECTED_LABEL_NAME= Đơn hàng/Đã xử lý ');
try {
    envGmailRejectedLabelName('đơn hàng/đã xử lý');
    throw new LogicException('Expected the conflicting Gmail labels to be rejected');
} catch (RuntimeException $e) {
    assertSame('GMAIL_REJECTED_LABEL_NAME は GMAIL_PROCESSED_LABEL_NAME と異なる名前を指定してください', $e->getMessage());
}

echo "Config mapping test passed\n";

function assertSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Assertion failed: expected=' . var_export($expected, true) . ', actual=' . var_export($actual, true));
    }
}
