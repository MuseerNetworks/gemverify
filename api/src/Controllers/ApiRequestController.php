<?php
/**
 * GemVerify — API Request Controller
 *
 * Handles user-facing submissions for all TechHub API-backed services.
 * Also handles the mixed-mode routing for self-service variants.
 *
 * Endpoints (registered in routes/user.php):
 *   POST /api-services/submit
 *
 * Supported services (sync):
 *   - nin-verification  (premium, standard, regular, vnin) × (by_nin, by_phone, by_demo)
 *   - bvn-verification  (premium, full)
 *
 * Supported services (async):
 *   - self-service      (Delinking Email → TechHub; Retrieval NIN Details → manual engine)
 *   - personalization
 *   - bvn-retrieval
 *   - ipe-clearance-single
 *
 * @package Controllers
 */

namespace Controllers;

use Core\Database;
use Helpers\Response;
use Services\PricingService;
use Services\WalletService;
use Services\AuditService;
use Services\NotificationService;
use Services\RequestService;
use Services\FileStorageService;
use Services\LocalStorageDriver;
use Services\TechHubService;
use Services\S8VService;
use Services\RecordDocsService;
use Services\InsufficientBalanceException;
use Exceptions\InsufficientBalanceException as LegacyInsufficientBalanceException;
use Exceptions\DuplicateTransactionException;
use PDO;
use Exception;

class ApiRequestController
{
    private PDO $db;
    private PricingService $pricingService;
    private WalletService $walletService;
    private AuditService $auditService;
    private NotificationService $notificationService;
    private TechHubService $techHubService;
    private S8VService $s8vService;
    private RecordDocsService $recordDocsService;
    private int $userId;


    // Variants that must be routed to the manual engine regardless of service is_manual flag
    private const MANUAL_VARIANT_OVERRIDES = [
        'self-service' => ['Retrieval NIN Details'],
    ];

    // Required fields per service + input_method combination
    private const REQUIRED_FIELDS = [
        'nin-verification' => [
            'by_nin'   => ['nin'],
            'by_phone' => ['phone'],
            'by_demo'  => ['firstname', 'lastname', 'dob'],
        ],
        'bvn-verification' => [
            null => ['bvn'],
        ],
        'self-service' => [
            'Delinking Email'        => ['nin', 'email'],
            'Retrieval NIN Details'  => [],  // handled by manual engine — it has its own validation
        ],
        'personalization' => [
            null => ['tracking_id'],
        ],
        'bvn-retrieval' => [
            null => ['first_name', 'last_name', 'phone_number'],
        ],
        'ipe-clearance-single' => [
            null => ['tracking_id'],
        ],
        'ipe-clearance' => [
            null => ['tracking_id'],
        ],
    ];

    public function __construct()
    {
        $this->db                  = db();
        $this->pricingService      = new PricingService($this->db);
        $this->walletService       = new WalletService($this->db);
        $this->auditService        = new AuditService($this->db);
        $this->notificationService = new NotificationService($this->db);
        $this->techHubService      = new TechHubService();
        $this->s8vService          = new S8VService();
        $this->recordDocsService   = new RecordDocsService();
        $this->userId              = \Middleware\AuthMiddleware::getUserId();
    }


    // ── Public Endpoint ────────────────────────────────────────────────────

