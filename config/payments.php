<?php
/**
 * Filing fee payment (GCash, checked by staff).
 *
 * After staff confirm that a complaint is covered by the KP, the case waits in
 * "awaiting_payment" until the resident pays the filing fee in the app and staff
 * verify it; only then is the case accepted. The amount and the GCash account
 * are set by the admin (Payment Settings) and kept in the database, not in code.
 */

if (!defined('GABAYBATAS_PAYMENT_DIR')) {
    // Inside storage/, which the web server does not serve directly.
    define('GABAYBATAS_PAYMENT_DIR', __DIR__ . '/../storage/payments');
}

if (!function_exists('gabaybatas_payments_ensure_schema')) {
    function gabaybatas_payments_ensure_schema(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $conn->query(
            "CREATE TABLE IF NOT EXISTS app_settings (
                setting_key   VARCHAR(80) NOT NULL PRIMARY KEY,
                setting_value TEXT NULL,
                updated_by    INT NULL,
                updated_at    DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $conn->query(
            "CREATE TABLE IF NOT EXISTS kp_payments (
                id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                case_id           INT NOT NULL,
                user_id           INT NULL,
                amount            DECIMAL(10,2) NOT NULL,
                method            VARCHAR(20) NOT NULL DEFAULT 'gcash',
                reference_number  VARCHAR(64) NULL,
                screenshot_file   VARCHAR(255) NULL,
                screenshot_mime   VARCHAR(80) NULL,
                status            VARCHAR(20) NOT NULL DEFAULT 'submitted',
                reject_reason     TEXT NULL,
                or_number         VARCHAR(50) NULL,
                submitted_at      DATETIME NOT NULL,
                reviewed_by       INT NULL,
                reviewed_at       DATETIME NULL,
                KEY idx_case (case_id),
                KEY idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}

if (!function_exists('gabaybatas_setting')) {
    function gabaybatas_setting(mysqli $conn, string $key, string $default = ''): string
    {
        gabaybatas_payments_ensure_schema($conn);
        $stmt = $conn->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1');
        if (!$stmt) {
            return $default;
        }
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (string)$row['setting_value'] : $default;
    }
}

if (!function_exists('gabaybatas_save_setting')) {
    function gabaybatas_save_setting(mysqli $conn, string $key, string $value, int $userId): void
    {
        gabaybatas_payments_ensure_schema($conn);
        $stmt = $conn->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()'
        );
        $stmt->bind_param('ssi', $key, $value, $userId);
        $stmt->execute();
        $stmt->close();
    }
}

if (!function_exists('gabaybatas_payment_settings')) {
    /** @return array{amount: float, account_name: string, number: string, qr_file: string} */
    function gabaybatas_payment_settings(mysqli $conn): array
    {
        return [
            'amount'       => (float)gabaybatas_setting($conn, 'filing_fee_amount', '0'),
            'account_name' => gabaybatas_setting($conn, 'gcash_account_name'),
            'number'       => gabaybatas_setting($conn, 'gcash_number'),
            'qr_file'      => gabaybatas_setting($conn, 'gcash_qr_file'),
        ];
    }
}

if (!function_exists('gabaybatas_filing_fee_required')) {
    /** A fee of 0 turns the payment step off: staff accept covered cases directly. */
    function gabaybatas_filing_fee_required(mysqli $conn): bool
    {
        return gabaybatas_payment_settings($conn)['amount'] > 0;
    }
}

if (!function_exists('gabaybatas_peso')) {
    function gabaybatas_peso(float $amount): string
    {
        return '₱' . number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }
}

if (!function_exists('gabaybatas_case_payments')) {
    /** Every payment attempt for a case, newest first. */
    function gabaybatas_case_payments(mysqli $conn, int $caseId): array
    {
        gabaybatas_payments_ensure_schema($conn);
        $stmt = $conn->prepare('SELECT * FROM kp_payments WHERE case_id = ? ORDER BY id DESC');
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $caseId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('gabaybatas_payment_status_label')) {
    function gabaybatas_payment_status_label(string $status): string
    {
        return [
            'submitted' => 'Waiting for verification',
            'verified'  => 'Verified',
            'rejected'  => 'Rejected',
        ][$status] ?? ucfirst($status);
    }
}

if (!function_exists('gabaybatas_store_payment_image')) {
    /**
     * Saves an uploaded image (screenshot or QR) under storage/payments.
     * Returns [stored file name, mime type] or null if it is not an accepted image.
     */
    function gabaybatas_store_payment_image(array $file, string $prefix): ?array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            return null;
        }
        if ((int)$file['size'] <= 0 || (int)$file['size'] > 8 * 1024 * 1024) {
            return null;
        }
        $info = @getimagesize((string)$file['tmp_name']);
        $types = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_WEBP => ['webp', 'image/webp']];
        if (!$info || !isset($types[$info[2]])) {
            return null;
        }
        [$ext, $mime] = $types[$info[2]];
        if (!is_dir(GABAYBATAS_PAYMENT_DIR)) {
            @mkdir(GABAYBATAS_PAYMENT_DIR, 0775, true);
        }
        $name = $prefix . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
        if (!move_uploaded_file((string)$file['tmp_name'], GABAYBATAS_PAYMENT_DIR . '/' . $name)) {
            return null;
        }
        return [$name, $mime];
    }
}

if (!function_exists('gabaybatas_send_payment_image')) {
    /** Streams a stored payment image to the browser or app. */
    function gabaybatas_send_payment_image(string $storedName, string $mime): void
    {
        $path = GABAYBATAS_PAYMENT_DIR . '/' . basename($storedName);
        if ($storedName === '' || !is_file($path)) {
            http_response_code(404);
            exit('Not found');
        }
        header('Content-Type: ' . ($mime !== '' ? $mime : 'image/jpeg'));
        header('Content-Length: ' . (string)filesize($path));
        header('Cache-Control: private, max-age=300');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit();
    }
}
