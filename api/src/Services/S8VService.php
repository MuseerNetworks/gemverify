<?php
namespace Services;

require_once __DIR__ . '/../Contracts/VerificationProviderInterface.php';
require_once __DIR__ . '/../Providers/S8VClient.php';

use Contracts\VerificationProviderInterface;
use Providers\S8VClient;

/**
 * GemVerify — S8V Provider Business Service
 *
 * Normalizes requests, sanitizes inputs, handles S8V state transitions,
 * and standardizes citizen demographic payloads.
 */
class S8VService implements VerificationProviderInterface
{
    private S8VClient $client;

    public function __construct(?S8VClient $client = null)
    {
        $this->client = $client ?? new S8VClient();
    }

    /**
     * Submit an asynchronous verification request to S8V.
     */
    public function submitAsync(string $serviceSlug, ?string $variantKey, array $formData): array
    {
        switch ($serviceSlug) {
            case 'personalization':
            case 'nin-personalization':
                return $this->submitPersonalization($formData, $variantKey);

            case 'ipe-clearance':
            case 'ipe-clearance-single':
                return $this->submitClearance($formData);

            case 'nin-validation':
            case 'vnin-validation':
                return $this->submitValidation($formData);

            default:
                return [
                    'success'                   => false,
                    'provider_accepted'         => false,
                    'ticket_id'                 => null,
                    'provider_status'           => 'rejected',
                    'provider_financial_status' => 'not_charged',
                    'safe_to_refund'            => true,
                    'requires_reconciliation'   => false,
                    'error_message'             => "Service '{$serviceSlug}' is not supported by S8V provider.",
                    'error_code'                => 'UNSUPPORTED_SERVICE',
                    'data'                      => []
                ];
        }
    }

    /**
     * Check status of an ongoing async request.
     */
    public function checkAsyncStatus(string $serviceSlug, ?string $variantKey, string $ticketId, ?string $trackingId = null): array
    {
        switch ($serviceSlug) {
            case 'personalization':
            case 'nin-personalization':
                return $this->checkPersonalizationStatus($ticketId, $trackingId);

            case 'ipe-clearance':
            case 'ipe-clearance-single':
                return $this->checkClearanceStatus($ticketId, $trackingId);

            case 'nin-validation':
            case 'vnin-validation':
                return $this->checkValidationStatus($ticketId, $trackingId);

            default:
                return [
                    'success'         => false,
                    'is_complete'     => false,
                    'is_failed'       => false,
                    'provider_status' => 'unknown',
                    'result_data'     => null,
                    'error_message'   => "Service '{$serviceSlug}' is not supported for status checks.",
                    'error_code'      => 'UNSUPPORTED_SERVICE'
                ];
        }
    }

    // ── Personalization Implementation ───────────────────────────────────────

