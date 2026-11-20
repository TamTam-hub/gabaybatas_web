<?php

declare(strict_types=1);

// The barangay's GCash QR image, for signed-in residents (the app's payment page).

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../config/payments.php';

api_require_method('GET');

if (!api_current_user($conn)) {
    api_error('Unauthorized.', 401);
}

$qr = gabaybatas_payment_settings($conn)['qr_file'];
if ($qr === '') {
    api_error('No QR code is set.', 404);
}
$ext = strtolower(pathinfo($qr, PATHINFO_EXTENSION));
header_remove('Content-Type');
gabaybatas_send_payment_image($qr, ['png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg');
