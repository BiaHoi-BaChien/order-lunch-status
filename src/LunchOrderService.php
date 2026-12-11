<?php

declare(strict_types=1);

final class LunchOrderService
{
    private const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];
    private const KIMURA_SHOP = 'RAMEN KIMURA';
    private const KORORI_SHOP = 'おむすび屋KORORI';
    private readonly GmailMessageAuthenticator $messageAuthenticator;

    public function __construct(
        private readonly GmailClient $gmail,
        private readonly NotionClient $notion,
        private readonly MailParser $parser,
        private readonly Logger $logger,
        private readonly array $config,
        ?GmailMessageAuthenticator $messageAuthenticator = null
    ) {
        $this->messageAuthenticator = $messageAuthenticator ?? new GmailMessageAuthenticator($gmail);
    }

    /**
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $summary = [
            'initial_created' => 0,
            'order_confirmation_found' => 0,
            'order_confirmation_success' => 0,
            'order_confirmation_skipped' => 0,
            'order_confirmation_labeled' => 0,
            'receipt_found' => 0,
            'receipt_success' => 0,
            'receipt_skipped' => 0,
            'receipt_labeled' => 0,
            'rejected_labeled' => 0,
            'rejected_label_failures' => 0,
            'errors' => 0,
            'error_details' => [],
        ];

        $summary['initial_created'] = $this->ensureInitialRecords();

        [$orderSearchLimit, $kimuraSearchLimit, $kororiSearchLimit] = $this->mailSearchLimits(
            (int) ($this->config['gmail_max_messages_per_run'] ?? 100)
        );
        [$orderCandidateLimit, $kimuraCandidateLimit, $kororiCandidateLimit] = $this->candidateSearchLimits(
            [$orderSearchLimit, $kimuraSearchLimit, $kororiSearchLimit]
        );
        $orderMessages = $orderSearchLimit > 0
            ? $this->gmail->searchMessages($this->gmailSearchQuery(
                (string) ($this->config['matsuya_mail_order_subject'] ?? '【松屋フーズ】お弁当ご注文受付完了のお知らせ'),
                (string) ($this->config['matsuya_mail_order_from'] ?? 'matsuyavanphong@gmail.com')
            ), $orderCandidateLimit)
            : [];
        $this->logger->info('注文確認メール検索候補件数: ' . count($orderMessages));
        $this->processMessageCandidates(
            $orderMessages,
            $orderSearchLimit,
            fn (string $messageId): string => $this->processOrderConfirmation($messageId),
            '注文確認メール処理失敗',
            'order_confirmation',
            $summary
        );

        $receiptMessages = $kimuraSearchLimit > 0
            ? $this->gmail->searchMessages($this->gmailSearchQuery(
                trim((string) ($this->config['ramen_kimura_mail_order_subject'] ?? 'ご注文を承りました')),
                (string) ($this->config['ramen_kimura_mail_order_from'] ?? 'tobe.kimura@gmail.com')
            ), $kimuraCandidateLimit)
            : [];
        $this->logger->info(self::KIMURA_SHOP . '「ご注文を承りました」メール検索候補件数: ' . count($receiptMessages));
        $this->processMessageCandidates(
            $receiptMessages,
            $kimuraSearchLimit,
            fn (string $messageId): string => $this->processOrderWithoutTicket($messageId, self::KIMURA_SHOP),
            '注文受付メール処理失敗',
            'receipt',
            $summary
        );

        $kororiOrderLimit = $this->kororiOrderSearchLimit($kororiSearchLimit);
        $kororiOrderCandidateLimit = $this->proportionalCandidateLimit(
            $kororiCandidateLimit,
            $kororiOrderLimit,
            $kororiSearchLimit
        );
        $kororiMessages = $kororiOrderLimit > 0
            ? $this->gmail->searchMessages($this->gmailSearchQuery(
                (string) ($this->config['korori_mail_order_subject'] ?? 'おむすびランチ ご注文・お支払いのご案内'),
                (string) ($this->config['korori_mail_order_from'] ?? 'createone.vn@gmail.com')
            ), $kororiOrderCandidateLimit)
            : [];
        $this->logger->info(self::KORORI_SHOP . '注文メール検索候補件数: ' . count($kororiMessages));
        $kororiOrderUsed = $this->processMessageCandidates(
            $kororiMessages,
            $kororiOrderLimit,
            fn (string $messageId): string => $this->processOrderWithoutTicket($messageId, self::KORORI_SHOP),
            self::KORORI_SHOP . '注文メール処理失敗',
            'order_confirmation',
            $summary
        );

        $kororiReceiptLimit = $kororiSearchLimit - $kororiOrderUsed;
        $kororiReceiptCandidateLimit = max(0, $kororiCandidateLimit - count($kororiMessages));
        $kororiReceipts = $kororiReceiptLimit > 0 && $kororiReceiptCandidateLimit > 0
            ? $this->gmail->searchMessages($this->gmailSearchQuery(
                'おむすびランチ お支払い確認のお知らせ',
                (string) ($this->config['korori_mail_order_from'] ?? 'createone.vn@gmail.com')
            ), $kororiReceiptCandidateLimit)
            : [];
        $this->logger->info(self::KORORI_SHOP . '支払い確認メール検索候補件数: ' . count($kororiReceipts));
        $this->processMessageCandidates(
            $kororiReceipts,
            $kororiReceiptLimit,
            fn (string $messageId): string => $this->processKororiReceiptConfirmation($messageId),
            self::KORORI_SHOP . '支払い確認メール処理失敗',
            'receipt',
            $summary
        );

        $this->logger->info('初期レコード作成件数: ' . $summary['initial_created']);
        $this->logger->info('注文確認メール処理成功件数: ' . $summary['order_confirmation_success']);
        $this->logger->info('注文確認メールスキップ件数: ' . $summary['order_confirmation_skipped']);
        $this->logger->info('注文確認メールラベル付与件数: ' . $summary['order_confirmation_labeled']);
        $this->logger->info('注文受付メール処理成功件数: ' . $summary['receipt_success']);
        $this->logger->info('注文受付メールスキップ件数: ' . $summary['receipt_skipped']);
        $this->logger->info('注文受付メールラベル付与件数: ' . $summary['receipt_labeled']);
        $this->logger->info('認証拒否メールラベル付与件数: ' . $summary['rejected_labeled']);
        $rejected = $summary['rejected_labeled'] + $summary['rejected_label_failures'];
        if ($rejected > 0) {
            $summary['error_details'][] = "送信元認証で拒否: {$rejected}件（隔離済み: {$summary['rejected_labeled']}件、ラベル付与失敗: {$summary['rejected_label_failures']}件）。個別の理由はバッチログを確認してください。";
        }
        $this->logger->info('エラー件数: ' . $summary['errors']);
        $summary['recent_orders'] = $this->recentOrders(5);

        return $summary;
    }

    private function ensureInitialRecords(): int
    {
        $created = 0;
        $today = new DateTimeImmutable('today');
        $days = (int) $this->config['initial_record_days'];

        for ($i = 0; $i <= $days; $i++) {
            $date = $today->modify("+{$i} days");
            $dateText = $date->format('Y-m-d');
            if ($this->notion->findOrderByDate($dateText) !== null) {
                continue;
            }

            $weekday = $this->weekday($date);
            $status = in_array($weekday, ['土', '日'], true) ? '利用しない' : '未注文';
            $this->notion->createInitialOrder($dateText, $weekday, $status);
            $created++;
            $this->logger->info("初期レコード作成: date={$dateText}, weekday={$weekday}, status={$status}");
        }

        return $created;
    }

    private function gmailSearchQuery(string $subject, string $from = ''): string
    {
        $terms = [];
        $fromAddresses = array_values(array_filter(
            array_map('trim', preg_split('/[|｜]/u', $from) ?: []),
            static fn (string $address): bool => $address !== ''
        ));
        if (count($fromAddresses) === 1) {
            $terms[] = 'from:' . $fromAddresses[0];
        } elseif ($fromAddresses !== []) {
            $terms[] = '{from:' . implode(' from:', $fromAddresses) . '}';
        }
        $terms[] = 'subject:"' . str_replace('"', '\\"', $subject) . '"';
        $terms[] = sprintf('newer_than:%dd', (int) $this->config['lookback_days']);
        $processedLabelName = trim((string) ($this->config['gmail_processed_label_name'] ?? ''));
        if ($processedLabelName !== '') {
            $terms[] = '-label:"' . str_replace('"', '\\"', $processedLabelName) . '"';
        }
        $rejectedLabelName = trim((string) ($this->config['gmail_rejected_label_name'] ?? 'order-lunch-status-rejected'));
        if ($rejectedLabelName === '') {
            throw new RuntimeException('Gmail認証拒否ラベル名が未設定です');
        }
        $terms[] = '-label:"' . str_replace('"', '\\"', $rejectedLabelName) . '"';

        return implode(' ', $terms);
    }

    /**
     * @return array{int, int, int}
     */
    private function mailSearchLimits(int $budget): array
    {
        if ($budget < 1) {
            return [0, 0, 0];
        }

        $limits = array_fill(0, 3, intdiv($budget, 3));
        $remainder = $budget % 3;
        if ($remainder === 0) {
            return $limits;
        }
        $path = (string) ($this->config['gmail_receipt_turn_path'] ?? '');
        if ($path === '') {
            throw new RuntimeException('メール検索順の状態ファイルが未設定です');
        }

        $next = 'kimura';
        if (is_file($path)) {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException("メール検索順の状態ファイルを読み込めません: {$path}");
            }
            $next = trim($contents);
        }

        $shops = ['matsuya', 'kimura', 'korori'];
        $index = array_search($next, $shops, true);
        $index = $index === false ? 1 : $index;
        for ($i = 0; $i < $remainder; $i++) {
            $limits[$index]++;
            $index = ($index + 1) % 3;
        }
        if (file_put_contents($path, $shops[$index], LOCK_EX) === false) {
            throw new RuntimeException("メール検索順の状態ファイルを更新できません: {$path}");
        }

        return $limits;
    }

    /**
     * @param array{int, int, int} $workLimits
     * @return array{int, int, int}
     */
    private function candidateSearchLimits(array $workLimits): array
    {
        $workBudget = array_sum($workLimits);
        if ($workBudget < 1) {
            return [0, 0, 0];
        }

        $defaultCandidateBudget = min($workBudget * 10, 10000);
        $candidateBudget = min(10000, (int) ($this->config['gmail_max_candidates_per_run'] ?? $defaultCandidateBudget));
        if ($candidateBudget <= $workBudget) {
            throw new RuntimeException('Gmail検索候補件数の上限は処理件数の上限より大きくしてください');
        }

        $limits = [];
        foreach ($workLimits as $workLimit) {
            $limits[] = intdiv($candidateBudget * $workLimit, $workBudget);
        }

        $remainder = $candidateBudget - array_sum($limits);
        foreach ($workLimits as $index => $workLimit) {
            if ($workLimit > 0 && $remainder > 0) {
                $limits[$index]++;
                $remainder--;
            }
        }

        return $limits;
    }

    private function proportionalCandidateLimit(int $candidateBudget, int $workLimit, int $workBudget): int
    {
        if ($candidateBudget < 1 || $workLimit < 1 || $workBudget < 1) {
            return 0;
        }

        return intdiv($candidateBudget * $workLimit + $workBudget - 1, $workBudget);
    }

    private function kororiOrderSearchLimit(int $budget): int
    {
        if ($budget !== 1) {
            return intdiv($budget + 1, 2);
        }
        $path = (string) ($this->config['gmail_receipt_turn_path'] ?? '');
        if ($path === '') {
            throw new RuntimeException('メール検索順の状態ファイルが未設定です');
        }
        $path .= '.korori.state';
        $next = is_file($path) ? file_get_contents($path) : 'order';
        if ($next === false) {
            throw new RuntimeException("メール検索順の状態ファイルを読み込めません: {$path}");
        }
        $isOrderTurn = trim($next) !== 'receipt';
        if (file_put_contents($path, $isOrderTurn ? 'receipt' : 'order', LOCK_EX) === false) {
            throw new RuntimeException("メール検索順の状態ファイルを更新できません: {$path}");
        }

        return $isOrderTurn ? 1 : 0;
    }

    private function labelProcessedMessage(string $messageId): bool
    {
        $labelName = trim((string) ($this->config['gmail_processed_label_name'] ?? ''));
        if ($labelName === '') {
            return false;
        }

        $this->gmail->addLabel($messageId, $labelName);
        $this->logger->info("Gmail処理済みラベル付与: label={$labelName}, message_id={$messageId}");

        return true;
    }

    /**
     * @param list<array{id:string,threadId:string}> $messages
     * @param callable(string):string $processor
     * @param array<string, mixed> $summary
     */
    private function processMessageCandidates(
        array $messages,
        int $workLimit,
        callable $processor,
        string $errorPrefix,
        string $summaryPrefix,
        array &$summary
    ): int {
        $used = 0;
        foreach ($messages as $messageRef) {
            if ($used >= $workLimit) {
                break;
            }

            try {
                $result = $processor($messageRef['id']);
                $summary[$summaryPrefix . ($result === 'success' ? '_success' : '_skipped')]++;
                if ($this->labelProcessedMessage($messageRef['id'])) {
                    $summary[$summaryPrefix . '_labeled']++;
                }
            } catch (GmailMessageRejectedException $e) {
                $this->recordRejectedMessage($messageRef['id'], $errorPrefix, $e, $summary);
                continue;
            } catch (Throwable $e) {
                $this->recordError(
                    "{$errorPrefix}: message_id={$messageRef['id']}, {$e->getMessage()}",
                    $summary
                );
            }

            $used++;
            $summary[$summaryPrefix . '_found']++;
        }

        return $used;
    }

    /** @param array<string, mixed> $summary */
    private function recordRejectedMessage(
        string $messageId,
        string $errorPrefix,
        GmailMessageRejectedException $exception,
        array &$summary
    ): void {
        $summary['errors']++;
        $this->logger->error("{$errorPrefix}: message_id={$messageId}, {$exception->getMessage()}");

        $labelName = trim((string) ($this->config['gmail_rejected_label_name'] ?? 'order-lunch-status-rejected'));
        try {
            if ($labelName === '') {
                throw new RuntimeException('Gmail認証拒否ラベル名が未設定です');
            }
            $this->gmail->addLabel($messageId, $labelName);
            $summary['rejected_labeled']++;
            $this->logger->warn("Gmail認証拒否ラベル付与: label={$labelName}, message_id={$messageId}");
        } catch (Throwable $e) {
            $error = "Gmail認証拒否ラベル付与失敗: message_id={$messageId}, {$e->getMessage()}";
            $summary['errors']++;
            $summary['rejected_label_failures']++;
            $this->logger->error($error);
            if ($summary['rejected_label_failures'] === 1) {
                $summary['error_details'][] = $error;
            }
        }
    }

    /** @param array<string, mixed> $summary */
    private function recordError(string $errorDetail, array &$summary): void
    {
        $summary['errors']++;
        $summary['error_details'][] = $errorDetail;
        $this->logger->error($errorDetail);
    }

    private function processOrderConfirmation(string $messageId): string
    {
        $message = $this->gmail->getMessage($messageId);
        $this->messageAuthenticator->assertAuthentic($message, (string) $this->config['matsuya_mail_order_from']);
        $order = $this->parser->parseOrderConfirmation($message);
        if ($order['warn_previous_year']) {
            $this->logger->warn("注文確認メールの日付が前年の可能性があります: date={$order['date']}, message_id={$messageId}");
        }
        $url = $this->gmail->messageUrl($messageId);

        $page = $this->notion->findOrderByDate($order['date']);
        if ($page === null) {
            throw new RuntimeException("更新対象の日付レコードがありません: date={$order['date']}");
        }

        $status = $this->selectName($page, '状況');
        if (in_array($status, ['注文済', '受付済'], true)) {
            if ($this->selectName($page, 'お店') !== $this->config['shop_name'] || $this->urlValue($page, '注文確認メール') !== $url) {
                throw new RuntimeException("同日の注文が既に登録されています: date={$order['date']}, status={$status}");
            }
            if ($status === '受付済' && $this->urlValue($page, '受付確認メール') === $url) {
                $this->logger->info("既に処理済みのためスキップ: date={$order['date']}, status={$status}");
                return 'skipped';
            }
        }
        if (!in_array($status, ['利用しない', '未注文', '注文済', '受付済', null], true)) {
            $this->logger->warn("想定外の状況を更新します: date={$order['date']}, current_status={$status}");
        }

        $ticket = $this->notion->findTicketByNumber($order['ticket_no']);
        if ($ticket === null || empty($ticket['id'])) {
            throw new RuntimeException("該当するチケットが見つかりません: ticket_no={$order['ticket_no']}, order_date={$order['date']}");
        }

        $date = new DateTimeImmutable($order['date']);
        $properties = [
            '品名' => ['title' => [['text' => ['content' => $order['item_name']]]]],
            '日付' => ['date' => ['start' => $order['date']]],
            '曜日' => ['select' => ['name' => $this->weekday($date)]],
            '状況' => ['select' => ['name' => '受付済']],
            'サイズ' => ['select' => ['name' => $order['size']]],
            'お店' => ['select' => ['name' => $this->config['shop_name']]],
            '備考' => ['rich_text' => $order['note'] === '' ? [] : [['text' => ['content' => $order['note']]]]],
            '注文確認メール' => ['url' => $url],
            '受付確認メール' => ['url' => $url],
            'お弁当チケット' => ['relation' => [['id' => (string) $ticket['id']]]],
        ];
        $mappedProperties = $this->mappedProperties(
            $this->config['mail_notion_property_mappings'] ?? [],
            $order['mapped_fields'] ?? []
        );
        foreach ($mappedProperties as $property => $payload) {
            if (!array_key_exists($property, $properties)) {
                $properties[$property] = $payload;
            }
        }

        $this->notion->updateOrder((string) $page['id'], $properties);

        $this->logger->info("注文確認メール処理成功: date={$order['date']}, ticket_no={$order['ticket_no']}, message_id={$messageId}");

        return 'success';
    }

    private function processOrderWithoutTicket(string $messageId, string $shop): string
    {
        $message = $this->gmail->getMessage($messageId);
        if ($shop === self::KORORI_SHOP) {
            $this->messageAuthenticator->assertAuthentic($message, (string) $this->config['korori_mail_order_from']);
            $order = $this->parser->parseKororiOrderConfirmation($message);
            $targetStatus = '注文済';
        } else {
            $this->messageAuthenticator->assertAuthentic($message, (string) $this->config['ramen_kimura_mail_order_from']);
            $order = $this->parser->parseKimuraOrderConfirmation($message);
            $targetStatus = '受付済';
        }
        $url = $this->gmail->messageUrl($messageId);
        $caption = $shop . " QRコード (Gmail: {$messageId})";

        $page = $this->notion->findOrderByDate($order['date']);
        if ($page === null || empty($page['id'])) {
            throw new RuntimeException("更新対象の日付レコードがありません: date={$order['date']}");
        }

        $pageId = (string) $page['id'];
        $status = $this->selectName($page, '状況');
        if (in_array($status, ['注文済', '受付済'], true)) {
            if ($this->selectName($page, 'お店') !== $shop || $this->urlValue($page, '注文確認メール') !== $url) {
                throw new RuntimeException("同日の注文が既に登録されています: date={$order['date']}, status={$status}");
            }
            if ($targetStatus === '注文済' || ($status === '受付済' && $this->urlValue($page, '受付確認メール') === $url)) {
                $this->logger->info($shop . "注文は既に処理済みのためスキップ: date={$order['date']}");
                return 'skipped';
            }
        }

        $qrImage = $this->gmail->extractQrImage($messageId, $message);
        if ($qrImage === null) {
            $this->logger->warn($shop . "メールにQR画像がないため画像追加をスキップ: message_id={$messageId}");
        } elseif (isset($qrImage['url'])) {
            $this->notion->appendExternalImageIfMissing($pageId, $qrImage['url'], $caption);
        } else {
            $this->notion->appendImageIfMissing($pageId, $qrImage['data'], $qrImage['mime_type'], $caption);
        }

        $date = new DateTimeImmutable($order['date']);
        $properties = [
            '品名' => ['title' => [['text' => ['content' => $order['item_name']]]]],
            '日付' => ['date' => ['start' => $order['date']]],
            '曜日' => ['select' => ['name' => $this->weekday($date)]],
            '状況' => ['select' => ['name' => $targetStatus]],
            'お店' => ['select' => ['name' => $shop]],
            '備考' => ['rich_text' => [['text' => ['content' => $order['note']]]]],
            '注文確認メール' => ['url' => $url],
        ];
        if ($targetStatus === '受付済') {
            $properties['受付確認メール'] = ['url' => $url];
        }
        $this->notion->updateOrder($pageId, $properties);

        $this->logger->info($shop . "注文メール処理成功: date={$order['date']}, status={$targetStatus}, message_id={$messageId}");

        return 'success';
    }

    private function processKororiReceiptConfirmation(string $messageId): string
    {
        $message = $this->gmail->getMessage($messageId);
        $this->messageAuthenticator->assertAuthentic($message, (string) $this->config['korori_mail_order_from']);
        $receipt = $this->parser->parseKororiReceiptConfirmation($message);
        $page = $this->notion->findOrderByDate($receipt['date']);
        if ($page === null || empty($page['id'])) {
            throw new RuntimeException("更新対象の日付レコードがありません: date={$receipt['date']}");
        }
        if ($this->selectName($page, 'お店') !== self::KORORI_SHOP
            || preg_match('/(?:^|、)注文番号: (M\d{6}-\d+)(?=、|$)/u', $this->richTextValue($page, '備考'), $orderNo) !== 1
            || $orderNo[1] !== $receipt['order_no']) {
            throw new RuntimeException("一致するおむすび屋KORORIの注文がありません: date={$receipt['date']}, order_no={$receipt['order_no']}");
        }

        $url = $this->gmail->messageUrl($messageId);
        $status = $this->selectName($page, '状況');
        if ($status === '受付済' && $this->urlValue($page, '受付確認メール') === $url) {
            $this->logger->info(self::KORORI_SHOP . "支払い確認は既に処理済みのためスキップ: date={$receipt['date']}");
            return 'skipped';
        }
        if ($status !== '注文済') {
            throw new RuntimeException("注文済ではないため受付済に更新できません: date={$receipt['date']}, status={$status}");
        }

        $this->notion->updateOrder((string) $page['id'], [
            '状況' => ['select' => ['name' => '受付済']],
            '受付確認メール' => ['url' => $url],
        ]);
        $this->logger->info(self::KORORI_SHOP . "支払い確認メール処理成功: date={$receipt['date']}, order_no={$receipt['order_no']}, message_id={$messageId}");

        return 'success';
    }

    /**
     * @return list<array{date:string,weekday:string,status:string,shop:string,item_name:string,size:string,note:string}>
     */
    private function recentOrders(int $days): array
    {
        $today = new DateTimeImmutable('today');
        $endDate = $today->modify("+{$days} days")->format('Y-m-d');
        $pages = $this->notion->findOrdersByDateRange($today->format('Y-m-d'), $endDate);
        $pagesByDate = [];
        foreach ($pages as $page) {
            $date = $this->dateValue($page, '日付');
            if ($date !== null) {
                $pagesByDate[$date] = $page;
            }
        }

        $orders = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $today->modify("+{$i} days");
            $dateText = $date->format('Y-m-d');
            $page = $pagesByDate[$dateText] ?? null;
            $orders[] = [
                'date' => $dateText,
                'weekday' => $this->weekday($date),
                'status' => is_array($page) ? ($this->selectName($page, '状況') ?? '未設定') : '未登録',
                'shop' => is_array($page) ? ($this->selectName($page, 'お店') ?? '') : '',
                'item_name' => is_array($page) ? $this->titleValue($page, '品名') : '',
                'size' => is_array($page) ? ($this->selectName($page, 'サイズ') ?? '') : '',
                'note' => is_array($page) ? $this->richTextValue($page, '備考') : '',
            ];
        }

        return $orders;
    }

    private function weekday(DateTimeImmutable $date): string
    {
        return self::WEEKDAYS[(int) $date->format('w')];
    }

    private function mappedProperties(array $mappings, array $fields): array
    {
        $properties = [];
        foreach ($mappings as $mapping) {
            $key = (string) ($mapping['key'] ?? '');
            $property = trim((string) ($mapping['notion_property'] ?? ''));
            $type = strtolower(trim((string) ($mapping['notion_type'] ?? 'rich_text')));
            $value = trim((string) ($fields[$key] ?? ''));
            if ($property === '' || $value === '') {
                continue;
            }

            $properties[$property] = $this->propertyPayload($type, $value);
        }

        return $properties;
    }

    private function propertyPayload(string $type, string $value): array
    {
        return match ($type) {
            'title' => ['title' => [['text' => ['content' => $value]]]],
            'select' => ['select' => ['name' => $value]],
            'url' => ['url' => $value],
            'number' => ['number' => $this->numberValue($value)],
            'checkbox' => ['checkbox' => in_array(strtolower($value), ['1', 'true', 'yes', 'on', 'checked', 'はい', 'あり'], true)],
            default => ['rich_text' => [['text' => ['content' => $value]]]],
        };
    }

    private function numberValue(string $value): int|float
    {
        $normalized = str_replace(',', '', mb_convert_kana($value, 'n', 'UTF-8'));
        if (!is_numeric($normalized)) {
            throw new RuntimeException("Notion number propertyに変換できません: {$value}");
        }

        $number = (float) $normalized;
        return floor($number) === $number ? (int) $number : $number;
    }

    private function selectName(array $page, string $property): ?string
    {
        return $page['properties'][$property]['select']['name'] ?? null;
    }

    private function dateValue(array $page, string $property): ?string
    {
        $value = $page['properties'][$property]['date']['start'] ?? null;
        if (!is_string($value)) {
            return null;
        }

        return substr($value, 0, 10);
    }

    private function titleValue(array $page, string $property): string
    {
        $value = '';
        foreach (($page['properties'][$property]['title'] ?? []) as $text) {
            $value .= $text['plain_text'] ?? $text['text']['content'] ?? '';
        }

        return $value;
    }

    private function richTextValue(array $page, string $property): string
    {
        $value = '';
        foreach (($page['properties'][$property]['rich_text'] ?? []) as $text) {
            $value .= $text['plain_text'] ?? $text['text']['content'] ?? '';
        }

        return $value;
    }

    private function urlValue(array $page, string $property): ?string
    {
        return $page['properties'][$property]['url'] ?? null;
    }
}
