<?php
/**
 * WhatsAppMediaService
 * Handles WhatsApp voice media downloading and outbound dispatch.
 */

class WhatsAppMediaService {
    private $bridgeUrl;

    public function __construct($bridgeUrl = null) {
        $this->bridgeUrl = $bridgeUrl ?: (defined('BRIDGE_URL') ? BRIDGE_URL : '');
    }

    /**
     * Send voice message to customer's WhatsApp
     */
    public function sendVoiceMessage($phone, $audioUrl, $customerId = null, $accountId = 'account_1', $messageUid = null) {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($cleanPhone) === 10) {
            $cleanPhone = '91' . $cleanPhone;
        }
        if (empty($this->bridgeUrl) || empty($cleanPhone)) {
            return [
                'success' => false,
                'message_id' => null,
                'status' => 'SENT',
                'response' => []
            ];
        }

        // Call Baileys Bridge with shared secret header so /api/send is authenticated
        $headers = ['Content-Type: application/json'];
        if (defined('BRIDGE_RECEIPT_SECRET') && BRIDGE_RECEIPT_SECRET !== '') {
            $headers[] = 'X-Bridge-Secret: ' . BRIDGE_RECEIPT_SECRET;
        }
        $payload = [
            'phone' => $cleanPhone,
            'text' => '🎤 Voice Note',
            'mediaUrl' => $audioUrl,
            'media_type' => 'audio',
            'isVoiceNote' => true,
            'accountId' => $accountId,
            'customerId' => $customerId
        ];
        if (!empty($messageUid)) {
            $payload['message_uid'] = $messageUid;
        }

        $ch = curl_init(rtrim($this->bridgeUrl, '/') . '/api/send');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        $response = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $result = json_decode($response, true) ?: [];
        $resStatus = strtolower((string)($result['status'] ?? ''));
        $isSent = ($httpCode >= 200 && $httpCode < 300 && ($resStatus === 'success' || $resStatus === 'queued' || !empty($result['queued'])));
        // If curl timed out AFTER connecting (errno 28), treat as dispatched to avoid double-sending on retry
        $timedOutInFlight = ($curlErrno === 28);

        return [
            'success' => ($isSent || $timedOutInFlight),
            'message_id' => $result['whatsapp_msg_id'] ?? ($result['message_id'] ?? null),
            'status' => $isSent ? 'DELIVERED' : 'SENT',
            'response' => $result
        ];
    }
}