    /**
     * 1. Submit Personalization
     * POST https://www.s8v.ng/api/personalization
     * Body: { "token": "...", "tracking_id": "...", "type": "info" }
     */
    private function submitPersonalization(array $formData, ?string $variantKey): array
    {
        $rawTracking = $formData['tracking_id'] ?? $formData['tracking'] ?? '';
        $trackingId  = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', (string)$rawTracking)));

        if (empty($trackingId)) {
            return [
                'success'                   => false,
                'provider_accepted'         => false,
                'ticket_id'                 => null,
                'provider_status'           => 'rejected',
                'provider_financial_status' => 'not_charged',
                'safe_to_refund'            => true,
                'requires_reconciliation'   => false,
                'error_message'             => 'Tracking ID is required for Personalization.',
                'error_code'                => 'MISSING_TRACKING_ID',
                'data'                      => []
            ];
        }

        $type = in_array($variantKey, ['info', 'standard', 'premium'], true) ? $variantKey : 'info';

        $payload = [
            'tracking_id' => $trackingId,
            'type'        => $type
        ];

        $res = $this->client->post('personalization', $payload);

        $respData   = is_array($res['data'] ?? null) ? $res['data'] : [];
        $httpCode   = (int)($res['http_code'] ?? 0);
        $errCode    = (string)($res['error_code'] ?? '');
        $rawAll     = json_encode($respData, JSON_UNESCAPED_SLASHES) ?: '';
        $rawMsg     = (string)($respData['message'] ?? $respData['error'] ?? $respData['reason'] ?? $res['error_message'] ?? '');
        $respStatus = strtolower(trim((string)($respData['status'] ?? '')));

        $isUnchargedRejection = (
            $httpCode === 402 ||
            $httpCode === 401 ||
            $httpCode === 403 ||
            $errCode === 'PROVIDER_INSUFFICIENT_BALANCE'
        );

        $isAmbiguousTransport = (
            $httpCode === 0 ||
            $httpCode >= 500 ||
            in_array($errCode, ['CURL_ERROR', 'INVALID_JSON'], true)
        );

        $isIpe = (
            preg_match('/\bipe\b/i', $rawMsg) ||
            preg_match('/clearance/i', $rawMsg) ||
            preg_match('/\bipe\b/i', $rawAll) ||
            preg_match('/clearance/i', $rawAll)
        );

        $isExplicitChargedFailure = (
            in_array($respStatus, ['failed', 'rejected'], true) ||
            $isIpe ||
            ($httpCode === 200 && ($respData['success'] ?? null) === false) ||
            stripos($rawMsg, 'no record') !== false ||
            stripos($rawMsg, 'not found') !== false ||
            stripos($rawMsg, 'no matching') !== false
        );

        if (!$res['success']) {
            if ($isUnchargedRejection) {
                return [
                    'success'                   => false,
                    'provider_accepted'         => false,
                    'ticket_id'                 => null,
                    'provider_status'           => 'rejected',
                    'provider_financial_status' => 'not_charged',
                    'safe_to_refund'            => true,
                    'requires_reconciliation'   => false,
                    'error_message'             => $rawMsg ?: 'Personalization submission rejected by gateway.',
                    'error_code'                => $errCode ?: 'SUBMISSION_FAILED',
                    'data'                      => $respData
                ];
            }

            if ($isAmbiguousTransport) {
                return [
                    'success'                   => false,
                    'provider_accepted'         => false,
                    'ticket_id'                 => null,
                    'provider_status'           => 'unknown',
                    'provider_financial_status' => 'unknown',
                    'safe_to_refund'            => false,
                    'requires_reconciliation'   => true,
                    'error_message'             => $rawMsg ?: 'Connection to verification service timed out. Please check status shortly.',
                    'error_code'                => $errCode ?: 'AMBIGUOUS_TIMEOUT',
                    'data'                      => $respData
                ];
            }

            if ($isExplicitChargedFailure) {
                return [
                    'success'                   => false,
                    'provider_accepted'         => false,
                    'is_failed'                 => true,
                    'ticket_id'                 => isset($respData['id']) ? (string)$respData['id'] : null,
                    'provider_status'           => 'failed',
                    'provider_financial_status' => 'charged',
                    'safe_to_refund'            => false,
                    'requires_reconciliation'   => false,
                    'error_message'             => $isIpe ? 'Tracking ID has IPE (Send for clearance).' : ($rawMsg ?: 'No matching record found for this tracking ID on identity registry.'),
                    'error_code'                => $isIpe ? 'FAILED_IPE_CLEARANCE_REQUIRED' : 'FAILED_RECORD_NOT_FOUND',
                    'data'                      => $respData
                ];
            }

            // Other 4xx errors without charged failure indicators: safe to refund
            return [
                'success'                   => false,
                'provider_accepted'         => false,
                'ticket_id'                 => null,
                'provider_status'           => 'rejected',
                'provider_financial_status' => 'not_charged',
                'safe_to_refund'            => ($httpCode >= 400 && $httpCode < 500),
                'requires_reconciliation'   => !($httpCode >= 400 && $httpCode < 500),
                'error_message'             => $rawMsg ?: 'Personalization submission rejected by gateway.',
                'error_code'                => $errCode ?: 'SUBMISSION_FAILED',
                'data'                      => $respData
            ];
        }

        if ($isExplicitChargedFailure) {
            return [
                'success'                   => false,
                'provider_accepted'         => false,
                'is_failed'                 => true,
                'ticket_id'                 => isset($respData['id']) ? (string)$respData['id'] : null,
                'provider_status'           => 'failed',
                'provider_financial_status' => 'charged',
                'safe_to_refund'            => false,
                'requires_reconciliation'   => false,
                'error_message'             => $isIpe ? 'Tracking ID has IPE (Send for clearance).' : ($rawMsg ?: 'No matching record found for this tracking ID on identity registry.'),
                'error_code'                => $isIpe ? 'FAILED_IPE_CLEARANCE_REQUIRED' : 'FAILED_RECORD_NOT_FOUND',
                'data'                      => $respData
            ];
        }

        $ticketId = $respData['id'] ?? null;
        $status   = $respStatus ?: 'in-progress';

        // S8V accepted request -> returns id and status 'In-Progress'
        return [
            'success'                   => true,
            'provider_accepted'         => true,
            'ticket_id'                 => $ticketId !== null ? (string)$ticketId : null,
            'provider_status'           => $status === 'successful' ? 'completed' : 'processing',
            'provider_financial_status' => 'charged',
            'safe_to_refund'            => false, // Cannot auto-refund full fee, job in-flight
            'requires_reconciliation'   => false,
            'error_message'             => null,
            'error_code'                => null,
            'data'                      => $respData
        ];
    }

