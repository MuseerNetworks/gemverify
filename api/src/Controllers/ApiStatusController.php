<?php
/**
 * GemVerify — API Status Controller
 *
 * Handles status checking, history listing, and result download for all
 * TechHub API-backed service requests (stored in api_transactions).
 *
 * Endpoints (registered in routes/user.php):
 *   GET  /api-services/requests           — paginated history of all API requests
 *   GET  /api-services/requests/{ref}     — single request detail + current status
 *   POST /api-services/requests/{ref}/poll — poll TechHub for latest status (async only)
 *   GET  /api-services/requests/{ref}/pdf  — stream / return PDF for completed slip requests
 *
 * Security:
 *   - All endpoints are authenticated (AuthMiddleware already applied in router)
 *   - Users can only access their own api_transactions (user_id = auth user)
 *   - Result data (PDF base64) is never exposed in list; only in /pdf endpoint
 *
 * @package Controllers
 */

namespace Controllers;

use Core\Database;
use Helpers\Response;
use Services\TechHubService;
use Services\S8VService;
use Services\WalletService;
use Services\AuditService;
use PDO;
use Exception;

class ApiStatusController
{
    private PDO $db;
    private TechHubService $techHubService;
    private S8VService $s8vService;
    private WalletService $walletService;
    private AuditService $auditService;
    private int $userId;

    // Maximum seconds between provider polls on async requests
    private const MIN_POLL_INTERVAL_SECONDS = 30;

    // Maximum rows per page for history list
    private const PAGE_SIZE = 20;

    public function __construct()
    {
        $this->db             = db();
        $this->techHubService = new TechHubService();
        $this->s8vService     = new S8VService();
        $this->walletService  = new WalletService($this->db);
        $this->auditService   = new AuditService($this->db);
        $this->userId         = \Middleware\AuthMiddleware::getUserId();
    }


    // ── Public Endpoints ───────────────────────────────────────────────────

