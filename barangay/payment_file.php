<?php
/**
 * Shows a resident's payment screenshot to barangay staff and the admin.
 * The files are kept in storage/payments, which is not served directly.
 */
session_start();

if (!in_array($_SESSION['role'] ?? '', ['barangay', 'admin'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

require_once '../config/database.php';
require_once '../config/payments.php';

gabaybatas_payments_ensure_schema($conn);
$paymentId = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare('SELECT screenshot_file, screenshot_mime FROM kp_payments WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $paymentId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

gabaybatas_send_payment_image((string)($row['screenshot_file'] ?? ''), (string)($row['screenshot_mime'] ?? ''));