    /**
     * 2. Check Personalization Status
     * POST https://www.s8v.ng/api/personalization/check
     * Body: { "token": "...", "id": 12345 } or { "token": "...", "tracking_id": "..." }
     */
    private function checkPersonalizationStatus(string $ticketId, ?string $trackingId = null): array
    {
        $cleanTracking = null;
        if (!empty($trackingId)) {
            if (preg_match('/(?:tracking[:=]\s*|tracking_id[:=]\s*|^)([a-zA-Z0-9]{10,25})/i', $trackingId, $m)) {
                $cleanTracking = strtoupper($m[1]);
            } else {
                $cleanTracking = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', (string)$trackingId)));
            }
            if ($cleanTracking === 'IPE') $cleanTracking = null;
        }

        $payload = [];
        if (!empty($ticketId) && is_numeric($ticketId)) {
            $payload['id'] = (int)$ticketId;
        }
        if (!empty($cleanTracking)) {
            $payload['tracking_id'] = $cleanTracking;
        }
        if (empty($payload)) {
            $payload['id'] = $ticketId;
        }

        $res = $this->client->post('personalization/check', $payload);

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $rawStatus = (string)($data['status'] ?? $res['status'] ?? '');
        $status = strtolower(trim($rawStatus));

        // Full-payload deep IPE inspection across all keys and raw serialized response
        $rawAll = json_encode($res, JSON_UNESCAPED_SLASHES) . ' ' . json_encode($data, JSON_UNESCAPED_SLASHES);
        $citizenData = (isset($data['data']) && is_array($data['data'])) ? $data['data'] : $data;

        $rawMsgParts = array_filter([
            $data['message'] ?? null, $data['reason'] ?? null, $data['comment'] ?? null,
            $data['remark'] ?? null, $data['remarks'] ?? null, $data['action'] ?? null,
            $data['response'] ?? null, $data['note'] ?? null, $data['error'] ?? null,
            $data['description'] ?? null,
            $citizenData['comment'] ?? null, $citizenData['remark'] ?? null, $citizenData['remarks'] ?? null,
            $citizenData['reason'] ?? null, $citizenData['action'] ?? null, $citizenData['message'] ?? null,
            $res['error_message'] ?? null,
        ], static fn($v) => is_string($v) && trim($v) !== '');
        $rawMsg = (string)(reset($rawMsgParts) ?: '');
        $combinedMsg = implode(' ', $rawMsgParts);

        $idNumberVal = strtoupper(trim((string)($citizenData['idNumber'] ?? $data['idNumber'] ?? $citizenData['nin'] ?? $data['nin'] ?? '')));
        $trackingVal = strtoupper(trim((string)($citizenData['tracking_id'] ?? $data['tracking_id'] ?? '')));

        $isIpe = (
            $idNumberVal === 'IPE' ||
            $trackingVal === 'IPE' ||
            $status === 'ipe' ||
            preg_match('/\bipe\b/i', $combinedMsg) ||
            preg_match('/clearance/i', $combinedMsg) ||
            preg_match('/\bipe\b/i', $rawAll) ||
            preg_match('/clearance/i', $rawAll)
        );

        // Check if provider explicitly responded with success === false and an error message, or a failed status
        $hasExplicitSuccessFalse = array_key_exists('success', $data) && $data['success'] === false;
        $isExplicitFailure = (
            $status === 'failed' ||
            $status === 'rejected' ||
            $status === 'error' ||
            (!empty($res['http_code']) && $res['http_code'] >= 400 && $res['http_code'] < 500 && $res['http_code'] !== 402) ||
            ($hasExplicitSuccessFalse && !empty($data['message']) && !in_array($status, ['processing', 'pending', 'queued', 'in-progress', 'submitted'], true))
        );

        if (!$res['success'] && !$isExplicitFailure) {
            return [
                'success'         => false,
                'is_complete'     => false,
                'is_failed'       => false,
                'provider_status' => 'processing',
                'result_data'     => null,
                'error_message'   => $res['error_message'] ?? 'Unable to retrieve status from gateway',
                'error_code'      => $res['error_code'] ?? null
            ];
        }

        // Intercept: If S8V returned IPE, it is ALWAYS a failure requiring clearance regardless of HTTP 200 or status text
        if ($isIpe) {
            return [
                'success'         => true,
                'is_complete'     => true,
                'is_failed'       => true,
                'provider_status' => 'failed',
                'result_data'     => $data,
                'error_message'   => 'Tracking ID has IPE (Send for clearance).',
                'error_code'      => 'FAILED_IPE_CLEARANCE_REQUIRED'
            ];
        }

        if ($status === 'successful' || $status === 'completed' || $status === 'success') {
            return [
                'success'         => true,
                'is_complete'     => true,
                'is_failed'       => false,
                'provider_status' => 'completed',
                'result_data'     => $citizenData,
                'error_message'   => null,
                'error_code'      => null
            ];
        }

        if ($status === 'failed' || $status === 'rejected' || $isExplicitFailure) {
            // Clean failure reason without fee notices
            $failureReason = !empty($rawMsg) ? $rawMsg : 'No matching record found for this tracking ID on identity registry.';

            // Failed: Provider penalty fee applies
            return [
                'success'         => true,
                'is_complete'     => true,
                'is_failed'       => true,
                'provider_status' => 'failed',
                'result_data'     => $data,
                'error_message'   => $failureReason,
                'error_code'      => 'FAILED_RECORD_NOT_FOUND'
            ];
        }

        // In-Progress / Pending
        return [
            'success'         => true,
            'is_complete'     => false,
            'is_failed'       => false,
            'provider_status' => 'processing',
            'result_data'     => null,
            'error_message'   => null,
            'error_code'      => null
        ];
    }