    /**
     * GET /api-services/requests
     *
     * Returns a paginated list of all API requests for the authenticated user.
     * Does NOT include result_data (PDF) to keep responses lean.
     *
     * Query params:
     *   page   int   Page number (1-based, default 1)
     *   status string Filter by gv_status (optional)
     *   slug   string Filter by service slug (optional, via service name join)
     */
    public function listRequests(): void
    {
        $page   = max(1, (int)($_GET['page']   ?? 1));
        $status = trim($_GET['status'] ?? '');
        $slug   = trim($_GET['slug']   ?? '');
        $offset = ($page - 1) * self::PAGE_SIZE;

        $where   = ['at.user_id = ?'];
        $params  = [$this->userId];

        if ($status !== '') {
            $allowed = ['pending', 'processing', 'completed', 'failed', 'refunded'];
            if (in_array($status, $allowed, true)) {
                $where[]  = 'at.gv_status = ?';
                $params[] = $status;
            }
        }

        if ($slug !== '') {
            $where[]  = 's.slug = ?';
            $params[] = $slug;
        }

        $whereClause = implode(' AND ', $where);

        try {
            // Total count
            $countParams = $params;
            $totalStmt = $this->db->prepare("
                SELECT COUNT(*)
                FROM api_transactions at
                JOIN services s ON s.id = at.service_id
                WHERE {$whereClause}
            ");
            $totalStmt->execute($countParams);
            $total = (int)$totalStmt->fetchColumn();

            // Paginated results (optimized lean projection)
            $listParams   = $params;
            $listParams[] = self::PAGE_SIZE;
            $listParams[] = $offset;

            $stmt = $this->db->prepare("
                SELECT
                    at.gv_reference,
                    at.gv_status,
                    at.provider_status,
                    at.result_type,
                    CASE
                        WHEN at.result_data IS NULL OR at.result_data = '' THEN NULL
                        WHEN at.result_data LIKE 'data:application/pdf%' OR at.result_data LIKE 'JVBERi%' THEN NULL
                        ELSE at.result_data
                    END AS result_data,
                    (at.result_data IS NOT NULL AND at.result_data != '') AS has_result,
                    at.penalty_deducted,
                    at.refund_amount,
                    at.variant_key,
                    at.input_method,
                    at.input_summary,
                    at.error_code,
                    at.error_message,
                    at.provider_ticket_id,
                    at.submitted_at,
                    at.completed_at,
                    at.last_checked_at,
                    s.name   AS service_name,
                    s.slug   AS service_slug,
                    sp.price AS price_paid
                FROM api_transactions at
                JOIN services s  ON s.id  = at.service_id
                LEFT JOIN service_pricing sp ON sp.id = at.pricing_id
                WHERE {$whereClause}
                ORDER BY at.submitted_at DESC
                LIMIT ? OFFSET ?
            ");
            $stmt->execute($listParams);

            // Stream row-by-row to avoid OOM when result_data contains base64 PDFs
            $items = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $items[] = $this->formatListRow($row);
                unset($row);
            }

            Response::success([
                'items'       => $items,
                'requests'    => $items,
                'data'        => $items,
                'total'       => $total,
                'page'        => $page,
                'page_size'   => self::PAGE_SIZE,
                'total_pages' => (int)ceil($total / self::PAGE_SIZE),
            ]);

        } catch (\Throwable $e) {
            error_log('[ApiStatusController] listRequests error: ' . $e->getMessage());
            Response::error('Failed to load requests: ' . $e->getMessage(), [], 500);
        }
    }

    /**
     * GET /api-services/requests/{ref}
     *
     * Returns full detail for a single api_transaction.
     * Includes all fields EXCEPT result_data (PDF).
     * Client should call /pdf endpoint for the actual PDF.
     */
    public function getRequest(string $ref): void
    {
        $tx = $this->findTransaction($ref);
        if (!$tx) {
            Response::error('Request not found.', [], 404);
            return;
        }

        $tx = $this->refreshS8vFailedDiagnosticsIfNeeded($tx);

        Response::success($this->formatDetailRow($tx));
    }

    /**
     * POST /api-services/requests/{ref}/poll
     *
     * Polls TechHub for the latest status of an async (ticket) request.
     * Rate-limited to once per MIN_POLL_INTERVAL_SECONDS.
     *
     * On status change to 'success', updates gv_status → 'completed'
     * and stores result_data. On 'failed', updates gv_status → 'failed'.
     */
    public function pollStatus(string $ref): void
    {
        $tx = $this->findTransaction($ref);
        if (!$tx) {
            Response::error('Request not found.', [], 404);
            return;
        }

        // Only async (ticket) requests can be polled
        if ($tx['result_type'] !== 'ticket') {
            Response::error('This request is not an async ticket — cannot poll status.', [], 400);
            return;
        }

        // Already in a terminal state
        if (in_array($tx['gv_status'], ['completed', 'failed', 'refunded'], true)) {
            $tx = $this->refreshS8vFailedDiagnosticsIfNeeded($tx);
            Response::success($this->formatDetailRow($tx));
            return;
        }

        // Rate limit: prevent hammering the provider
        if (!empty($tx['last_checked_at'])) {
            $lastChecked = strtotime($tx['last_checked_at']);
            $elapsed     = time() - $lastChecked;
            if ($elapsed < self::MIN_POLL_INTERVAL_SECONDS) {
                $waitSecs = self::MIN_POLL_INTERVAL_SECONDS - $elapsed;
                Response::error(
                    "Please wait {$waitSecs} seconds before polling again.",
                    ['retry_after' => $waitSecs],
                    429
                );
                return;
            }
        }

        $providerName = !empty($tx['provider']) ? strtolower(trim($tx['provider'])) : (!empty($tx['provider_name']) ? strtolower(trim($tx['provider_name'])) : 'techhub');

        // No ticket ID — can't poll (unless S8V has input_summary tracking ID fallback)
        if (empty($tx['provider_ticket_id']) && !($providerName === 's8v' && !empty($tx['input_summary']))) {
            Response::error('No ticket ID available for this request.', [], 422);
            return;
        }

        try {
            // Update last_checked_at before calling provider
            $this->db->prepare("UPDATE api_transactions SET last_checked_at = NOW() WHERE id = ?")
                     ->execute([$tx['id']]);

            // Call appropriate provider
            if ($providerName === 's8v') {
                $statusResult = $this->s8vService->checkAsyncStatus(
                    $tx['service_slug'],
                    $tx['variant_key'],
                    (string)($tx['provider_ticket_id'] ?? ''),
                    $tx['input_summary'] // passed for tracking ID fallback lookup
                );
            } else {
                $statusResult = $this->techHubService->checkAsyncStatus(
                    $tx['service_slug'],
                    $tx['variant_key'],
                    $tx['provider_ticket_id']
                );
            }

            if (!$statusResult['success']) {
                Response::error(
                    'Status check failed: ' . ($statusResult['error_message'] ?? 'Unknown error'),
                    ['error_code' => $statusResult['error_code'] ?? null],
                    502
                );
                return;
            }

            // Update DB based on new status
            $this->applyStatusUpdate($tx, $statusResult);

            // Re-fetch updated row
            $updated = $this->findTransactionById($tx['id']);

            $this->auditService->log(
                'API_POLL_STATUS',
                $tx['id'],
                'user',
                $this->userId,
                null, null,
                "Polled status for {$ref}: provider_status={$statusResult['provider_status']}"
            );

            Response::success($this->formatDetailRow($updated));

        } catch (Exception $e) {
            Response::error('Status poll error: ' . $e->getMessage(), [], 500);
        }
    }

    /**
     * GET /api-services/requests/{ref}/pdf
     *
     * Returns the base64-encoded PDF for a completed sync (pdf_base64) request.
     * The PDF is served as JSON {pdf_base64: "..."} so the frontend can render
     * it inline or trigger a download without a separate streaming endpoint.
     *
     * For simplicity and security (no separate file serving), we return base64.
     * The frontend already handles this pattern from the initial submit response.
     */
    public function downloadPdf(string $ref): void
    {
        $tx = $this->findTransaction($ref);
        if (!$tx) {
            Response::error('Request not found.', [], 404);
            return;
        }

        if ($tx['gv_status'] !== 'completed') {
            Response::error('PDF is not available — request status is: ' . $tx['gv_status'], [], 422);
            return;
        }

        if (empty($tx['result_data'])) {
            Response::error('PDF data not found for this request.', [], 404);
            return;
        }

        $pdfBase64 = $tx['result_data'];
        $fileName  = 'NIN_Slip_' . $ref . '.pdf';
        $decoded   = json_decode($tx['result_data'], true);

        if (is_array($decoded)) {
            if (!empty($decoded['pdf_base64'])) {
                $pdfBase64 = $decoded['pdf_base64'];
                $fileName  = $decoded['file_name'] ?? $fileName;
            } elseif (in_array($tx['service_slug'] ?? '', ['bvn-retrieval', 'bvn-verification'], true)) {
                require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                $slipRes = \Services\SlipGeneratorService::generateBvnSlip($decoded, $tx['variant_key'] ?? null);
                if ($slipRes['success']) {
                    $pdfBase64 = $slipRes['pdf_base64'];
                    $fileName = $slipRes['filename'];
                    $decoded['pdf_base64'] = $pdfBase64;
                    $decoded['file_name'] = $fileName;
                    $this->db->prepare("UPDATE api_transactions SET result_type = 'pdf_base64', result_data = ? WHERE id = ?")
                             ->execute([json_encode($decoded), $tx['id']]);
                }
            } elseif (in_array($tx['service_slug'] ?? '', ['personalization', 'nin-personalization', 'nin-verification'], true)) {
                // Generate NIN slip on-demand if missing
                if (empty($decoded['slip_type'])) {
                    if (!empty($tx['variant_key'])) {
                        $decoded['slip_type'] = $tx['variant_key'];
                    } elseif (in_array($tx['service_slug'] ?? '', ['personalization', 'nin-personalization'], true)) {
                        $decoded['slip_type'] = 'standard';
                    }
                }
                require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                $slipRes = \Services\SlipGeneratorService::generateNinSlip($decoded);
                if ($slipRes['success']) {
                    $pdfBase64 = $slipRes['pdf_base64'];
                    $fileName  = $slipRes['filename'];
                    $decoded['pdf_base64']    = $pdfBase64;
                    $decoded['file_name']     = $fileName;
                    $decoded['formatted_nin'] = $slipRes['nin'];
                    $this->db->prepare("UPDATE api_transactions SET result_type = 'pdf_base64', result_data = ? WHERE id = ?")
                             ->execute([json_encode($decoded), $tx['id']]);
                }
            }
        }

        if (empty($pdfBase64) || !is_string($pdfBase64) || (!str_starts_with(trim($pdfBase64), 'data:application/pdf') && !str_starts_with(trim($pdfBase64), 'JVBERi'))) {
            Response::error('This request does not have a downloadable PDF slip.', [], 400);
            return;
        }

        $this->auditService->log(
            'API_PDF_DOWNLOAD',
            $tx['id'],
            'user',
            $this->userId,
            null, null,
            "PDF download for {$ref}"
        );

        Response::success([
            'gv_reference' => $ref,
            'service_name' => $tx['service_name'],
            'file_name'    => $fileName,
            'pdf_base64'   => $pdfBase64,
        ]);
    }

    // ── Private Helpers ────────────────────────────────────────────────────

    /**
     * Find a single api_transaction by GV reference for the current user.
     * Joins services and service_pricing to get names/prices.
     */
    private function findTransaction(string $ref): ?array
    {
        $stmt = $this->db->prepare("
            SELECT
                at.*,
                s.name AS service_name,
                s.slug AS service_slug,
                s.failure_penalty_fee,
                s.provider_name,
                sp.price AS price_paid
            FROM api_transactions at
            JOIN services s  ON s.id  = at.service_id
            JOIN service_pricing sp ON sp.id = at.pricing_id
            WHERE at.gv_reference = ? AND at.user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$ref, $this->userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Re-query S8V if a failed personalization transaction is missing IPE diagnostics or refund metadata.
     */
    private function refreshS8vFailedDiagnosticsIfNeeded(array $tx): array
    {
        $providerName = !empty($tx['provider']) ? strtolower(trim($tx['provider'])) : (!empty($tx['provider_name']) ? strtolower(trim($tx['provider_name'])) : 'techhub');
        $isPersonalization = in_array($tx['service_slug'] ?? '', ['personalization', 'nin-personalization'], true);

        if (
            $providerName !== 's8v' ||
            !$isPersonalization ||
            ($tx['gv_status'] ?? '') !== 'failed' ||
            (empty($tx['provider_ticket_id']) && empty($tx['input_summary']))
        ) {
            return $tx;
        }

        $errCode = $tx['error_code'] ?? '';
        $errMsg  = $tx['error_message'] ?? '';
        $needsRefresh = (
            $errCode !== 'FAILED_IPE_CLEARANCE_REQUIRED' ||
            empty($tx['result_data']) ||
            stripos($errMsg, 'Provider processing failed') !== false ||
            stripos($errMsg, 'No matching record found') !== false ||
            empty($tx['refund_issued'])
        );

        if (!$needsRefresh) {
            return $tx;
        }

        try {
            $statusResult = $this->s8vService->checkAsyncStatus(
                $tx['service_slug'],
                $tx['variant_key'] ?? null,
                (string)($tx['provider_ticket_id'] ?? ''),
                $tx['input_summary'] ?? null
            );

            if (!empty($statusResult['success']) && !empty($statusResult['is_complete'])) {
                $this->applyStatusUpdate($tx, $statusResult);
                $updated = $this->findTransactionById((int)$tx['id']);
                if ($updated) {
                    return $updated;
                }
            }
        } catch (\Throwable $e) {
            error_log('[ApiStatusController] S8V diagnostic refresh failed for ' . ($tx['gv_reference'] ?? '') . ': ' . $e->getMessage());
        }

        return $tx;
    }

    /**
     * Find a single api_transaction by internal ID.
     */
    private function findTransactionById(int $id): ?array
    {
        $stmt = $this->db->prepare("
            SELECT
                at.*,
                s.name AS service_name,
                s.slug AS service_slug,
                s.failure_penalty_fee,
                s.provider_name,
                sp.price AS price_paid
            FROM api_transactions at
            JOIN services s  ON s.id  = at.service_id
            JOIN service_pricing sp ON sp.id = at.pricing_id
            WHERE at.id = ? AND at.user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$id, $this->userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Apply a provider status update to an api_transaction row.
     * Handles successful completion and in-flight failure partial refunds.
     */
    private function applyStatusUpdate(array $tx, array $statusResult): void
    {
        $txId           = (int)$tx['id'];
        $providerStatus = $statusResult['provider_status'] ?? 'pending';

        if ($statusResult['is_complete'] && !$statusResult['is_failed']) {
            // Provider succeeded — mark completed
            $rawResultData = $statusResult['result_data'] ?? [];
            $serviceSlug = $tx['service_slug'] ?? '';
            $resultType  = $tx['result_type'] ?? 'ticket';

            if ($serviceSlug === 'bvn-retrieval' && is_array($rawResultData)) {
                require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                $slipRes = \Services\SlipGeneratorService::generateBvnSlip($rawResultData, $tx['variant_key'] ?? null);
                if ($slipRes['success']) {
                    $rawResultData['pdf_base64'] = $slipRes['pdf_base64'];
                    $rawResultData['file_name'] = $slipRes['filename'];
                    $resultType = 'pdf_base64';
                }
            } elseif (in_array($serviceSlug, ['personalization', 'nin-personalization'], true) && is_array($rawResultData)) {
                if (empty($rawResultData['pdf_base64'])) {
                    if (empty($rawResultData['slip_type'])) {
                        $rawResultData['slip_type'] = !empty($tx['variant_key']) ? $tx['variant_key'] : 'standard';
                    }
                    require_once __DIR__ . '/../Services/SlipGeneratorService.php';
                    $slipRes = \Services\SlipGeneratorService::generateNinSlip($rawResultData);
                    if ($slipRes['success']) {
                        $rawResultData['pdf_base64']    = $slipRes['pdf_base64'];
                        $rawResultData['file_name']     = $slipRes['filename'];
                        $rawResultData['formatted_nin'] = $slipRes['nin'];
                        $resultType = 'pdf_base64';
                    }
                } else {
                    $resultType = 'pdf_base64';
                }
            }

            $resultData = !empty($rawResultData) ? json_encode($rawResultData) : null;

            $this->db->prepare("
                UPDATE api_transactions
                SET gv_status            = 'completed',
                    provider_status      = ?,
                    result_type          = ?,
                    result_data          = ?,
                    completed_at         = NOW()
                WHERE id = ?
            ")->execute([$providerStatus, $resultType, $resultData, $txId]);

        } elseif ($statusResult['is_failed']) {
            // Provider failed — execute non-refundable processing fee partial refund
            $pricePaid  = (float)($tx['price_paid'] ?? 0.00);
            $penaltyFee = (float)($tx['failure_penalty_fee'] ?? 0.00);
            $providerName = !empty($tx['provider']) ? strtolower(trim($tx['provider'])) : (!empty($tx['provider_name']) ? strtolower(trim($tx['provider_name'])) : 'techhub');
            if ($penaltyFee <= 0 && $providerName === 's8v' && in_array($tx['service_slug'] ?? '', ['personalization', 'nin-personalization'], true)) {
                $penaltyFee = 100.00;
            }

            // Refund = Paid minus Penalty Fee (e.g. ₦1,000 - ₦100 = ₦900)
            $refundAmount = max(0.00, $pricePaid - $penaltyFee);

            // Execute wallet credit if not already refunded
            if ((int)($tx['refund_issued'] ?? 0) === 0 && $refundAmount > 0) {
                $serviceName = $tx['service_name'] ?? 'Service';
                $penaltyText = $penaltyFee > 0 ? " (₦" . number_format($refundAmount, 2) . " refunded, ₦" . number_format($penaltyFee, 2) . " processing fee applied)" : "";
                $desc = "Refund: {$serviceName}{$penaltyText} — Ref: {$tx['gv_reference']}";

                $this->walletService->creditAtomically(
                    (int)$tx['user_id'],
                    $refundAmount,
                    $desc,
                    $txId
                );
            }

            $userReason = $statusResult['error_message'] ?? 'No record found on identity registry for this request.';
            $feeNotice  = $penaltyFee > 0 ? " ₦" . number_format($penaltyFee, 2) . " processing fee applied. ₦" . number_format($refundAmount, 2) . " returned to wallet." : " Full fee refunded to wallet.";

            $fullErrorMsg = (stripos($userReason, 'processing fee applied') !== false || stripos($userReason, 'returned to wallet') !== false)
                ? $userReason
                : $userReason . $feeNotice;

            $updateSets = [
                "gv_status        = 'failed'",
                "provider_status  = ?",
                "refund_issued    = 1",
                "penalty_deducted = ?",
                "refund_amount    = ?",
                "error_message    = ?",
                "completed_at     = NOW()"
            ];
            $params = [
                $providerStatus,
                $penaltyFee,
                $refundAmount,
                $fullErrorMsg
            ];

            if (!empty($statusResult['error_code'])) {
                $updateSets[] = "error_code = ?";
                $params[] = $statusResult['error_code'];
            }
            if (!empty($statusResult['result_data'])) {
                $updateSets[] = "result_data = ?";
                $params[] = json_encode($statusResult['result_data']);
            }

            $params[] = $txId;

            $sql = "UPDATE api_transactions SET " . implode(", ", $updateSets) . " WHERE id = ?";
            $this->db->prepare($sql)->execute($params);

        } else {
            // Still in progress — update provider_status only
            $this->db->prepare("
                UPDATE api_transactions
                SET provider_status = ?
                WHERE id = ?
            ")->execute([$providerStatus, $txId]);
        }
    }


    /**
     * Format a row for the list endpoint (lean — no PDF data).
     */
    private function formatListRow(array $row): array
    {
        $leanResultData = null;
        if (!empty($row['result_data'])) {
            $parsed = is_array($row['result_data']) ? $row['result_data'] : json_decode($row['result_data'], true);
            if (is_array($parsed)) {
                unset($parsed['pdf_base64'], $parsed['photo'], $parsed['image'], $parsed['passport'], $parsed['passportPhoto']);
                if (isset($parsed['data']) && is_array($parsed['data'])) {
                    unset($parsed['data']['pdf_base64'], $parsed['data']['photo'], $parsed['data']['image'], $parsed['data']['passport'], $parsed['data']['passportPhoto']);
                }
                $leanResultData = $parsed;
            }
        }

        return [
            'gv_reference'      => $row['gv_reference'],
            'service_name'      => $row['service_name'],
            'service_slug'      => $row['service_slug'],
            'variant_key'       => $row['variant_key'],
            'input_method'      => $row['input_method'],
            'input_summary'     => $row['input_summary'] ?? null,
            'gv_status'         => $row['gv_status'],
            'provider_status'   => $row['provider_status'],
            'result_type'       => $row['result_type'],
            'result_data'       => $leanResultData,
            'has_result'        => !empty($row['has_result']) || !empty($leanResultData),
            'penalty_deducted'  => (float)($row['penalty_deducted'] ?? 0),
            'refund_amount'     => (float)($row['refund_amount'] ?? 0),
            'has_pdf'           => ($row['result_type'] === 'pdf_base64' && $row['gv_status'] === 'completed'),
            'ticket_id'         => $row['provider_ticket_id'] ?? null,
            'provider_ticket_id'=> $row['provider_ticket_id'] ?? null,
            'price_paid'        => (float)($row['price_paid'] ?? 0),
            'error_code'        => $row['error_code']  ?? null,
            'error_message'     => $row['error_message'] ?? null,
            'submitted_at'      => $row['submitted_at'],
            'completed_at'      => $row['completed_at'] ?? null,
            'last_checked_at'   => $row['last_checked_at'] ?? null,
        ];
    }

    /**
     * Format a row for the detail endpoint (full — except PDF data itself).
     */
    private function formatDetailRow(array $row): array
    {
        $base = $this->formatListRow($row);
        $base['input_summary']    = $row['input_summary'] ?? null;
        $base['provider']         = $row['provider']      ?? 'techhub';
        $base['provider_txn_id']  = $row['provider_txn_id'] ?? null;
        return $base;
    }
}
