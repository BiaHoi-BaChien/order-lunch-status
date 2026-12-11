<?php

declare(strict_types=1);

require_once __DIR__ . '/PrivateJsonFile.php';

final class GmailClient
{
    private ?string $accessToken = null;
    /** @var array<string, string> */
    private array $labelIdsByName = [];

    public function __construct(
        private readonly string $userId,
        private readonly string $credentialsPath,
        private readonly string $tokenPath,
        private readonly Logger $logger,
        private readonly ?string $caBundlePath = null,
        private readonly ?Closure $transport = null
    ) {
    }

    /**
     * @return array<int, array{id:string,threadId:string}>
     */
    public function searchMessages(string $query, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Gmail検索上限は1以上を指定してください');
        }

        $messages = [];
        $pageToken = null;

        do {
            $params = ['q' => $query, 'maxResults' => min(100, $limit - count($messages))];
            if ($pageToken !== null) {
                $params['pageToken'] = $pageToken;
            }

            $response = $this->request('GET', '/messages?' . http_build_query($params));
            foreach (($response['messages'] ?? []) as $message) {
                if (isset($message['id'], $message['threadId'])) {
                    $messages[] = ['id' => $message['id'], 'threadId' => $message['threadId']];
                    if (count($messages) >= $limit) {
                        break;
                    }
                }
            }

            $pageToken = $response['nextPageToken'] ?? null;
        } while ($pageToken !== null && count($messages) < $limit);

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMessage(string $messageId): array
    {
        return $this->getMessageFormat($messageId, 'full');
    }

    public function getRawMessage(string $messageId): string
    {
        $message = $this->getMessageFormat($messageId, 'raw');
        if (!is_string($message['raw'] ?? null) || $message['raw'] === '') {
            throw new RuntimeException('Gmail API応答からメール原文を取得できません');
        }
        return $this->decodeBase64Url($message['raw']);
    }

    /** @return array<string, mixed> */
    private function getMessageFormat(string $messageId, string $format): array
    {
        $message = $this->request('GET', '/messages/' . rawurlencode($messageId) . '?format=' . $format);
        if (($message['id'] ?? null) !== $messageId || $messageId === '') {
            throw new RuntimeException('Gmail API応答のメッセージIDが一致しません');
        }
        return $message;
    }

    /**
     * @return array{data:string,mime_type:string,description:string}|array{url:string,description:string}|null
     */
    public function extractQrImage(string $messageId, array $message): ?array
    {
        $images = [];
        $qrContentIds = [];
        $payload = $message['payload'] ?? null;
        if (is_array($payload)) {
            $this->collectQrContentIds($payload, $qrContentIds);
            $this->collectInlineImages($messageId, $payload, $qrContentIds, $images);
        }

        $qrImages = array_values(array_filter(
            $images,
            static fn (array $image): bool => stripos($image['description'], 'qr') !== false
        ));
        if (count($qrImages) === 1) {
            return $qrImages[0];
        }
        if (count($images) === 1) {
            return $images[0];
        }

        if (count($images) === 0) {
            return null;
        }

        throw new RuntimeException('メールのQR画像を一意に特定できません');
    }

    public function messageUrl(string $messageId): string
    {
        return "https://mail.google.com/mail/u/0/#inbox/{$messageId}";
    }

    public function addLabel(string $messageId, string $labelName): void
    {
        $labelId = $this->labelId($labelName);
        $this->request('POST', '/messages/' . rawurlencode($messageId) . '/modify', [
            'addLabelIds' => [$labelId],
            'removeLabelIds' => [],
        ]);
    }

