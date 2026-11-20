<?php
/**
 * Payment Settings: the filing fee and the GCash account residents pay to.
 * Kept in the database (app_settings) so the account can change without code.
 */
session_start();

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../login.php');
    exit();
}

require_once '../config/database.php';
require_once '../config/payments.php';

$userId = (int)($_SESSION['user_id'] ?? 0);
$settings = gabaybatas_payment_settings($conn);

// The current QR image, shown on this page.
if (isset($_GET['qr'])) {
    $qr = $settings['qr_file'];
    $ext = strtolower(pathinfo($qr, PATHINFO_EXTENSION));
    gabaybatas_send_payment_image($qr, ['png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg');
}

$message = '';
$messageType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $amountRaw = trim((string)($_POST['filing_fee_amount'] ?? ''));
    $name = trim((string)($_POST['gcash_account_name'] ?? ''));
    $number = preg_replace('/[^0-9+]/', '', (string)($_POST['gcash_number'] ?? ''));
    $newQr = $_FILES['gcash_qr'] ?? null;
    $hasNewQr = $newQr && ($newQr['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if ($amountRaw === '' || !is_numeric($amountRaw) || (float)$amountRaw < 0 || (float)$amountRaw > 100000) {
        $message = 'Enter the filing fee as an amount in pesos (0 turns the payment step off).';
        $messageType = 'error';
    } elseif ((float)$amountRaw > 0 && ($name === '' || $number === '' || (!$hasNewQr && $settings['qr_file'] === ''))) {
        $message = 'With a filing fee, the GCash account name, number and QR image are all required.';
        $messageType = 'error';
    } else {
        $stored = null;
        if ($hasNewQr) {
            $stored = gabaybatas_store_payment_image($newQr, 'qr');
            if (!$stored) {
                $message = 'The QR image must be a JPG, PNG or WEBP picture of up to 8 MB.';
                $messageType = 'error';
            }
        }
        if ($messageType !== 'error') {
            gabaybatas_save_setting($conn, 'filing_fee_amount', (string)round((float)$amountRaw, 2), $userId);
            gabaybatas_save_setting($conn, 'gcash_account_name', $name, $userId);
            gabaybatas_save_setting($conn, 'gcash_number', $number, $userId);
            if ($stored) {
                $old = $settings['qr_file'];
                gabaybatas_save_setting($conn, 'gcash_qr_file', $stored[0], $userId);
                if ($old !== '' && is_file(GABAYBATAS_PAYMENT_DIR . '/' . basename($old))) {
                    @unlink(GABAYBATAS_PAYMENT_DIR . '/' . basename($old));
                }
            }
            $settings = gabaybatas_payment_settings($conn);
            $message = 'Payment settings saved.';
            $messageType = 'success';
        }
    }
}

include('../includes/header_admin.php');
include('../includes/sidebar_admin.php');
?>

<div class="main">
<div class="topbar">
    <div class="topbar-left"><div class="topbar-title">Payment Settings</div></div>
    <div class="topbar-right">
        <div class="notif-btn"><i class="uil uil-bell"></i></div>
        <div class="topbar-sep"></div>
        <div class="user-pill">
            <div class="user-avatar"><i class="uil uil-user"></i></div>
            <div class="user-text">
                <strong><?= htmlspecialchars($_SESSION['name'] ?? 'Admin') ?></strong>
                <span>Administrator</span>
            </div>
        </div>
    </div>
</div>

    <div class="page-body">
        <div class="page-header">
            <div>
                <div class="page-header-sub">The filing fee residents pay in the app before their complaint is accepted</div>
            </div>
        </div>

        <?php if ($message): ?>
        <div class="alert alert-<?= $messageType ?>">
            <i class="uil uil-<?= ($messageType === 'success') ? 'check-circle' : 'exclamation-circle' ?>"></i>
            <?= htmlspecialchars($message) ?>
        </div>
        <?php endif; ?>

        <div class="settings-layout">
            <div class="card-box form-card">
                <form method="POST" enctype="multipart/form-data" class="settings-form">
                    <div class="form-group">
                        <label for="feeAmount" class="form-label">Filing Fee (₱)</label>
                        <div class="input-icon-wrap">
                            <i class="input-icon uil uil-money-bill"></i>
                            <input type="number" id="feeAmount" name="filing_fee_amount" class="form-input" min="0" step="0.01" required
                                   value="<?= htmlspecialchars(rtrim(rtrim(number_format($settings['amount'], 2, '.', ''), '0'), '.')) ?>">
                        </div>
                        <div class="form-hint">Set to 0 to turn the payment step off; staff then accept covered complaints directly.</div>
                    </div>

                    <div class="form-group">
                        <label for="gcashName" class="form-label">GCash Account Name</label>
                        <div class="input-icon-wrap">
                            <i class="input-icon uil uil-user"></i>
                            <input type="text" id="gcashName" name="gcash_account_name" class="form-input" maxlength="120"
                                   value="<?= htmlspecialchars($settings['account_name']) ?>" placeholder="Name shown on the GCash account">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="gcashNumber" class="form-label">GCash Number</label>
                        <div class="input-icon-wrap">
                            <i class="input-icon uil uil-phone"></i>
                            <input type="text" id="gcashNumber" name="gcash_number" class="form-input" maxlength="20" inputmode="tel"
                                   value="<?= htmlspecialchars($settings['number']) ?>" placeholder="09XX XXX XXXX">
                        </div>
                    </div>

                    <div class="form-group">
                        <span class="form-label">GCash QR Code</span>
                        <label for="gcashQr" class="file-drop" id="qrDrop">
                            <i class="uil uil-image-upload file-drop-icon"></i>
                            <span class="file-drop-text">
                                <strong id="qrDropTitle"><?= $settings['qr_file'] !== '' ? 'Replace the QR image' : 'Choose the QR image' ?></strong>
                                <span id="qrDropName">JPG, PNG or WEBP, up to 8 MB</span>
                            </span>
                            <span class="file-drop-btn"><i class="uil uil-upload"></i> Browse</span>
                        </label>
                        <input type="file" id="gcashQr" name="gcash_qr" class="file-hidden" accept="image/png,image/jpeg,image/webp">
                        <div class="form-hint">A screenshot of the account's "Receive money" QR from the GCash app.<?= $settings['qr_file'] !== '' ? ' Leave it empty to keep the current one.' : '' ?></div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-submit"><i class="uil uil-check"></i> Save Settings</button>
                    </div>
                </form>
            </div>

            <div class="card-box preview-card">
                <div class="tips-title"><i class="uil uil-mobile-android"></i> What residents see</div>
                <div class="pay-preview">
                    <div class="pay-preview-label">Amount to pay</div>
                    <div class="pay-preview-amount"><?= gabaybatas_peso($settings['amount']) ?></div>
                    <img id="qrPreview" alt="GCash QR code" class="pay-preview-qr"<?= $settings['qr_file'] !== '' ? ' src="payment_settings.php?qr=1&amp;v=' . urlencode($settings['qr_file']) . '"' : ' hidden' ?>>
                    <div class="pay-preview-empty" id="qrEmpty"<?= $settings['qr_file'] !== '' ? ' hidden' : '' ?>><i class="uil uil-qrcode-scan"></i> No QR code uploaded yet</div>
                    <div class="pay-preview-new" id="qrNewNote" hidden>New image: saved when you click Save Settings</div>
                    <div class="pay-preview-label">Account name</div>
                    <div class="pay-preview-value"><?= $settings['account_name'] !== '' ? htmlspecialchars($settings['account_name']) : '—' ?></div>
                    <div class="pay-preview-label">Mobile number</div>
                    <div class="pay-preview-value"><?= $settings['number'] !== '' ? htmlspecialchars($settings['number']) : '—' ?></div>
                </div>
                <p class="form-hint" style="margin-top:12px;">Use the barangay's official GCash account for real use. The fee goes to the Barangay Treasurer.</p>
            </div>
        </div>
    </div>
</div>

<style>
.main { --navy: var(--accent); --navy-dark: #0f766e; --blue-soft: var(--accent-glow); --text-muted: var(--text-sub); --green: #059669; --green-bg: #d1fae5; }
.page-header { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:20px; padding:0; }
.page-header-title { font-family:'Source Serif 4',serif; font-size:22px; font-weight:700; color:var(--text-main); margin:0 0 4px; }
.page-header-sub { font-size:13.5px; color:var(--text-muted); margin:0; }
.settings-layout { display:grid; grid-template-columns: minmax(420px, 1.5fr) minmax(300px, 1fr); gap:20px; align-items:start; }

.alert { padding:14px 16px; border-radius:6px; display:flex; align-items:center; gap:12px; margin-bottom:20px; font-size:13.5px; font-weight:500; }
.alert-success { background:var(--green-bg); color:var(--green); border:1px solid #a7f3cb; }
.alert-error { background:#fed7d7; color:#c53030; border:1px solid #fca5a5; }
.alert i { flex-shrink:0; font-size:18px; }

.settings-form { display:flex; flex-direction:column; gap:18px; }
.form-group { display:flex; flex-direction:column; gap:6px; }
.form-label { font-size:12px; font-weight:600; text-transform:uppercase; letter-spacing:.8px; color:var(--text-muted); }
.form-input { width:100%; padding:10px 12px 10px 38px; border:1px solid var(--border); border-radius:6px; font-size:13.5px; color:var(--text-main); background:#fff; transition:border-color .2s; }
.form-input:focus { outline:none; border-color:var(--navy); box-shadow:0 0 0 3px var(--blue-soft); }
.file-hidden { position:absolute; width:1px; height:1px; opacity:0; pointer-events:none; }
.file-drop { display:flex; align-items:center; gap:14px; padding:14px 16px; border:1.5px dashed var(--border); border-radius:8px; background:#fafbfd; cursor:pointer; transition:border-color .2s, background .2s; }
.file-drop:hover, .file-drop.is-dragover { border-color:var(--navy); background:var(--blue-soft); }
.file-drop.has-file { border-style:solid; border-color:var(--navy); }
.file-drop-icon { font-size:26px; color:var(--navy); flex-shrink:0; }
.file-drop-text { display:flex; flex-direction:column; gap:2px; min-width:0; flex:1; }
.file-drop-text strong { font-size:13.5px; color:var(--text-main); }
.file-drop-text span { font-size:12px; color:var(--text-muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.file-drop-btn { display:inline-flex; align-items:center; gap:6px; padding:8px 14px; border-radius:6px; background:var(--navy); color:#fff; font-size:13px; font-weight:600; flex-shrink:0; }
.file-drop:focus-within { box-shadow:0 0 0 3px var(--blue-soft); }
.pay-preview-new { font-size:11.5px; color:var(--navy); text-align:center; font-weight:600; }
.pay-preview-qr[hidden], .pay-preview-empty[hidden], .pay-preview-new[hidden] { display:none; }
.input-icon-wrap { position:relative; display:flex; align-items:center; }
.input-icon { position:absolute; left:12px; font-size:16px; color:var(--text-muted); pointer-events:none; }
.form-hint { font-size:12px; color:var(--text-muted); }
.form-actions { display:flex; gap:10px; margin-top:10px; }
.btn-submit { display:inline-flex; align-items:center; gap:7px; padding:10px 18px; border-radius:6px; font-size:13.5px; font-weight:600; cursor:pointer; border:none; background:var(--navy); color:#fff; transition:background .2s; }
.btn-submit:hover { background:var(--navy-dark); }

.preview-card { background:#f7f9fc; border-left:4px solid var(--navy); }
.tips-title { display:flex; align-items:center; gap:8px; font-size:13.5px; font-weight:700; color:var(--navy); margin-bottom:12px; }
.tips-title i { font-size:18px; }
.pay-preview { background:#fff; border:1px solid var(--border); border-radius:10px; padding:16px; }
.pay-preview-label { font-size:11.5px; color:var(--text-muted); margin-top:10px; }
.pay-preview-label:first-child { margin-top:0; }
.pay-preview-amount { font-size:28px; font-weight:800; color:var(--text-main); }
.pay-preview-value { font-size:14px; font-weight:600; color:var(--text-main); }
.pay-preview-qr { display:block; width:100%; max-width:220px; margin:12px auto 4px; border-radius:8px; }
.pay-preview-empty { margin:12px 0; padding:22px; text-align:center; border:1px dashed var(--border); border-radius:8px; color:var(--text-muted); font-size:13px; }

@media (max-width: 980px) { .settings-layout { grid-template-columns: 1fr; } }
@media (max-width: 480px) { .file-drop { flex-wrap:wrap; } }
@media (max-width: 600px) { .page-header { flex-direction:column; } }
</style>

<script>
// QR upload: show the chosen file's name and preview it before saving; files can also be dropped.
(function () {
    const input = document.getElementById('gcashQr');
    const drop = document.getElementById('qrDrop');
    const preview = document.getElementById('qrPreview');
    const empty = document.getElementById('qrEmpty');
    const note = document.getElementById('qrNewNote');
    const show = function () {
        const file = input.files && input.files[0];
        if (!file) return;
        document.getElementById('qrDropTitle').textContent = 'Selected image';
        document.getElementById('qrDropName').textContent = file.name + ' (' + Math.max(1, Math.round(file.size / 1024)) + ' KB)';
        drop.classList.add('has-file');
        preview.src = URL.createObjectURL(file);
        preview.hidden = false;
        empty.hidden = true;
        note.hidden = false;
    };
    input.addEventListener('change', show);
    ['dragenter', 'dragover'].forEach(function (type) {
        drop.addEventListener(type, function (e) { e.preventDefault(); drop.classList.add('is-dragover'); });
    });
    ['dragleave', 'drop'].forEach(function (type) {
        drop.addEventListener(type, function () { drop.classList.remove('is-dragover'); });
    });
    drop.addEventListener('drop', function (e) {
        e.preventDefault();
        if (e.dataTransfer.files.length) {
            input.files = e.dataTransfer.files;
            show();
        }
    });
})();
</script>