    // ── IPE Clearance Implementation ─────────────────────────────────────────

    private function submitClearance(array $formData): array
    {
        $rawTracking = $formData['tracking_id'] ?? $formData['tracking'] ?? '';
        $trackingId  = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', (string)$rawTracking)));

        $res = $this->client->post('clearance', ['tracking_id' => $trackingId]);
        if (!$res['success']) {
            return [
                'success'                   => false,
                'provider_accepted'         => false,
                'ticket_id'                 => null,
                'provider_status'           => 'rejected',
                'provider_financial_status' => 'not_charged',
                'safe_to_refund'            => true,
                'requires_reconciliation'   => false,
                'error_message'             => $res['error_message'] ?? 'Clearance submission rejected.',
                'error_code'                => $res['error_code'] ?? 'SUBMISSION_FAILED',
                'data'                      => []
            ];
        }

        return [
            'success'                   => true,
            'provider_accepted'         => true,
            'ticket_id'                 => (string)($res['data']['id'] ?? $trackingId),
            'provider_status'           => 'processing',
            'provider_financial_status' => 'charged',
            'safe_to_refund'            => false,
            'requires_reconciliation'   => false,
            'error_message'             => null,
            'error_code'                => null,
            'data'                      => $res['data'] ?? []
        ];
    }