    private function labelId(string $labelName): string
    {
        $labelName = trim($labelName);
        if ($labelName === '') {
            throw new RuntimeException('Gmailラベル名が空です');
        }

        if (isset($this->labelIdsByName[$labelName])) {
            return $this->labelIdsByName[$labelName];
        }

        $response = $this->request('GET', '/labels');
        foreach (($response['labels'] ?? []) as $label) {
            if (($label['type'] ?? null) === 'user' && ($label['name'] ?? null) === $labelName && isset($label['id'])) {
                return $this->labelIdsByName[$labelName] = (string) $label['id'];
            }
        }

        $created = $this->request('POST', '/labels', [
            'name' => $labelName,
            'labelListVisibility' => 'labelShow',
            'messageListVisibility' => 'show',
        ]);
        if (empty($created['id'])) {
            throw new RuntimeException("Gmailラベルを作成できません: {$labelName}");
        }

        $this->logger->info("Gmailラベル作成: name={$labelName}");

        return $this->labelIdsByName[$labelName] = (string) $created['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        if ($this->transport !== null) {
            $response = ($this->transport)($method, $path, $payload);
            if (!is_array($response)) {
                throw new RuntimeException('Gmailテストトランスポートの応答が不正です');
            }
            return $response;
        }

        $url = 'https://gmail.googleapis.com/gmail/v1/users/' . rawurlencode($this->userId) . $path;
        $headers = [
            'Authorization: Bearer ' . $this->getAccessToken(),
            'Accept: application/json',
        ];

        $response = $this->curlJson($method, $url, $headers, $payload);
        if ($response['status'] === 401) {
            $this->accessToken = null;
            $response = $this->curlJson($method, $url, [
                'Authorization: Bearer ' . $this->refreshAccessToken(),
                'Accept: application/json',
            ], $payload);
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new RuntimeException('Gmail APIエラー: status=' . $response['status'] . ', error=' . $this->apiErrorSummary($response['body']));
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Gmail APIレスポンスJSONの解析に失敗しました');
        }

        return $decoded;
    }

    private function getAccessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $token = $this->readJsonFile($this->tokenPath);
        if (isset($token['access_token'], $token['expires_at']) && (int) $token['expires_at'] > time() + 60) {
            return $this->accessToken = (string) $token['access_token'];
        }