    /**
     * POST /api-services/submit
     *
     * Accepts JSON body:
     * {
     *   "service_slug":    "nin-verification",
     *   "variant_key":     "premium",
     *   "input_method":    "by_nin",
     *   "idempotency_key": "unique-client-key",
     *   "pin":             "1234",           (optional)
     *   "nin":             "12345678901",    (for by_nin)
     *   "phone":           "08012345678",    (for by_phone)
     *   "firstname":       "JOHN",           (for by_demo)
     *   "lastname":        "DOE",            (for by_demo)
     *   "dob":             "01-01-1990",     (for by_demo)
     *   "gender":          "M",              (for by_demo)
     *   "bvn":             "12345678901",    (for bvn-verification)
     *   "tracking_id":     "TRK123456",      (for personalization / ipe-clearance)
     *   "first_name":      "John",           (for bvn-retrieval)
     *   "last_name":       "Doe",            (for bvn-retrieval)
     *   "phone_number":    "08012345678",    (for bvn-retrieval)
     *   "email":           "user@email.com", (for self-service Delinking Email)
     * }
     */
    public function submit(): void
    {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        if (isset($input['form_data']) && is_array($input['form_data'])) {
            $input = array_merge($input['form_data'], $input);
            unset($input['form_data']);
        }

        $serviceSlug    = trim($input['service_slug']  ?? '');
        $variantKey     = isset($input['variant_key']) ? trim($input['variant_key']) : null;
        $inputMethod    = isset($input['input_method']) ? trim($input['input_method']) : null;
        $idempotencyKey = trim($input['idempotency_key'] ?? '');
        $pin            = $input['pin'] ?? null;

        // Auto-detect input_method if not explicitly passed
        if (empty($inputMethod) && !empty($input['method'])) {
            $methodMap = [
                'nin'         => 'by_nin',
                'by_nin'      => 'by_nin',
                'phone'       => 'by_phone',
                'by_phone'    => 'by_phone',
                'demographic' => 'by_demo',
                'by_demo'     => 'by_demo',
            ];
            $inputMethod = $methodMap[$input['method']] ?? null;
        }

        if (empty($inputMethod)) {
            if (!empty($input['nin'])) {
                $inputMethod = 'by_nin';
            } elseif (!empty($input['phone']) || !empty($input['phone_number'])) {
                $inputMethod = 'by_phone';
            } elseif (!empty($input['firstname']) || !empty($input['first_name']) || !empty($input['first'])) {
                $inputMethod = 'by_demo';
            }
        }

        // Normalize demographic and contact field aliases
        if (!empty($input['first']) && empty($input['firstname'])) {
            $input['firstname'] = trim((string)$input['first']);
        }
        if (!empty($input['first_name']) && empty($input['firstname'])) {
            $input['firstname'] = trim((string)$input['first_name']);
        }
        if (!empty($input['last']) && empty($input['lastname'])) {
            $input['lastname'] = trim((string)$input['last']);
        }
        if (!empty($input['last_name']) && empty($input['lastname'])) {
            $input['lastname'] = trim((string)$input['last_name']);
        }
        if (!empty($input['phone_number']) && empty($input['phone'])) {
            $input['phone'] = trim((string)$input['phone_number']);
        }

        // Strip meta-fields from formData passed to provider
        $formData = $input;
        foreach (['service_slug','variant_key','input_method','idempotency_key','pin','method'] as $k) {
            unset($formData[$k]);
        }

        // ── 1. Basic input validation ──────────────────────────────────────
        if (empty($serviceSlug)) {
            Response::error('service_slug is required', [], 400);
            return;
        }
        if (empty($idempotencyKey)) {
            Response::error('idempotency_key is required', [], 400);
            return;
        }

        // ── 2. Dynamic Manual & Provider Routing Check ─────────────────────
        // Check if the service is marked as manual (is_manual = 1) in the database,
        // or matches a manual variant override, and route directly to the manual engine.
        \Helpers\SchemaHelper::ensureProviderColumns($this->db);
        $cols = $this->db->query("SHOW COLUMNS FROM services")->fetchAll(PDO::FETCH_COLUMN);
        $providerCol = in_array('provider_name', $cols, true) ? 'provider_name' : "'techhub' AS provider_name";
        $penaltyCol  = in_array('failure_penalty_fee', $cols, true) ? 'failure_penalty_fee' : "0.00 AS failure_penalty_fee";

        $svcStmt = $this->db->prepare("SELECT id, is_manual, {$providerCol}, {$penaltyCol} FROM services WHERE slug = ? AND is_active = 1 LIMIT 1");
        $svcStmt->execute([$serviceSlug]);
        $svcRow = $svcStmt->fetch(PDO::FETCH_ASSOC);

        if (($svcRow && (int)$svcRow['is_manual'] === 1) || $this->isManualVariantOverride($serviceSlug, $variantKey)) {
            $this->delegateToManualEngine($serviceSlug, $variantKey, $formData, $idempotencyKey, $pin);
            return;
        }

        $activeProvider = !empty($svcRow['provider_name']) ? strtolower(trim($svcRow['provider_name'])) : 'techhub';

        // ── 3. Validate input_method for NIN ──────────────────────────────
        if ($serviceSlug === 'nin-verification') {
            $validMethods = ['by_nin', 'by_phone', 'by_demo'];
            if (!in_array($inputMethod, $validMethods, true)) {
                Response::error('input_method must be one of: by_nin, by_phone, by_demo', [], 400);
                return;
            }
        }

        // ── 4. Validate required form fields ──────────────────────────────
        $fieldErrors = $this->validateRequiredFields($serviceSlug, $variantKey, $inputMethod, $formData);
        if (!empty($fieldErrors)) {
            Response::error('Validation failed: ' . implode(', ', $fieldErrors), [], 400);
            return;
        }

        // ── 5. Provider endpoint / mapping validation ─────────────────────
        if ($activeProvider === 'techhub') {
            $mappingCheck = $this->techHubService->validateMapping($serviceSlug, $variantKey, $inputMethod);
            if (!$mappingCheck['valid']) {
                Response::error('Service configuration error: ' . $mappingCheck['error'], [], 422);
                return;
            }
        } elseif ($activeProvider === 'recorddocs') {
            $mappingCheck = $this->recordDocsService->validateMapping($serviceSlug, $variantKey, $inputMethod);
            if (!$mappingCheck['valid']) {
                Response::error('Service configuration error: ' . $mappingCheck['error'], [], 422);
                return;
            }
        }

        // ── 6. Pricing check ──────────────────────────────────────────────
        $priceInfo = $this->pricingService->getPrice($serviceSlug, $variantKey);
        if (!$priceInfo || (float)$priceInfo['price'] <= 0) {
            Response::error('This service is not available — price is not configured.', [], 422);
            return;
        }
        $price     = (float)$priceInfo['price'];
        $serviceId = (int)$priceInfo['service_id'];
        $pricingId = (int)$priceInfo['pricing_id'];

        // ── 7. Balance check ──────────────────────────────────────────────
        if (!$this->walletService->hasEnoughBalance($this->userId, $price)) {
            Response::error('Insufficient wallet balance.', ['required' => $price], 402);
            return;
        }

        // ── 8. Idempotency check ──────────────────────────────────────────
        $existingTx = $this->findExistingApiTransaction($idempotencyKey);
        if ($existingTx) {
            Response::success($this->formatExistingResult($existingTx));
            return;
        }

        // ── 9. PIN verification (if provided) ─────────────────────────────
        if ($pin !== null) {
            if (!$this->verifyPin($this->userId, (string)$pin)) {
                Response::error('Invalid PIN.', [], 401);
                return;
            }
        }

        // ── 10. Determine result type ──────────────────────────────────────
        if ($activeProvider === 's8v') {
            $resultType = 'ticket';
        } elseif ($activeProvider === 'recorddocs') {
            $resultType = in_array($serviceSlug, ['nin-verification', 'bvn-verification'], true) ? 'pdf_base64' : 'ticket';
        } else {
            $resultType = $this->techHubService->getResultType($serviceSlug);
        }

        // ── 11. Begin DB transaction ───────────────────────────────────────
        try {
            $this->db->beginTransaction();

            // ── 12. Deduct wallet ──────────────────────────────────────────
            $serviceName = $priceInfo['service_name'] ?? $serviceSlug;
            $txResult    = $this->walletService->deductAtomically(
                $this->userId,
                $price,
                "Payment for {$serviceName}" . ($variantKey ? " ({$variantKey})" : ''),
                null,
                $idempotencyKey
            );

            // ── 13. Create api_transactions row (pending) ──────────────────
            $gvReference   = $this->generateGvReference();
            if ($activeProvider === 's8v') {
                $inputSummary = "service={$serviceSlug}" . (!empty($formData['tracking_id']) ? " | Tracking:{$formData['tracking_id']}" : (!empty($formData['nin']) ? " | NIN:{$formData['nin']}" : ''));
                $endpoint     = 'https://www.s8v.ng/api/' . $serviceSlug;
            } elseif ($activeProvider === 'recorddocs') {
                $trackingId   = $formData['tracking_id'] ?? $formData['trackingId'] ?? null;
                $ninVal       = $formData['nin'] ?? null;
                $inputSummary = "service={$serviceSlug}" . ($trackingId ? " | Tracking:{$trackingId}" : ($ninVal ? " | NIN:{$ninVal}" : ''));
                $endpoint     = 'https://api-service.recorddocs.net/api/v1';
            } else {
                $inputSummary = $this->techHubService->buildInputSummary($serviceSlug, $inputMethod, $formData);
                $endpoint     = $this->techHubService->resolveEndpoint($serviceSlug, $variantKey, $inputMethod);
            }

            $insertStmt = $this->db->prepare("
                INSERT INTO api_transactions
                (gv_reference, user_id, service_id, pricing_id, variant_key, transaction_id,
                 input_method, input_summary, provider, provider_endpoint, gv_status,
                 result_type, idempotency_key, submitted_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, NOW())
            ");
            $insertStmt->execute([
                $gvReference,
                $this->userId,
                $serviceId,
                $pricingId,
                $variantKey,
                $txResult['id'],
                $inputMethod,
                $inputSummary,
                $activeProvider,
                $endpoint,
                $resultType,
                $idempotencyKey,
            ]);
            $apiTxId = (int)$this->db->lastInsertId();

            // ── 14. Update transaction with api_tx reference ───────────────
            $this->db->prepare("UPDATE transactions SET related_request_id = ? WHERE id = ?")
                     ->execute([$apiTxId, $txResult['id']]);

            // Commit initial deduction & record so DB row lock is immediately released (<5ms)
            $this->db->commit();

            // ── 15. Call Provider Gateway (Outside DB Transaction to prevent locking) ─
            if ($activeProvider === 's8v') {
                $providerResult = $this->s8vService->submitAsync(
                    $serviceSlug, $variantKey, $formData
                );
            } elseif ($activeProvider === 'recorddocs') {
                if ($resultType === 'pdf_base64') {
                    $providerResult = $this->recordDocsService->submitSync(
                        $serviceSlug, $variantKey, $inputMethod, $formData
                    );
                } else {
                    $providerResult = $this->recordDocsService->submitAsync(
                        $serviceSlug, $variantKey, $formData
                    );
                }
            } else {
                if ($resultType === 'pdf_base64') {
                    $providerResult = $this->techHubService->submitSync(
                        $serviceSlug, $variantKey, $inputMethod, $formData
                    );
                } else {
                    $providerResult = $this->techHubService->submitAsync(
                        $serviceSlug, $variantKey, $formData
                    );
                }
            }


            // ── 16. CENTRAL FINANCIAL DECISION ENGINE ──────────────────────────
            $providerAccepted       = $providerResult['provider_accepted'] ?? $providerResult['success'];
            $providerChargeState    = $providerResult['provider_charge_state'] ?? ($providerAccepted ? 'charged' : 'unknown');
            $safeToRefund           = $providerResult['safe_to_refund'] ?? false;
            $requiresReconciliation = $providerResult['requires_reconciliation'] ?? false;
            $ticketId               = $providerResult['ticket_id'] ?? null;
            $providerTxnId          = $providerResult['provider_txn_id'] ?? null;
            $rawMsg                 = $providerResult['error_message'] ?? $providerResult['message'] ?? '';
            $errorCode              = $providerResult['error_code'] ?? null;

            if ($providerAccepted) {
                // ── CASE A: PROVIDER ACCEPTED REQUEST ──────────────────────────────
                if ($resultType === 'pdf_base64' || !empty($providerResult['pdf_base64'])) {
                    $storedResult = !empty($providerResult['pdf_base64'])
                        ? $providerResult['pdf_base64']
                        : json_encode($providerResult['user_data'] ?? []);

                    $this->db->prepare("
                        UPDATE api_transactions
                        SET gv_status = 'completed',
                            provider_status = 'success',
                            provider_financial_status = 'charged',
                            result_data = ?,
                            provider_txn_id = ?,
                            provider_ticket_id = ?,
                            provider_responded_at = NOW(),
                            completed_at = NOW()
                        WHERE id = ?
                    ")->execute([
                        $storedResult,
                        $providerTxnId,
                        $ticketId,
                        $apiTxId,
                    ]);
                } else {
                    // Async job accepted: stays 'processing', NO AUTO-REFUND
                    $this->db->prepare("
                        UPDATE api_transactions
                        SET gv_status = 'processing',
                            provider_status = 'processing',
                            provider_financial_status = 'charged',
                            provider_ticket_id = ?,
                            provider_txn_id = ?,
                            provider_responded_at = NOW()
                        WHERE id = ?
                    ")->execute([
                        $ticketId,
                        $providerTxnId,
                        $apiTxId,
                    ]);
                }

                $this->auditService->log(
                    'API_REQUEST_' . strtoupper(($resultType === 'pdf_base64' || !empty($providerResult['pdf_base64'])) ? 'COMPLETED' : 'PROCESSING'),
                    $apiTxId,
                    'user',
                    $this->userId,
                    null,
                    ['provider_financial_status' => 'charged'],
                    "API request {$gvReference} accepted by provider ({$serviceSlug}) ticket={$ticketId}"
                );

                $balanceAfter = $this->walletService->getBalance($this->userId);

                if ($resultType === 'pdf_base64' && !empty($providerResult['pdf_base64'])) {
                    $ts = time();
                    $ident = preg_replace('/\D/', '', (string)($formData['nin'] ?? $formData['bvn'] ?? $formData['phone'] ?? $formData['number'] ?? ''));
                    if (empty($ident)) $ident = substr($gvReference, -8);
                    
                    $computedFileName = !empty($providerResult['filename'])
                        ? $providerResult['filename']
                        : "{$serviceSlug}_{$ident}_{$ts}.pdf";

                    Response::success([
                        'gv_reference'        => $gvReference,
                        'status'              => 'completed',
                        'service_name'        => $serviceName,
                        'variant'             => $variantKey,
                        'price_paid'          => $price,
                        'wallet_balance_after'=> $balanceAfter,
                        'pdf_base64'          => $providerResult['pdf_base64'],
                        'user_data'           => $providerResult['user_data'] ?? null,
                        'file_name'           => $computedFileName,
                        'message'             => $providerResult['message'] ?? 'PDF generated successfully.',
                    ]);
                } elseif (!empty($providerResult['user_data'])) {
                    Response::success([
                        'gv_reference'        => $gvReference,
                        'status'              => 'completed',
                        'service_name'        => $serviceName,
                        'variant'             => $variantKey,
                        'price_paid'          => $price,
                        'wallet_balance_after'=> $balanceAfter,
                        'user_data'           => $providerResult['user_data'],
                        'message'             => $providerResult['message'] ?? 'Identity verified successfully.',
                    ]);
                } else {
                    Response::success([
                        'gv_reference'        => $gvReference,
                        'status'              => 'processing',
                        'service_name'        => $serviceName,
                        'variant'             => $variantKey,
                        'price_paid'          => $price,
                        'wallet_balance_after'=> $balanceAfter,
                        'ticket_id'           => $ticketId,
                        'message'             => 'Request submitted successfully and is being processed.',
                    ]);
                }
                return;

            } else {
                // ── CASE B: PROVIDER DID NOT RETURN IMMEDIATE SUCCESS ──────────────
                // B1: Explicit charged failure on S8V (e.g. No Record Found / IPE) -> apply processing fee & partial refund
                if (!empty($providerResult['is_failed']) && $providerChargeState === 'charged' && $activeProvider === 's8v') {
                    $penaltyFee = (float)($svcRow['failure_penalty_fee'] ?? 100.00);
                    if ($penaltyFee <= 0 && in_array($serviceSlug, ['personalization', 'nin-personalization'], true)) {
                        $penaltyFee = 100.00;
                    }
                    $refundAmount = max(0.00, $price - $penaltyFee);

                    if ($refundAmount > 0) {
                        $penaltyText = $penaltyFee > 0
                            ? " (₦" . number_format($refundAmount, 2) . " refunded, ₦" . number_format($penaltyFee, 2) . " processing fee applied)"
                            : "";
                        $this->walletService->creditAtomically(
                            $this->userId,
                            $refundAmount,
                            "Refund: {$serviceName}{$penaltyText} — Ref: {$gvReference}",
                            $apiTxId
                        );
                    }

                    $userReason   = $rawMsg ?: 'No matching record found on identity registry for this request.';
                    $feeNotice    = $penaltyFee > 0
                        ? " ₦" . number_format($penaltyFee, 2) . " processing fee applied. ₦" . number_format($refundAmount, 2) . " returned to wallet."
                        : " Full fee refunded to wallet.";
                    $fullErrorMsg = (stripos($userReason, 'processing fee applied') !== false || stripos($userReason, 'returned to wallet') !== false)
                        ? $userReason
                        : $userReason . $feeNotice;
                    $finalErrCode = $errorCode ?: 'FAILED_RECORD_NOT_FOUND';
                    $resultDataJson = !empty($providerResult['data']) ? json_encode($providerResult['data']) : null;

                    $txCols = $this->db->query("SHOW COLUMNS FROM api_transactions")->fetchAll(PDO::FETCH_COLUMN);
                    $updateSets = [
                        "gv_status = 'failed'",
                        "provider_status = 'failed'",
                        "provider_financial_status = 'charged'",
                        "refund_issued = 1",
                        "error_message = ?",
                        "provider_responded_at = NOW()",
                        "completed_at = NOW()",
                    ];
                    $params = [$fullErrorMsg];
                    if (in_array('penalty_deducted', $txCols, true)) { $updateSets[] = "penalty_deducted = ?"; $params[] = $penaltyFee; }
                    if (in_array('refund_amount', $txCols, true))    { $updateSets[] = "refund_amount = ?";    $params[] = $refundAmount; }
                    if (in_array('error_code', $txCols, true))       { $updateSets[] = "error_code = ?";       $params[] = $finalErrCode; }
                    if (in_array('result_data', $txCols, true) && $resultDataJson) { $updateSets[] = "result_data = ?"; $params[] = $resultDataJson; }
                    if ($ticketId !== null) { $updateSets[] = "provider_ticket_id = ?"; $params[] = $ticketId; }
                    $params[] = $apiTxId;

                    $this->db->prepare("UPDATE api_transactions SET " . implode(", ", $updateSets) . " WHERE id = ?")
                             ->execute($params);

                    $this->auditService->log(
                        'API_REQUEST_CHARGED_FAIL',
                        $apiTxId,
                        'system',
                        null,
                        null,
                        ['refund_issued' => 1, 'refund_amount' => $refundAmount, 'penalty_deducted' => $penaltyFee],
                        "Charged failure for {$gvReference}: [{$finalErrCode}] {$userReason}"
                    );

                    $balanceAfter = $this->walletService->getBalance($this->userId);

                    Response::error(
                        $fullErrorMsg,
                        [
                            'gv_reference'         => $gvReference,
                            'error_code'           => $finalErrCode,
                            'refunded'             => $refundAmount > 0,
                            'refund_amount'        => $refundAmount,
                            'penalty_deducted'     => $penaltyFee,
                            'wallet_balance_after' => $balanceAfter,
                        ],
                        422
                    );
                    return;
                }

                // RULE: Automatic refund is ONLY allowed if safe_to_refund is strictly TRUE
                // (e.g. transport failed before reaching server OR provider explicitly rejected before debit).
                if ($safeToRefund && $price > 0) {
                    $this->walletService->creditAtomically(
                        $this->userId,
                        $price,
                        "Refund: Provider uncharged for {$serviceName} ({$gvReference})",
                        $apiTxId
                    );

                    $this->db->prepare("
                        UPDATE api_transactions
                        SET gv_status = 'refunded',
                            provider_status = 'rejected',
                            provider_financial_status = 'not_charged',
                            refund_issued = 1,
                            error_code = ?,
                            error_message = ?,
                            provider_responded_at = NOW(),
                            completed_at = NOW()
                        WHERE id = ?
                    ")->execute([
                        $errorCode ?: 'PROVIDER_REJECT',
                        $rawMsg ?: 'Request rejected before charge',
                        $apiTxId
                    ]);

                    $this->auditService->log(
                        'API_REQUEST_SAFE_REFUND',
                        $apiTxId,
                        'system',
                        null,
                        null,
                        ['refund_issued' => 1, 'amount' => $price, 'provider_financial_status' => 'not_charged'],
                        "Safe automatic refund issued for {$gvReference}: " . $rawMsg
                    );

                    $balanceAfter = $this->walletService->getBalance($this->userId);

                    Response::error(
                        $rawMsg ?: 'Service request could not be processed — you have not been charged.',
                        [
                            'gv_reference'        => $gvReference,
                            'error_code'          => $errorCode,
                            'refunded'            => true,
                            'wallet_balance_after'=> $balanceAfter,
                            'note'                => 'Your ₦' . number_format($price, 2) . ' has been automatically returned to your wallet.'
                        ],
                        422
                    );
                    return;

                } else {
                    // ── CASE C: PROVIDER STATE AMBIGUOUS OR CHARGED WITHOUT REVERSAL ─
                    // FINANCIAL SAFETY RULE: DO NOT AUTO-REFUND! Enter reconciliation_required
                    $this->db->prepare("
                        UPDATE api_transactions
                        SET gv_status = 'reconciliation_required',
                            provider_status = 'unknown',
                            provider_financial_status = ?,
                            error_code = ?,
                            error_message = ?,
                            reconciliation_notes = ?,
                            provider_responded_at = NOW()
                        WHERE id = ?
                    ")->execute([
                        $providerChargeState,
                        $errorCode ?: 'AMBIGUOUS_STATE',
                        $rawMsg ?: 'Provider state uncertain or timeout',
                        'Provider transaction state uncertain after request. Automatic refund blocked for financial safety.',
                        $apiTxId
                    ]);

                    $this->auditService->log(
                        'API_FINANCIAL_ANOMALY_FLAGGED',
                        $apiTxId,
                        'system',
                        null,
                        null,
                        ['provider_financial_status' => $providerChargeState, 'gv_status' => 'reconciliation_required'],
                        "Auto-refund blocked for {$gvReference}: Provider state uncertain ([{$errorCode}] {$rawMsg})"
                    );

                    $balanceAfter = $this->walletService->getBalance($this->userId);

                    Response::success([
                        'gv_reference'        => $gvReference,
                        'status'              => 'processing',
                        'service_name'        => $serviceName,
                        'variant'             => $variantKey,
                        'price_paid'          => $price,
                        'wallet_balance_after'=> $balanceAfter,
                        'message'             => 'Your request has been submitted and is currently being verified. You can check status on your dashboard.',
                    ]);
                    return;
                }
            }

        } catch (InsufficientBalanceException | LegacyInsufficientBalanceException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            Response::error('Insufficient wallet balance.', [], 402);
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            Response::error($e->getMessage(), [], 500);
        }
    }

    // ── Private Helpers ────────────────────────────────────────────────────

    /**
     * Check if this variant should be silently handled by the manual engine
     * instead of TechHub (Option B — Retrieval NIN Details).
     */
    private function isManualVariantOverride(string $slug, ?string $variantKey): bool
    {
        if (!isset(self::MANUAL_VARIANT_OVERRIDES[$slug])) {
            return false;
        }
        return in_array($variantKey, self::MANUAL_VARIANT_OVERRIDES[$slug], true);
    }

    /**
     * Delegate to the existing manual RequestService.
     * This is the Option B path for 'Retrieval NIN Details'.
     */
    private function delegateToManualEngine(
        string $serviceSlug,
        ?string $variantKey,
        array $formData,
        string $idempotencyKey,
        ?string $pin
    ): void {
        try {
            // Build the services the manual engine needs
            $driver  = new LocalStorageDriver(STORAGE_BASE_PATH);
            $storage = new FileStorageService($driver);
            $requestService = new RequestService(
                $this->db,
                $this->pricingService,
                $this->walletService,
                $storage,
                $this->auditService,
                $this->notificationService
            );

            // PIN goes into formData for the manual engine
            if ($pin !== null) {
                $formData['pin'] = $pin;
            }

            $result = $requestService->submit(
                $this->userId,
                $serviceSlug,
                $variantKey,
                $formData,
                [],  // no file uploads through this path
                $idempotencyKey
            );
            Response::success($result);
        } catch (\Exceptions\InsufficientBalanceException $e) {
            Response::error('Insufficient wallet balance.', [], 402);
        } catch (\Exceptions\DuplicateTransactionException $e) {
            Response::success(['success' => true, 'data' => $e->getExistingData()]);
        } catch (Exception $e) {
            Response::error($e->getMessage(), [], 500);
        }
    }

    /**
     * Validate required fields for a given service/variant/input_method.
     * Returns array of error strings (empty = valid).
     */
    private function validateRequiredFields(
        string $slug,
        ?string $variantKey,
        ?string $inputMethod,
        array $formData
    ): array {
        $errors   = [];
        $lookupKey = $variantKey ?? $inputMethod ?? null;

        $serviceRules = self::REQUIRED_FIELDS[$slug] ?? null;
        if ($serviceRules === null) {
            return ["Service '{$slug}' is not recognised"];
        }

        // For NIN verification, look up by input_method
        if ($slug === 'nin-verification') {
            $rules = $serviceRules[$inputMethod] ?? [];
        } elseif ($slug === 'self-service') {
            $rules = $serviceRules[$variantKey] ?? [];
        } else {
            // Everything else has only a null key
            $rules = $serviceRules[null] ?? array_values($serviceRules)[0] ?? [];
        }

        foreach ($rules as $field) {
            if (empty($formData[$field])) {
                $errors[] = "'{$field}' is required";
            }
        }

        return $errors;
    }

    /**
     * Check for an existing api_transaction by idempotency_key.
     */
    private function findExistingApiTransaction(string $idempotencyKey): ?array
    {
        $stmt = $this->db->prepare("
            SELECT id, gv_reference, gv_status, result_type, result_data,
                   provider_ticket_id, provider_txn_id, error_message
            FROM api_transactions
            WHERE idempotency_key = ? AND user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$idempotencyKey, $this->userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Format an existing api_transaction row as a response for idempotency returns.
     */
    private function formatExistingResult(array $tx): array
    {
        $base = [
            'gv_reference' => $tx['gv_reference'],
            'status'       => $tx['gv_status'],
            'message'      => 'Request already processed (idempotency).',
        ];
        if ($tx['result_type'] === 'pdf_base64' && !empty($tx['result_data'])) {
            $base['pdf_base64'] = $tx['result_data'];
        }
        if (!empty($tx['provider_ticket_id'])) {
            $base['ticket_id'] = $tx['provider_ticket_id'];
        }
        return $base;
    }

    /**
     * A "hard failure" is when TechHub never processed the request at all —
     * e.g. connection refused, timeout, HTTP 5xx from provider.
     * In these cases we rollback and do NOT charge the user.
     *
     * A "soft failure" is when TechHub received the request but rejected the
     * input (e.g. NIN not found, invalid BVN) — these are business errors
     * where the user IS charged (provider consumed the lookup).
     */
    private function isHardFailure(array $providerResult): bool
    {
        $hardCodes = [
            'CURL_ERROR_6',   // Could not resolve host
            'CURL_ERROR_7',   // Failed to connect
            'CURL_ERROR_28',  // Operation timed out
            'PROVIDER_NOT_CONFIGURED',
            'MALFORMED_RESPONSE',
            'HTTP_500',
            'HTTP_502',
            'HTTP_503',
            'HTTP_504',
        ];
        $code = $providerResult['error_code'] ?? '';
        // Any cURL error is a hard failure
        if (str_starts_with($code, 'CURL_ERROR_')) return true;
        return in_array($code, $hardCodes, true);
    }

    /**
     * Verify user PIN.
     */
    private function verifyPin(int $userId, string $pin): bool
    {
        $stmt = $this->db->prepare("SELECT pin_hash FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || empty($user['pin_hash'])) return false;
        return password_verify($pin, $user['pin_hash']);
    }

    /**
     * Generate a GemVerify API reference: GVA-YYYYMMDD-XXXXXXXX
     */
    private function generateGvReference(): string
    {
        return 'GVA-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }

    /**
     * Log a provider error without throwing (called before rollback).
     */
    private function logProviderError(string $slug, string $ref, array $result): void
    {
        try {
            $this->auditService->log(
                'API_PROVIDER_HARD_FAIL',
                0,
                'user',
                $this->userId,
                null,
                null,
                "Hard failure for {$slug} ref={$ref}: [{$result['error_code']}] {$result['error_message']}"
            );
        } catch (Exception $e) {
            // Don't let logging break the error response
        }
    }

    /**
     * Public method: Poll provider gateway live for an async transaction status.
     */
    public function checkStatus(string $reference): void
    {
        $stmt = $this->db->prepare("
            SELECT t.*, s.name as service_name, s.slug as service_slug, s.provider_name, s.failure_penalty_fee, COALESCE(sp.price, 0) as price_paid
            FROM api_transactions t
            LEFT JOIN services s ON s.id = t.service_id
            LEFT JOIN service_pricing sp ON sp.id = t.pricing_id
            WHERE t.gv_reference = :ref AND t.user_id = :userId
            LIMIT 1
        ");
        $stmt->execute(['ref' => $reference, 'userId' => $this->userId]);
        $tx = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$tx) {
            Response::error('Transaction not found.', [], 404);
            return;
        }

        $activeProvider = !empty($tx['provider']) ? strtolower(trim($tx['provider'])) : (!empty($tx['provider_name']) ? strtolower(trim($tx['provider_name'])) : 'techhub');

        $trackingIdForFallback = null;
        if ($activeProvider === 's8v') {
            if (!empty($tx['input_summary']) && preg_match('/(?:tracking[:=]\s*|tracking_id[:=]\s*|^)([a-zA-Z0-9]{10,25})/i', $tx['input_summary'], $m)) {
                $trackingIdForFallback = $m[1];
            } elseif (!empty($tx['form_data'])) {
                $fd = is_array($tx['form_data']) ? $tx['form_data'] : json_decode($tx['form_data'] ?? '', true);
                if (is_array($fd)) {
                    $trackingIdForFallback = $fd['tracking_id'] ?? $fd['tracking'] ?? null;
                }
            }
            if ($trackingIdForFallback === 'IPE') $trackingIdForFallback = null;
        }

        if (empty($tx['provider_ticket_id']) && empty($trackingIdForFallback)) {
            Response::success([
                'gv_reference' => $tx['gv_reference'],
                'status'       => $tx['gv_status'],
                'message'      => 'No provider session reference associated with this transaction.',
                'tx'           => $tx
            ]);
            return;
        }

        $isPersonalization = in_array($tx['service_slug'] ?? '', ['personalization', 'nin-personalization'], true);

        // Retroactive fix: If completed personalization record has IPE in result_data or idNumber
        if ($isPersonalization && $tx['gv_status'] === 'completed') {
            $rd = is_array($tx['result_data']) ? $tx['result_data'] : json_decode($tx['result_data'] ?? '', true);
            $rdAll = json_encode($rd);
            if (is_array($rd) && (
                strtoupper((string)($rd['idNumber'] ?? $rd['nin'] ?? '')) === 'IPE' ||
                strtoupper((string)($rd['data']['idNumber'] ?? '')) === 'IPE' ||
                strtoupper((string)($rd['tracking_id'] ?? '')) === 'IPE' ||
                strtoupper((string)($rd['data']['tracking_id'] ?? '')) === 'IPE' ||
                preg_match('/\bIPE\b/', $rdAll)
            )) {
                $penaltyFee   = 100.00;
                $pricePaid    = (float)($tx['price_paid'] ?? 200.00);
                $refundAmount = max(0.00, $pricePaid - $penaltyFee);
                $fullErrorMsg = "Tracking ID has IPE (Send for clearance). ₦100.00 processing fee applied. ₦" . number_format($refundAmount, 2) . " returned to wallet.";
                $this->db->prepare("
                    UPDATE api_transactions
                    SET gv_status = 'failed', provider_status = 'failed', error_code = 'FAILED_IPE_CLEARANCE_REQUIRED',
                        error_message = ?, penalty_deducted = ?, refund_amount = ?
                    WHERE id = ?
                ")->execute([$fullErrorMsg, $penaltyFee, $refundAmount, $tx['id']]);
                $tx['gv_status']     = 'failed';
                $tx['error_code']    = 'FAILED_IPE_CLEARANCE_REQUIRED';
                $tx['error_message'] = $fullErrorMsg;
            }
        }

        // Check if an S8V failed transaction needs diagnostics/IPE enrichment
        $needsS8vRefresh = ($activeProvider === 's8v' && (!empty($tx['provider_ticket_id']) || !empty($trackingIdForFallback)) && $tx['gv_status'] === 'failed' && $isPersonalization && ($tx['error_code'] !== 'FAILED_IPE_CLEARANCE_REQUIRED' || empty($tx['result_data']) || empty($tx['refund_issued']) || stripos($tx['error_message'] ?? '', 'Provider processing failed') !== false || stripos($tx['error_message'] ?? '', 'No matching record found') !== false));

        // If already completed NIN Personalization/verification or BVN Retrieval/verification, ensure its selected PDF is available.
        if ($tx['gv_status'] === 'completed' && ($isPersonalization || in_array($tx['service_slug'] ?? '', ['nin-verification', 'bvn-retrieval', 'bvn-verification'], true))) {
            $rd = json_decode($tx['result_data'] ?? '', true);
            if (is_array($rd) && empty($rd['pdf_base64'])) {
                if (in_array($tx['service_slug'] ?? '', ['bvn-retrieval', 'bvn-verification'], true)) {
                    require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                    $slipRes = \Services\SlipGeneratorService::generateBvnSlip($rd, $tx['variant_key'] ?? null);
                } else {
                if (empty($rd['slip_type'])) {
                    if (!empty($tx['variant_key'])) {
                        $rd['slip_type'] = $tx['variant_key'];
                    } elseif ($isPersonalization) {
                        $rd['slip_type'] = 'standard';
                    }
                }
                require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                $slipRes = \Services\SlipGeneratorService::generateNinSlip($rd);
                }
                if ($slipRes['success']) {
                    $rd['pdf_base64']    = $slipRes['pdf_base64'];
                    $rd['file_name']     = $slipRes['filename'];
                    if (!empty($slipRes['nin'])) $rd['formatted_nin'] = $slipRes['nin'];
                    $newJson = json_encode($rd);
                    $this->db->prepare("UPDATE api_transactions SET result_type = 'pdf_base64', result_data = ? WHERE id = ?")
                             ->execute([$newJson, $tx['id']]);
                    $tx['result_type'] = 'pdf_base64';
                    $tx['result_data'] = $newJson;
                }
            }
        }

        // If already final state and doesn't need refresh, return immediately
        if (!$needsS8vRefresh && in_array($tx['gv_status'], ['completed', 'failed', 'refunded'], true)) {
            Response::success([
                'gv_reference' => $tx['gv_reference'],
                'status'       => $tx['gv_status'],
                'message'      => "Transaction is already {$tx['gv_status']}.",
                'tx'           => $tx
            ]);
            return;
        }

        // ── RATE LIMIT / THROTTLE GUARD (Prevents Apache Thread Congestion) ──
        // If polled less than 45 seconds ago, return current DB state immediately.
        // This stops repetitive frontend polls from exhausting web server threads.
        $lastChecked = !empty($tx['last_checked_at']) ? strtotime($tx['last_checked_at']) : 0;
        $secondsSinceCheck = time() - $lastChecked;
        if ($secondsSinceCheck < 45 && !empty($lastChecked)) {
            $statusLabel = match($tx['gv_status']) {
                'completed'  => 'Your request has been completed! You can now view and download your result.',
                'processing' => 'Your request is being processed on the registry. Next live sync in ' . (45 - $secondsSinceCheck) . 's.',
                default      => 'Current status: ' . $tx['gv_status'],
            };
            Response::success([
                'gv_reference' => $tx['gv_reference'],
                'status'       => $tx['gv_status'],
                'message'      => $statusLabel,
                'cached'       => true,
                'tx'           => $tx
            ]);
            return;
        }

        // Update last_checked_at immediately to reserve this execution slot
        try {
            $this->db->prepare("UPDATE api_transactions SET last_checked_at = NOW() WHERE id = ?")
                     ->execute([$tx['id']]);
        } catch (\Throwable $_) {}

        try {
            if ($activeProvider === 's8v') {
                $trackingIdForCheck = null;
                if (!empty($tx['input_summary'])) {
                    if (preg_match('/(?:tracking[:=]\s*|tracking_id[:=]\s*|^)([a-zA-Z0-9]{10,25})/i', $tx['input_summary'], $m)) {
                        $trackingIdForCheck = $m[1];
                    }
                }
                if (empty($trackingIdForCheck) && !empty($tx['form_data'])) {
                    $fd = is_array($tx['form_data']) ? $tx['form_data'] : json_decode($tx['form_data'] ?? '', true);
                    if (is_array($fd)) {
                        $trackingIdForCheck = $fd['tracking_id'] ?? $fd['tracking'] ?? null;
                    }
                }
                if ($trackingIdForCheck === 'IPE') $trackingIdForCheck = null;

                $statusResult = $this->s8vService->checkAsyncStatus(
                    $tx['service_slug'] ?? 'nin-personalization',
                    $tx['variant_key'] ?? null,
                    (string)($tx['provider_ticket_id'] ?? ''),
                    $trackingIdForCheck ?: ($tx['input_summary'] ?? null)
                );
            } else {
                $statusResult = $this->techHubService->checkAsyncStatus(
                    $tx['service_slug'] ?? 'ipe-clearance-single',
                    $tx['variant_key'] ?? null,
                    $tx['provider_ticket_id']
                );
            }

            if ($statusResult['success']) {
                $pStatus = $statusResult['provider_status'] ?? 'pending';

                if ($statusResult['is_complete']) {
                    if (in_array($pStatus, ['success', 'completed', 'successful'], true)) {
                        $resultData = $statusResult['result_data'] ?? [];
                        $serviceSlug = $tx['service_slug'] ?? '';
                        $resultType  = $tx['result_type'] ?? 'ticket';

                        // Synthesize the selected BVN slip after successful retrieval.
                        if ($serviceSlug === 'bvn-retrieval' && is_array($resultData)) {
                            require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                            $slipRes = \Services\SlipGeneratorService::generateBvnSlip($resultData, $tx['variant_key'] ?? null);
                            if ($slipRes['success']) {
                                $resultData['pdf_base64'] = $slipRes['pdf_base64'];
                                $resultData['file_name'] = $slipRes['filename'];
                                $resultType = 'pdf_base64';
                            }
                        // If personalization, synthesize high-resolution official NIN slip
                        } elseif (in_array($serviceSlug, ['personalization', 'nin-personalization'], true) && is_array($resultData)) {
                            if (empty($resultData['pdf_base64'])) {
                                if (empty($resultData['slip_type'])) {
                                    $resultData['slip_type'] = !empty($tx['variant_key']) ? $tx['variant_key'] : 'standard';
                                }
                                require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                                $slipRes = \Services\SlipGeneratorService::generateNinSlip($resultData);
                                if ($slipRes['success']) {
                                    $resultData['pdf_base64']    = $slipRes['pdf_base64'];
                                    $resultData['file_name']     = $slipRes['filename'];
                                    $resultData['formatted_nin'] = $slipRes['nin'];
                                    $resultType = 'pdf_base64';
                                }
                            } else {
                                $resultType = 'pdf_base64';
                            }
                        }

                        $resultJson = json_encode($resultData);
                        $upd = $this->db->prepare("
                            UPDATE api_transactions
                            SET gv_status = 'completed', provider_status = 'completed', result_type = ?, result_data = ?, completed_at = NOW()
                            WHERE id = ?
                        ");
                        $upd->execute([$resultType, $resultJson, $tx['id']]);
                        $tx['gv_status']   = 'completed';
                        $tx['result_type'] = $resultType;
                        $tx['result_data'] = $resultJson;

                        $this->auditService->log(
                            'API_STATUS_COMPLETED',
                            $tx['id'],
                            'user',
                            $this->userId,
                            null, null,
                            "Async transaction {$reference} completed via {$activeProvider}"
                        );

                    } elseif ($pStatus === 'failed') {
                        $priceStmt = $this->db->prepare("
                            SELECT COALESCE(sp.price, t.amount, 0) as price_paid
                            FROM api_transactions at
                            LEFT JOIN service_pricing sp ON sp.id = at.pricing_id
                            LEFT JOIN transactions t ON t.id = at.transaction_id
                            WHERE at.id = ?
                            LIMIT 1
                        ");
                        $priceStmt->execute([$tx['id']]);
                        $pricePaid = (float)($priceStmt->fetchColumn() ?: 0);

                        if ($activeProvider === 's8v') {
                            // S8V Failure Policy: Non-refundable ₦100 processing fee retained, remaining balance refunded to wallet
                            $serviceSlug = $tx['service_slug'] ?? '';
                            $penaltyFee  = (float)($tx['failure_penalty_fee'] ?? 100.00);
                            if ($penaltyFee <= 0 && in_array($serviceSlug, ['personalization', 'nin-personalization'], true)) {
                                $penaltyFee = 100.00;
                            }
                            $refundAmount = max(0.00, $pricePaid - $penaltyFee);

                            if (empty($tx['refund_issued']) && $refundAmount > 0) {
                                $serviceName = $tx['service_name'] ?? 'Verification';
                                $penaltyText = $penaltyFee > 0 ? " (₦" . number_format($refundAmount, 2) . " refunded, ₦" . number_format($penaltyFee, 2) . " processing fee applied)" : "";
                                $desc = "Refund: {$serviceName}{$penaltyText} — Ref: {$tx['gv_reference']}";

                                $this->walletService->creditAtomically(
                                    (int)$tx['user_id'],
                                    $refundAmount,
                                    $desc,
                                    null
                                );
                            }

                            $userReason   = $statusResult['error_message'] ?? 'No record found on identity registry for this request.';
                            $feeNotice    = $penaltyFee > 0 ? " ₦" . number_format($penaltyFee, 2) . " processing fee applied. ₦" . number_format($refundAmount, 2) . " returned to wallet." : " Full fee refunded to wallet.";
                            $fullErrorMsg = (stripos($userReason, 'processing fee applied') !== false || stripos($userReason, 'returned to wallet') !== false)
                                ? $userReason
                                : $userReason . $feeNotice;
                            $errorCode    = $statusResult['error_code'] ?? 'FAILED_RECORD_NOT_FOUND';
                            $resultDataJson = !empty($statusResult['result_data']) ? json_encode($statusResult['result_data']) : null;

                            $txCols = $this->db->query("SHOW COLUMNS FROM api_transactions")->fetchAll(PDO::FETCH_COLUMN);
                            $hasPenaltyCol   = in_array('penalty_deducted', $txCols, true);
                            $hasRefundCol    = in_array('refund_amount', $txCols, true);
                            $hasErrorCodeCol = in_array('error_code', $txCols, true);
                            $hasResultDataCol = in_array('result_data', $txCols, true);

                            $updateSets = [
                                "gv_status        = 'failed'",
                                "provider_status  = 'failed'",
                                "refund_issued    = 1",
                            ];
                            $params = [];

                            if ($hasPenaltyCol) {
                                $updateSets[] = "penalty_deducted = ?";
                                $params[] = $penaltyFee;
                            }
                            if ($hasRefundCol) {
                                $updateSets[] = "refund_amount = ?";
                                $params[] = $refundAmount;
                            }
                            if ($hasErrorCodeCol && $errorCode) {
                                $updateSets[] = "error_code = ?";
                                $params[] = $errorCode;
                            }
                            if ($hasResultDataCol && $resultDataJson) {
                                $updateSets[] = "result_data = ?";
                                $params[] = $resultDataJson;
                            }

                            $updateSets[] = "error_message    = ?";
                            $params[] = $fullErrorMsg;

                            $updateSets[] = "completed_at     = NOW()";
                            $params[] = $tx['id'];

                            $sql = "UPDATE api_transactions SET " . implode(", ", $updateSets) . " WHERE id = ?";
                            $this->db->prepare($sql)->execute($params);

                            $tx['gv_status']     = 'failed';
                            $tx['error_message'] = $fullErrorMsg;
                            $tx['error_code']    = $errorCode;
                            if ($resultDataJson) {
                                $tx['result_data'] = $resultDataJson;
                            }

                        } else {
                            // TechHub Reversal Check
                            $isReversed = !empty($statusResult['is_reversed']) || !empty($statusResult['result_data']['reversed']);
                            
                            if ($isReversed && $pricePaid > 0 && empty($tx['refund_issued'])) {
                                $this->walletService->creditAtomically(
                                    (int)$tx['user_id'],
                                    $pricePaid,
                                    'Refund: Verification request unsuccessful and reversed — ' . $tx['gv_reference'],
                                    null
                                );
                                $upd = $this->db->prepare("
                                    UPDATE api_transactions
                                    SET gv_status = 'refunded',
                                        provider_status = 'failed',
                                        provider_financial_status = 'reversed',
                                        error_message = ?,
                                        refund_issued = 1,
                                        completed_at  = NOW()
                                    WHERE id = ?
                                ");
                                $upd->execute([$statusResult['error_message'] ?? 'Request unsuccessful on registry (reversed)', $tx['id']]);
                                $tx['gv_status'] = 'refunded';
                            } else {
                                $upd = $this->db->prepare("
                                    UPDATE api_transactions
                                    SET gv_status = 'reconciliation_required',
                                        provider_status = 'failed',
                                        provider_financial_status = 'charged',
                                        error_message = ?,
                                        reconciliation_notes = 'Provider reported failure but charge not confirmed reversed.'
                                    WHERE id = ?
                                ");
                                $upd->execute([$statusResult['error_message'] ?? 'Provider failed request', $tx['id']]);
                                $tx['gv_status'] = 'reconciliation_required';
                            }
                        }
                    }
                } else {
                    // Still processing
                    $this->db->prepare("UPDATE api_transactions SET provider_status = 'processing' WHERE id = ?")
                             ->execute([$tx['id']]);
                    $tx['gv_status'] = 'processing';
                }
            } else {
                $providerError = $statusResult['error_message'] ?? 'Could not retrieve status from registry gateway at this time.';
                error_log("[ApiRequestController] {$activeProvider} status check note: " . $providerError);
                Response::error(
                    $providerError,
                    [
                        'gv_reference' => $tx['gv_reference'],
                        'status'       => $tx['gv_status'],
                        'error_code'   => $statusResult['error_code'] ?? null,
                    ],
                    502
                );
                return;
            }
        } catch (\Throwable $e) {
            error_log('[ApiRequestController] Live checkStatus error: ' . $e->getMessage());
            Response::error(
                'Status check error: ' . $e->getMessage(),
                ['gv_reference' => $tx['gv_reference'], 'status' => $tx['gv_status']],
                502
            );
            return;
        }

        $statusLabel = match($tx['gv_status']) {
            'completed'               => 'Your request has been completed! You can now view and download your result.',
            'processing'              => 'Your request is being processed on the identity registry. Please check back soon.',
            'failed'                  => !empty($tx['error_message']) ? $tx['error_message'] : 'Your request was not successful. The applicable refund has been credited to your wallet.',
            'refunded'                => 'Your request was not successful and your wallet has been refunded.',
            'reconciliation_required' => 'Your request is currently being verified by support. Please check back shortly.',
            default                   => 'Current status: ' . $tx['gv_status'],
        };

        Response::success([
            'gv_reference' => $tx['gv_reference'],
            'status'       => $tx['gv_status'],
            'message'      => $statusLabel,
            'tx'           => $tx
        ]);
    }
}
