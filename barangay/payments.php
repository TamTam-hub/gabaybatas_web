<?php
/**
 * Payments — the filing fees the barangay has received.
 *
 * A payment counts as received only once staff clicked Verify Payment (or recorded
 * a walk-in payment at the Barangay Hall); it is dated by that verification.
 * Payments still waiting for verification are listed apart and not counted.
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
gabaybatas_payments_ensure_schema($conn);
$currentBarangay = gabaybatas_get_user_barangay($conn);

// ─── Selected month/year (default: current) ─────────────────────────────────
$selMonth = (int)($_GET['month'] ?? date('n'));
$selYear  = (int)($_GET['year']  ?? date('Y'));
if ($selMonth < 1 || $selMonth > 12) $selMonth = (int)date('n');
if ($selYear < 2020 || $selYear > (int)date('Y') + 1) $selYear = (int)date('Y');
$monthLabel = date('F Y', mktime(0, 0, 0, $selMonth, 1, $selYear));
$startAt = sprintf('%04d-%02d-01 00:00:00', $selYear, $selMonth);
$endAt   = date('Y-m-t 23:59:59', mktime(0, 0, 0, $selMonth, 1, $selYear));

$baseJoin = "FROM kp_payments p JOIN cases c ON c.id = p.case_id WHERE LOWER(c.barangay) = LOWER(?)";

// Verified payments of the month, newest first
$stmt = $conn->prepare(
    "SELECT p.*, c.id AS case_row_id, c.case_id AS case_ref, c.name AS complainant, u.name AS verified_by
     FROM kp_payments p
     JOIN cases c ON c.id = p.case_id
     LEFT JOIN users u ON u.id = p.reviewed_by
     WHERE LOWER(c.barangay) = LOWER(?) AND p.status = 'verified' AND p.reviewed_at BETWEEN ? AND ?
     ORDER BY p.reviewed_at DESC, p.id DESC"
);
$stmt->bind_param('sss', $currentBarangay, $startAt, $endAt);
$stmt->execute();
$verified = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$monthTotal = array_sum(array_map(static fn($p) => (float)$p['amount'], $verified));

// All-time total
$stmt = $conn->prepare("SELECT COALESCE(SUM(p.amount), 0) AS total, COUNT(*) AS n {$baseJoin} AND p.status = 'verified'");
$stmt->bind_param('s', $currentBarangay);
$stmt->execute();
$allTime = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Waiting for verification (not counted yet)
$stmt = $conn->prepare(
    "SELECT p.id, p.amount, p.submitted_at, p.reference_number, c.id AS case_row_id, c.case_id AS case_ref, c.name AS complainant
     {$baseJoin} AND p.status = 'submitted' AND c.kp_status = 'awaiting_payment'
     ORDER BY p.submitted_at ASC"
);
$stmt->bind_param('s', $currentBarangay);
$stmt->execute();
$waiting = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$methodLabel = static fn(string $m): string => $m === 'barangay_hall' ? 'Barangay Hall' : 'GCash';
?>
<?php include('../includes/header.php'); ?>
<?php include('../includes/sidebar_barangay.php'); ?>

<div class="main">

    <div class="topbar">
        <div class="topbar-title">Payments</div>
        <div class="topbar-right">
            <div class="icon-btn" title="Notifications">
                <i class="uil uil-bell"></i>
            </div>
            <div class="topbar-divider"></div>
            <div class="user-pill">
                <div class="user-avatar"><i class="uil uil-user"></i></div>
                <div class="user-text">
                    <strong><?= htmlspecialchars($_SESSION['name'] ?? 'Barangay Official') ?></strong>
                    <span>Barangay Administrator</span>
                </div>
            </div>
        </div>
    </div>

    <div class="page-body">

        <div class="pay-head">
            <p class="pay-intro">Filing fees received. A payment is counted only after staff click <strong>Verify Payment</strong>, on the date it was verified.</p>
            <div class="pay-tools">
                <form method="GET" class="pay-filter">
                    <select name="month" aria-label="Month" onchange="this.form.submit()">
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $m === $selMonth ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option>
                        <?php endfor; ?>
                    </select>
                    <select name="year" aria-label="Year" onchange="this.form.submit()">
                        <?php for ($y = (int)date('Y'); $y >= 2026; $y--): ?>
                        <option value="<?= $y ?>" <?= $y === $selYear ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                </form>
                <?php $reportQuery = http_build_query(['month' => $selMonth, 'year' => $selYear]); ?>
                <a href="payment_report.php?<?= $reportQuery ?>&amp;download=pdf" class="pay-btn pay-btn-download"><i class="uil uil-file-download"></i> Download</a>
            </div>
        </div>

        <div class="pay-sum-row">
            <div class="pay-sum-card" style="--pay-sum:#15803d;">
                <div class="pay-sum-label">Collected in <?= htmlspecialchars($monthLabel) ?></div>
                <div class="pay-sum-value"><?= gabaybatas_peso($monthTotal) ?></div>
                <div class="pay-sum-sub">verified filing fees</div>
            </div>
            <div class="pay-sum-card" style="--pay-sum:#24508f;">
                <div class="pay-sum-label">Verified Payments</div>
                <div class="pay-sum-value"><?= count($verified) ?></div>
                <div class="pay-sum-sub">in <?= htmlspecialchars($monthLabel) ?></div>
            </div>
            <div class="pay-sum-card" style="--pay-sum:#0e2242;">
                <div class="pay-sum-label">Collected All Time</div>
                <div class="pay-sum-value"><?= gabaybatas_peso((float)$allTime['total']) ?></div>
                <div class="pay-sum-sub"><?= (int)$allTime['n'] ?> verified payment<?= (int)$allTime['n'] === 1 ? '' : 's' ?></div>
            </div>
            <a class="pay-sum-card pay-sum-link" href="#waiting" style="--pay-sum:#0ea5e9;">
                <div class="pay-sum-label">Waiting for Verification</div>
                <div class="pay-sum-value"><?= count($waiting) ?></div>
                <div class="pay-sum-sub">not counted yet</div>
            </a>
        </div>

        <div class="card-box">
            <div class="section-heading">Verified Payments — <?= htmlspecialchars($monthLabel) ?></div>
            <div class="section-heading-sub">Barangay <?= htmlspecialchars(KP_BARANGAY_NAME) ?></div>
            <div class="table-wrap">
                <table class="table-dashboard pay-table">
                    <thead>
                        <tr>
                            <th>Date Verified</th>
                            <th>Case No.</th>
                            <th>Complainant</th>
                            <th>Paid Through</th>
                            <th>Reference No.</th>
                            <th>Verified By</th>
                            <th class="pay-amt">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$verified): ?>
                        <tr><td colspan="7" class="pay-empty">No verified payments in <?= htmlspecialchars($monthLabel) ?>.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($verified as $p): ?>
                        <tr>
                            <td class="pay-date"><strong><?= date('M d, Y', strtotime($p['reviewed_at'])) ?></strong><small><?= date('h:i A', strtotime($p['reviewed_at'])) ?></small></td>
                            <td><a href="case_process.php?id=<?= (int)$p['case_row_id'] ?>#review" class="pay-case"><?= htmlspecialchars((string)$p['case_ref']) ?></a></td>
                            <td><?= htmlspecialchars((string)$p['complainant']) ?></td>
                            <td>
                                <?= $methodLabel((string)$p['method']) ?>
                                <?php if (!empty($p['screenshot_file'])): ?><a href="payment_file.php?id=<?= (int)$p['id'] ?>" target="_blank" rel="noopener" class="pay-shot-link"><i class="uil uil-image"></i> Screenshot</a><?php endif; ?>
                            </td>
                            <td><?= (string)$p['reference_number'] !== '' ? htmlspecialchars($p['reference_number']) : '<span class="pay-muted">—</span>' ?></td>
                            <td><?= htmlspecialchars((string)($p['verified_by'] ?? '—')) ?></td>
                            <td class="pay-amt"><?= gabaybatas_peso((float)$p['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <?php if ($verified): ?>
                    <tfoot>
                        <tr class="pay-total">
                            <td colspan="6">
                                <span class="pay-total-label">Total collected</span>
                                <span class="pay-total-sub"><?= htmlspecialchars($monthLabel) ?> · <?= count($verified) ?> verified payment<?= count($verified) === 1 ? '' : 's' ?></span>
                            </td>
                            <td class="pay-amt pay-total-amt"><?= gabaybatas_peso($monthTotal) ?></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>
        </div>

        <div class="card-box pay-waiting" id="waiting">
            <div class="section-heading">Waiting for Verification</div>
            <div class="section-heading-sub">Sent by residents in the app; open the case to verify or reject. These are not counted until verified.</div>
            <?php if (!$waiting): ?>
            <p class="pay-empty">No payments are waiting.</p>
            <?php else: ?>
            <div class="table-wrap">
                <table class="table-dashboard">
                    <thead><tr><th>Sent</th><th>Case No.</th><th>Complainant</th><th>Reference No.</th><th class="pay-amt">Amount</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($waiting as $w): ?>
                        <tr>
                            <td class="pay-date"><strong><?= date('M d, Y', strtotime($w['submitted_at'])) ?></strong><small><?= date('h:i A', strtotime($w['submitted_at'])) ?></small></td>
                            <td><?= htmlspecialchars((string)$w['case_ref']) ?></td>
                            <td><?= htmlspecialchars((string)$w['complainant']) ?></td>
                            <td><?= (string)$w['reference_number'] !== '' ? htmlspecialchars($w['reference_number']) : '<span class="pay-muted">—</span>' ?></td>
                            <td class="pay-amt"><?= gabaybatas_peso((float)$w['amount']) ?></td>
                            <td><a href="case_process.php?id=<?= (int)$w['case_row_id'] ?>#review" class="table-action"><i class="uil uil-check-circle"></i> Check payment</a></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<style>
.pay-head { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; margin-bottom: 16px; }
.pay-intro { margin: 0; font-size: 13.5px; color: #64748b; max-width: 640px; }
.pay-tools { display: flex; gap: 10px; align-items: center; }
.pay-filter { display: flex; gap: 8px; }
.pay-filter select { appearance: none; -webkit-appearance: none; min-height: 40px; padding: 8px 36px 8px 12px; font-size: 13.5px; font-weight: 500; color: #1f2937; border: 1.5px solid #d6deea; border-radius: 10px; cursor: pointer;
    background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2324508f' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E") no-repeat right 11px center / 14px; }
.pay-filter select:hover { border-color: #9fb3d1; background-color: #f8fbff; }
.pay-filter select:focus { outline: none; border-color: #24508f; box-shadow: 0 0 0 4px rgba(36,80,143,.12); }
.pay-btn { display: inline-flex; align-items: center; gap: 6px; min-height: 40px; padding: 8px 16px; border-radius: 10px; font-size: 13.5px; font-weight: 600; text-decoration: none; border: 1.5px solid #24508f; transition: background .15s; }
.pay-btn-download { background: #24508f; color: #fff; }
.pay-btn-download:hover { background: #1a3d70; border-color: #1a3d70; }

.pay-sum-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px; }
.pay-sum-card { display: block; background: #fff; border: 1px solid #e2e8f0; border-top: 3px solid var(--pay-sum); border-radius: 12px; padding: 18px 20px; box-shadow: 0 1px 4px rgba(15,23,42,.04); text-decoration: none; }
.pay-sum-link:hover { border-color: #bfdbfe; border-top-color: var(--pay-sum); }
.pay-sum-label { font-size: 11px; text-transform: uppercase; letter-spacing: .7px; color: #64748b; font-weight: 700; line-height: 1.4; }
.pay-sum-value { font-family: "Source Serif 4", Georgia, serif; font-size: 30px; font-weight: 700; color: #0f172a; line-height: 1.15; margin: 6px 0 4px; }
.pay-sum-sub { font-size: 11.5px; color: #94a3b8; }

.pay-table td, .pay-table th { vertical-align: middle; }
.pay-date strong { display: block; font-weight: 600; color: #0f172a; }
.pay-date small { display: block; font-size: 12px; color: #94a3b8; }
.gb-ui .table-dashboard th.pay-amt, .gb-ui .table-dashboard tbody td.pay-amt, .gb-ui .table-dashboard tfoot td.pay-amt { text-align: right; }
.pay-amt { text-align: right; white-space: nowrap; font-weight: 700; }
.gb-ui .pay-table tfoot tr.pay-total td { padding: 16px; background: #f3f7fd; border-top: 2px solid #d6e2f3; vertical-align: middle; }
.gb-ui .pay-table tfoot tr.pay-total td:first-child { border-radius: 0 0 0 10px; }
.gb-ui .pay-table tfoot tr.pay-total td:last-child { border-radius: 0 0 10px 0; }
.pay-total-label { display: block; font-size: 11px; font-weight: 700; letter-spacing: .7px; text-transform: uppercase; color: #24508f; }
.pay-total-sub { display: block; margin-top: 2px; font-size: 13px; color: #64748b; }
.pay-total-amt { font-family: "Source Serif 4", Georgia, serif; font-size: 22px; color: #15803d; }
.pay-case { font-weight: 700; color: #24508f; text-decoration: none; }
.pay-case:hover { text-decoration: underline; }
.pay-shot-link { display: block; font-size: 12px; color: #24508f; text-decoration: none; margin-top: 2px; }
.pay-muted { color: #94a3b8; }
.pay-empty { color: #64748b; font-size: 13.5px; }
.pay-waiting { margin-top: 16px; }

@media (max-width: 1100px) { .pay-sum-row { grid-template-columns: 1fr 1fr; } }
@media (max-width: 560px) { .pay-sum-row { grid-template-columns: 1fr; } }
</style>