        return $this->refreshAccessToken();
    }

    private function refreshAccessToken(): string
    {
        $credentials = $this->readJsonFile($this->credentialsPath);
        $token = $this->readJsonFile($this->tokenPath);
        $client = $credentials['installed'] ?? $credentials['web'] ?? $credentials;

        foreach (['client_id', 'client_secret'] as $key) {
            if (empty($client[$key])) {
                throw new RuntimeException("Gmail OAuth credentialsに {$key} がありません");
            }
        }
        if (empty($token['refresh_token'])) {
            throw new RuntimeException('gmail_token.jsonに refresh_token がありません');
        }

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $client['client_id'],
                'client_secret' => $client['client_secret'],
                'refresh_token' => $token['refresh_token'],
                'grant_type' => 'refresh_token',
            ]),
        ]);
        if ($this->caBundlePath !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caBundlePath);
        }
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($body === false || $status < 200 || $status >= 300) {
            $summary = $body === false ? $error : $this->apiErrorSummary((string) $body);
            throw new RuntimeException("Gmail API認証失敗: status={$status}, error={$summary}");
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded) || empty($decoded['access_token'])) {
            throw new RuntimeException('Gmail OAuthトークンレスポンスの解析に失敗しました');
        }

        $token['access_token'] = $decoded['access_token'];
        $token['expires_at'] = time() + (int) ($decoded['expires_in'] ?? 3600);
        $tokenJson = json_encode($token, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($tokenJson === false) {
            throw new RuntimeException('Gmail OAuthトークンJSONの生成に失敗しました');
        }
        PrivateJsonFile::write($this->tokenPath, $tokenJson);

        $this->logger->info('Gmail access_tokenを更新しました');

        return $this->accessToken = (string) $decoded['access_token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Gmail認証ファイルがありません: {$path}");
        }

        if (filesize($path) === 0) {
            throw new RuntimeException("Gmail認証ファイルが空です: {$path}。初回は php gmail_auth.php を実行してください");
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new RuntimeException("JSONファイルを解析できません: {$path}。初回は php gmail_auth.php を実行して再生成してください");
        }

        return $decoded;
    }

    /**
     * @param list<array{data?:string,mime_type?:string,url?:string,description:string}> $images
     */
    private function collectInlineImages(string $messageId, array $part, array $qrContentIds, array &$images): void
    {
        $mimeType = strtolower((string) ($part['mimeType'] ?? ''));
        if (str_starts_with($mimeType, 'image/')) {
            $data = $part['body']['data'] ?? null;
            $attachmentId = $part['body']['attachmentId'] ?? null;
            if (!is_string($data) && is_string($attachmentId) && $attachmentId !== '') {
                $attachment = $this->request(
                    'GET',
                    '/messages/' . rawurlencode($messageId) . '/attachments/' . rawurlencode($attachmentId)
                );
                $data = $attachment['data'] ?? null;
            }
            if (is_string($data) && $data !== '') {
                $contentId = strtolower(trim($this->partHeader($part, 'Content-ID'), '<> '));
                $images[] = [
                    'data' => $this->decodeBase64Url($data),
                    'mime_type' => $mimeType,
                    'description' => trim((string) ($part['filename'] ?? '') . ' ' . $contentId
                        . (in_array($contentId, $qrContentIds, true) ? ' QRコード' : '')),
                ];
            }
        } elseif ($mimeType === 'text/html' && is_string($part['body']['data'] ?? null)) {
            $this->collectHtmlImages($this->decodeBase64Url($part['body']['data']), $images);
        }

        foreach (($part['parts'] ?? []) as $child) {
            if (is_array($child)) {
                $this->collectInlineImages($messageId, $child, $qrContentIds, $images);
            }
        }
    }

    /**
     * @param list<string> $qrContentIds
     */
    private function collectQrContentIds(array $part, array &$qrContentIds): void
    {
        if (strtolower((string) ($part['mimeType'] ?? '')) === 'text/html'
            && is_string($part['body']['data'] ?? null)) {
            $document = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $document->loadHTML('<?xml encoding="UTF-8">' . $this->decodeBase64Url($part['body']['data']), LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            foreach ($document->getElementsByTagName('img') as $image) {
                $description = trim($image->getAttribute('alt') . ' ' . $image->getAttribute('title'));
                $src = (string) $image->getAttribute('src');
                if (stripos($description, 'qr') !== false && str_starts_with(strtolower($src), 'cid:')) {
                    $qrContentIds[] = strtolower(trim(substr($src, 4), '<> '));
                }
            }
        }

        foreach (($part['parts'] ?? []) as $child) {
            if (is_array($child)) {
                $this->collectQrContentIds($child, $qrContentIds);
            }
        }
    }

    /**
     * @param list<array{data?:string,mime_type?:string,url?:string,description:string}> $images
     */
    private function collectHtmlImages(string $html, array &$images): void
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ($document->getElementsByTagName('img') as $image) {
            $src = (string) $image->getAttribute('src');
            $description = trim($image->getAttribute('alt') . ' ' . $image->getAttribute('title'));
            if (preg_match('/^data:(image\/[a-z0-9.+-]+);base64,(.+)$/is', $src, $match) === 1) {
                $data = base64_decode(preg_replace('/\s+/', '', $match[2]) ?? $match[2], true);
                if ($data === false) {
                    continue;
                }
                $images[] = [
                    'data' => $data,
                    'mime_type' => strtolower($match[1]),
                    'description' => $description,
                ];
                continue;
            }

            $host = strtolower((string) parse_url($src, PHP_URL_HOST));
            if (parse_url($src, PHP_URL_SCHEME) === 'https'
                && ($host === 'img.vietqr.io' || stripos($description, 'qr') !== false)) {
                $images[] = [
                    'url' => $src,
                    'description' => trim($description . ' QRコード'),
                ];
            }
        }
    }

    private function partHeader(array $part, string $name): string
    {
        foreach (($part['headers'] ?? []) as $header) {
            if (strcasecmp((string) ($header['name'] ?? ''), $name) === 0) {
                return (string) ($header['value'] ?? '');
            }
        }

        return '';
    }

    private function decodeBase64Url(string $data): string
    {
        $normalized = strtr($data, '-_', '+/');
        $normalized .= str_repeat('=', (4 - strlen($normalized) % 4) % 4);
        $decoded = base64_decode($normalized, true);
        if ($decoded === false) {
            throw new RuntimeException('Gmailデータのデコードに失敗しました');
        }

        return $decoded;
    }

    /**
     * @return array{status:int,body:string}
     */
    private function curlJson(string $method, string $url, array $headers, ?array $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Content-Type: application/json']),
        ]);
        if ($this->caBundlePath !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caBundlePath);
        }
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($body === false) {
            throw new RuntimeException("Gmail API通信失敗: {$error}");
        }

        return ['status' => (int) $status, 'body' => (string) $body];
    }

    private function apiErrorSummary(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $error = $decoded['error'] ?? null;
            if (is_array($error)) {
                return $this->truncateErrorSummary(implode(' / ', array_filter([
                    $error['status'] ?? null,
                    $error['reason'] ?? null,
                    $error['message'] ?? null,
                ], static fn ($value): bool => is_scalar($value) && (string) $value !== '')));
            }
            if (is_scalar($error) && (string) $error !== '') {
                return $this->truncateErrorSummary((string) $error);
            }
        }

        return 'レスポンス本文はログ出力しません';
    }

    private function truncateErrorSummary(string $summary): string
    {
        $summary = trim(preg_replace('/\s+/u', ' ', $summary) ?? $summary);
        if ($summary === '') {
            return '詳細なし';
        }

        return mb_strlen($summary, 'UTF-8') > 200 ? mb_substr($summary, 0, 200, 'UTF-8') . '...' : $summary;
    }
}
