<?php
declare(strict_types=1);

class WhatsAppApiException extends RuntimeException
{
    public int $statusCode;
    public mixed $details;

    public function __construct(string $message, int $statusCode = 500, mixed $details = null)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->details = $details;
    }
}

class WhatsAppService
{
    /**
     * Reads required Meta WhatsApp Cloud API credentials from environment variables.
     *
     * @return array{accessToken: string, phoneNumberId: string, graphApiVersion: string}
     */
    private function getConfig(): array
    {
        $accessToken = envValue('WHATSAPP_ACCESS_TOKEN');
        $phoneNumberId = envValue('WHATSAPP_PHONE_NUMBER_ID');
        $graphApiVersion = envValue('GRAPH_API_VERSION', 'v22.0');

        $missing = [];
        if ($accessToken === null) {
            $missing[] = 'WHATSAPP_ACCESS_TOKEN';
        }
        if ($phoneNumberId === null) {
            $missing[] = 'WHATSAPP_PHONE_NUMBER_ID';
        }

        if (!empty($missing)) {
            throw new WhatsAppApiException(
                'Missing required environment variables: ' . implode(', ', $missing),
                500
            );
        }

        return [
            'accessToken' => $accessToken,
            'phoneNumberId' => $phoneNumberId,
            'graphApiVersion' => $graphApiVersion,
        ];
    }

    /**
     * Verifies Meta's X-Hub-Signature-256 header against the raw request body
     * using HMAC-SHA256 and timing-safe comparison.
     */
    public function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, ?string $appSecret): bool
    {
        if ($signatureHeader === null || $appSecret === null || $appSecret === '') {
            return false;
        }

        if (!str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expectedSignature = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);
        return hash_equals($expectedSignature, $signatureHeader);
    }

    /**
     * Sends a plain text WhatsApp message via Meta Graph API.
     */
    public function sendTextMessage(string $to, string $text, bool $previewUrl = false): array
    {
        return $this->postToMessagesEndpoint([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => $previewUrl,
                'body' => $text,
            ],
        ]);
    }

    /**
     * Sends a pre-approved WhatsApp template message (e.g., order confirmation).
     */
    public function sendTemplateMessage(
        string $to,
        string $templateName,
        string $languageCode = 'en_US',
        array $components = []
    ): array {
        $template = [
            'name' => $templateName,
            'language' => ['code' => $languageCode],
        ];

        if (!empty($components)) {
            $template['components'] = $components;
        }

        return $this->postToMessagesEndpoint([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /**
     * Executes an HTTPS POST request to Meta's /{version}/{phone-number-id}/messages endpoint.
     */
    private function postToMessagesEndpoint(array $payload): array
    {
        $config = $this->getConfig();
        $url = sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            $config['graphApiVersion'],
            $config['phoneNumberId']
        );

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $ch = curl_init($url);
        if ($ch === false) {
            throw new WhatsAppApiException('Failed to initialize cURL request.', 500);
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $config['accessToken'],
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => $jsonPayload,
        ]);

        $responseBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($responseBody === false) {
            throw new WhatsAppApiException('Failed to reach Meta Graph API: ' . $curlError, 502);
        }

        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            $decoded = ['raw' => $responseBody];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $metaMessage = $decoded['error']['message'] ?? "Meta Graph API returned HTTP {$httpCode}";
            $statusCode = ($httpCode >= 400 && $httpCode < 500) ? 400 : 502;
            throw new WhatsAppApiException($metaMessage, $statusCode, $decoded['error'] ?? $decoded);
        }

        return $decoded;
    }
}
