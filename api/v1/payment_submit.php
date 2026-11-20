<?php

declare(strict_types=1);

// The resident sends the filing fee payment: a screenshot of the GCash receipt
// (required) and the reference number (optional). Staff then verify or reject it.

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../config/kp.php';
require_once __DIR__ . '/../../config/payments.php';

api_require_method('POST');

$user = api_current_user($conn);
if (!$user) {
    api_error('Unauthorized.', 401);
}

$caseIdRaw = trim((string)($_POST['case_id'] ?? ''));
$reference = trim((string)($_POST['reference_number'] ?? ''));
$userId = (int)($user['user_id'] ?? 0);

$stmt = $conn->prepare("SELECT id, case_id, kp_status FROM cases WHERE (CAST(id AS CHAR) = ? OR LOWER(case_id) = LOWER(?)) AND user_id = ? AND archived_at IS NULL LIMIT 1");
$stmt->bind_param('ssi', $caseIdRaw, $caseIdRaw, $userId);
$stmt->execute();
$case = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$case) {
    api_error('Case not found.', 404);
}
$caseId = (int)$case['id'];

if ($case['kp_status'] !== 'awaiting_payment') {
    api_error('This case does not need a payment right now.', 409);
}
$latest = gabaybatas_case_payments($conn, $caseId)[0] ?? null;
if ($latest && $latest['status'] === 'submitted') {
    api_error('Your payment was already sent and is being checked by the barangay.', 409);
}
if (mb_strlen($reference) > 64) {
    api_error('The reference number is too long.', 422);
}

$stored = isset($_FILES['screenshot']) ? gabaybatas_store_payment_image($_FILES['screenshot'], 'pay') : null;
if (!$stored) {
    api_error('Attach a screenshot of your GCash receipt (JPG or PNG, up to 8 MB).', 422);
}
[$fileName, $mime] = $stored;

$amount = gabaybatas_payment_settings($conn)['amount'];
$referenceValue = $reference !== '' ? $reference : null;
$ins = $conn->prepare(
    "INSERT INTO kp_payments (case_id, user_id, amount, method, reference_number, screenshot_file, screenshot_mime, status, submitted_at)
     VALUES (?, ?, ?, 'gcash', ?, ?, ?, 'submitted', NOW())"
);
$ins->bind_param('iidsss', $caseId, $userId, $amount, $referenceValue, $fileName, $mime);
if (!$ins->execute()) {
    @unlink(GABAYBATAS_PAYMENT_DIR . '/' . $fileName);
    api_error('Unable to save your payment right now. Please try again.', 500);
}
$ins->close();

kp_log_event($conn, $caseId, 'intake', 'awaiting_payment', 'payment_submitted',
    'Filing fee payment sent by the resident',
    gabaybatas_peso($amount) . ' through GCash' . ($reference !== '' ? "\nReference No.: {$reference}" : ''),
    null);

api_success([
    'message' => 'Payment sent. The barangay will check it and accept your complaint once it is verified.',
    'data' => ['status' => 'submitted'],
]);
