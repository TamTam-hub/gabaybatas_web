<?php
/**
 * KP Filing Fee Payment Handler
 * Staff verify or reject the GCash payment a resident sent from the app. A verified
 * payment accepts the case for KP processing. For a walk-in complaint (no app
 * account), staff record the fee paid at the Barangay Hall instead.
 */
session_start();

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'barangay') {
    header('Location: ../login.php');
    exit();
}

require_once '../config/database.php';
require_once '../config/kp.php';
require_once '../config/payments.php';
require_once __DIR__ . '/../includes/barangay_auth.php';
gabaybatas_block_barangay_delete_requests();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: cases.php');
    exit();
}

$caseId    = (int)($_POST['case_id'] ?? 0);
$action    = trim($_POST['action'] ?? '');
$paymentId = (int)($_POST['payment_id'] ?? 0);
$orNumber  = trim($_POST['or_number'] ?? '');
$reason    = trim($_POST['reject_reason'] ?? '');
$userId    = (int)($_SESSION['user_id'] ?? 0);

$stmt = $conn->prepare("SELECT id, kp_status, user_id FROM cases WHERE id = ? AND archived_at IS NULL LIMIT 1");
$stmt->bind_param('i', $caseId);
$stmt->execute();
$case = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$case) {
    header('Location: cases.php');
    exit();
}

$fail = static function (string $code) use ($caseId): void {
    header("Location: case_process.php?id={$caseId}&kp_error={$code}#review");
    exit();
};
if ((string)$case['kp_status'] !== 'awaiting_payment') {
    $fail('invalid_stage');
}

// Accept the case: the same mediation deadline as a direct acceptance (kp_review.php).
$acceptCase = static function (string $paidBy) use ($conn, $caseId, $userId, $fail): void {
    if (!kp_transition_case($conn, $caseId, 'accepted')) {
        $fail('invalid_transition');
    }
    $deadline = date('Y-m-d', strtotime('+15 days'));
    $upd = $conn->prepare("UPDATE cases SET mediation_deadline = ? WHERE id = ? LIMIT 1");
    $upd->bind_param('si', $deadline, $caseId);
    $upd->execute();
    $upd->close();
    kp_log_event($conn, $caseId, 'intake', 'accepted', 'payment_verified',
        'Filing fee paid — case accepted for KP processing', $paidBy, $userId);
};

$now = date('Y-m-d H:i:s');

switch ($action) {
    // ── GCash payment from the app ──
    case 'verify':
    case 'reject':
        $stmt = $conn->prepare("SELECT * FROM kp_payments WHERE id = ? AND case_id = ? AND status = 'submitted' LIMIT 1");
        $stmt->bind_param('ii', $paymentId, $caseId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payment) {
            $fail('payment_not_found');
        }

        if ($action === 'reject') {
            if ($reason === '') {
                $fail('payment_reason_required');
            }
            $upd = $conn->prepare("UPDATE kp_payments SET status = 'rejected', reject_reason = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? LIMIT 1");
            $upd->bind_param('sisi', $reason, $userId, $now, $paymentId);
            $upd->execute();
            $upd->close();
            kp_log_event($conn, $caseId, 'intake', 'awaiting_payment', 'payment_rejected',
                'Filing fee payment not verified', "Reason: {$reason}\nThe resident was asked to pay again.", $userId);
            break;
        }

        $orValue = $orNumber !== '' ? $orNumber : null;
        $upd = $conn->prepare("UPDATE kp_payments SET status = 'verified', or_number = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? LIMIT 1");
        $upd->bind_param('sisi', $orValue, $userId, $now, $paymentId);
        $upd->execute();
        $upd->close();
        $acceptCase(gabaybatas_peso((float)$payment['amount']) . ' paid through GCash'
            . ((string)$payment['reference_number'] !== '' ? "\nReference No.: {$payment['reference_number']}" : '')
            . ($orNumber !== '' ? "\nOfficial Receipt No.: {$orNumber}" : ''));
        break;

    // ── Walk-in complaint: the fee was paid at the Barangay Hall ──
    case 'record_hall':
        if (!empty($case['user_id'])) {
            $fail('invalid_stage');
        }
        if ($orNumber === '') {
            $fail('payment_or_required');
        }
        $amount = gabaybatas_payment_settings($conn)['amount'];
        $ins = $conn->prepare(
            "INSERT INTO kp_payments (case_id, user_id, amount, method, status, or_number, submitted_at, reviewed_by, reviewed_at)
             VALUES (?, NULL, ?, 'barangay_hall', 'verified', ?, ?, ?, ?)"
        );
        $ins->bind_param('idssis', $caseId, $amount, $orNumber, $now, $userId, $now);
        $ins->execute();
        $ins->close();
        $acceptCase(gabaybatas_peso($amount) . " paid at the Barangay Hall\nOfficial Receipt No.: {$orNumber}");
        break;

    default:
        $fail('invalid_input');
}

header("Location: case_process.php?id={$caseId}&saved=1#review");
exit();