    private function checkClearanceStatus(string $ticketId, ?string $trackingId = null): array
    {
        $cleanTracking = null;
        if (!empty($trackingId)) {
            if (preg_match('/tracking[:=]\s*([a-zA-Z0-9]+)/i', $trackingId, $m)) {
                $cleanTracking = strtoupper($m[1]);
            } else {
                $cleanTracking = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', (string)$trackingId)));
            }
        }

        $payload = [];
        if (!empty($cleanTracking) && $cleanTracking !== 'IPE') {
            $payload['tracking_id'] = $cleanTracking;
        } elseif (!empty($ticketId) && is_numeric($ticketId)) {
            $payload['id'] = (int)$ticketId;
        } else {
            $payload['tracking_id'] = strtoupper(trim($ticketId));
        }

        $res = $this->client->post('clearance/status', $payload);
        if (!$res['success']) {
            return [
                'success'         => false,
                'is_complete'     => false,
                'is_failed'       => false,
                'provider_status' => 'processing',
                'result_data'     => null,
                'error_message'   => $res['error_message'] ?? null,
                'error_code'      => $res['error_code'] ?? null
            ];
        }

        $data   = $res['data'];
        $status = strtolower(trim((string)($data['status'] ?? '')));
        $isSuccess = ($status === 'successful' || $status === 'completed');
        $isFailed  = ($status === 'failed');

        return [
            'success'         => true,
            'is_complete'     => $isSuccess || $isFailed,
            'is_failed'       => $isFailed,
            'provider_status' => $isSuccess ? 'completed' : ($isFailed ? 'failed' : 'processing'),
            'result_data'     => $data['data'] ?? $data,
            'error_message'   => $isFailed ? ($data['message'] ?? 'Clearance unsuccessful') : null,
            'error_code'      => null
        ];
    }

    // ── Validation Implementation ────────────────────────────────────────────

    private function submitValidation(array $formData): array
    {
        $nin = trim((string)($formData['nin'] ?? ''));
        $errorDesc = trim((string)($formData['error'] ?? 'No Record'));

        $res = $this->client->post('validation', [
            'nin'   => $nin,
            'error' => $errorDesc,
            'api'   => defined('S8V_API_TOKEN') ? S8V_API_TOKEN : ''
        ]);

        if (!$res['success']) {
            return [
                'success'                   => false,
                'provider_accepted'         => false,
                'ticket_id'                 => null,
                'provider_status'           => 'rejected',
                'provider_financial_status' => 'not_charged',
                'safe_to_refund'            => true,
                'requires_reconciliation'   => false,
                'error_message'             => $res['error_message'] ?? 'Validation submission failed.',
                'error_code'                => $res['error_code'] ?? null,
                'data'                      => []
            ];
        }

        return [
            'success'                   => true,
            'provider_accepted'         => true,
            'ticket_id'                 => (string)($res['data']['id'] ?? $nin),
            'provider_status'           => 'processing',
            'provider_financial_status' => 'charged',
            'safe_to_refund'            => false,
            'requires_reconciliation'   => false,
            'error_message'             => null,
            'error_code'                => null,
            'data'                      => $res['data'] ?? []
        ];
    }

    private function checkValidationStatus(string $ticketId, ?string $trackingId = null): array
    {
        $nin = $trackingId ?: $ticketId;
        $res = $this->client->post('validation/status', [
            'nin'   => $nin,
            'token' => defined('S8V_API_TOKEN') ? S8V_API_TOKEN : ''
        ]);

        if (!$res['success']) {
            return [
                'success'         => false,
                'is_complete'     => false,
                'is_failed'       => false,
                'provider_status' => 'processing',
                'result_data'     => null,
                'error_message'   => $res['error_message'] ?? null,
                'error_code'      => $res['error_code'] ?? null
            ];
        }

        $data      = $res['data'];
        $status    = strtolower(trim((string)($data['status'] ?? '')));
        $isSuccess = ($status === 'successful');
        $isFailed  = ($status === 'failed');

        return [
            'success'         => true,
            'is_complete'     => $isSuccess || $isFailed,
            'is_failed'       => $isFailed,
            'provider_status' => $isSuccess ? 'completed' : ($isFailed ? 'failed' : 'processing'),
            'result_data'     => $data,
            'error_message'   => $isFailed ? ($data['message'] ?? 'Validation unsuccessful') : null,
            'error_code'      => null
        ];
    }
}