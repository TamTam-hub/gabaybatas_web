<?php

declare(strict_types=1);

// What the resident needs to pay the filing fee for one of their cases: the amount,
// the GCash account (from the admin's Payment Settings) and the latest payment.

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../config/payments.php';

api_require_method('GET');

$user = api_current_user($conn);
if (!$user) {
    api_error('Unauthorized.', 401);
}

$caseIdRaw = trim((string)($_GET['case_id'] ?? ''));
$userId = (int)($user['user_id'] ?? 0);
$stmt = $conn->prepare("SELECT id, case_id, kp_status FROM cases WHERE (CAST(id AS CHAR) = ? OR LOWER(case_id) = LOWER(?)) AND user_id = ? AND archived_at IS NULL LIMIT 1");
$stmt->bind_param('ssi', $caseIdRaw, $caseIdRaw, $userId);
$stmt->execute();
$case = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$case) {
    api_error('Case not found.', 404);
}

$settings = gabaybatas_payment_settings($conn);
$latest = gabaybatas_case_payments($conn, (int)$case['id'])[0] ?? null;

api_success([
    'message' => 'Payment details loaded.',
    'data' => [
        'case_id' => (string)$case['case_id'],
        'payment_required' => $case['kp_status'] === 'awaiting_payment',
        'amount' => $settings['amount'],
        'amount_label' => gabaybatas_peso($settings['amount']),
        'account_name' => $settings['account_name'],
        'number' => $settings['number'],
        'qr_available' => $settings['qr_file'] !== '',
        // The case number goes in the GCash message, so staff can match the payment.
        'note' => (string)$case['case_id'],
        'latest_payment' => $latest ? [
            'status' => (string)$latest['status'],
            'reject_reason' => (string)($latest['reject_reason'] ?? ''),
            'reference_number' => (string)($latest['reference_number'] ?? ''),
            'submitted_at' => api_iso_timestamp($latest['submitted_at']),
        ] : null,
    ],
]);
