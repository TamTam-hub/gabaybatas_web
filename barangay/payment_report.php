<?php
/**
 * Filing Fee Collection Report (PDF) for one month: the verified payments listed
 * on the Payments page, in the Barangay Muñoz report format (same letterhead,
 * summary boxes and signatures as the Flexible Reports PDF, generate_report.php).
 * ?download=pdf saves the file; otherwise it opens in the browser.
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
require_once __DIR__ . '/../vendor/autoload.php';
gabaybatas_block_barangay_delete_requests();
gabaybatas_payments_ensure_schema($conn);

use Dompdf\Dompdf;
use Dompdf\Options;

$currentBarangay = gabaybatas_get_user_barangay($conn);
$selMonth = (int)($_GET['month'] ?? date('n'));
$selYear  = (int)($_GET['year']  ?? date('Y'));
if ($selMonth < 1 || $selMonth > 12) $selMonth = (int)date('n');
if ($selYear < 2020 || $selYear > (int)date('Y') + 1) $selYear = (int)date('Y');
$monthLabel = date('F Y', mktime(0, 0, 0, $selMonth, 1, $selYear));
$startAt = sprintf('%04d-%02d-01 00:00:00', $selYear, $selMonth);
$endAt   = date('Y-m-t 23:59:59', mktime(0, 0, 0, $selMonth, 1, $selYear));

$stmt = $conn->prepare(
    "SELECT p.*, c.id AS case_row_id, c.case_id AS case_ref, c.name AS complainant, u.name AS verified_by
     FROM kp_payments p
     JOIN cases c ON c.id = p.case_id
     LEFT JOIN users u ON u.id = p.reviewed_by
     WHERE LOWER(c.barangay) = LOWER(?) AND p.status = 'verified' AND p.reviewed_at BETWEEN ? AND ?
     ORDER BY p.reviewed_at ASC, p.id ASC"
);
$stmt->bind_param('sss', $currentBarangay, $startAt, $endAt);
$stmt->execute();
$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$total = 0.0;
$byMethod = ['gcash' => 0.0, 'barangay_hall' => 0.0];
foreach ($payments as $p) {
    $total += (float)$p['amount'];
    $byMethod[$p['method'] === 'barangay_hall' ? 'barangay_hall' : 'gcash'] += (float)$p['amount'];
}

$nowManila = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$generatedAt = $nowManila->format('F d, Y \a\t h:i A');
$reportTitle = 'Filing Fee Collection Report';
$filename = 'Barangay_Munoz_Filing_Fees_' . date('F_Y', mktime(0, 0, 0, $selMonth, 1, $selYear)) . '.pdf';

// Seals, embedded so Dompdf needs no file access (as in generate_report.php).
$seal = static function (string $file): string {
    $path = __DIR__ . '/../images/' . $file;
    return is_file($path)
        ? '<img src="data:image/png;base64,' . base64_encode((string)file_get_contents($path)) . '" style="height:70px;">'
        : '';
};
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$upper = static fn(string $v): string => mb_strtoupper($v, 'UTF-8');

$htmlRows = '';
foreach ($payments as $i => $p) {
    $ts = strtotime((string)$p['reviewed_at']);
    $htmlRows .= '<tr' . ($i % 2 === 1 ? ' class="alt"' : '') . '>'
        . '<td class="c">' . ($i + 1) . '</td>'
        . '<td class="c nowrap">' . date('m/d/Y', $ts) . '<br><span class="time">' . date('h:i A', $ts) . '</span></td>'
        . '<td class="c nowrap"><b>' . $e($p['case_ref']) . '</b></td>'
        . '<td>' . $e($p['complainant']) . '</td>'
        . '<td>' . ($p['method'] === 'barangay_hall' ? 'Barangay Hall' : 'GCash') . '</td>'
        . '<td>' . ((string)$p['reference_number'] !== '' ? $e($p['reference_number']) : '—') . '</td>'
        . '<td>' . $e($p['verified_by'] ?? '—') . '</td>'
        . '<td class="r nowrap">' . gabaybatas_peso((float)$p['amount']) . '</td>'
        . '</tr>';
}
if (!$payments) {
    $htmlRows = '<tr><td colspan="8" class="c empty">No verified filing fee payments for ' . $e($monthLabel) . '.</td></tr>';
}
$count = count($payments);
$preparedBy = defined('KP_LUPON_SECRETARY') ? KP_LUPON_SECRETARY : '';
$captain    = defined('KP_PUNONG_BARANGAY') ? KP_PUNONG_BARANGAY : '';

$html = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>' . $e($reportTitle) . ' - Barangay ' . $e(KP_BARANGAY_NAME) . '</title>
<style>
    @page { margin: 0; }
    body { margin: 0; padding: 36px 46px 62px; font-family: "DejaVu Sans", sans-serif; font-size: 9px; color: #111; }

    .head { width: 470px; border-collapse: collapse; margin: 0 auto; }
    .head td { vertical-align: middle; padding: 0; }
    .head .seal { width: 92px; text-align: center; }
    .lgu { text-align: center; font-size: 10px; line-height: 1.4; }
    .lgu b { font-size: 12px; letter-spacing: .5px; }
    .lgu .office { font-size: 9px; font-weight: bold; letter-spacing: 1px; margin-top: 3px; color: #1a3a6b; }
    .rule { border-top: 2px solid #1a3a6b; border-bottom: 1px solid #c2560c; height: 2px; margin: 10px 0 12px; }

    h1 { text-align: center; font-size: 15px; letter-spacing: 1px; margin: 0; color: #0e2242; }
    .period { text-align: center; font-size: 9.5px; margin: 3px 0 12px; }

    .meta { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    .meta td { border: 1px solid #9aa7b8; padding: 5px 7px; font-size: 8.5px; width: 25%; }
    .meta .lbl { display: block; font-size: 7px; font-weight: bold; letter-spacing: .8px; text-transform: uppercase; color: #5a6a7e; margin-bottom: 1px; }

    .section { font-size: 9.5px; font-weight: bold; letter-spacing: .8px; text-transform: uppercase; color: #0e2242;
               border-left: 4px solid #c2560c; padding-left: 7px; margin: 14px 0 6px; }

    .stats { width: 100%; border-collapse: collapse; }
    .stats td { border: 1px solid #9aa7b8; text-align: center; padding: 6px 4px; width: 25%; }
    .stats .num { font-size: 15px; font-weight: bold; color: #0e2242; }
    .stats .lbl { font-size: 7.5px; letter-spacing: .6px; text-transform: uppercase; color: #5a6a7e; }

    table.cases { width: 100%; border-collapse: collapse; }
    table.cases th { background: #1a3a6b; color: #fff; font-size: 7.5px; letter-spacing: .5px; text-transform: uppercase;
                     border: 1px solid #1a3a6b; padding: 5px 4px; }
    table.cases td { border: 1px solid #9aa7b8; padding: 4px 5px; font-size: 8.5px; vertical-align: top; }
    table.cases tr.alt td { background: #f4f6fa; }
    table.cases tr.total td { background: #e8eef8; font-weight: bold; font-size: 9px; border-top: 2px solid #1a3a6b; }
    .time { font-size: 7.5px; color: #5a6a7e; }
    .c { text-align: center; }
    .r { text-align: right; }
    .nowrap { white-space: nowrap; }
    .empty { padding: 18px; font-style: italic; color: #5a6a7e; }

    .cert { margin-top: 14px; font-size: 8.5px; line-height: 1.5; text-align: justify; }
    .sign { width: 100%; border-collapse: collapse; margin-top: 26px; page-break-inside: avoid; }
    .sign td { width: 50%; vertical-align: top; font-size: 8.5px; padding: 0; }
    .sign .sigblock { width: 230px; margin: 0 auto; }
    .sign .sig-gap { height: 36px; }
    .sign .line { margin-top: 34px; width: 230px; border-top: 1px solid #111; text-align: center; padding-top: 3px; }

    .footer { position: fixed; left: 46px; right: 46px; bottom: 24px; border-top: 1px solid #9aa7b8; padding-top: 4px;
              font-size: 7.5px; color: #5a6a7e; }
</style>
</head>
<body>

<div class="footer">
    <table style="width:100%;border-collapse:collapse;"><tr>
        <td>Barangay ' . $e(KP_BARANGAY_NAME) . ', City of ' . $e(KP_MUNICIPALITY) . ', ' . $e(KP_PROVINCE) . ' &bull; Generated ' . $e($generatedAt) . ' through GabayBatas</td>
    </tr></table>
</div>

<table class="head"><tr>
    <td class="seal">' . $seal('seal_city_catbalogan.png') . '</td>
    <td class="lgu">
        Republic of the Philippines<br>
        PROVINCE OF ' . $e($upper(KP_PROVINCE)) . '<br>
        CITY OF ' . $e($upper(KP_MUNICIPALITY)) . '<br>
        <b>BARANGAY ' . $e($upper(KP_BARANGAY_NAME)) . '</b>
        <div class="office">OFFICE OF THE PUNONG BARANGAY</div>
    </td>
    <td class="seal">' . $seal('seal_barangay_munoz.png') . '</td>
</tr></table>
<div class="rule"></div>

<h1>' . $e($upper($reportTitle)) . '</h1>
<div class="period">Period covered: <u>&nbsp;' . $e($monthLabel) . '&nbsp;</u></div>

<table class="meta"><tr>
    <td><span class="lbl">Prepared for</span>Barangay ' . $e(KP_BARANGAY_NAME) . '</td>
    <td><span class="lbl">Date generated</span>' . $e($generatedAt) . '</td>
    <td><span class="lbl">Records listed</span>' . $count . ' verified ' . ($count === 1 ? 'payment' : 'payments') . '</td>
    <td><span class="lbl">Basis</span>Filing fees verified by barangay staff</td>
</tr></table>

<div class="section">Summary of Collections</div>
<table class="stats"><tr>
    <td><div class="num">' . gabaybatas_peso($total) . '</div><div class="lbl">Total collected</div></td>
    <td><div class="num">' . $count . '</div><div class="lbl">Verified payments</div></td>
    <td><div class="num">' . gabaybatas_peso($byMethod['gcash']) . '</div><div class="lbl">Through GCash</div></td>
    <td><div class="num">' . gabaybatas_peso($byMethod['barangay_hall']) . '</div><div class="lbl">At the Barangay Hall</div></td>
</tr></table>

<div class="section">List of Payments</div>
<table class="cases">
    <thead><tr>
        <th style="width:4%;">No.</th>
        <th style="width:11%;">Date Verified</th>
        <th style="width:9%;">Case No.</th>
        <th style="width:21%;">Complainant</th>
        <th style="width:11%;">Paid Through</th>
        <th style="width:15%;">Reference No.</th>
        <th style="width:17%;">Verified By</th>
        <th style="width:12%;">Amount</th>
    </tr></thead>
    <tbody>' . $htmlRows . ($payments ? '
        <tr class="total"><td colspan="7" class="r">TOTAL FOR ' . $e($upper($monthLabel)) . '</td><td class="r nowrap">' . gabaybatas_peso($total) . '</td></tr>' : '') . '
    </tbody>
</table>

<div class="cert">
    I hereby certify that the foregoing is a true and correct record of the filing fees received and verified by the
    Barangay ' . $e(KP_BARANGAY_NAME) . ' for the period stated above, as of the date of generation. Payments not yet
    verified are not included.
</div>

<table class="sign"><tr>
    <td><div class="sigblock">Prepared by:<div class="sig-gap"></div><div class="line"><b>' . ($preparedBy !== '' ? $e($preparedBy) : '&nbsp;') . '</b><br>Barangay Secretary</div></div></td>
    <td><div class="sigblock">Approved by:<div class="sig-gap"></div><div class="line"><b>' . $e($captain) . '</b><br>Punong Barangay</div></div></td>
</tr></table>

</body>
</html>';

$options = new Options();
$options->set('isRemoteEnabled', false);
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');
$options->set('isPhpEnabled', false);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
// Long bond (8.5in × 13in), like the other barangay reports.
$dompdf->setPaper([0, 0, 612, 936], 'portrait');
$dompdf->render();
$canvas = $dompdf->getCanvas();
$canvas->page_text(
    $canvas->get_width() - 46 - 62, $canvas->get_height() - 22,
    'Page {PAGE_NUM} of {PAGE_COUNT}',
    $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.35, 0.42, 0.49]
);
$download = ($_GET['download'] ?? '') === 'pdf';
if ($download) {
    require_once __DIR__ . '/../includes/download_signal.php';
    gabaybatas_download_ready();
}
$dompdf->stream($filename, ['Attachment' => $download]);
