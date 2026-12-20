<?php
declare(strict_types=1);

class WhatsAppController
{
    private WhatsAppService $whatsappService;

    public function __construct(WhatsAppService $whatsappService)
    {
        $this->whatsappService = $whatsappService;
    }

    /**
     * GET /webhook/whatsapp
     * Handles Meta Webhook verification challenge.
     * Note: PHP converts dots in query parameter names (hub.mode -> hub_mode).
     */
    public function verifyWebhook(): void
    {
        $mode = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? null;
        $token = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? null;
        $challenge = $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? null;

        $expectedToken = envValue('WHATSAPP_VERIFY_TOKEN');
        if ($expectedToken === null) {
            error_log('[Webhook] WHATSAPP_VERIFY_TOKEN is not configured.');
            $this->jsonResponse(500, ['error' => 'Webhook verification token is not configured.']);
            return;
        }

        if (
            $mode === 'subscribe'
            && is_string($challenge)
            && is_string($token)
            && hash_equals($expectedToken, $token)
        ) {
            error_log('[Webhook] Verification succeeded.');
            http_response_code(200);
            header('Content-Type: text/plain; charset=utf-8');
            echo $challenge;
            return;
        }

        error_log('[Webhook] Verification failed: invalid mode or verify token.');
        $this->jsonResponse(403, ['error' => 'Webhook verification failed.']);
    }

    /**
     * POST /webhook/whatsapp
     * Receives incoming WhatsApp messages and message status updates.
     * Verifies X-Hub-Signature-256 against the raw request body.
     */
    public function handleWebhookEvent(string $rawBody): void
    {
        $appSecret = envValue('META_APP_SECRET');
        if ($appSecret === null) {
            error_log('[Webhook] META_APP_SECRET is not configured.');
            $this->jsonResponse(500, ['error' => 'Webhook app secret is not configured.']);
            return;
        }

        $signatureHeader = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null;
        if (!$this->whatsappService->verifyWebhookSignature($rawBody, $signatureHeader, $appSecret)) {
            error_log('[Webhook] Rejected event: missing or invalid X-Hub-Signature-256.');
            $this->jsonResponse(401, ['error' => 'Invalid webhook signature.']);
            return;
        }

        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            $this->jsonResponse(400, ['error' => 'Invalid JSON request body.']);
            return;
        }

        if (($body['object'] ?? null) !== 'whatsapp_business_account') {
            error_log('[Webhook] Ignored non-WhatsApp webhook payload.');
            $this->jsonResponse(404, ['error' => 'Unsupported webhook object.']);
            return;
        }

        $entries = is_array($body['entry'] ?? null) ? $body['entry'] : [];
        foreach ($entries as $entry) {
            $changes = is_array($entry['changes'] ?? null) ? $entry['changes'] : [];
            foreach ($changes as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];

                // 1. Incoming customer messages
                if (is_array($value['messages'] ?? null)) {
                    foreach ($value['messages'] as $message) {
                        error_log('[Webhook] Incoming message: ' . json_encode([
                            'id' => $message['id'] ?? null,
                            'from' => $message['from'] ?? null,
                            'type' => $message['type'] ?? null,
                            'timestamp' => $message['timestamp'] ?? null,
                            'text' => ($message['type'] ?? null) === 'text' ? ($message['text']['body'] ?? null) : null,
                        ]));
                        // TODO: Integrate with SACASAI e-commerce order/support workflows here
                    }
                }

                // 2. Message delivery/read/failed status updates
                if (is_array($value['statuses'] ?? null)) {
                    foreach ($value['statuses'] as $status) {
                        error_log('[Webhook] Message status update: ' . json_encode([
                            'id' => $status['id'] ?? null,
                            'recipientId' => $status['recipient_id'] ?? null,
                            'status' => $status['status'] ?? null,
                            'timestamp' => $status['timestamp'] ?? null,
                            'errors' => $status['errors'] ?? null,
                        ]));
                    }
                }
            }
        }

        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'EVENT_RECEIVED';
    }

    /**
     * POST /api/whatsapp/send-message
     * Validates input and sends a WhatsApp text or template message via Meta Cloud API.
     */
    public function sendMessage(string $rawBody): void
    {
        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            $this->jsonResponse(400, ['error' => 'Invalid JSON request body.']);
            return;
        }

        $normalizedTo = $this->normalizePhoneNumber($body['to'] ?? null);
        if ($normalizedTo === null) {
            $this->jsonResponse(400, [
                'error' => 'Invalid or missing "to" phone number. Provide an international number (7-15 digits, optional leading "+").',
            ]);
            return;
        }

        $type = $body['type'] ?? 'text';

        if ($type === 'text') {
            $bodyText = $body['text'] ?? $body['message'] ?? null;
            if (!is_string($bodyText) || trim($bodyText) === '') {
                $this->jsonResponse(400, ['error' => 'Missing or empty "text" message body.']);
                return;
            }
            if (mb_strlen($bodyText, 'UTF-8') > 4096) {
                $this->jsonResponse(400, [
                    'error' => 'Message "text" exceeds Meta WhatsApp maximum length of 4096 characters.',
                ]);
                return;
            }

            $previewUrl = (bool) ($body['previewUrl'] ?? false);
            $data = $this->whatsappService->sendTextMessage($normalizedTo, trim($bodyText), $previewUrl);

            error_log('[API] Text message queued via Meta Cloud API: ' . json_encode([
                'to' => $normalizedTo,
                'messageId' => $data['messages'][0]['id'] ?? null,
            ]));

            $this->jsonResponse(200, ['success' => true, 'data' => $data]);
            return;
        }

        if ($type === 'template') {
            $templateName = $body['templateName'] ?? null;
            if (!is_string($templateName) || trim($templateName) === '') {
                $this->jsonResponse(400, ['error' => 'Missing or empty "templateName" for template message.']);
                return;
            }

            $components = $body['components'] ?? [];
            if (!is_array($components)) {
                $this->jsonResponse(400, ['error' => '"components" must be an array when provided.']);
                return;
            }

            $languageCode = (is_string($body['languageCode'] ?? null) && trim($body['languageCode']) !== '')
                ? trim($body['languageCode'])
                : 'en_US';

            $data = $this->whatsappService->sendTemplateMessage(
                $normalizedTo,
                trim($templateName),
                $languageCode,
                $components
            );

            error_log('[API] Template message queued via Meta Cloud API: ' . json_encode([
                'to' => $normalizedTo,
                'templateName' => trim($templateName),
                'messageId' => $data['messages'][0]['id'] ?? null,
            ]));

            $this->jsonResponse(200, ['success' => true, 'data' => $data]);
            return;
        }

        $this->jsonResponse(400, [
            'error' => 'Unsupported "type". Supported values are "text" and "template".',
        ]);
    }

    /**
     * Normalizes and validates an international E.164 phone number (7-15 digits).
     */
    private function normalizePhoneNumber(mixed $rawPhone): ?string
    {
        if (!is_string($rawPhone)) {
            return null;
        }

        $trimmed = trim($rawPhone);
        if (preg_match('/^\+?[1-9]\d{6,14}$/', $trimmed) !== 1) {
            return null;
        }

        return str_starts_with($trimmed, '+') ? substr($trimmed, 1) : $trimmed;
    }

    private function jsonResponse(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
