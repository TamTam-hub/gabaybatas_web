<?php
session_start();

$active_page = 'cases';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'barangay') {
    header('Location: ../login.php');
    exit();
}

require_once '../config/database.php';
require_once '../config/kp.php';
require_once '../config/payments.php';
require_once __DIR__ . '/../includes/barangay_auth.php';
require_once __DIR__ . '/../includes/pagination.php';
gabaybatas_block_barangay_delete_requests();

$currentBarangay = gabaybatas_get_user_barangay($conn);

// ── Get case data ──
$caseIdParam = trim((string)($_GET['id'] ?? ''));
$case = null;
$error = '';

// ── Case finder (opened from the sidebar without a case) ──
$finderMode = $caseIdParam === '';
$finderQuery = trim((string)($_GET['q'] ?? ''));
$finderCases = [];

if ($finderMode) {
    $hasCaseBarangay = gabaybatas_table_has_column($conn, 'cases', 'barangay');
    $where = ['c.archived_at IS NULL'];
    $types = '';
    $params = [];
    if ($hasCaseBarangay && $currentBarangay !== '') {
        $where[] = 'LOWER(c.barangay) = LOWER(?)';
        $types .= 's';
        $params[] = $currentBarangay;
    }
    if ($finderQuery !== '') {
        // "C-0055", "0055" and "55" all find case C-0055.
        $digits = preg_replace('/^\s*C\s*-\s*/i', '', $finderQuery);
        $where[] = '(c.case_id LIKE ? OR c.name LIKE ? OR c.complained_person LIKE ? OR c.case_type LIKE ?'
            . (ctype_digit($digits) ? ' OR c.id = ?' : '') . ')';
        $like = '%' . $finderQuery . '%';
        $types .= 'ssss';
        array_push($params, $like, $like, $like, $like);
        if (ctype_digit($digits)) {
            $types .= 'i';
            $params[] = (int)$digits;
        }
    }
    // One page at a time (includes/pagination.php).
    $finderTotal = 0;
    $countStmt = $conn->prepare('SELECT COUNT(*) FROM cases c WHERE ' . implode(' AND ', $where));
    if ($countStmt) {
        if ($types !== '') {
            $countStmt->bind_param($types, ...$params);
        }
        $countStmt->execute();
        $finderTotal = (int)$countStmt->get_result()->fetch_row()[0];
        $countStmt->close();
    }
    $finderPerPage = gabaybatas_per_page(10);
    $finderPage = min(max(1, (int)($_GET['page'] ?? 1)), max(1, (int)ceil($finderTotal / $finderPerPage)));
    $finderOffset = ($finderPage - 1) * $finderPerPage;
    $stmt = $conn->prepare(
        'SELECT c.id, c.case_id, c.name, c.complained_person, c.case_type, c.kp_status, c.date_submitted
         FROM cases c WHERE ' . implode(' AND ', $where) . " ORDER BY c.id DESC LIMIT {$finderOffset}, {$finderPerPage}"
    );
    if ($stmt) {
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $finderCases = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
} else {
    $stmt = $conn->prepare(
        "SELECT c.*, 
                (SELECT COUNT(*) FROM kp_hearings h WHERE h.case_id = c.id) AS hearing_count,
                (SELECT COUNT(*) FROM kp_documents d WHERE d.case_id = c.id) AS document_count,
                (SELECT COUNT(*) FROM kp_timeline_events t WHERE t.case_id = c.id) AS event_count,
                (SELECT COUNT(*) FROM kp_settlements s WHERE s.case_id = c.id) AS settlement_count
         FROM cases c WHERE c.id = ? AND c.archived_at IS NULL LIMIT 1"
    );
    if ($stmt) {
        $stmt->bind_param('i', $caseIdParam);
        $stmt->execute();
        $case = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if (!$case) {
        $error = 'Case not found.';
    }
}

// ── Derived data ──
$kpStatus    = $case['kp_status'] ?? 'filed';
$currentStage = kp_status_stage($kpStatus);
$stages       = kp_stages();
$allStatuses  = kp_statuses();
$statusInfo   = $allStatuses[$kpStatus] ?? null;
$requestedTab = trim((string)($_GET['tab'] ?? ''));
if ($requestedTab === '' && isset($_GET['generated'])) {
    $requestedTab = 'documents';
}

// ── Get review history ──
$reviews = [];
if ($case) {
    $r = $conn->prepare("SELECT * FROM kp_case_reviews WHERE case_id = ? ORDER BY created_at DESC");
    $r->bind_param('i', $case['id']);
    $r->execute();
    $reviews = $r->get_result()->fetch_all(MYSQLI_ASSOC);
    $r->close();
}

// ── Filing fee ──
$paymentSettings = gabaybatas_payment_settings($conn);
$feeRequired     = $paymentSettings['amount'] > 0;
$payments        = $case ? gabaybatas_case_payments($conn, (int)$case['id']) : [];
$latestPayment   = $payments[0] ?? null;
$pendingPayment  = ($latestPayment && $latestPayment['status'] === 'submitted') ? $latestPayment : null;
// A walk-in complaint (entered by staff) has no app account to pay from.
$isWalkIn        = $case && empty($case['user_id']);

// ── Get hearings ──
$hearings = [];
if ($case) {
    $h = $conn->prepare("SELECT * FROM kp_hearings WHERE case_id = ? ORDER BY hearing_date ASC");
    $h->bind_param('i', $case['id']);
    $h->execute();
    $hearings = $h->get_result()->fetch_all(MYSQLI_ASSOC);
    $h->close();
}

// ── Get documents ──
$documents = [];
if ($case) {
    $d = $conn->prepare("SELECT * FROM kp_documents WHERE case_id = ? ORDER BY generated_at DESC, id DESC");
    $d->bind_param('i', $case['id']);
    $d->execute();
    $documents = $d->get_result()->fetch_all(MYSQLI_ASSOC);
    $d->close();
}

// ── Get timeline events ──
$timeline = [];
if ($case) {
    $t = $conn->prepare("SELECT * FROM kp_timeline_events WHERE case_id = ? ORDER BY event_at DESC LIMIT 50");
    $t->bind_param('i', $case['id']);
    $t->execute();
    $timeline = $t->get_result()->fetch_all(MYSQLI_ASSOC);
    $t->close();
}

// ── Get pangkat members ──
$pangkat = [];
if ($case) {
    $p = $conn->prepare("SELECT * FROM kp_pangkat WHERE case_id = ? ORDER BY role DESC, id ASC");
    $p->bind_param('i', $case['id']);
    $p->execute();
    $pangkat = $p->get_result()->fetch_all(MYSQLI_ASSOC);
    $p->close();
}

// ── Get settlements ──
$settlements = [];
if ($case) {
    $s = $conn->prepare("SELECT * FROM kp_settlements WHERE case_id = ? ORDER BY created_at DESC");
    $s->bind_param('i', $case['id']);
    $s->execute();
    $settlements = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
}

// ── Get evidence ──
$evidence = [];
if ($case) {
    $cid = (int)$case['id'];
    $cCode = (string)($case['case_id'] ?? '');
    $evStmt = $conn->prepare("SELECT id, evidence_type, original_filename, mime_type, file_size, created_at FROM api_case_evidence WHERE case_id = ? OR case_id = ? ORDER BY id ASC");
    if ($evStmt) {
        $evStmt->bind_param('is', $cid, $cCode);
        $evStmt->execute();
        $evidence = $evStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $evStmt->close();
    }
}

// ── Get executions ──
$executions = [];
if ($case) {
    $ex = $conn->prepare("SELECT * FROM kp_executions WHERE case_id = ? ORDER BY created_at DESC");
    if ($ex) {
        $ex->bind_param('i', $case['id']);
        $ex->execute();
        $executions = $ex->get_result()->fetch_all(MYSQLI_ASSOC);
        $ex->close();
    }
}

// ── Arbitration agreements, repudiations and derived proceeding state ──
$caseContext = $case ? kp_load_case_context($conn, (int)$case['id']) : [];

// ── Service of summons already recorded (Officer's Return) ──
$serviceAttempts = [];
if ($case) {
    $sv = $conn->prepare("SELECT hearing_id, service_method, served_date, received_by FROM kp_service_attempts WHERE case_id = ? ORDER BY id ASC");
    $sv->bind_param('i', $case['id']);
    $sv->execute();
    $serviceAttempts = $sv->get_result()->fetch_all(MYSQLI_ASSOC);
    $sv->close();
}
$serviceMethodLabels = [
    'personal'         => 'handed to the respondent in person',
    'refused'          => 'tendered in person but refused',
    'left_at_dwelling' => 'left at the dwelling',
    'left_at_office'   => 'left at the office/place of business',
];
$agreements   = $caseContext['agreements'] ?? [];
$repudiations = $caseContext['repudiations'] ?? [];
$today        = date('Y-m-d');
$defaultLocation = 'Barangay Hall, Barangay Muñoz, Catbalogan City';

$latestAgreement = $agreements[0] ?? null;

$referral = null;
if ($case && ($case['kp_disposition'] ?? '') === 'not_covered') {
    $refStmt = $conn->prepare("SELECT * FROM kp_referrals WHERE case_id = ? ORDER BY id DESC LIMIT 1");
    if ($refStmt) {
        $refCaseId = (int)$case['id'];
        $refStmt->bind_param('i', $refCaseId);
        $refStmt->execute();
        $referral = $refStmt->get_result()->fetch_assoc() ?: null;
        $refStmt->close();
    }
}
$agreementWindowOpen = $latestAgreement && (int)$latestAgreement['repudiated'] === 0 && $today <= $latestAgreement['repudiation_deadline'];

$activeSettlement = null;
foreach ($settlements as $stlRow) {
    if ((int)$stlRow['repudiated'] === 0) {
        $activeSettlement = $stlRow;
        break;
    }
}
$finalSettlement = ($activeSettlement && !empty($activeSettlement['final_at'])) ? $activeSettlement : null;
$executionLimit  = $finalSettlement ? date('Y-m-d', strtotime($finalSettlement['settlement_date'] . ' +6 months')) : null;
$latestExecution = $executions[0] ?? null;
$hasPangkat      = !empty($pangkat);
$lastAwardHearing = null;
foreach ($hearings as $hRow) {
    if ($hRow['stage'] === 'arbitration' && ($hRow['outcome'] ?? '') === 'Submitted for award') {
        $lastAwardHearing = max((string)$lastAwardHearing, (string)$hRow['hearing_date']);
    }
}

$partyRoleOptions = static function () use ($case): string {
    return '<option value="">— Select —</option>'
        . '<option value="complainant">Complainant — ' . htmlspecialchars((string)($case['name'] ?? '')) . '</option>'
        . '<option value="respondent">Respondent — ' . htmlspecialchars((string)($case['complained_person'] ?? '')) . '</option>';
};

/**
 * Render a list of hearings. A hearing still waiting for its outcome gets a
 * set of outcome cards that explain what each outcome leads to.
 *
 * @param array<string, string|array{0: string, 1: string}> $outcomes outcome key => label, or [label, what happens next]
 */
function kp_render_hearings(array $list, int $caseId, string $stage, array $outcomes, bool $canRecord): void
{
    if (empty($list)) {
        return;
    }
    echo '<div class="kp-hearing-list">';
    foreach ($list as $hearing) {
        $ts = strtotime((string)$hearing['hearing_date']);
        $pending = empty($hearing['outcome']);
        echo '<div class="kp-hearing-item' . ($pending && $canRecord ? ' kp-hearing-pending' : '') . '">';
        echo '<div class="kp-hearing-date-badge"><span class="kp-hb-day">' . date('d', $ts) . '</span><span class="kp-hb-month">' . date('M', $ts) . '</span></div>';
        echo '<div class="kp-hearing-info">';
        echo '<div class="kp-hearing-title">' . htmlspecialchars((string)($hearing['purpose'] ?: ucfirst($stage) . ' Hearing')) . '</div>';
        echo '<div class="kp-hearing-meta"><span><i class="uil uil-clock"></i> ' . ($hearing['hearing_time'] ? date('h:i A', strtotime((string)$hearing['hearing_time'])) : 'TBD') . '</span>';
        echo '<span><i class="uil uil-map-marker"></i> ' . htmlspecialchars((string)($hearing['location'] ?: 'Barangay Hall')) . '</span></div>';
        if (!$pending) {
            echo '<div class="kp-hearing-outcome"><strong>Outcome:</strong> ' . htmlspecialchars((string)$hearing['outcome']) . '</div>';
        } elseif ($canRecord) {
            echo '<span class="kp-hearing-waiting"><i class="uil uil-hourglass"></i> Waiting for outcome</span>';
        }
        echo '</div>';
        if ($pending && $canRecord) {
            echo '<form method="POST" action="kp_hearing.php" class="kp-outcome-form">';
            echo '<input type="hidden" name="case_id" value="' . $caseId . '">';
            echo '<input type="hidden" name="stage" value="' . htmlspecialchars($stage) . '">';
            echo '<input type="hidden" name="hearing_id" value="' . (int)$hearing['id'] . '">';
            echo '<div class="kp-outcome-heading">What happened at this hearing?</div>';
            echo '<div class="kp-outcome-grid">';
            foreach ($outcomes as $key => $option) {
                [$label, $hint] = is_array($option) ? $option : [$option, ''];
                echo '<label class="kp-outcome-opt"><input type="radio" name="outcome" value="' . htmlspecialchars($key) . '" data-label="' . htmlspecialchars($label) . '" required>';
                echo '<span class="kp-outcome-card"><strong>' . htmlspecialchars($label) . '</strong>';
                if ($hint !== '') {
                    echo '<small>' . $hint . '</small>';
                }
                echo '</span></label>';
            }
            echo '</div>';
            echo '<div class="kp-form-actions"><button type="submit" name="action" value="record_outcome" class="kp-btn kp-btn-primary"><i class="uil uil-save"></i> Record Outcome</button></div>';
            echo '</form>';
        }
        echo '</div>';
    }
    echo '</div>';
}

/**
 * The KP forms that go with the current step, so staff know what to print.
 * Forms already generated can be downloaded; the rest can be generated here.
 *
 * @param int[] $forms     forms that belong to this step, in order
 * @param int[] $available forms the case may generate now (kp_available_forms)
 */
function kp_render_step_forms(array $forms, array $available, array $documents, int $caseId, string $tab, array $pangkat = [], array $upcoming = []): void
{
    $forms = array_values(array_filter($forms, fn($fn) => in_array($fn, $available, true)));
    // Forms of this step that open later, shown greyed with when they become available.
    $upcoming = array_filter($upcoming, fn($fn) => !in_array($fn, $available, true), ARRAY_FILTER_USE_KEY);
    if (!$forms && !$upcoming) {
        return;
    }
    $latest = [];
    foreach ($documents as $doc) {
        $fn = (int)$doc['form_number'];
        if (!isset($latest[$fn]) && !empty($doc['file_path']) && file_exists($doc['file_path'])) {
            $latest[$fn] = $doc;
        }
    }
    echo '<div class="kp-step-forms"><div class="kp-step-forms-title"><i class="uil uil-file-download-alt"></i> Forms for this step</div><div class="kp-step-forms-list">';
    foreach ($forms as $fn) {
        $info = kp_form_info($fn);
        if (!$info) {
            continue;
        }
        if ($fn === 11 && $pangkat) {
            // KP Form 11 goes to each chosen member separately.
            foreach ($pangkat as $member) {
                $memberDoc = null;
                foreach ($documents as $doc) {
                    $input = json_decode((string)($doc['input_json'] ?? ''), true) ?: [];
                    if ((int)$doc['form_number'] === 11 && (int)($input['pangkat_member_id'] ?? 0) === (int)$member['id']
                        && !empty($doc['file_path']) && file_exists($doc['file_path'])) {
                        $memberDoc = $doc;
                        break;
                    }
                }
                echo '<div class="kp-step-form"><div><strong>KP Form #11</strong><span>' . htmlspecialchars($info['title']) . ': ' . htmlspecialchars($member['member_name']) . '</span></div><div class="kp-step-form-actions">';
                if ($memberDoc) {
                    echo '<a href="kp_download.php?doc_id=' . (int)$memberDoc['id'] . '" class="kp-btn kp-btn-sm kp-btn-outline"><i class="uil uil-download-alt"></i> Download v' . (int)($memberDoc['version_number'] ?? 1) . '</a>';
                }
                echo '<form method="POST" action="kp_document.php" style="display:inline;"><input type="hidden" name="case_id" value="' . $caseId . '"><input type="hidden" name="form_number" value="11"><input type="hidden" name="pangkat_member_id" value="' . (int)$member['id'] . '"><input type="hidden" name="return_tab" value="' . htmlspecialchars($tab) . '">';
                echo '<button type="submit" name="action" value="generate" class="kp-btn kp-btn-sm' . ($memberDoc ? '' : ' kp-btn-primary') . '"><i class="uil uil-file-alt"></i> ' . ($memberDoc ? 'New version' : 'Generate') . '</button></form>';
                echo '</div></div>';
            }
            continue;
        }
        echo '<div class="kp-step-form"><div><strong>KP Form #' . htmlspecialchars(kp_form_label($fn)) . '</strong><span>' . htmlspecialchars($info['title']) . '</span></div><div class="kp-step-form-actions">';
        if (isset($latest[$fn])) {
            echo '<a href="kp_download.php?doc_id=' . (int)$latest[$fn]['id'] . '" class="kp-btn kp-btn-sm kp-btn-outline"><i class="uil uil-download-alt"></i> Download v' . (int)($latest[$fn]['version_number'] ?? 1) . '</a>';
        }
        if ($fn === 13) {
            // The subpoena needs a witness name, entered in the Documents tab.
            echo '<button type="button" class="kp-btn kp-btn-sm" onclick="switchTab(\'documents\')"><i class="uil uil-file-alt"></i> Open in Documents</button>';
        } else {
            echo '<form method="POST" action="kp_document.php" style="display:inline;"><input type="hidden" name="case_id" value="' . $caseId . '"><input type="hidden" name="form_number" value="' . $fn . '"><input type="hidden" name="return_tab" value="' . htmlspecialchars($tab) . '">';
            echo '<button type="submit" name="action" value="generate" class="kp-btn kp-btn-sm' . (isset($latest[$fn]) ? '' : ' kp-btn-primary') . '"><i class="uil uil-file-alt"></i> ' . (isset($latest[$fn]) ? 'New version' : 'Generate') . '</button></form>';
        }
        echo '</div></div>';
    }
    foreach ($upcoming as $fn => $when) {
        $info = kp_form_info($fn);
        if ($info) {
            echo '<div class="kp-step-form kp-step-form-later"><div><strong>KP Form #' . htmlspecialchars(kp_form_label($fn)) . '</strong><span>' . htmlspecialchars($info['title']) . '</span></div>'
                . '<div class="kp-step-form-when"><i class="uil uil-clock"></i> ' . htmlspecialchars($when) . '</div></div>';
        }
    }
    echo '</div></div>';
}

/**
 * Hearings of one stage: the hearing waiting for its outcome first, then the
 * finished ones (newest first) folded away so the tab stays tidy.
 *
 * @param array<int, array{0: array, 1: array, 2: bool}> $groups [hearings, outcome options, can record]
 */
function kp_render_hearing_groups(array $groups, int $caseId, string $stage): void
{
    $pending = [];
    $past = [];
    foreach ($groups as [$list, $outcomes, $canRecord]) {
        foreach ($list as $hearing) {
            if (empty($hearing['outcome'])) {
                $pending[] = [$hearing, $outcomes, $canRecord];
            } else {
                $past[] = $hearing;
            }
        }
    }
    if ($pending) {
        echo '<h4 class="kp-sub-title">Current Hearing</h4>';
        foreach ($pending as [$hearing, $outcomes, $canRecord]) {
            kp_render_hearings([$hearing], $caseId, $stage, $outcomes, $canRecord);
        }
    }
    if ($past) {
        usort($past, fn($a, $b) => [$b['hearing_date'], (int)$b['id']] <=> [$a['hearing_date'], (int)$a['id']]);
        echo '<details class="kp-past-hearings"><summary><i class="uil uil-history"></i> Past hearings (' . count($past) . ')<span>newest first</span></summary>';
        kp_render_hearings($past, $caseId, $stage, [], false);
        echo '</details>';
    }
}

/**
 * Shown in a stage tab once the case has moved past it: where the case is now
 * and a button to the tab where it continues.
 */
function kp_render_moved_on(string $tab, ?array $nextStep, string $statusLabel): void
{
    if (!$nextStep || $nextStep[0] === $tab) {
        return;
    }
    echo '<div class="kp-info-box kp-moved-on"><i class="uil uil-arrow-circle-right"></i><div><strong>This step is finished</strong>'
        . '<p>The case is now: <strong>' . htmlspecialchars($statusLabel) . '</strong>.</p></div></div>';
}

/**
 * One entry of the Review History timeline: a barangay review decision or a
 * reply from the resident (with the files sent with it).
 */
function kp_render_review_entry(array $entry): void
{
    $row = $entry['row'];
    $resident = $entry['type'] === 'resident';
    if ($resident) {
        $title = 'Resident sent additional information';
        $icon = 'uil-user';
        $body = kp_resident_update_text((string)($row['details'] ?? ''));
    } else {
        $decision = (string)$row['decision'];
        $title = kp_status_label($decision);
        $icon = ['accepted' => 'uil-check-circle', 'awaiting_payment' => 'uil-receipt', 'additional_info_required' => 'uil-exclamation-circle', 'not_eligible' => 'uil-times-circle', 'referred' => 'uil-share'][$decision] ?? 'uil-clipboard-notes';
        $body = trim((string)($row['notes'] ?? ''));
    }
    echo '<li class="kp-rh-item ' . ($resident ? 'kp-rh-resident' : 'kp-rh-barangay') . '">';
    echo '<span class="kp-rh-dot"><i class="uil ' . $icon . '"></i></span><div class="kp-rh-body">';
    echo '<div class="kp-rh-head"><strong>' . htmlspecialchars($title) . '</strong><span class="kp-rh-who">' . ($resident ? 'Resident' : 'Barangay') . '</span>'
        . '<time>' . date('M d, Y · h:i A', $entry['at']) . '</time></div>';
    if (!$resident && trim((string)($row['missing_items'] ?? '')) !== '') {
        echo '<div class="kp-rh-required"><strong>Requested:</strong> ' . nl2br(htmlspecialchars(trim((string)$row['missing_items']))) . '</div>';
    }
    if ($body !== '') {
        echo '<div class="kp-rh-text">' . nl2br(htmlspecialchars($body)) . '</div>';
    }
    if ($entry['files']) {
        echo '<div class="kp-rh-files">';
        foreach ($entry['files'] as $file) {
            $isVideo = strtolower((string)$file['evidence_type']) === 'video';
            echo '<a href="../api/v1/case_evidence.php?id=' . (int)$file['id'] . '" target="_blank" rel="noopener" title="' . htmlspecialchars((string)$file['original_filename']) . '">'
                . '<i class="uil uil-' . ($isVideo ? 'video' : 'image') . '"></i><span>' . htmlspecialchars((string)$file['original_filename']) . '</span></a>';
        }
        echo '</div>';
    }
    echo '</div></li>';
}

/** Render the date/time/location fields of a hearing scheduling form. */
function kp_render_schedule_fields(string $defaultLocation, ?string $min = null, ?string $max = null): void
{
    $min = $min ?? date('Y-m-d');
    echo '<div class="kp-field-row">';
    echo '<div class="kp-field"><label>Hearing Date <span>*</span></label><input type="date" name="hearing_date" required min="' . htmlspecialchars($min) . '"' . ($max ? ' max="' . htmlspecialchars($max) . '"' : '') . '></div>';
    echo '<div class="kp-field"><label>Time <span>*</span></label><input type="time" name="hearing_time" required value="10:00"></div>';
    echo '</div>';
    echo '<div class="kp-field"><label>Location</label><input type="text" name="location" value="' . htmlspecialchars($defaultLocation) . '"></div>';
}

// ── Deadline warnings ──
$deadlineWarning = '';
if ($case) {
    $now = new DateTime();
    if ($case['mediation_deadline'] && in_array($kpStatus, ['accepted','mediation_scheduled','mediation_ongoing'])) {
        $dl = new DateTime($case['mediation_deadline']);
        $diff = $now->diff($dl);
        if ($dl < $now) {
            $deadlineWarning = 'Mediation period has EXPIRED (' . $diff->days . ' days overdue)';
        } elseif ($diff->days <= 3) {
            $deadlineWarning = 'Mediation deadline in ' . $diff->days . ' day(s)!';
        }
    }
    if ($case['conciliation_deadline'] && in_array($kpStatus, ['conciliation_scheduled','conciliation_ongoing'])) {
        $dl = new DateTime($case['conciliation_deadline']);
        $diff = $now->diff($dl);
        if ($dl < $now) {
            $deadlineWarning = 'Conciliation period has EXPIRED (' . $diff->days . ' days overdue)';
        } elseif ($diff->days <= 3) {
            $deadlineWarning = 'Conciliation deadline in ' . $diff->days . ' day(s)!';
        }
    }
}

// A stage has a hearing still waiting for its outcome: no new hearing is scheduled until then.
$kpPendingHearing = static function (string $stage) use ($hearings): ?array {
    foreach (kp_filter_hearings($hearings, $stage) as $h) {
        if (empty($h['outcome'])) {
            return $h;
        }
    }
    return null;
};
$stepFormsAvailable = ($case && empty($case['archived_at'])) ? kp_available_forms($case, $caseContext) : [];

$caseDisplayId = $case['case_id'] ?? ('C-' . str_pad((string)($case['id'] ?? 0), 4, '0', STR_PAD_LEFT));
$dateTs = strtotime($case['date_submitted'] ?? '');
$dateDisplay = $dateTs ? date('M d, Y h:i A', $dateTs) : 'N/A';
$generationError = [
    'archived' => 'Archived cases are view-only. No new document version can be generated.',
    'not_accepted' => 'The complaint must be accepted for KP processing before this form can be generated.',
    'missing_respondent' => 'A respondent is required before the summons can be generated.',
    'hearing_required' => 'Schedule a hearing first before generating this hearing or service document.',
    'not_available' => 'This form is not applicable at the current point of the proceedings.',
    'member_required' => 'Choose the Pangkat member to whom the notice is addressed.',
    'witness_required' => 'Enter the name of the witness to be subpoenaed.',
    'record_missing' => 'The proceeding record this form is based on was not found.',
][(string)($_GET['gen_error'] ?? '')] ?? '';
$actionError = [
    'missing_date'              => 'Please provide the hearing date.',
    'invalid_stage'             => 'This action is not available at the current stage of the case.',
    'invalid_transition'        => 'This step is not allowed from the current status under the KP procedure.',
    'invalid_input'             => 'Please complete all required fields with valid values (dates cannot be in the future).',
    'invalid_hearing'           => 'That hearing was not found or already has a recorded outcome.',
    'invalid_outcome'           => 'Please choose a valid outcome for this hearing.',
    'pangkat_required'          => 'Constitute the Pangkat ng Tagapagkasundo first.',
    'pangkat_incomplete'        => 'Enter all three Pangkat members and how each was chosen.',
    'meeting_required'          => 'Schedule the constitution meeting first. The Pangkat members are chosen at that meeting.',
    'pangkat_officers'          => 'Select a Chairman and a different Secretary from among the three members.',
    'agreement_required'        => 'Record the Agreement for Arbitration first.',
    'agreement_window_open'     => 'The arbitration hearing can only be held after the 5-day period to repudiate the agreement has ended.',
    'repudiation_period_lapsed' => 'The sworn repudiation must be dated within the repudiation period.',
    'award_hearing_required'    => 'Record an arbitration hearing with the outcome "Submitted for award" first.',
    'award_too_early'           => 'The award may only be made after the 5-day period to repudiate the agreement, and not before the last arbitration hearing.',
    'coverage_reason'           => 'Choose the legal ground for excluding the complaint (and explain it in the notes if you chose "Other").',
    'finality_period_open'      => 'Finality can only be confirmed after the 10-day period has ended.',
    'payment_required'          => 'This complaint needs the filing fee first: choose "Covered: request filing fee".',
    'payment_not_found'         => 'That payment was already checked or no longer exists.',
    'payment_reason_required'   => 'Write why the payment is rejected, so the resident knows what to fix.',
    'comply_by_invalid'         => 'The "carried out by" date must be on or after the settlement date and within 6 months of it.',
    'execution_period_lapsed'   => 'More than 6 months have passed since the settlement; it can no longer be executed by the Lupon.',
    'execution_hearing_date'    => 'The hearing on the motion must be set no later than 5 days after the motion was filed.',
    'compliance_period_open'    => 'The Notice of Execution may only be issued after the 5-day voluntary compliance period.',
    'hearing_pending'           => 'Record the outcome of the scheduled hearing first. A new hearing can be set once it is adjourned.',
    'extension_not_allowed'     => 'The conciliation period can be extended only once, with a stated reason.',
][(string)($_GET['kp_error'] ?? '')] ?? '';
$generatedForm = (int)($_GET['generated'] ?? 0);
$successMessage = match (true) {
    $generatedForm > 0           => 'KP Form #' . kp_form_label($generatedForm) . ' was generated.',
    isset($_GET['scheduled'])    => 'Hearing scheduled. Generate its notices under "Forms for this step" in this tab.',
    isset($_GET['outcome'])      => 'Outcome recorded.',
    isset($_GET['reviewed'])     => $kpStatus === 'accepted' ? 'Case accepted for KP processing.' : 'Review saved.',
    isset($_GET['pangkat'])      => 'Pangkat saved. Generate the notice to each chosen member (KP Form #11).',
    ($_GET['saved'] ?? '') === 'service' => 'Service of summons recorded. You can now generate the Officer\'s Return (KP Form #9-A).',
    isset($_GET['saved'])        => 'Saved.',
    default                      => '',
};

// Where the case continues next, so staff are pointed to the right tab: [tab, button text].
$kpNextStep = match (true) {
    in_array($kpStatus, ['filed', 'under_review'], true)                     => ['review', 'Review the complaint'],
    $kpStatus === 'awaiting_payment'                                         => ['review', 'Go to Review: filing fee'],
    $kpStatus === 'accepted'                                                 => ['mediation', 'Go to Mediation: schedule the hearing'],
    in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing', 'mediation_noshow_complainant'], true) => ['mediation', 'Go to Mediation'],
    in_array($kpStatus, ['mediation_settled', 'conciliation_settled'], true) => ['settlement', 'Go to Settlement: record the terms'],
    $kpStatus === 'pangkat_constitution' && $hasPangkat                      => ['conciliation', 'Go to Conciliation: schedule the first hearing'],
    $kpStatus === 'pangkat_constitution'                                     => ['pangkat', 'Go to Pangkat: constitute the Pangkat'],
    in_array($kpStatus, ['conciliation_scheduled', 'conciliation_ongoing', 'conciliation_noshow_complainant', 'conciliation_noshow_respondent'], true) => ['conciliation', 'Go to Conciliation'],
    str_starts_with($kpStatus, 'arbitration_')                               => ['arbitration', 'Go to Arbitration'],
    $kpStatus === 'settlement_repudiation'                                   => ['settlement', 'Go to Settlement & Finality'],
    $kpStatus === 'settlement_final'                                         => ['compliance', 'Go to Compliance: begin monitoring'],
    $kpStatus === 'compliance_monitoring'                                    => ['compliance', 'Go to Compliance'],
    str_starts_with($kpStatus, 'execution_')                                 => ['execution', 'Go to Execution'],
    in_array($kpStatus, ['certified_to_court', 'dismissed', 'closed'], true) => ['disposition', 'View the Disposition'],
    default                                                                  => null,
};

// The one thing to do next, shown in the bar under the tabs: [tab, text].
$kpNext = null;
if ($case && empty($case['archived_at'])) {
    $pendingOf = static fn(string $stage, string $type) => array_values(array_filter(kp_filter_hearings($hearings, $stage, $type), fn($h) => empty($h['outcome'])))[0] ?? null;
    $whenText = static fn(?array $h) => $h ? date('M d, Y', strtotime($h['hearing_date'])) . ($h['hearing_time'] ? ' at ' . date('h:i A', strtotime($h['hearing_time'])) : '') : '';
    $nonComplianceNoted = false;
    foreach ($timeline as $evt) {
        if (($evt['event_type'] ?? '') === 'compliance_update') {
            $nonComplianceNoted = ($evt['title'] ?? '') === 'Non-compliance noted';
            break;
        }
    }
    $stageHearingNext = static function (string $stage, string $label) use ($kpPendingHearing, $whenText): array {
        $pending = $kpPendingHearing($stage);
        return $pending
            ? [$stage, 'Record what happened at the ' . $label . ' hearing on ' . $whenText($pending) . '.']
            : [$stage, 'Schedule the next ' . $label . ' hearing.'];
    };
    $kpNext = match (true) {
        in_array($kpStatus, ['filed', 'under_review'], true) => ['review', 'Review the complaint and decide whether to accept it for KP processing.'],
        $kpStatus === 'additional_info_required' => ['review', "Wait for the resident's reply, then review the complaint again."],
        $kpStatus === 'awaiting_payment' => ['review', $pendingPayment
            ? 'Check the filing fee payment the resident sent, then verify or reject it.'
            : ($isWalkIn ? 'Record the filing fee paid at the Barangay Hall to accept the case.' : 'Wait for the resident to pay the filing fee in the app.')],
        $kpStatus === 'accepted' => ['mediation', 'Schedule the first mediation hearing.'],
        in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing'], true) => $stageHearingNext('mediation', 'mediation'),
        in_array($kpStatus, ['mediation_noshow_complainant', 'conciliation_noshow_complainant', 'conciliation_noshow_respondent'], true) => (function () use ($kpStatus, $pendingOf, $whenText) {
            $stage = str_starts_with($kpStatus, 'mediation') ? 'mediation' : 'conciliation';
            $party = str_ends_with($kpStatus, 'respondent') ? 'respondent' : 'complainant';
            $pending = $pendingOf($stage, 'explanation_' . $party);
            return $pending
                ? [$stage, 'Record whether the ' . $party . "'s absence was justified (hearing on " . $whenText($pending) . ').']
                : [$stage, 'Schedule a hearing for the ' . $party . ' to explain the absence.'];
        })(),
        $kpStatus === 'pangkat_constitution' && $hasPangkat => ['conciliation', 'Schedule the first conciliation hearing before the Pangkat.'],
        $kpStatus === 'pangkat_constitution' => $pendingOf('conciliation', 'pangkat_constitution')
            ? ['pangkat', 'Record the three members chosen at the constitution meeting.']
            : ['pangkat', 'Schedule the meeting to constitute the Pangkat.'],
        in_array($kpStatus, ['conciliation_scheduled', 'conciliation_ongoing'], true) => $stageHearingNext('conciliation', 'conciliation'),
        in_array($kpStatus, ['mediation_settled', 'conciliation_settled'], true) => ['settlement', 'Record the terms of the amicable settlement (KP Form #16).'],
        $kpStatus === 'arbitration_agreed' && $agreementWindowOpen && !KP_SKIP_WAITING_PERIODS => ['arbitration', 'Wait for the 5-day period to repudiate the agreement to end (' . date('M d, Y', strtotime($latestAgreement['repudiation_deadline'])) . '), then schedule the arbitration hearing.'],
        $kpStatus === 'arbitration_agreed' => ['arbitration', 'Schedule the arbitration hearing.'],
        $kpStatus === 'arbitration_hearing' => $kpPendingHearing('arbitration')
            ? ['arbitration', 'Record what happened at the arbitration hearing on ' . $whenText($kpPendingHearing('arbitration')) . '.']
            : ($lastAwardHearing ? ['arbitration', 'Record the arbitration award (KP Form #15).'] : ['arbitration', 'Schedule the next arbitration hearing.']),
        in_array($kpStatus, ['arbitration_awarded', 'settlement_repudiation'], true) && $activeSettlement => kp_period_over($activeSettlement['repudiation_deadline'])
            ? ['settlement', 'Confirm the ' . ($kpStatus === 'arbitration_awarded' ? 'award' : 'settlement') . ' as final and executory.']
            : ['settlement', 'Wait until ' . date('M d, Y', strtotime($activeSettlement['repudiation_deadline'])) . ' (the 10-day period), then confirm finality.'],
        $kpStatus === 'settlement_final' => ['compliance', 'Begin compliance monitoring.'],
        $kpStatus === 'compliance_monitoring' && $nonComplianceNoted => ['execution', 'File the Motion for Execution (KP Form #23) for the party who asks for it.'],
        $kpStatus === 'compliance_monitoring' => ['compliance', 'Record whether the parties complied with the settlement or award.'],
        $kpStatus === 'execution_pending' && $latestExecution && empty($latestExecution['hearing_date']) => ['execution', 'Schedule the hearing on the motion for execution (KP Form #24).'],
        $kpStatus === 'execution_pending' && $latestExecution && empty($latestExecution['execution_issued_at']) => ['execution', 'Record whether the obliged party complied, or issue the Notice of Execution (KP Form #25).'],
        $kpStatus === 'execution_pending' => ['execution', 'Record that the execution was carried out.'],
        $kpStatus === 'execution_completed' => ['execution', 'Close the case.'],
        in_array($kpStatus, kp_terminal_statuses(), true) => ['disposition', 'The case is concluded. No further action is needed.'],
        default => null,
    };
    // The "Go to …" buttons elsewhere follow the same next step.
    if ($kpNext && $kpNextStep && $kpNext[0] !== $kpNextStep[0] && !in_array($kpStatus, kp_terminal_statuses(), true)) {
        $kpNextStep = [$kpNext[0], 'Go to ' . ucfirst($kpNext[0])];
    }
}
$kpTabNames = ['review' => 'Review', 'mediation' => 'Mediation', 'pangkat' => 'Pangkat', 'conciliation' => 'Conciliation', 'settlement' => 'Settlement',
               'arbitration' => 'Arbitration', 'compliance' => 'Compliance', 'execution' => 'Execution', 'disposition' => 'Disposition'];
?>
<?php include('../includes/header.php'); ?>
<?php include('../includes/sidebar_barangay.php'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-title">Case Process</div>
        <div class="topbar-right">
            <div class="icon-btn" title="Notifications"><i class="uil uil-bell"></i></div>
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

    <div class="page-body kp-body">
        <?php if ($finderMode): ?>
            <div class="kp-section-card">
                <h3 class="kp-section-title">Find a Case</h3>
                <p class="kp-section-desc">Search by case number, complainant, respondent or case type, then open the case to continue its process.</p>
                <form method="GET" action="case_process.php" class="kp-finder-form">
                    <div class="kp-field kp-finder-input">
                        <input type="text" name="q" value="<?= htmlspecialchars($finderQuery) ?>" placeholder="e.g. C-0055, Albos, Noise Complaint" autofocus>
                    </div>
                    <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-search"></i> Search</button>
                    <?php if ($finderQuery !== ''): ?>
                        <a href="case_process.php" class="kp-btn kp-btn-ghost">Clear</a>
                    <?php endif; ?>
                </form>
                <div class="kp-finder-meta">
                    <span>
                        <?= $finderTotal ?> case<?= $finderTotal === 1 ? '' : 's' ?><?= $finderQuery !== '' ? ' found' : '' ?>
                    </span>
                </div>

                <?php if (!$finderCases): ?>
                    <div class="kp-finder-empty">
                        <?= gabaybatas_lottie($finderQuery !== '' ? 'search-file' : 'empty-box', 120) ?>
                        <p><?= $finderQuery !== '' ? 'No case matches "' . htmlspecialchars($finderQuery) . '".' : 'No cases to show.' ?></p>
                    </div>
                <?php else: ?>
                    <div class="kp-finder-list">
                        <?php foreach ($finderCases as $row):
                            $rowStatus = (string)($row['kp_status'] ?: 'filed');
                            $rowColor = kp_status_color($rowStatus);
                            $rowCode = $row['case_id'] ?: ('C-' . str_pad((string)$row['id'], 4, '0', STR_PAD_LEFT));
                        ?>
                        <a class="kp-finder-row" href="case_process.php?id=<?= (int)$row['id'] ?>">
                            <div class="kp-finder-code"><?= htmlspecialchars($rowCode) ?></div>
                            <div class="kp-finder-parties">
                                <strong><?= htmlspecialchars($row['name'] ?: '—') ?></strong>
                                <span>vs. <?= htmlspecialchars($row['complained_person'] ?: '—') ?> · <?= htmlspecialchars($row['case_type'] ?: 'Unspecified') ?></span>
                            </div>
                            <span class="kp-status-badge" style="background: <?= $rowColor ?>15; color: <?= $rowColor ?>; border: 1px solid <?= $rowColor ?>30;">
                                <?= htmlspecialchars(kp_status_label($rowStatus)) ?>
                            </span>
                            <i class="uil uil-angle-right kp-finder-arrow"></i>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php gabaybatas_pagination($finderTotal, $finderPage, $finderPerPage, ['q' => $finderQuery], 'cases'); ?>
                <?php endif; ?>
            </div>
        <?php elseif ($error !== ''): ?>
            <div class="kp-error-card">
                <i class="uil uil-exclamation-circle"></i>
                <div class="kp-error-title"><?= htmlspecialchars($error) ?></div>
                <a href="case_process.php" class="kp-back-link">Search for another case</a>
            </div>
        <?php else: ?>

        <!-- ─── Back Button & Case Header ─── -->
        <div class="kp-page-head">
            <a href="cases.php" class="kp-back-btn"><i class="uil uil-arrow-left"></i> Back to Cases</a>
            <div class="kp-case-header">
                <div class="kp-case-id"><?= htmlspecialchars($caseDisplayId) ?></div>
                <span class="kp-status-badge" style="background: <?= kp_status_color($kpStatus) ?>15; color: <?= kp_status_color($kpStatus) ?>; border: 1px solid <?= kp_status_color($kpStatus) ?>30;">
                    <?= htmlspecialchars(kp_status_label($kpStatus)) ?>
                </span>
            </div>
        </div>

        <?php if ($deadlineWarning): ?>
        <div class="kp-deadline-alert">
            <i class="uil uil-exclamation-triangle"></i>
            <span><?= htmlspecialchars($deadlineWarning) ?></span>
        </div>
        <?php endif; ?>
        <div class="kp-toasts">
        <?php if ($generationError !== ''): ?>
        <div class="kp-error-card kp-toast" role="alert">
            <i class="uil uil-file-exclamation"></i>
            <div class="kp-error-title"><?= htmlspecialchars($generationError) ?></div>
            <button type="button" class="kp-toast-close" aria-label="Close" onclick="this.closest('.kp-toast').remove()"><i class="uil uil-times"></i></button>
        </div>
        <?php endif; ?>
        <?php if ($actionError !== ''): ?>
        <div class="kp-error-card kp-toast" role="alert">
            <i class="uil uil-exclamation-circle"></i>
            <div class="kp-error-title"><?= htmlspecialchars($actionError) ?></div>
            <button type="button" class="kp-toast-close" aria-label="Close" onclick="this.closest('.kp-toast').remove()"><i class="uil uil-times"></i></button>
        </div>
        <?php endif; ?>
        <?php if ($successMessage !== '' && $generationError === '' && $actionError === ''): ?>
        <div class="kp-success-banner kp-toast" role="status" data-autohide="1">
            <i class="uil uil-check-circle"></i>
            <span><?= htmlspecialchars($successMessage) ?></span>
            <button type="button" class="kp-toast-close" aria-label="Close" onclick="this.closest('.kp-toast').remove()"><i class="uil uil-times"></i></button>
        </div>
        <?php endif; ?>
        </div>

        <!-- ─── Stage Progress Bar ─── -->
        <div class="kp-stage-bar">
            <?php
            $stageOrder = $stages[$currentStage]['order'] ?? 1;
            foreach ($stages as $stageKey => $stageData):
                $sClass = '';
                if ($stageData['order'] < $stageOrder) $sClass = 'completed';
                elseif ($stageData['order'] === $stageOrder) $sClass = 'active';
                else $sClass = 'upcoming';
            ?>
            <div class="kp-stage-item <?= $sClass ?>">
                <div class="kp-stage-dot"><i class="uil <?= htmlspecialchars($stageData['icon']) ?>"></i></div>
                <span class="kp-stage-label"><?= $stageData['label'] ?></span>
            </div>
            <?php if ($stageData['order'] < count($stages)): ?>
            <div class="kp-stage-line <?= $stageData['order'] < $stageOrder ? 'completed' : '' ?>"></div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <!-- ─── Main Layout: Case Info + Tabs ─── -->
        <div class="kp-layout">

            <!-- Left Panel: Case Summary -->
            <div class="kp-sidebar-panel">
                <div class="kp-panel-card">
                    <div class="kp-panel-title">Case Summary</div>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Complainant</span>
                        <span class="kp-info-value"><?= htmlspecialchars($case['name'] ?? 'N/A') ?></span>
                    </div>
                    <?php if (!empty($case['complainant_address'])): ?>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Address</span>
                        <span class="kp-info-value kp-info-sm"><?= htmlspecialchars($case['complainant_address']) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="kp-divider"></div>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Respondent</span>
                        <span class="kp-info-value"><?= htmlspecialchars($case['complained_person'] ?? 'N/A') ?></span>
                    </div>
                    <?php if (!empty($case['respondent_address'])): ?>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Address</span>
                        <span class="kp-info-value kp-info-sm"><?= htmlspecialchars($case['respondent_address']) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="kp-divider"></div>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Case Type</span>
                        <span class="kp-info-value"><?= htmlspecialchars($case['case_type'] ?? 'N/A') ?></span>
                    </div>
                    <?php if (in_array($kpStatus, kp_post_acceptance_statuses(), true)): ?>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Nature</span>
                        <form method="POST" action="kp_review.php" class="kp-info-value" style="display:flex;gap:4px;align-items:center;">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="set_nature">
                            <select name="kp_nature" class="kp-select-sm" onchange="this.form.submit()" title="Nature of case for the monthly report">
                                <?php foreach (kp_case_natures() as $natureKey => $natureLabel): ?>
                                <option value="<?= $natureKey ?>" <?= kp_case_nature($case) === $natureKey ? 'selected' : '' ?>><?= $natureLabel ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    </div>
                    <?php endif; ?>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Date Filed</span>
                        <span class="kp-info-value"><?= htmlspecialchars($dateDisplay) ?></span>
                    </div>
                    <?php if ($case['mediation_deadline']): ?>
                    <div class="kp-info-row">
                        <span class="kp-info-label">Mediation Deadline</span>
                        <span class="kp-info-value kp-info-warn"><?= date('M d, Y', strtotime($case['mediation_deadline'])) ?></span>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Quick Actions -->
                <div class="kp-panel-card">
                    <div class="kp-panel-title">Quick Actions</div>
                    <div class="kp-quick-actions">
                        <a href="view_case.php?id=<?= urlencode($caseIdParam) ?>&amp;from=process" class="kp-action-btn kp-action-view">
                            <i class="uil uil-eye"></i> View Full Details
                        </a>
                        <a href="update_case.php?id=<?= urlencode($caseIdParam) ?>&amp;from=process" class="kp-action-btn kp-action-edit">
                            <i class="uil uil-edit"></i> Edit Case Info
                        </a>
                    </div>
                </div>

                <!-- Stats Card -->
                <div class="kp-panel-card">
                    <div class="kp-panel-title">Statistics</div>
                    <div class="kp-stats-grid">
                        <div class="kp-stat"><span class="kp-stat-num"><?= (int)($case['hearing_count'] ?? 0) ?></span><span class="kp-stat-label">Hearings</span></div>
                        <div class="kp-stat"><span class="kp-stat-num"><?= (int)($case['document_count'] ?? 0) ?></span><span class="kp-stat-label">Documents</span></div>
                        <div class="kp-stat"><span class="kp-stat-num"><?= (int)($case['event_count'] ?? 0) ?></span><span class="kp-stat-label">Events</span></div>
                        <div class="kp-stat"><span class="kp-stat-num"><?= (int)($case['settlement_count'] ?? 0) ?></span><span class="kp-stat-label">Settlements</span></div>
                    </div>
                </div>

                <!-- Evidence Card -->
                <div class="kp-panel-card">
                    <div class="kp-panel-title" style="display:flex;justify-content:space-between;align-items:center;">
                        <span><i class="uil uil-paperclip"></i> Submitted Evidence</span>
                        <span style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:#475569;"><?= count($evidence) ?></span>
                    </div>
                    <?php if (empty($evidence)): ?>
                        <div style="font-size:12px;color:#94a3b8;font-style:italic;padding:6px 0;"><i class="uil uil-file-slash"></i> No evidence files attached.</div>
                    <?php else: ?>
                        <div style="display:flex;flex-direction:column;gap:8px;margin-top:6px;">
                            <?php foreach ($evidence as $ev): ?>
                                <?php
                                $isVid = strtolower((string)$ev['evidence_type']) === 'video';
                                $szMb = number_format(((int)$ev['file_size']) / (1024 * 1024), 2);
                                ?>
                                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                                    <div style="display:flex;align-items:center;gap:8px;min-width:0;">
                                        <i class="uil <?= $isVid ? 'uil-video' : 'uil-image' ?>" style="font-size:18px;color:<?= $isVid ? '#9333ea' : '#2563eb' ?>;"></i>
                                        <div style="min-width:0;">
                                            <div style="font-size:12px;font-weight:600;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:130px;" title="<?= htmlspecialchars((string)$ev['original_filename']) ?>"><?= htmlspecialchars((string)$ev['original_filename']) ?></div>
                                            <div style="font-size:10px;color:#64748b;"><?= $isVid ? 'Video' : 'Photo' ?> &bull; <?= $szMb ?>MB</div>
                                        </div>
                                    </div>
                                    <a href="../api/v1/case_evidence.php?id=<?= (int)$ev['id'] ?>" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:3px;font-size:11px;font-weight:600;color:#2563eb;text-decoration:none;padding:3px 8px;background:#eff6ff;border-radius:5px;border:1px solid #bfdbfe;white-space:nowrap;">
                                        <i class="uil uil-eye"></i> View
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Right Panel: Tabbed Content -->
            <div class="kp-main-panel">
                <!-- Tab Bar -->
                <?php if (KP_SKIP_WAITING_PERIODS): ?>
                <div class="kp-info-box" style="border-left: 3px solid #b45309; background:#fffbeb; margin-bottom:14px;">
                    <i class="uil uil-presentation-play" style="color:#b45309"></i>
                    <div><strong>Demo mode: legal waiting periods are skipped</strong><p>So the whole process can be shown at once, actions that normally wait 5 days, 10 days or 6 months are available right away. The live site follows the real periods.</p></div>
                </div>
                <?php endif; ?>
                <div class="kp-tabs">
                    <button class="kp-tab active" data-tab="overview"><i class="uil uil-clipboard-alt"></i> Overview</button>
                    <button class="kp-tab" data-tab="review"><i class="uil uil-file-search-alt"></i> Review</button>
                    <button class="kp-tab" data-tab="mediation"><i class="uil uil-balance-scale"></i> Mediation</button>
                    <button class="kp-tab" data-tab="pangkat"><i class="uil uil-users-alt"></i> Pangkat</button>
                    <button class="kp-tab" data-tab="conciliation"><i class="uil uil-comments-alt" aria-hidden="true"></i> Conciliation</button>
                    <button class="kp-tab" data-tab="settlement"><i class="uil uil-file-check-alt"></i> Settlement</button>
                    <button class="kp-tab" data-tab="arbitration"><i class="uil uil-user-check" aria-hidden="true"></i> Arbitration</button>
                    <button class="kp-tab" data-tab="compliance"><i class="uil uil-check-circle"></i> Compliance</button>
                    <button class="kp-tab" data-tab="execution"><i class="uil uil-bolt"></i> Execution</button>
                    <button class="kp-tab" data-tab="disposition"><i class="uil uil-archive"></i> Disposition</button>
                    <button class="kp-tab" data-tab="documents"><i class="uil uil-file-download-alt"></i> Documents</button>
                    <button class="kp-tab" data-tab="timeline"><i class="uil uil-clock-three"></i> Timeline</button>
                </div>

                <?php if ($kpNext): ?>
                <div class="kp-next-bar<?= in_array($kpStatus, kp_terminal_statuses(), true) ? ' kp-next-done' : '' ?>" data-next-tab="<?= $kpNext[0] ?>">
                    <i class="uil uil-<?= in_array($kpStatus, kp_terminal_statuses(), true) ? 'check-circle' : 'arrow-circle-right' ?>"></i>
                    <div class="kp-next-text"><span>Next step<span class="kp-next-where" data-next-tab="<?= $kpNext[0] ?>" data-label="<?= $kpTabNames[$kpNext[0]] ?? '' ?>"> · <?= $kpTabNames[$kpNext[0]] ?? '' ?> tab</span></span><strong><?= htmlspecialchars($kpNext[1]) ?></strong></div>
                    <?php if (!in_array($kpStatus, kp_terminal_statuses(), true)): ?>
                    <button type="button" class="kp-btn kp-btn-primary kp-btn-sm kp-next-go" data-next-tab="<?= $kpNext[0] ?>" onclick="switchTab('<?= $kpNext[0] ?>'); this.closest('.kp-next-bar').scrollIntoView({behavior: 'smooth', block: 'start'});">Go to <?= $kpTabNames[$kpNext[0]] ?? '' ?> <i class="uil uil-arrow-right"></i></button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- ═══ TAB: Overview ═══ -->
                <div class="kp-tab-content <?= $requestedTab === 'overview' || $requestedTab === '' ? 'active' : '' ?>" id="tab-overview">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Current Status</h3>
                        <div class="kp-current-status">
                            <span class="kp-big-badge" style="background: <?= kp_status_color($kpStatus) ?>15; color: <?= kp_status_color($kpStatus) ?>;">
                                <?= htmlspecialchars(kp_status_label($kpStatus)) ?>
                            </span>
                            <span class="kp-stage-text">Stage: <?= htmlspecialchars($stages[$currentStage]['label'] ?? $currentStage) ?></span>
                        </div>
                    </div>

                    <!-- What to do next -->
                    <div class="kp-section-card kp-next-steps">
                        <h3 class="kp-section-title"><i class="uil uil-arrow-circle-right"></i> What To Do Next</h3>
                        <div class="kp-next-body">
                            <?php if ($kpStatus === 'filed'): ?>
                                <p>This complaint has been filed and needs to be <strong>reviewed</strong>.</p>
                                <p>Go to the <strong>Review</strong> tab to screen this complaint and decide whether to accept it for KP processing.</p>

                            <?php elseif ($kpStatus === 'under_review'): ?>
                                <p>This complaint is under review. Complete the review in the <strong>Review</strong> tab.</p>

                            <?php elseif ($kpStatus === 'additional_info_required'): ?>
                                <p>Additional information was requested. Once received, go to the <strong>Review</strong> tab to update the decision.</p>

                            <?php elseif ($kpStatus === 'awaiting_payment'): ?>
                                <p>The complaint is covered. It is accepted for KP processing once the filing fee of <strong><?= gabaybatas_peso($paymentSettings['amount']) ?></strong> is paid.</p>
                                <p>Check and verify the payment in the <strong>Review</strong> tab.</p>

                            <?php elseif ($kpStatus === 'accepted'): ?>
                                <p>This complaint has been accepted for KP processing. Next steps:</p>
                                <ol>
                                    <li>Generate <strong>KP Form #7</strong> (Complaint)</li>
                                    <li>Schedule the <strong>mediation hearing</strong> and issue the summons on the next working day after the complaint is received</li>
                                    <li>After scheduling, generate <strong>KP Form #8</strong> (Notice of Hearing) and <strong>KP Form #9</strong> (Summons)</li>
                                </ol>

                            <?php elseif (in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing'])): ?>
                                <p>Mediation is <?= $kpStatus === 'mediation_scheduled' ? 'scheduled' : 'ongoing' ?>. Record each hearing's outcome in the <strong>Mediation</strong> tab: settled, adjourned, failed, or a party absent.</p>
                                <p>If the parties agree in writing to arbitration, record it in the <strong>Arbitration</strong> tab.</p>

                            <?php elseif ($kpStatus === 'mediation_settled' || $kpStatus === 'conciliation_settled'): ?>
                                <p>The parties reached a settlement. Record the terms in the <strong>Settlement</strong> tab, then generate <strong>KP Form #16</strong>. The 10-day repudiation period starts on the settlement date.</p>

                            <?php elseif (in_array($kpStatus, ['mediation_noshow_complainant', 'conciliation_noshow_complainant', 'conciliation_noshow_respondent'], true)): ?>
                                <?php $absentParty = $kpStatus === 'conciliation_noshow_respondent' ? 'respondent' : 'complainant'; ?>
                                <p>The <?= $absentParty ?> failed to appear. Schedule a hearing for the <?= $absentParty ?> to explain the absence and generate <strong>KP Form #<?= $absentParty === 'complainant' ? '18' : '19' ?></strong>.</p>
                                <?php if ($absentParty === 'complainant'): ?>
                                <p>If the absence is found unjustified, the complaint is dismissed and a Certification to Bar Action (KP Form #21) is issued.</p>
                                <?php else: ?>
                                <p>If the absence is found unjustified, the complainant may file in court (KP Form #20-B) and the respondent's counterclaim is barred (KP Form #22).</p>
                                <?php endif; ?>

                            <?php elseif ($kpStatus === 'pangkat_constitution'): ?>
                                <p>Mediation failed. Within 15 days, call the parties to constitute the <strong>Pangkat ng Tagapagkasundo</strong>:</p>
                                <ol>
                                    <li>Schedule the constitution meeting and generate <strong>KP Form #10</strong></li>
                                    <li>Record the 3 members chosen by the parties (or by drawing of lots) and the elected Chairman and Secretary</li>
                                    <li>Generate <strong>KP Form #11</strong> for each chosen member, then schedule conciliation — the Pangkat meets within 3 days of its constitution</li>
                                </ol>

                            <?php elseif (in_array($kpStatus, ['conciliation_scheduled', 'conciliation_ongoing'])): ?>
                                <p>Conciliation is <?= $kpStatus === 'conciliation_scheduled' ? 'scheduled' : 'ongoing' ?>. Record each hearing's outcome in the <strong>Conciliation</strong> tab and generate <strong>KP Form #12</strong> for each hearing.</p>

                            <?php elseif ($kpStatus === 'arbitration_agreed'): ?>
                                <p>The parties signed an Agreement for Arbitration (KP Form #14). Either party may repudiate it until <strong><?= $latestAgreement ? date('M d, Y', strtotime($latestAgreement['repudiation_deadline'])) : '—' ?></strong>. The arbitration hearing can be held after that date.</p>

                            <?php elseif ($kpStatus === 'arbitration_hearing'): ?>
                                <p>Arbitration hearings are in progress. Once the parties have presented their case, mark the hearing <strong>Submitted for award</strong>. The award (KP Form #15) is made after the 5-day period to repudiate the agreement and within 10 days thereafter.</p>

                            <?php elseif ($kpStatus === 'arbitration_awarded' || $kpStatus === 'settlement_repudiation'): ?>
                                <?php $periodEnd = $activeSettlement ? $activeSettlement['repudiation_deadline'] : null; ?>
                                <?php if ($kpStatus === 'arbitration_awarded'): ?>
                                <p>The arbitration award was rendered. It becomes final and executory 10 days after the award unless a petition to nullify it is filed in court.</p>
                                <?php else: ?>
                                <p>The settlement was recorded. Either party may repudiate it by a sworn statement (KP Form #17) on the ground of fraud, violence or intimidation.</p>
                                <?php endif; ?>
                                <p>Period ends: <strong><?= $periodEnd ? date('M d, Y', strtotime($periodEnd)) : '—' ?></strong>. After that date, confirm finality in the <strong>Settlement</strong> tab.</p>

                            <?php elseif ($kpStatus === 'settlement_final'): ?>
                                <p>The settlement/award is <strong>final and executory</strong>. Begin compliance monitoring.</p>

                            <?php elseif ($kpStatus === 'compliance_monitoring'): ?>
                                <p>Monitor compliance. If the obliged party does not comply, the other party may file a Motion for Execution (KP Form #23) until <strong><?= $executionLimit ? date('M d, Y', strtotime($executionLimit)) : '—' ?></strong> (6 months from the settlement date).</p>

                            <?php elseif ($kpStatus === 'execution_pending'): ?>
                                <p>A Motion for Execution was filed. Hear the motion within 5 days (KP Form #24). If there is no voluntary compliance within 5 days after the hearing, issue the Notice of Execution (KP Form #25).</p>

                            <?php elseif ($kpStatus === 'execution_completed'): ?>
                                <p>Execution is complete. Close the case in the <strong>Execution</strong> tab.</p>

                            <?php elseif (in_array($kpStatus, kp_terminal_statuses(), true)): ?>
                                <p>This case is <strong>concluded</strong>. No further action required.</p>
                                <?php if (!empty($case['kp_disposition'])): ?>
                                <p>Disposition: <strong><?= htmlspecialchars(kp_disposition_label($case['kp_disposition'])) ?></strong></p>
                                <?php endif; ?>

                            <?php else: ?>
                                <p>Continue processing this case in the relevant tab above.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Case Description -->
                    <?php if (!empty($case['description'])): ?>
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Complaint Narrative</h3>
                        <div class="kp-narrative"><?= preg_replace('/\[Resident Update - [^\]]+\]:/', '<mark class="kp-update-tag">$0</mark>', nl2br(htmlspecialchars($case['description']))) ?></div>
                        <?php $residentUpdates = array_reverse(array_values(array_filter($timeline, fn($evt) => ($evt['event_type'] ?? '') === 'resident_update'))); ?>
                        <?php if ($residentUpdates): ?>
                        <div class="kp-resident-updates">
                            <div class="kp-ru-title"><i class="uil uil-sync"></i> Resident Updates (<?= count($residentUpdates) ?>)</div>
                            <?php foreach ($residentUpdates as $upd): ?>
                            <div class="kp-ru-item">
                                <div class="kp-ru-date">Resident Update &middot; <?= date('M d, Y h:i A', strtotime($upd['event_at'])) ?></div>
                                <div class="kp-ru-text"><?= nl2br(htmlspecialchars(kp_resident_update_text((string)($upd['details'] ?? '')))) ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Recent Timeline -->
                    <?php if (!empty($timeline)): ?>
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Recent Activity</h3>
                        <div class="kp-mini-timeline">
                            <?php foreach (array_slice($timeline, 0, 5) as $evt): ?>
                            <div class="kp-tl-item">
                                <div class="kp-tl-dot"></div>
                                <div class="kp-tl-content">
                                    <div class="kp-tl-title"><?= htmlspecialchars($evt['title']) ?></div>
                                    <div class="kp-tl-time"><?= date('M d, Y h:i A', strtotime($evt['event_at'])) ?></div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if (count($timeline) > 5): ?>
                        <button class="kp-see-all" onclick="switchTab('timeline')">See all events →</button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- ═══ TAB: Review ═══ -->
                <div class="kp-tab-content" id="tab-review">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Intake Review & Screening</h3>

                        <?php if (in_array($kpStatus, ['filed', 'under_review', 'additional_info_required'])): ?>
                        <p class="kp-section-desc">Review this complaint and decide how to proceed. All decisions are logged in the timeline.</p>

                        <form method="POST" action="kp_review.php" class="kp-review-form" id="reviewForm">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">

                            <div class="kp-field">
                                <label>Decision <span>*</span></label>
                                <select name="decision" id="reviewDecision" required>
                                    <option value="">— Select Decision —</option>
                                    <option value="under_review">Mark as Under Review</option>
                                    <?php if ($feeRequired): ?>
                                    <option value="awaiting_payment">Covered: request filing fee (<?= gabaybatas_peso($paymentSettings['amount']) ?>)</option>
                                    <?php else: ?>
                                    <option value="accepted">Accept for KP Processing</option>
                                    <?php endif; ?>
                                    <option value="additional_info_required">Require Additional Information</option>
                                    <option value="not_eligible">Not Eligible for KP Processing</option>
                                </select>
                            </div>

                            <div class="kp-field" id="natureField" style="display:none;">
                                <label>Nature of Case <span>*</span></label>
                                <select name="kp_nature">
                                    <?php foreach (kp_case_natures() as $natureKey => $natureLabel): ?>
                                    <option value="<?= $natureKey ?>" <?= kp_case_nature($case) === $natureKey ? 'selected' : '' ?>><?= $natureLabel ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <small style="display:block;margin-top:4px;color:#64748b;">Suggested from the case type; used in the monthly KP Monitoring Form.</small>
                            </div>

                            <div id="coverageFields" style="display:none;">
                                <div class="kp-field">
                                    <label>Ground for exclusion <span>*</span></label>
                                    <select name="not_covered_reason" id="coverageReason">
                                        <option value="">— Select the legal ground —</option>
                                        <?php foreach (kp_not_covered_reasons() as $reasonKey => $reasonLabel): ?>
                                        <option value="<?= htmlspecialchars($reasonKey) ?>"><?= htmlspecialchars($reasonLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="kp-field">
                                    <label>Referred to (optional)</label>
                                    <input type="text" name="referral_destination" placeholder="e.g. PNP Women and Children Protection Desk, Office of the Prosecutor, DOLE">
                                </div>
                            </div>

                            <div class="kp-field" id="missingItemsField" style="display:none;">
                                <label>Required Items / Missing Information</label>
                                <textarea name="missing_items" rows="3" placeholder="List what information is needed from the complainant..."></textarea>
                            </div>

                            <div class="kp-field">
                                <label>Notes</label>
                                <textarea name="notes" rows="3" placeholder="Optional notes about this review decision..."></textarea>
                            </div>

                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-check"></i> Submit Decision</button>
                            </div>
                        </form>

                        <?php elseif ($kpStatus === 'awaiting_payment'): ?>
                        <h4 class="kp-sub-title" style="border-top:0;padding-top:0;margin-top:0;">Filing Fee: <?= gabaybatas_peso($paymentSettings['amount']) ?></h4>
                        <?php if ($pendingPayment): ?>
                        <p class="kp-section-desc">The resident sent this payment on <strong><?= date('M d, Y h:i A', strtotime($pendingPayment['submitted_at'])) ?></strong>. Open the GCash account and check that it arrived before verifying it.</p>
                        <div class="kp-pay-sent">
                            <?php if (!empty($pendingPayment['screenshot_file'])): ?>
                            <a href="payment_file.php?id=<?= (int)$pendingPayment['id'] ?>" target="_blank" rel="noopener" class="kp-pay-shot" title="Open the full screenshot">
                                <img src="payment_file.php?id=<?= (int)$pendingPayment['id'] ?>" alt="Payment screenshot">
                            </a>
                            <?php endif; ?>
                            <div class="kp-pay-facts">
                                <div class="kp-info-row"><span class="kp-info-label">Amount</span><span class="kp-info-value"><?= gabaybatas_peso((float)$pendingPayment['amount']) ?> through GCash</span></div>
                                <div class="kp-info-row"><span class="kp-info-label">Reference No.</span><span class="kp-info-value"><?= (string)$pendingPayment['reference_number'] !== '' ? htmlspecialchars($pendingPayment['reference_number']) : '<span class="kp-info-sm">Not given</span>' ?></span></div>
                                <div class="kp-info-row"><span class="kp-info-label">Paid to</span><span class="kp-info-value"><?= htmlspecialchars($paymentSettings['account_name']) ?> <span class="kp-info-sm"><?= htmlspecialchars($paymentSettings['number']) ?></span></span></div>
                            </div>
                        </div>
                        <div class="kp-ex-choices">
                            <form method="POST" action="kp_payment.php" class="kp-ex-choice">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="payment_id" value="<?= (int)$pendingPayment['id'] ?>">
                                <input type="hidden" name="action" value="verify">
                                <strong>Payment received</strong>
                                <small>The case is accepted for KP processing.</small>
                                <button type="submit" class="kp-btn kp-btn-primary kp-btn-sm"><i class="uil uil-check-circle"></i> Verify Payment</button>
                            </form>
                            <form method="POST" action="kp_payment.php" class="kp-ex-choice">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="payment_id" value="<?= (int)$pendingPayment['id'] ?>">
                                <input type="hidden" name="action" value="reject">
                                <strong>Not received or unclear</strong>
                                <small>The resident sees the reason and is asked to pay again.</small>
                                <textarea name="reject_reason" rows="2" required placeholder="e.g. The amount did not arrive in the GCash account."></textarea>
                                <button type="submit" class="kp-btn kp-btn-outline kp-btn-sm"><i class="uil uil-times-circle"></i> Reject Payment</button>
                            </form>
                        </div>
                        <?php elseif ($isWalkIn): ?>
                        <p class="kp-section-desc">This complaint was entered at the Barangay Hall, so the complainant pays the filing fee there. Record it once it is paid to accept the case.</p>
                        <form method="POST" action="kp_payment.php" class="kp-review-form">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="record_hall">
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-save"></i> Record Payment</button>
                            </div>
                        </form>
                        <?php else: ?>
                        <div class="kp-info-box">
                            <i class="uil uil-hourglass"></i>
                            <div><strong>Waiting for the resident's payment</strong><p>The resident was asked to pay the filing fee through GCash in the app. The payment will appear here to verify.<?php if ($latestPayment && $latestPayment['status'] === 'rejected'): ?> The last payment was rejected: <?= htmlspecialchars((string)$latestPayment['reject_reason']) ?><?php endif; ?></p></div>
                        </div>
                        <?php endif; ?>

                        <?php else: ?>
                        <div class="kp-info-box">
                            <i class="uil uil-check-circle"></i>
                            <div>
                                <strong>Review Complete</strong>
                                <p>This case has already been reviewed. Current status: <strong><?= htmlspecialchars(kp_status_label($kpStatus)) ?></strong></p>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($payments): ?>
                        <h4 class="kp-sub-title">Filing Fee Payments</h4>
                        <div class="kp-pay-list">
                            <?php foreach ($payments as $pay): ?>
                            <div class="kp-pay-item">
                                <span class="kp-pay-badge kp-pay-<?= htmlspecialchars($pay['status']) ?>"><?= htmlspecialchars(gabaybatas_payment_status_label((string)$pay['status'])) ?></span>
                                <span><?= gabaybatas_peso((float)$pay['amount']) ?> · <?= $pay['method'] === 'barangay_hall' ? 'Barangay Hall' : 'GCash' ?> · <?= date('M d, Y', strtotime($pay['submitted_at'])) ?></span>
                                <?php if ((string)$pay['reference_number'] !== ''): ?><span class="kp-info-sm">Ref. <?= htmlspecialchars($pay['reference_number']) ?></span><?php endif; ?>
                                <?php if ((string)$pay['or_number'] !== ''): ?><span class="kp-info-sm">O.R. <?= htmlspecialchars($pay['or_number']) ?></span><?php endif; ?>
                                <?php if (!empty($pay['screenshot_file'])): ?><a href="payment_file.php?id=<?= (int)$pay['id'] ?>" target="_blank" rel="noopener" class="kp-info-sm">Screenshot</a><?php endif; ?>
                                <?php if ($pay['status'] === 'rejected' && (string)$pay['reject_reason'] !== ''): ?><span class="kp-info-sm">Reason: <?= htmlspecialchars($pay['reject_reason']) ?></span><?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <!-- Review History: the barangay's decisions and the resident's replies, newest first -->
                        <?php
                            $reviewHistory = [];
                            foreach ($reviews as $rev) {
                                $reviewHistory[] = ['type' => 'review', 'at' => strtotime($rev['created_at']), 'row' => $rev, 'files' => []];
                            }
                            foreach ($timeline as $evt) {
                                if (($evt['event_type'] ?? '') !== 'resident_update') {
                                    continue;
                                }
                                $at = strtotime($evt['event_at']);
                                // Files uploaded in the same request as this reply share its timestamp.
                                $files = array_values(array_filter($evidence, fn($ev) => !empty($ev['created_at']) && abs(strtotime($ev['created_at']) - $at) <= 2));
                                $reviewHistory[] = ['type' => 'resident', 'at' => $at, 'row' => $evt, 'files' => $files];
                            }
                            usort($reviewHistory, fn($a, $b) => $b['at'] <=> $a['at']);
                            $reviewRecent = array_slice($reviewHistory, 0, 3);
                            $reviewOlder  = array_slice($reviewHistory, 3);
                        ?>
                        <?php if ($reviewHistory): ?>
                        <h4 class="kp-sub-title">Review History <span class="kp-rh-count"><?= count($reviewHistory) ?></span></h4>
                        <ol class="kp-rh">
                            <?php foreach ($reviewRecent as $entry) { kp_render_review_entry($entry); } ?>
                        </ol>
                        <?php if ($reviewOlder): ?>
                        <details class="kp-rh-more">
                            <summary>Show <?= count($reviewOlder) ?> older <?= count($reviewOlder) === 1 ? 'entry' : 'entries' ?></summary>
                            <ol class="kp-rh">
                                <?php foreach ($reviewOlder as $entry) { kp_render_review_entry($entry); } ?>
                            </ol>
                        </details>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Mediation ═══ -->
                <div class="kp-tab-content" id="tab-mediation">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Mediation</h3>

                        <?php kp_render_step_forms([7, 8, 9, 91, 13, 18], $stepFormsAvailable, $documents, (int)$case['id'], 'mediation', [],
                            in_array($kpStatus, ['accepted', 'mediation_scheduled', 'mediation_ongoing'], true)
                                ? [8 => 'After you schedule the hearing below', 9 => 'After you schedule the hearing below', 91 => 'After you schedule the hearing below']
                                : []); ?>
                        <?php $medPending = $kpPendingHearing('mediation'); ?>
                        <?php if (in_array($kpStatus, ['accepted', 'mediation_scheduled', 'mediation_ongoing']) && $medPending): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-calendar-alt"></i>
                            <div><strong>Hearing scheduled for <?= date('M d, Y', strtotime($medPending['hearing_date'])) ?><?= $medPending['hearing_time'] ? ' at ' . date('h:i A', strtotime($medPending['hearing_time'])) : '' ?></strong><p>Record what happened at the hearing below. If it is adjourned, you can schedule the next one here.</p></div>
                        </div>
                        <?php elseif (in_array($kpStatus, ['accepted', 'mediation_scheduled', 'mediation_ongoing'])): ?>
                        <p class="kp-section-desc"><?= kp_filter_hearings($hearings, 'mediation') ? 'The last hearing was adjourned. Schedule the next mediation hearing before the Punong Barangay.' : 'Schedule the mediation hearing before the Punong Barangay. The summons (KP Form #9) and the notice to the complainant (KP Form #8) are issued on the next working day after the complaint is received.' ?> Pick a hearing date usually 3 to 5 days after the summons, so it can be served and both parties have time to prepare.</p>
                        <form method="POST" action="kp_hearing.php" class="kp-hearing-form">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="stage" value="mediation">
                            <?php kp_render_schedule_fields($defaultLocation); ?>
                            <div class="kp-field">
                                <label>Purpose</label>
                                <input type="text" name="purpose" value="Mediation hearing between the parties">
                            </div>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="schedule" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Hearing</button>
                            </div>
                        </form>
                        <?php elseif ($kpStatus === 'mediation_noshow_complainant'): ?>
                        <div class="kp-info-box" style="border-left: 3px solid #b45309;">
                            <i class="uil uil-exclamation-triangle" style="color:#b45309"></i>
                            <div><strong>Complainant failed to appear</strong><p>Schedule a hearing for the complainant to explain the absence (KP Form #18).</p></div>
                        </div>
                        <p class="kp-section-desc">There is no waiting period for this hearing. Pick a date that gives the complainant time to receive the notice (KP Form #18), usually 2 to 3 days from today, then generate the notice under "Forms for this step".</p>
                        <?php if (!kp_filter_hearings($hearings, 'mediation', 'explanation_complainant') || !array_filter(kp_filter_hearings($hearings, 'mediation', 'explanation_complainant'), fn($h) => empty($h['outcome']))): ?>
                        <form method="POST" action="kp_hearing.php" class="kp-hearing-form" style="margin-top:12px;">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <?php kp_render_schedule_fields($defaultLocation); ?>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="schedule_explanation" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Explanation Hearing</button>
                            </div>
                        </form>
                        <?php endif; ?>
                        <?php elseif ($kpStatus === 'mediation_settled'): ?>
                        <div class="kp-info-box kp-info-success">
                            <i class="uil uil-check-circle"></i>
                            <div><strong>Mediation Settled</strong><p>Parties reached settlement during mediation. Record the settlement in the Settlement tab.</p></div>
                        </div>
                        <?php elseif (!in_array($kpStatus, kp_post_acceptance_statuses(), true)): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Mediation not available</strong><p>The case must be accepted before scheduling mediation.</p></div>
                        </div>
                        <?php elseif (kp_filter_hearings($hearings, 'mediation')): ?>
                        <?php kp_render_moved_on('mediation', $kpNextStep, kp_status_label($kpStatus)); ?>
                        <?php endif; ?>

                        <?php
                            $medHearings = kp_filter_hearings($hearings, 'mediation');
                            // Service of summons is recorded once for each hearing still waiting for its outcome.
                            $servedHearingIds = array_map('intval', array_column($serviceAttempts, 'hearing_id'));
                            $unservedHearings = array_values(array_filter($medHearings, fn($mh) => empty($mh['outcome']) && !in_array((int)$mh['id'], $servedHearingIds, true)));
                        ?>
                        <?php $canRecordService = $unservedHearings && !in_array($kpStatus, kp_terminal_statuses(), true); ?>
                        <?php if ($serviceAttempts || $canRecordService): ?>
                        <details class="kp-fold">
                        <summary><i class="uil uil-envelope-check"></i> Service of Summons (Officer's Return)<span><?= $serviceAttempts ? count($serviceAttempts) . ' recorded' : 'Optional: show' ?></span></summary>
                        <div class="kp-fold-body">
                        <p class="kp-section-desc">Optional. The serving officer can fill in KP Form #9-A by hand. Recording the service here prints it filled in and keeps proof that the respondent was notified, which helps if the respondent later does not appear.</p>
                        <?php if ($canRecordService): ?>
                        <form method="POST" action="kp_hearing.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="record_service">
                            <div class="kp-field-row">
                                <div class="kp-field">
                                    <label>Hearing <span>*</span></label>
                                    <select name="hearing_id" required>
                                        <?php foreach ($unservedHearings as $mh): ?>
                                        <option value="<?= (int)$mh['id'] ?>"><?= date('M d, Y', strtotime($mh['hearing_date'])) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="kp-field">
                                    <label>Date Served <span>*</span></label>
                                    <input type="date" name="served_date" required value="<?= $today ?>" max="<?= $today ?>">
                                </div>
                            </div>
                            <div class="kp-field-row">
                                <div class="kp-field">
                                    <label>Mode of Service <span>*</span></label>
                                    <select name="service_method" required>
                                        <option value="personal">Handed to respondent in person</option>
                                        <option value="refused">Handed in person, but refused to receive</option>
                                        <option value="left_at_dwelling">Left at dwelling with a person of suitable age</option>
                                        <option value="left_at_office">Left at office/place of business with person in charge</option>
                                    </select>
                                </div>
                                <div class="kp-field">
                                    <label>Received by (if left with another person)</label>
                                    <input type="text" name="received_by" placeholder="Name of person who received it">
                                </div>
                            </div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-save"></i> Record Service</button>
                            </div>
                        </form>
                        <?php endif; ?>
                        <?php if ($serviceAttempts): ?>
                        <div class="kp-service-list" style="margin-top:12px;">
                            <?php foreach (array_reverse($serviceAttempts) as $sa): ?>
                            <div class="kp-service-row"><i class="uil uil-check-circle"></i> Served <?= date('M d, Y', strtotime($sa['served_date'])) ?> &middot; <?= htmlspecialchars($serviceMethodLabels[$sa['service_method']] ?? $sa['service_method']) ?><?= $sa['received_by'] !== '' && $sa['received_by'] !== null ? ' (received by ' . htmlspecialchars($sa['received_by']) . ')' : '' ?></div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        </div>
                        </details>
                        <?php endif; ?>

                        <?php kp_render_hearing_groups([
                            [$medHearings, [
                                'adjourned'          => ['Adjourned', 'The hearing is postponed. You can then schedule the next mediation hearing.'],
                                'settled'            => ['Settled', 'The parties agreed. Record the terms in the Settlement tab, then generate KP Form #16.'],
                                'failed'             => ['Failed', 'No agreement. The case moves to the Pangkat (KP Form #10).'],
                                'complainant_absent' => ['Complainant absent', 'A hearing is set for the complainant to explain the absence (KP Form #18).'],
                                'respondent_absent'  => ['Respondent absent', 'Mediation fails and the case moves to the Pangkat (KP Form #10).'],
                            ], in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing'], true)],
                            [kp_filter_hearings($hearings, 'mediation', 'explanation_complainant'), [
                                'justified'   => ['Absence justified', 'Mediation resumes. Schedule the next mediation hearing.'],
                                'unjustified' => ['Absence unjustified', 'The complaint is dismissed and the action is barred (KP Form #' . kp_form_label(23) . ').'],
                            ], $kpStatus === 'mediation_noshow_complainant'],
                        ], (int)$case['id'], 'mediation'); ?>
                    </div>
                </div>

                <!-- ═══ TAB: Pangkat ═══ -->
                <div class="kp-tab-content" id="tab-pangkat">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Pangkat ng Tagapagkasundo</h3>

                        <?php
                            $constitutionMeetings = kp_filter_hearings($hearings, 'conciliation', 'pangkat_constitution');
                            $pendingMeeting = null;
                            foreach ($constitutionMeetings as $cm) {
                                if (empty($cm['outcome'])) { $pendingMeeting = $cm; }
                            }
                        ?>
                        <?php if ($kpStatus === 'pangkat_constitution' || $hasPangkat): ?>
                        <?php kp_render_step_forms([10, 11], $stepFormsAvailable, $documents, (int)$case['id'], 'pangkat', $pangkat,
                            $kpStatus === 'pangkat_constitution' && !$hasPangkat
                                ? [10 => 'After you schedule the constitution meeting below', 11 => 'After you record the chosen members below']
                                : []); ?>
                        <?php endif; ?>

                        <?php if ($kpStatus === 'pangkat_constitution' && !$hasPangkat): ?>
                        <p class="kp-section-desc">Within 15 days from the last mediation hearing, the Punong Barangay calls the parties to a meeting to choose the three Pangkat members from the Lupon (KP Form #10). If they fail to agree or to appear, the Punong Barangay chooses the members by drawing of lots. Once constituted, the Pangkat meets within 3 days.</p>

                        <h4 class="kp-sub-title">1. Constitution Meeting</h4>
                        <?php if ($pendingMeeting): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-calendar-alt"></i>
                            <div>
                                <strong>Meeting scheduled for <?= date('M d, Y', strtotime($pendingMeeting['hearing_date'])) ?><?= $pendingMeeting['hearing_time'] ? ' at ' . date('h:i A', strtotime($pendingMeeting['hearing_time'])) : '' ?></strong>
                                <p>What happened at the meeting? If it took place, the parties chose the three members: record them in step 2. If it did not take place, mark it as not held and schedule it again.</p>
                                <div class="kp-meeting-choices">
                                    <button type="button" class="kp-btn kp-btn-primary kp-btn-sm" onclick="kpGoToPangkatForm()"><i class="uil uil-check-circle"></i> Meeting held: record the members</button>
                                    <form method="POST" action="kp_hearing.php">
                                        <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                        <input type="hidden" name="stage" value="conciliation">
                                        <input type="hidden" name="hearing_id" value="<?= (int)$pendingMeeting['id'] ?>">
                                        <input type="hidden" name="outcome" value="not_held">
                                        <button type="submit" name="action" value="meeting_not_held" class="kp-btn kp-btn-outline kp-btn-sm"><i class="uil uil-times-circle"></i> Meeting not held: schedule again</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                        <?php if ($constitutionMeetings): ?>
                        <p class="kp-section-desc">The last meeting was not held. Schedule the constitution meeting again.</p>
                        <?php endif; ?>
                        <form method="POST" action="kp_hearing.php" class="kp-hearing-form">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="stage" value="conciliation">
                            <input type="hidden" name="purpose_type" value="pangkat_constitution">
                            <?php kp_render_schedule_fields($defaultLocation); ?>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="schedule" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Constitution Meeting</button>
                            </div>
                        </form>
                        <?php endif; ?>

                        <h4 class="kp-sub-title">2. Chosen Members and Officers</h4>
                        <?php if (!$pendingMeeting): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Schedule the constitution meeting first</strong><p>The members are chosen at that meeting.</p></div>
                        </div>
                        <?php else: ?>
                        <p class="kp-section-desc">Record the three members chosen at the meeting and the officers they elected. Saving this also records the meeting as held.</p>
                        <form method="POST" action="kp_pangkat.php" class="kp-pangkat-form" id="kpPangkatForm">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <?php for ($i = 1; $i <= 3; $i++): ?>
                            <div class="kp-field-row">
                                <div class="kp-field">
                                    <label>Member <?= $i ?> <span>*</span></label>
                                    <input type="text" name="member_<?= $i ?>_name" required placeholder="Full name of Lupon member">
                                </div>
                                <div class="kp-field">
                                    <label>How chosen <span>*</span></label>
                                    <select name="member_<?= $i ?>_chosen_by" required>
                                        <option value="both_parties">Agreed by both parties</option>
                                        <option value="complainant">Chosen by complainant</option>
                                        <option value="respondent">Chosen by respondent</option>
                                        <option value="drawing_lots">By drawing of lots</option>
                                    </select>
                                </div>
                            </div>
                            <?php endfor; ?>
                            <div class="kp-field-row">
                                <div class="kp-field">
                                    <label>Elected Chairman <span>*</span></label>
                                    <select name="chairman" required>
                                        <option value="">— Select —</option>
                                        <option value="1">Member 1</option><option value="2">Member 2</option><option value="3">Member 3</option>
                                    </select>
                                </div>
                                <div class="kp-field">
                                    <label>Elected Secretary <span>*</span></label>
                                    <select name="secretary" required>
                                        <option value="">— Select —</option>
                                        <option value="1">Member 1</option><option value="2">Member 2</option><option value="3">Member 3</option>
                                    </select>
                                </div>
                            </div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-users-alt"></i> Record Pangkat</button>
                            </div>
                        </form>
                        <?php endif; ?>

                        <?php elseif ($hasPangkat): ?>
                        <div class="kp-info-box kp-info-success">
                            <i class="uil uil-check-circle"></i>
                            <div><strong>Pangkat Constituted</strong><p>Generate KP Form #11 for each chosen member under "Forms for this step" above. Next, schedule the first conciliation hearing; the Pangkat meets within 3 days of its constitution.</p>
                            <?php if ($kpStatus !== 'pangkat_constitution'): ?>
                            <p style="margin-top:8px;">The case is now: <strong><?= htmlspecialchars(kp_status_label($kpStatus)) ?></strong>.</p>
                            <?php endif; ?></div>
                        </div>
                        <div class="kp-pangkat-list">
                            <?php foreach ($pangkat as $pm): ?>
                            <?php $chosenLabels = ['both_parties' => 'Agreed by both parties', 'complainant' => 'Chosen by complainant', 'respondent' => 'Chosen by respondent', 'drawing_lots' => 'By drawing of lots']; ?>
                            <div class="kp-pangkat-member">
                                <div class="kp-pm-avatar"><i class="uil uil-user"></i></div>
                                <div>
                                    <strong><?= htmlspecialchars($pm['member_name']) ?></strong>
                                    <span class="kp-pm-role"><?= ucfirst($pm['role']) ?> — <?= htmlspecialchars($chosenLabels[$pm['chosen_by']] ?? ucfirst(str_replace('_', ' ', $pm['chosen_by']))) ?></span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php kp_render_hearing_groups([[$constitutionMeetings, [], false]], (int)$case['id'], 'conciliation'); ?>
                        <?php else: ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Not yet available</strong><p>Pangkat constitution begins after mediation fails.</p></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Conciliation ═══ -->
                <div class="kp-tab-content" id="tab-conciliation">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Conciliation</h3>
                        <?php kp_render_step_forms([12, 9, 13, 18, 19], $stepFormsAvailable, $documents, (int)$case['id'], 'conciliation', [],
                            $hasPangkat && in_array($kpStatus, ['pangkat_constitution', 'conciliation_scheduled', 'conciliation_ongoing'], true)
                                ? [12 => 'After you schedule the first conciliation hearing below']
                                : []); ?>
                        <?php $conPending = $kpPendingHearing('conciliation'); ?>
                        <?php if ($hasPangkat && in_array($kpStatus, ['conciliation_scheduled', 'conciliation_ongoing'], true) && $conPending): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-calendar-alt"></i>
                            <div><strong>Hearing scheduled for <?= date('M d, Y', strtotime($conPending['hearing_date'])) ?><?= $conPending['hearing_time'] ? ' at ' . date('h:i A', strtotime($conPending['hearing_time'])) : '' ?></strong><p>Record what happened at the hearing below. If it is adjourned, you can schedule the next one here.</p></div>
                        </div>
                        <?php elseif ($hasPangkat && in_array($kpStatus, ['pangkat_constitution', 'conciliation_scheduled', 'conciliation_ongoing'], true)): ?>
                        <p class="kp-section-desc">Schedule conciliation hearings before the Pangkat ng Tagapagkasundo (KP Form #12). The Pangkat meets within 3 days of its constitution and has 15 days to settle the dispute<?= $case['conciliation_deadline'] ? ' — until <strong>' . date('M d, Y', strtotime($case['conciliation_deadline'])) . '</strong>' : '' ?>.</p>
                        <form method="POST" action="kp_hearing.php" class="kp-hearing-form">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="stage" value="conciliation">
                            <?php kp_render_schedule_fields($defaultLocation); ?>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="schedule" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Hearing</button>
                            </div>
                        </form>


                        <?php elseif (in_array($kpStatus, ['conciliation_noshow_complainant', 'conciliation_noshow_respondent'], true)): ?>
                        <?php
                            $absentParty = $kpStatus === 'conciliation_noshow_respondent' ? 'respondent' : 'complainant';
                            $explainType = 'explanation_' . $absentParty;
                            $pendingExplain = array_filter(kp_filter_hearings($hearings, 'conciliation', $explainType), fn($h) => empty($h['outcome']));
                        ?>
                        <div class="kp-info-box" style="border-left: 3px solid #b45309;">
                            <i class="uil uil-exclamation-triangle" style="color:#b45309"></i>
                            <div><strong><?= ucfirst($absentParty) ?> failed to appear before the Pangkat</strong><p>Schedule a hearing for the <?= $absentParty ?> to explain the absence (KP Form #<?= $absentParty === 'complainant' ? '18' : '19' ?>).</p></div>
                        </div>
                        <p class="kp-section-desc">There is no waiting period for this hearing. Pick a date that gives the <?= $absentParty ?> time to receive the notice (KP Form #<?= $absentParty === 'complainant' ? '18' : '19' ?>), usually 2 to 3 days from today, then generate the notice under "Forms for this step".</p>
                        <?php if (!$pendingExplain): ?>
                        <form method="POST" action="kp_hearing.php" class="kp-hearing-form" style="margin-top:12px;">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <?php kp_render_schedule_fields($defaultLocation); ?>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="schedule_explanation" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Explanation Hearing</button>
                            </div>
                        </form>
                        <?php endif; ?>

                        <?php elseif (!$hasPangkat && $kpStatus !== 'pangkat_constitution'): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Conciliation not yet available</strong><p>Conciliation begins after a Pangkat is constituted following failed mediation.</p></div>
                        </div>
                        <?php endif; ?>

                        <?php if (in_array($kpStatus, ['conciliation_scheduled', 'conciliation_ongoing'], true) && (int)($case['conciliation_extended'] ?? 0) === 0 && !empty($case['conciliation_deadline'])): ?>
                        <details class="kp-fold">
                        <summary><i class="uil uil-calendar-alt"></i> Extend Conciliation Period<span>Only if needed: show</span></summary>
                        <div class="kp-fold-body">
                        <p class="kp-section-desc">The Pangkat has 15 days to settle<?= !empty($case['conciliation_deadline']) ? ' (until <strong>' . date('M d, Y', strtotime($case['conciliation_deadline'])) . '</strong>)' : '' ?>. In a meritorious case it may be extended once by 15 more days.</p>
                        <form method="POST" action="kp_hearing.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <div class="kp-field">
                                <label>Reason (meritorious case) <span>*</span></label>
                                <textarea name="reason" rows="2" required placeholder="Why the Pangkat needs 15 more days..."></textarea>
                            </div>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="extend_conciliation" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Extend by 15 Days</button>
                            </div>
                        </form>
                        </div>
                        </details>
                        <?php endif; ?>

                        <?php if ($kpStatus === 'pangkat_constitution' && !$hasPangkat): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Constitute the Pangkat first</strong><p>Conciliation hearings are held before the Pangkat. Schedule the constitution meeting and record the chosen members in the Pangkat tab.</p></div>
                        </div>
                        <?php endif; ?>

                        <?php if (kp_filter_hearings($hearings, 'conciliation') && !in_array($kpStatus, ['pangkat_constitution', 'conciliation_scheduled', 'conciliation_ongoing', 'conciliation_noshow_complainant', 'conciliation_noshow_respondent'], true)) {
                            kp_render_moved_on('conciliation', $kpNextStep, kp_status_label($kpStatus));
                        } ?>
                        <?php kp_render_hearing_groups([
                            [kp_filter_hearings($hearings, 'conciliation'), [
                                'adjourned'          => ['Adjourned', 'The hearing is postponed. You can then schedule the next conciliation hearing.'],
                                'settled'            => ['Settled', 'The parties agreed. Record the terms in the Settlement tab, then generate KP Form #16.'],
                                'failed'             => ['Failed', 'No agreement. A Certification to File Action is issued (KP Form #' . kp_form_label(21) . ').'],
                                'complainant_absent' => ['Complainant absent', 'A hearing is set for the complainant to explain the absence (KP Form #18).'],
                                'respondent_absent'  => ['Respondent absent', 'A hearing is set for the respondent to explain the absence (KP Form #19).'],
                            ], in_array($kpStatus, ['conciliation_scheduled', 'conciliation_ongoing'], true)],
                            [kp_filter_hearings($hearings, 'conciliation', 'explanation_complainant'), [
                                'justified'   => ['Absence justified', 'Conciliation resumes. Schedule the next conciliation hearing.'],
                                'unjustified' => ['Absence unjustified', 'The complaint is dismissed and the action is barred (KP Form #' . kp_form_label(23) . ').'],
                            ], $kpStatus === 'conciliation_noshow_complainant'],
                            [kp_filter_hearings($hearings, 'conciliation', 'explanation_respondent'), [
                                'justified'   => ['Absence justified', 'Conciliation resumes. Schedule the next conciliation hearing.'],
                                'unjustified' => ['Absence unjustified', 'Certification to File Action (KP Form #' . kp_form_label(22) . ') and to Bar Counterclaim (KP Form #' . kp_form_label(24) . ').'],
                            ], $kpStatus === 'conciliation_noshow_respondent'],
                        ], (int)$case['id'], 'conciliation'); ?>
                    </div>
                </div>

                <!-- ═══ TAB: Settlement ═══ -->
                <div class="kp-tab-content" id="tab-settlement">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Settlement &amp; Finality</h3>
                        <?php kp_render_step_forms([16, 15, 17, 20], $stepFormsAvailable, $documents, (int)$case['id'], 'settlement'); ?>

                        <?php if (in_array($kpStatus, ['mediation_settled', 'conciliation_settled'], true)): ?>
                        <p class="kp-section-desc">Record the terms of the amicable settlement (KP Form #16), written in a language or dialect known to the parties. The 10-day repudiation period starts on the settlement date.</p>
                        <form method="POST" action="kp_settlement.php" class="kp-settlement-form">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="record">
                            <div class="kp-field">
                                <label>Settlement Terms <span>*</span></label>
                                <textarea name="terms" rows="5" required placeholder="Describe the agreed terms of settlement in detail..."></textarea>
                            </div>
                            <div class="kp-field">
                                <label>Settlement Date <span>*</span></label>
                                <input type="date" name="settlement_date" required value="<?= $today ?>" max="<?= $today ?>">
                            </div>
                            <div class="kp-field">
                                <label class="kp-check-label"><input type="checkbox" name="complied_at_signing" value="1" data-kp-carried-out> The terms were carried out when the settlement was signed</label>
                                <small class="kp-field-hint">For example, the payment was made or the apology was given right there. The case is closed today; a party may still repudiate within 10 days.</small>
                            </div>
                            <div class="kp-field" data-kp-comply-by>
                                <label>To Be Carried Out By (optional)</label>
                                <input type="date" name="comply_by" min="<?= $today ?>" max="<?= date('Y-m-d', strtotime($today . ' +6 months')) ?>">
                                <small class="kp-field-hint">The date the parties agreed on, for example 5 months from now. It cannot be later than 6 months after the settlement, the limit for barangay enforcement.</small>
                            </div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-file-check-alt"></i> Record Settlement</button>
                            </div>
                        </form>
                        <?php endif; ?>

                        <?php if ($activeSettlement && $today <= $activeSettlement['repudiation_deadline']
                            && ($kpStatus === 'settlement_repudiation' || ($kpStatus === 'closed' && (int)$activeSettlement['complied_at_signing'] === 1))): ?>
                        <details class="kp-fold">
                        <summary><i class="uil uil-file-block-alt"></i> Record Repudiation (KP Form #17)<span>Only if a party repudiates: show</span></summary>
                        <div class="kp-fold-body">
                        <p class="kp-section-desc">A party may repudiate the settlement until <strong><?= date('M d, Y', strtotime($activeSettlement['repudiation_deadline'])) ?></strong> by a statement sworn before the Punong Barangay / Pangkat Chairman, only on the ground that consent was obtained by fraud, violence or intimidation.</p>
                        <form method="POST" action="kp_settlement.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="repudiate">
                            <div class="kp-field-row">
                                <div class="kp-field"><label>Repudiating Party <span>*</span></label><select name="party_role" required><?= $partyRoleOptions() ?></select></div>
                                <div class="kp-field"><label>Ground <span>*</span></label>
                                    <select name="ground" required><option value="">— Select —</option><option value="fraud">Fraud</option><option value="violence">Violence</option><option value="intimidation">Intimidation</option></select>
                                </div>
                            </div>
                            <div class="kp-field"><label>Details</label><textarea name="details" rows="3" placeholder="State the details of the ground..."></textarea></div>
                            <div class="kp-field"><label>Date Sworn <span>*</span></label><input type="date" name="sworn_date" required value="<?= $today ?>" min="<?= htmlspecialchars($activeSettlement['settlement_date']) ?>" max="<?= $today ?>"></div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-save"></i> Record Repudiation</button>
                            </div>
                        </form>
                        </div>
                        </details>
                        <?php endif; ?>

                        <?php if (in_array($kpStatus, ['settlement_repudiation', 'arbitration_awarded'], true) && $activeSettlement): ?>
                        <h4 class="kp-sub-title">Finality</h4>
                        <?php if (kp_period_over($activeSettlement['repudiation_deadline'])): ?>
                        <form method="POST" action="kp_settlement.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="confirm_final">
                            <p class="kp-section-desc">The period ended on <?= date('M d, Y', strtotime($activeSettlement['repudiation_deadline'])) ?> with no repudiation recorded<?= $activeSettlement['settlement_type'] === 'arbitration_award' ? ' (confirm also that no petition to nullify the award was filed in court)' : '' ?>.</p>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-check-circle"></i> Confirm Final &amp; Executory</button>
                            </div>
                        </form>
                        <?php else: ?>
                        <div class="kp-info-box"><i class="uil uil-clock"></i><div><strong>Finality on <?= date('M d, Y', strtotime($activeSettlement['repudiation_deadline'] . ' +1 day')) ?></strong><p>The settlement/award becomes final and executory once the 10-day period ends.</p></div></div>
                        <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($settlements && !in_array($kpStatus, ['mediation_settled', 'conciliation_settled', 'settlement_repudiation', 'arbitration_awarded'], true)): ?>
                        <?php kp_render_moved_on('settlement', $kpNextStep, kp_status_label($kpStatus)); ?>
                        <?php endif; ?>

                        <?php if (!empty($settlements)): ?>
                        <h4 class="kp-sub-title">Settlement Records</h4>
                        <?php foreach ($settlements as $stl): ?>
                        <div class="kp-settlement-card">
                            <div class="kp-stl-header">
                                <strong><?= $stl['settlement_type'] === 'amicable' ? 'Amicable Settlement' : 'Arbitration Award' ?><?= !empty($stl['stage']) ? ' — ' . htmlspecialchars(ucfirst($stl['stage'])) : '' ?></strong>
                                <span class="kp-stl-date"><?= date('M d, Y', strtotime($stl['settlement_date'])) ?></span>
                            </div>
                            <div class="kp-stl-terms"><?= nl2br(htmlspecialchars($stl['terms'])) ?></div>
                            <?php if (!empty($stl['comply_by'])): ?>
                            <div class="kp-stl-footer"><span><i class="uil uil-calendar-alt"></i> To be carried out by: <strong><?= date('M d, Y', strtotime($stl['comply_by'])) ?></strong></span></div>
                            <?php endif; ?>
                            <div class="kp-stl-footer">
                                <span><?= $stl['settlement_type'] === 'amicable' ? 'Repudiation' : 'Nullification' ?> period ends: <strong><?= date('M d, Y', strtotime($stl['repudiation_deadline'])) ?></strong></span>
                                <?php if ($stl['repudiated']): ?>
                                <span class="kp-badge-red">REPUDIATED</span>
                                <?php elseif ((int)$stl['complied_at_signing'] === 1): ?>
                                <span class="kp-badge-green">CARRIED OUT AT SIGNING</span>
                                <?php elseif ($stl['final_at']): ?>
                                <span class="kp-badge-green">FINAL &amp; EXECUTORY</span>
                                <?php else: ?>
                                <span class="kp-badge-yellow"><?= $stl['settlement_type'] === 'amicable' ? 'REPUDIATION PERIOD' : 'NULLIFICATION PERIOD' ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if (!$stl['repudiated']): ?>
                            <div class="kp-stl-footer" style="border-top:1px dashed #e2e8f0;margin-top:8px;padding-top:8px;">
                                <span><i class="uil uil-info-circle"></i> Reminder: the Lupon Secretary sends a copy of the <?= $stl['settlement_type'] === 'arbitration_award' ? 'award (KP Form #15)' : 'settlement (KP Form #16)' ?> to the city court within 5 days<?= $stl['settlement_type'] === 'arbitration_award' ? ' of the award' : ' after the repudiation period ends' ?> (LGC Sec. 419).</span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                        <?php elseif (!in_array($kpStatus, ['mediation_settled', 'conciliation_settled'], true)): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>No settlements yet</strong><p>Settlements are recorded after parties agree during mediation or conciliation.</p></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Arbitration ═══ -->
                <div class="kp-tab-content" id="tab-arbitration">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Arbitration</h3>
                        <?php kp_render_step_forms([14, 15, 17, 20, 13], $stepFormsAvailable, $documents, (int)$case['id'], 'arbitration'); ?>

                        <?php if (in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing', 'pangkat_constitution', 'conciliation_scheduled', 'conciliation_ongoing'], true)): ?>
                        <?php $arbitrationDuringMediation = in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing'], true); ?>
                        <p class="kp-section-desc">At any stage, the parties may agree in writing to abide by an arbitration award (KP Form #14). The Punong Barangay arbitrates when they agree during mediation; the Pangkat arbitrates when they agree during conciliation. Either party may repudiate the agreement within 5 days.</p>
                        <?php if (!$arbitrationDuringMediation && !$hasPangkat): ?>
                        <div class="kp-info-box"><i class="uil uil-info-circle"></i><div><strong>Constitute the Pangkat first</strong><p>During conciliation, the Pangkat ng Tagapagkasundo serves as the arbitrator.</p></div></div>
                        <?php else: ?>
                        <form method="POST" action="kp_arbitration.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="agree">
                            <div class="kp-field-row">
                                <div class="kp-field">
                                    <label>Arbitrator</label>
                                    <input type="text" value="<?= $arbitrationDuringMediation ? 'Punong Barangay (Lupon Chairman)' : 'Pangkat ng Tagapagkasundo' ?>" readonly>
                                </div>
                                <div class="kp-field">
                                    <label>Date of Agreement <span>*</span></label>
                                    <input type="date" name="agreement_date" required value="<?= $today ?>" max="<?= $today ?>">
                                </div>
                            </div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-user-check"></i> Record Agreement for Arbitration</button>
                            </div>
                        </form>
                        <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($latestAgreement): ?>
                        <div class="kp-settlement-card">
                            <div class="kp-stl-header">
                                <strong>Agreement for Arbitration — <?= $latestAgreement['arbitrator'] === 'pangkat' ? 'Pangkat ng Tagapagkasundo' : 'Punong Barangay' ?></strong>
                                <span class="kp-stl-date"><?= date('M d, Y', strtotime($latestAgreement['agreement_date'])) ?></span>
                            </div>
                            <div class="kp-stl-footer">
                                <span>Repudiation period ends: <strong><?= date('M d, Y', strtotime($latestAgreement['repudiation_deadline'])) ?></strong></span>
                                <?php if ((int)$latestAgreement['repudiated'] === 1): ?><span class="kp-badge-red">REPUDIATED</span>
                                <?php elseif ($agreementWindowOpen && $kpStatus === 'arbitration_agreed'): ?><span class="kp-badge-yellow">REPUDIATION PERIOD</span>
                                <?php else: ?><span class="kp-badge-green">BINDING</span><?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($kpStatus === 'arbitration_agreed' && $agreementWindowOpen): ?>
                        <details class="kp-fold">
                        <summary><i class="uil uil-file-block-alt"></i> Record Repudiation of the Agreement (KP Form #17)<span>Only if a party repudiates: show</span></summary>
                        <div class="kp-fold-body">
                        <p class="kp-section-desc">A party may repudiate the agreement for arbitration within 5 days<?= !empty($latestAgreement['repudiation_deadline']) ? ' (until <strong>' . date('M d, Y', strtotime($latestAgreement['repudiation_deadline'])) . '</strong>)' : '' ?> by a sworn statement, only on the ground that consent was obtained by fraud, violence or intimidation.</p>
                        <form method="POST" action="kp_arbitration.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="repudiate_agreement">
                            <div class="kp-field-row">
                                <div class="kp-field"><label>Repudiating Party <span>*</span></label><select name="party_role" required><?= $partyRoleOptions() ?></select></div>
                                <div class="kp-field"><label>Ground <span>*</span></label>
                                    <select name="ground" required><option value="">— Select —</option><option value="fraud">Fraud</option><option value="violence">Violence</option><option value="intimidation">Intimidation</option></select>
                                </div>
                            </div>
                            <div class="kp-field"><label>Details</label><textarea name="details" rows="3"></textarea></div>
                            <div class="kp-field"><label>Date Sworn <span>*</span></label><input type="date" name="sworn_date" required value="<?= $today ?>" min="<?= htmlspecialchars($latestAgreement['agreement_date']) ?>" max="<?= $today ?>"></div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-save"></i> Record Repudiation</button>
                            </div>
                        </form>
                        </div>
                        </details>
                        <?php endif; ?>

                        <?php $arbPending = $kpPendingHearing('arbitration'); ?>
                        <?php if (in_array($kpStatus, ['arbitration_agreed', 'arbitration_hearing'], true) && $latestAgreement && (!$agreementWindowOpen || KP_SKIP_WAITING_PERIODS) && !$arbPending && !$lastAwardHearing): ?>
                        <h4 class="kp-sub-title">Schedule Arbitration Hearing</h4>
                        <form method="POST" action="kp_hearing.php" class="kp-hearing-form">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="stage" value="arbitration">
                            <?php kp_render_schedule_fields($defaultLocation, KP_SKIP_WAITING_PERIODS ? $today : max($today, date('Y-m-d', strtotime($latestAgreement['repudiation_deadline'] . ' +1 day')))); ?>
                            <div class="kp-form-actions">
                                <button type="submit" name="action" value="schedule" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Arbitration Hearing</button>
                            </div>
                        </form>
                        <?php endif; ?>

                        <?php
                            $arbitrationAward = null;
                            foreach ($settlements as $stl) {
                                if ($stl['settlement_type'] === 'arbitration_award' && (int)$stl['repudiated'] === 0) { $arbitrationAward = $stl; break; }
                            }
                        ?>
                        <?php if ($arbitrationAward): ?>
                        <h4 class="kp-sub-title">Arbitration Award (KP Form #15)</h4>
                        <div class="kp-settlement-card">
                            <div class="kp-stl-header">
                                <strong>Award by the <?= ($latestAgreement['arbitrator'] ?? '') === 'pangkat' ? 'Pangkat ng Tagapagkasundo' : 'Punong Barangay' ?></strong>
                                <span class="kp-stl-date"><?= date('M d, Y', strtotime($arbitrationAward['settlement_date'])) ?></span>
                            </div>
                            <div class="kp-stl-terms"><?= nl2br(htmlspecialchars((string)$arbitrationAward['terms'])) ?></div>
                            <div class="kp-stl-footer">
                                <span>Final after 10 days, unless a petition to nullify it is filed in court: <strong><?= date('M d, Y', strtotime($arbitrationAward['repudiation_deadline'])) ?></strong></span>
                                <?php if (!empty($arbitrationAward['final_at'])): ?><span class="kp-badge-green">FINAL &amp; EXECUTORY</span>
                                <?php else: ?><span class="kp-badge-yellow">NULLIFICATION PERIOD</span><?php endif; ?>
                            </div>
                        </div>
                        <?php if ($kpStatus === 'arbitration_awarded'): ?>
                        <div class="kp-info-box kp-moved-on" style="margin-top:12px;">
                            <i class="uil uil-arrow-circle-right"></i>
                            <div><strong>Next: confirm finality</strong><p>After the 10-day period, confirm the award as final and executory in the Settlement tab. Then follow its compliance.</p></div>
                        </div>
                        <?php endif; ?>
                        <?php endif; ?>

                        <?php kp_render_hearing_groups([
                            [kp_filter_hearings($hearings, 'arbitration'), [
                                'adjourned' => ['Adjourned', 'The hearing is postponed. You can then schedule the next arbitration hearing.'],
                                'concluded' => ['Submitted for award', 'Both sides have been heard. Record the Arbitration Award (KP Form #15) below.'],
                            ], $kpStatus === 'arbitration_hearing'],
                        ], (int)$case['id'], 'arbitration'); ?>

                        <?php if ($kpStatus === 'arbitration_hearing' && $lastAwardHearing): ?>
                        <?php
                            $awardEarliest = KP_SKIP_WAITING_PERIODS ? $lastAwardHearing : max($lastAwardHearing, date('Y-m-d', strtotime($latestAgreement['repudiation_deadline'] . ' +1 day')));
                            $awardDue = date('Y-m-d', strtotime($latestAgreement['repudiation_deadline'] . ' +10 days'));
                        ?>
                        <h4 class="kp-sub-title">Arbitration Award (KP Form #15)</h4>
                        <p class="kp-section-desc">The award may be made from <strong><?= date('M d, Y', strtotime($awardEarliest)) ?></strong> and should be made by <strong><?= date('M d, Y', strtotime($awardDue)) ?></strong> (within 10 days after the agreement's repudiation period).</p>
                        <?php if ($today >= $awardEarliest): ?>
                        <form method="POST" action="kp_arbitration.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="award">
                            <div class="kp-field"><label>Award <span>*</span></label><textarea name="award_text" rows="5" required placeholder="State the award..."></textarea></div>
                            <div class="kp-field"><label>Date of Award <span>*</span></label><input type="date" name="award_date" required value="<?= $today ?>" min="<?= $awardEarliest ?>" max="<?= $today ?>"></div>
                            <div class="kp-form-actions">
                                <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-file-check-alt"></i> Record Award</button>
                            </div>
                        </form>
                        <?php endif; ?>
                        <?php endif; ?>

                        <?php if (!$latestAgreement && !in_array($kpStatus, ['mediation_scheduled', 'mediation_ongoing', 'pangkat_constitution', 'conciliation_scheduled', 'conciliation_ongoing'], true)): ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Arbitration not available</strong><p>The parties may agree in writing to arbitration during mediation or conciliation.</p></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Compliance ═══ -->
                <div class="kp-tab-content" id="tab-compliance">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Compliance Monitoring</h3>

                        <?php if ($kpStatus === 'settlement_final'): ?>
                        <p class="kp-section-desc">The settlement/award is final and executory. Monitor whether the parties comply with its terms.</p>
                        <form method="POST" action="kp_compliance.php">
                            <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                            <input type="hidden" name="action" value="start_monitoring">
                            <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-check-circle"></i> Begin Compliance Monitoring</button>
                        </form>
                        <?php elseif ($kpStatus === 'compliance_monitoring'): ?>
                        <div class="kp-info-box kp-info-success">
                            <i class="uil uil-eye"></i>
                            <div><strong>Compliance Monitoring Active</strong><p>The Lupon may execute the settlement/award until <?= $executionLimit ? date('M d, Y', strtotime($executionLimit)) : '—' ?> (6 months from the settlement date).<?php if (!empty($finalSettlement['comply_by'])): ?> The parties agreed to carry out the terms by <strong><?= date('M d, Y', strtotime($finalSettlement['comply_by'])) ?></strong>.<?php endif; ?></p></div>
                        </div>
                        <?php if (!empty($finalSettlement['comply_by']) && $today > $finalSettlement['comply_by']): ?>
                        <div class="kp-info-box" style="border-left: 3px solid #b45309; background:#fffbeb; margin-top:12px;">
                            <i class="uil uil-exclamation-triangle" style="color:#b45309;"></i>
                            <div><strong>The agreed date has passed</strong><p>The terms were due on <?= date('M d, Y', strtotime($finalSettlement['comply_by'])) ?>. If they were not carried out, record the non-compliance below.</p></div>
                        </div>
                        <?php endif; ?>
                        <h4 class="kp-sub-title">Did the parties comply?</h4>
                        <div class="kp-ex-choices">
                            <form method="POST" action="kp_compliance.php" class="kp-ex-choice">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="action" value="mark_complied">
                                <strong>Fully complied</strong>
                                <small>All terms were carried out. The case is closed as settled and complied with.</small>
                                <textarea name="notes" rows="2" placeholder="Optional note"></textarea>
                                <button type="submit" class="kp-btn kp-btn-primary kp-btn-sm"><i class="uil uil-check-circle"></i> Close as Complied</button>
                            </form>
                            <form method="POST" action="kp_compliance.php" class="kp-ex-choice">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="action" value="partial_compliance">
                                <strong>Partly complied</strong>
                                <small>Some terms were done. Note what was done; monitoring continues.</small>
                                <textarea name="notes" rows="2" placeholder="e.g. paid 2,000 of 5,000"></textarea>
                                <button type="submit" class="kp-btn kp-btn-outline kp-btn-sm"><i class="uil uil-save"></i> Save Note</button>
                            </form>
                            <form method="POST" action="kp_compliance.php" class="kp-ex-choice">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="action" value="non_compliance">
                                <strong>Not complied</strong>
                                <small>The other party may ask the barangay to enforce it with a Motion for Execution (Execution tab).</small>
                                <textarea name="notes" rows="2" placeholder="Optional note"></textarea>
                                <button type="submit" class="kp-btn kp-btn-outline kp-btn-sm"><i class="uil uil-exclamation-circle"></i> Record Non-compliance</button>
                            </form>
                        </div>
                        <?php elseif ($kpStatus === 'closed' && $activeSettlement && (int)$activeSettlement['complied_at_signing'] === 1): ?>
                        <div class="kp-info-box kp-info-success">
                            <i class="uil uil-check-circle"></i>
                            <div><strong>Nothing to monitor</strong><p>The terms were carried out when the settlement was signed, so the case was closed that day.</p></div>
                        </div>
                        <?php else: ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Compliance monitoring not yet available</strong><p>A settlement or award must become final and executory first.</p></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Execution ═══ -->
                <div class="kp-tab-content" id="tab-execution">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Execution</h3>
                        <?php kp_render_step_forms([25, 26, 27], $stepFormsAvailable, $documents, (int)$case['id'], 'execution'); ?>

                        <?php if ($kpStatus === 'compliance_monitoring' && $finalSettlement): ?>
                            <?php if ($today <= $executionLimit): ?>
                            <h4 class="kp-sub-title">1. Motion for Execution (KP Form #23)</h4>
                            <p class="kp-section-desc">If the obliged party fails to comply, the other party may file a Motion for Execution (KP Form #23) with the Punong Barangay until <strong><?= date('M d, Y', strtotime($executionLimit)) ?></strong>. Then come the hearing on the motion (KP Form #24), 5 days for voluntary compliance, and if still not complied, the Notice of Execution (KP Form #25).</p>
                            <form method="POST" action="kp_execution.php">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="action" value="file_motion">
                                <div class="kp-field-row">
                                    <div class="kp-field"><label>Moving Party <span>*</span></label><select name="moving_party_role" required><?= $partyRoleOptions() ?></select></div>
                                    <div class="kp-field"><label>Date Filed <span>*</span></label><input type="date" name="motion_date" required value="<?= $today ?>" max="<?= min($today, $executionLimit) ?>"></div>
                                </div>
                                <div class="kp-field"><label>Notes</label><textarea name="notes" rows="2" placeholder="Terms not complied with..."></textarea></div>
                                <div class="kp-form-actions">
                                    <button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-bolt"></i> File Motion for Execution</button>
                                </div>
                            </form>
                            <?php endif; ?>
                            <?php if (kp_period_over($executionLimit)): ?>
                            <div class="kp-info-box" style="border-left: 3px solid #dc2626;">
                                <i class="uil uil-exclamation-triangle" style="color:#dc2626"></i>
                                <div><strong>6-month execution period has lapsed</strong><p>The settlement/award may now be enforced only by motion in the Municipal Trial Court.</p></div>
                            </div>
                            <form method="POST" action="kp_execution.php" style="margin-top:12px;">
                                <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                <input type="hidden" name="action" value="close_lapsed">
                                <div class="kp-field"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>
                                <div class="kp-form-actions"><button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-archive"></i> Close Case</button></div>
                            </form>
                            <?php endif; ?>

                        <?php elseif (in_array($kpStatus, ['execution_pending', 'execution_completed'], true) && $latestExecution): ?>
                        <?php
                            $ex = $latestExecution;
                            $movingParty = preg_match('/Moving party:\s*(.+)/', (string)$ex['notes'], $mp) ? trim($mp[1]) : '';
                            $exSettlement = $activeSettlement;
                            foreach ($settlements as $stl) {
                                if ((int)$stl['id'] === (int)($ex['settlement_id'] ?? 0)) { $exSettlement = $stl; }
                            }
                            $hasHearing = !empty($ex['hearing_date']);
                            $noticeIssued = !empty($ex['execution_issued_at']);
                            $completed = $kpStatus === 'execution_completed';
                            $complied = (int)($ex['voluntary_compliance'] ?? 0) === 1;
                            $compliancePassed = $hasHearing && kp_period_over($ex['compliance_deadline']);
                            // Step states: done / current / todo / skipped
                            $exSteps = [
                                1 => 'done',
                                2 => $hasHearing ? 'done' : 'current',
                                3 => $complied || $noticeIssued ? 'done' : ($hasHearing ? 'current' : 'todo'),
                                4 => $complied ? 'skipped' : ($completed ? 'done' : ($noticeIssued ? 'current' : 'todo')),
                                5 => $completed ? 'current' : 'todo',
                            ];
                            $exStep = static function (int $n, string $title, string $state, string $meta = ''): void {
                                $mark = $state === 'done' ? '<i class="uil uil-check"></i>' : ($state === 'skipped' ? '<i class="uil uil-minus"></i>' : $n);
                                echo '<div class="kp-ex-step kp-ex-' . $state . '"><span class="kp-ex-num">' . $mark . '</span><div class="kp-ex-main"><div class="kp-ex-title">' . $title . '</div>'
                                    . ($meta !== '' ? '<div class="kp-ex-meta">' . $meta . '</div>' : '');
                            };
                        ?>
                        <p class="kp-section-desc">Follow the steps in order. Only the current step can be acted on.</p>
                        <div class="kp-ex-steps">
                            <?php $exStep(1, 'Motion for Execution (KP Form #23)', 'done',
                                'Filed ' . date('M d, Y', strtotime($ex['motion_date'])) . ($movingParty !== '' ? ' by ' . htmlspecialchars($movingParty) : '')); ?>
                            </div></div>

                            <?php $exStep(2, 'Hearing on the motion (KP Form #24)', $exSteps[2],
                                $hasHearing ? ($ex['hearing_date'] > $today ? 'Scheduled for ' : 'Held on ') . date('M d, Y', strtotime($ex['hearing_date'])) : 'Set within 5 days of the motion: until ' . date('M d, Y', strtotime($ex['motion_date'] . ' +5 days')) . '.'); ?>
                                <?php if (!$hasHearing): ?>
                                <form method="POST" action="kp_execution.php" class="kp-hearing-form kp-ex-form">
                                    <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                    <input type="hidden" name="action" value="schedule_hearing">
                                    <?php kp_render_schedule_fields($defaultLocation, $ex['motion_date'], date('Y-m-d', strtotime($ex['motion_date'] . ' +5 days'))); ?>
                                    <div class="kp-form-actions"><button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-calendar-alt"></i> Schedule Hearing</button></div>
                                </form>
                                <?php endif; ?>
                            </div></div>

                            <?php $exStep(3, 'Voluntary compliance (5 days after the hearing)', $exSteps[3],
                                $complied ? 'The obliged party complied voluntarily.'
                                    : ($noticeIssued ? 'Not complied. Notice of Execution (KP Form #25) issued ' . date('M d, Y', strtotime($ex['execution_issued_at'])) . (!empty($ex['amount']) ? ' for PHP ' . number_format((float)$ex['amount'], 2) : '') . '.'
                                    : ($hasHearing ? 'The obliged party may still comply until ' . date('M d, Y', strtotime($ex['compliance_deadline'])) . '.' : ''))); ?>
                                <?php if ($exSteps[3] === 'current'): ?>
                                <div class="kp-ex-choices">
                                    <form method="POST" action="kp_execution.php" class="kp-ex-choice">
                                        <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                        <input type="hidden" name="action" value="complied">
                                        <strong>The obliged party complied</strong>
                                        <small>The settlement was carried out without enforcement. The case can then be closed.</small>
                                        <textarea name="notes" rows="2" placeholder="Optional note, e.g. paid in full on Nov 3"></textarea>
                                        <button type="submit" class="kp-btn kp-btn-outline kp-btn-sm"><i class="uil uil-check-circle"></i> Record Compliance</button>
                                    </form>
                                    <form method="POST" action="kp_execution.php" class="kp-ex-choice">
                                        <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                        <input type="hidden" name="action" value="issue_notice">
                                        <strong>Not complied: issue the Notice of Execution (KP Form #25)</strong>
                                        <?php if ($compliancePassed): ?>
                                        <small>Enter the amount still unpaid under the settlement<?= $exSettlement ? ': "' . htmlspecialchars(mb_strimwidth((string)$exSettlement['terms'], 0, 120, '…')) . '"' : '' ?>.</small>
                                        <input type="text" name="amount" placeholder="Amount still unpaid, e.g. 5,000.00">
                                        <textarea name="notes" rows="2" placeholder="Optional note"></textarea>
                                        <button type="submit" class="kp-btn kp-btn-primary kp-btn-sm"><i class="uil uil-bolt"></i> Issue Notice of Execution</button>
                                        <?php else: ?>
                                        <small>Available after <?= date('M d, Y', strtotime($ex['compliance_deadline'])) ?>, when the 5 days for voluntary compliance have passed.</small>
                                        <?php endif; ?>
                                    </form>
                                </div>
                                <?php endif; ?>
                            </div></div>

                            <?php $exStep(4, 'Carry out the execution', $exSteps[4],
                                $complied ? 'Not needed: the obliged party complied.'
                                    : ($completed ? 'Execution carried out.' : ($noticeIssued ? 'Enforce the settlement by the Notice of Execution, then record it here.' : ''))); ?>
                                <?php if ($exSteps[4] === 'current'): ?>
                                <form method="POST" action="kp_execution.php" class="kp-ex-form">
                                    <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                    <input type="hidden" name="action" value="mark_executed">
                                    <div class="kp-field"><label>Notes</label><textarea name="notes" rows="2" placeholder="Optional, e.g. amount collected"></textarea></div>
                                    <div class="kp-form-actions"><button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-check-circle"></i> Execution Carried Out</button></div>
                                </form>
                                <?php endif; ?>
                            </div></div>

                            <?php $exStep(5, 'Close the case', $exSteps[5], $completed ? 'Records the outcome: ' . ($complied ? 'settled and complied with' : 'settlement executed') . '.' : ''); ?>
                                <?php if ($exSteps[5] === 'current'): ?>
                                <form method="POST" action="kp_execution.php" class="kp-ex-form">
                                    <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                    <input type="hidden" name="action" value="close_case">
                                    <div class="kp-field"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>
                                    <div class="kp-form-actions"><button type="submit" class="kp-btn kp-btn-primary"><i class="uil uil-archive"></i> Close Case</button></div>
                                </form>
                                <?php endif; ?>
                            </div></div>
                        </div>

                        <?php else: ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Execution not yet available</strong><p>Execution begins when a party fails to comply with a final settlement or award.</p></div>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($executions) && !in_array($kpStatus, ['execution_pending', 'execution_completed'], true)): ?>
                        <h4 class="kp-sub-title">Execution History</h4>
                        <?php foreach ($executions as $exec): ?>
                        <div class="kp-settlement-card">
                            <div class="kp-stl-header">
                                <strong>Motion for Execution</strong>
                                <span class="kp-stl-date"><?= date('M d, Y', strtotime($exec['motion_date'] ?? $exec['created_at'])) ?></span>
                            </div>
                            <?php if (!empty($exec['notes'])): ?>
                            <div class="kp-stl-terms"><?= nl2br(htmlspecialchars($exec['notes'])) ?></div>
                            <?php endif; ?>
                            <div class="kp-stl-footer">
                                <span>Status: <strong><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)($exec['status'] ?? 'pending')))) ?></strong></span>
                                <?php if (!empty($exec['amount'])): ?><span>Amount: PHP <?= number_format((float)$exec['amount'], 2) ?></span><?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Disposition ═══ -->
                <div class="kp-tab-content" id="tab-disposition">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Case Disposition</h3>
                        <?php kp_render_step_forms([20, 21, 22, 23, 24], $stepFormsAvailable, $documents, (int)$case['id'], 'disposition'); ?>
                        <?php if (in_array($kpStatus, kp_terminal_statuses(), true)): ?>
                        <?php
                            $dispKey  = (string)($case['kp_disposition'] ?? '');
                            $dispInfo = kp_dispositions()[$dispKey] ?? null;
                        ?>
                        <div class="kp-info-box <?= in_array($kpStatus, ['closed', 'certified_to_court'], true) ? 'kp-info-success' : '' ?>">
                            <i class="uil uil-<?= $kpStatus === 'closed' ? 'check-circle' : ($kpStatus === 'certified_to_court' ? 'file-check-alt' : 'ban') ?>"></i>
                            <div>
                                <strong>Case <?= htmlspecialchars(kp_status_label($kpStatus)) ?></strong>
                                <p><?= $dispInfo ? htmlspecialchars($dispInfo['label']) : 'This case has been finalized.' ?></p>
                                <?php if ($referral): ?>
                                <p><strong>Ground:</strong> <?= htmlspecialchars(kp_not_covered_reasons()[$referral['reason']] ?? $referral['reason']) ?></p>
                                <?php if (!empty($referral['destination'])): ?>
                                <p><strong>Referred to:</strong> <?= htmlspecialchars($referral['destination']) ?></p>
                                <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($dispInfo && $dispInfo['form']): ?>
                                <p>Issue <strong>KP Form #<?= htmlspecialchars(kp_form_label((int)$dispInfo['form'])) ?></strong><?= $dispKey === 'cfa_respondent_absent' ? ' and <strong>KP Form #' . kp_form_label(24) . '</strong>' : '' ?> from the Documents tab.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="kp-info-box">
                            <i class="uil uil-info-circle"></i>
                            <div><strong>Case still in progress</strong><p>The disposition is recorded automatically by the step that concludes the case: failed conciliation, an unjustified absence, a repudiation, full compliance, or execution.</p></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Documents ═══ -->
                <div class="kp-tab-content <?= $requestedTab === 'documents' ? 'active' : '' ?>" id="tab-documents">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">KP Documents</h3>
                        <p class="kp-section-desc">Generate, download, and manage KP forms for this case. Only forms that apply to the proceedings recorded so far are offered.</p>

                        <!-- Generate Buttons -->
                        <div class="kp-doc-generate">
                            <h4 class="kp-sub-title">Generate Forms</h4>
                            <div class="kp-doc-btn-grid">
                                <?php
                                $availableForms = empty($case['archived_at']) ? kp_available_forms($case, $caseContext) : [];
                                foreach ($availableForms as $fn):
                                    $fi = kp_form_info($fn);
                                    if (!$fi) continue;
                                    $formLabel = kp_form_label($fn);
                                    if ($fn === 11):
                                        foreach ($pangkat as $pm):
                                ?>
                                <form method="POST" action="kp_document.php" style="display:inline;">
                                    <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                    <input type="hidden" name="form_number" value="11">
                                    <input type="hidden" name="pangkat_member_id" value="<?= (int)$pm['id'] ?>">
                                    <button type="submit" name="action" value="generate" class="kp-doc-btn">
                                        <i class="uil uil-file-alt"></i>
                                        <span>Form #11</span>
                                        <small><?= htmlspecialchars($fi['title']) ?> — <?= htmlspecialchars($pm['member_name']) ?></small>
                                    </button>
                                </form>
                                <?php
                                        endforeach;
                                        continue;
                                    elseif ($fn === 13):
                                ?>
                                <form method="POST" action="kp_document.php" class="kp-doc-btn" style="display:inline-flex;flex-direction:column;gap:6px;align-items:stretch;cursor:default;">
                                    <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                    <input type="hidden" name="form_number" value="13">
                                    <span><i class="uil uil-file-alt"></i> Form #13 — <?= htmlspecialchars($fi['title']) ?></span>
                                    <input type="text" name="witness_name" required placeholder="Witness name" class="kp-doc-input">
                                    <input type="text" name="witness_address" placeholder="Witness address" class="kp-doc-input">
                                    <button type="submit" name="action" value="generate" class="kp-btn kp-btn-sm kp-btn-primary">Generate Subpoena</button>
                                </form>
                                <?php
                                        continue;
                                    endif;
                                ?>
                                <form method="POST" action="kp_document.php" style="display:inline;">
                                    <input type="hidden" name="case_id" value="<?= (int)$case['id'] ?>">
                                    <input type="hidden" name="form_number" value="<?= $fn ?>">
                                    <button type="submit" name="action" value="generate" class="kp-doc-btn">
                                        <i class="uil uil-file-alt"></i>
                                        <span>Form #<?= $formLabel ?></span>
                                        <small><?= htmlspecialchars($fi['title']) ?></small>
                                    </button>
                                </form>
                                <?php endforeach; ?>

                                <?php if (empty($availableForms)): ?>
                                <div class="kp-info-box">
                                    <i class="uil uil-info-circle"></i>
                                    <div><strong>No forms available yet</strong><p>Accept the case in the Review tab to begin generating KP forms.</p></div>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Existing Documents -->
                        <?php if (!empty($documents)): ?>
                        <h4 class="kp-sub-title">Generated Documents</h4>
                        <div class="kp-doc-list">
                            <?php foreach ($documents as $doc): ?>
                            <div class="kp-doc-item">
                                <div class="kp-doc-icon"><i class="uil uil-file-alt"></i></div>
                                <div class="kp-doc-info">
                                    <strong>KP Form #<?= htmlspecialchars(kp_form_label((int)$doc['form_number'])) ?> · v<?= (int)($doc['version_number'] ?? 1) ?></strong>
                                    <span><?= htmlspecialchars($doc['form_title']) ?></span>
                                    <small>Generated: <?= date('M d, Y h:i A', strtotime($doc['generated_at'])) ?></small>
                                </div>
                                <div class="kp-doc-actions">
                                    <span class="kp-doc-status <?= strtolower($doc['status']) ?>"><?= htmlspecialchars($doc['status']) ?></span>
                                    <?php if ($doc['file_path'] && file_exists($doc['file_path'])): ?>
                                    <a href="kp_download.php?doc_id=<?= $doc['id'] ?>" class="kp-btn kp-btn-sm kp-btn-outline" title="Download DOCX">
                                        <i class="uil uil-download-alt"></i> Download
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ═══ TAB: Timeline ═══ -->
                <div class="kp-tab-content" id="tab-timeline">
                    <div class="kp-section-card">
                        <h3 class="kp-section-title">Case Timeline</h3>
                        <p class="kp-section-desc">Complete audit trail of all events for this case.</p>

                        <?php if (!empty($timeline)): ?>
                        <div class="kp-full-timeline">
                            <?php foreach ($timeline as $evt): ?>
                            <div class="kp-ftl-item">
                                <div class="kp-ftl-line">
                                    <div class="kp-ftl-dot" style="background: <?= kp_status_color($evt['status'] ?? 'filed') ?>;"></div>
                                </div>
                                <div class="kp-ftl-content">
                                    <div class="kp-ftl-header">
                                        <strong><?= htmlspecialchars($evt['title']) ?></strong>
                                        <span class="kp-ftl-badge"><?= htmlspecialchars($evt['event_type']) ?></span>
                                    </div>
                                    <?php if ($evt['details']): ?>
                                    <div class="kp-ftl-details"><?= nl2br(htmlspecialchars($evt['details'])) ?></div>
                                    <?php endif; ?>
                                    <div class="kp-ftl-time"><?= date('M d, Y h:i A', strtotime($evt['event_at'])) ?></div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div class="kp-empty-state">
                            <i class="uil uil-clock-three"></i>
                            <p>No events recorded yet. Events will appear here as the case progresses.</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div><!-- /.kp-main-panel -->
        </div><!-- /.kp-layout -->

        <?php endif; ?>
    </div><!-- /.page-body -->
</div><!-- /.main -->

<script>
// Settlement carried out at signing: no "carried out by" date is needed.
document.querySelectorAll('[data-kp-carried-out]').forEach(function (box) {
    const dateField = box.closest('form').querySelector('[data-kp-comply-by]');
    const sync = function () {
        dateField.hidden = box.checked;
        if (box.checked) dateField.querySelector('input').value = '';
    };
    box.addEventListener('change', sync);
    sync();
});
// ── Tab Switching ──
// "Meeting held": bring the members form (step 2) into view.
function kpGoToPangkatForm() {
    const form = document.getElementById('kpPangkatForm');
    if (!form) return;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    const first = form.querySelector('input[type="text"]');
    if (first) setTimeout(() => first.focus({ preventScroll: true }), 400);
}

function switchTab(tabName) {
    const panel = document.getElementById(`tab-${tabName}`);
    if (!panel) return;
    // The bar shows on the Overview, on the tab of the next step, and on the tab where an action was just completed.
    document.querySelectorAll('.kp-next-bar').forEach(bar => { bar.hidden = tabName !== 'overview' && bar.dataset.nextTab !== tabName && tabName !== kpActionTab; });
    document.querySelectorAll('.kp-next-go').forEach(b => { b.hidden = b.dataset.nextTab === tabName; });
    document.querySelectorAll('.kp-next-where').forEach(w => { w.textContent = w.dataset.nextTab === tabName ? ' · on this tab' : ' · ' + w.dataset.label + ' tab'; });
    document.querySelectorAll('.kp-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.kp-tab-content').forEach(t => t.classList.remove('active'));
    const btn = document.querySelector(`.kp-tab[data-tab="${tabName}"]`);
    if (btn) btn.classList.add('active');
    panel.classList.add('active');
}

document.querySelectorAll('.kp-tab').forEach(btn => {
    btn.addEventListener('click', () => switchTab(btn.dataset.tab));
});

// ── Review form: show/hide missing items field ──
const reviewDecision = document.getElementById('reviewDecision');
const missingField = document.getElementById('missingItemsField');
if (reviewDecision && missingField) {
    reviewDecision.addEventListener('change', () => {
        missingField.style.display = reviewDecision.value === 'additional_info_required' ? 'block' : 'none';
        const natureField = document.getElementById('natureField');
        if (natureField) {
            natureField.style.display = ['accepted', 'awaiting_payment'].includes(reviewDecision.value) ? 'block' : 'none';
        }
        const coverageFields = document.getElementById('coverageFields');
        const coverageReason = document.getElementById('coverageReason');
        if (coverageFields && coverageReason) {
            const excluded = reviewDecision.value === 'not_eligible';
            coverageFields.style.display = excluded ? 'block' : 'none';
            coverageReason.required = excluded;
        }
    });
}

// ── Auto-select tab from URL hash ──
const hash = window.location.hash.replace('#', '');
const requestedTab = <?= json_encode($requestedTab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const initialTab = hash || requestedTab;
// Tab the page returned to after an action (a success message is shown).
const kpActionTab = <?= $successMessage !== '' ? 'initialTab' : "''" ?>;
switchTab(initialTab || 'overview');

// ── Form confirmations (styled dialog from includes/header.php) ──
// Searches and document generation do not change the case, so they skip this.
const kpConfirmTexts = {
    set_nature:           { title: 'Update the nature of the case?', message: 'This changes how the case is counted in the KP Monitoring Report.', confirmText: 'Update' },
    review:               { title: 'Submit this decision?', message: 'Decision: {choice}. The resident will see the updated status of the complaint in the app.', confirmText: 'Submit Decision' },
    schedule:             { title: 'Schedule this hearing?', message: 'The date, time and place will be saved to the case. Notices for this hearing can then be generated.', confirmText: 'Schedule' },
    meeting_not_held:     { title: 'Mark the meeting as not held?', message: 'The meeting will be recorded as not held, and you can schedule it again.', confirmText: 'Mark Not Held' },
    schedule_explanation: { title: 'Schedule the explanation hearing?', message: 'The absent party will be given a chance to explain why they did not appear.', confirmText: 'Schedule' },
    record_outcome:       { title: 'Record this hearing outcome?', message: 'Outcome: {choice}. The case will move to the next step based on this outcome.', confirmText: 'Record Outcome' },
    record_service:       { title: 'Record service of the summons?', message: 'The date and manner of service will be printed on the Officer\'s Return.', confirmText: 'Record Service' },
    pangkat:              { title: 'Record the Pangkat members?', message: 'The chosen members, chairman and secretary will be saved and used on the conciliation forms.', confirmText: 'Record Pangkat' },
    extend_conciliation:  { title: 'Extend conciliation by 15 days?', message: 'The Pangkat may extend the conciliation period only once, for a meritorious case.', confirmText: 'Extend' },
    record:               { title: 'Record the amicable settlement?', message: 'The 10-day repudiation period starts from the settlement date.', confirmText: 'Record Settlement' },
    repudiate:            { title: 'Record the repudiation?', message: 'The settlement will be set aside and the complainant will be certified to file the case in court (KP Form 20).', confirmText: 'Record Repudiation', danger: true },
    confirm_final:        { title: 'Confirm final and executory?', message: 'Confirm only if no repudiation was filed within the 10-day period. The settlement or award will then have the force of a final court judgment.', confirmText: 'Confirm Final' },
    agree:                { title: 'Record the agreement for arbitration?', message: 'Either party may repudiate the agreement within 5 days. The arbitration hearing can be scheduled after that period.', confirmText: 'Record Agreement' },
    repudiate_agreement:  { title: 'Record repudiation of the arbitration agreement?', message: 'The agreement will be set aside and the complainant will be certified to file the case in court.', confirmText: 'Record Repudiation', danger: true },
    award:                { title: 'Record the arbitration award?', message: 'The award becomes final after 10 days unless a petition to nullify it is filed in court.', confirmText: 'Record Award' },
    start_monitoring:     { title: 'Begin compliance monitoring?', message: 'Track whether the parties carry out the settlement or award.', confirmText: 'Begin Monitoring' },
    mark_complied:        { title: 'Close the case as complied?', message: 'The parties fully carried out the settlement or award. The case will be closed.', confirmText: 'Close Case' },
    partial_compliance:   { title: 'Record partial compliance?', message: 'Your note will be added to the case. The case stays under monitoring.', confirmText: 'Save Note' },
    non_compliance:       { title: 'Record non-compliance?', message: 'The case will move to Execution so the prevailing party can file a Motion for Execution.', confirmText: 'Record' },
    file_motion:          { title: 'File the Motion for Execution?', message: 'A hearing on the motion must be held within 5 days.', confirmText: 'File Motion' },
    schedule_hearing:     { title: 'Schedule the execution hearing?', message: 'The obliged party will be asked why they have not complied.', confirmText: 'Schedule' },
    complied:             { title: 'Record voluntary compliance?', message: 'The obliged party complied after the motion was filed.', confirmText: 'Record' },
    issue_notice:         { title: 'Issue the Notice of Execution?', message: 'Use this only if the obliged party still has not complied 5 days after the hearing.', confirmText: 'Issue Notice', danger: true },
    mark_executed:        { title: 'Mark execution as completed?', message: 'The settlement or award has been enforced.', confirmText: 'Mark Completed' },
    close_lapsed:         { title: 'Close the case?', message: 'The 6-month barangay execution period has passed. The settlement or award can now be enforced only through the court.', confirmText: 'Close Case', danger: true },
    close_case:           { title: 'Close the case?', message: 'The case will be closed and its outcome recorded.', confirmText: 'Close Case' }
};

function kpFormAction(form, submitter) {
    if (submitter && submitter.name === 'action') return submitter.value;
    const field = form.querySelector('[name="action"]');
    if (field) return field.value;
    if (form.action.includes('kp_review.php')) return 'review';
    if (form.action.includes('kp_pangkat.php')) return 'pangkat';
    return '';
}

function kpSelectedChoice(form, action) {
    const name = action === 'record_outcome' ? 'outcome' : (action === 'review' ? 'decision' : 'action');
    const radio = form.querySelector('input[type="radio"][name="' + name + '"]:checked');
    if (radio) return radio.dataset.label || radio.value;
    const select = form.querySelector('select[name="' + name + '"]');
    return select && select.selectedIndex > 0 ? select.options[select.selectedIndex].text.trim() : '';
}

// Keep the scroll position when an action reloads the page.
const kpScrollKey = 'kp-scroll:' + <?= (int)($case['id'] ?? 0) ?>;
document.addEventListener('submit', e => {
    if ((e.target.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    try { sessionStorage.setItem(kpScrollKey, JSON.stringify({ y: window.scrollY, at: Date.now() })); } catch (err) {}
}, true);
window.addEventListener('load', () => {
    let saved = null;
    try { saved = JSON.parse(sessionStorage.getItem(kpScrollKey) || 'null'); sessionStorage.removeItem(kpScrollKey); } catch (err) {}
    if (saved && Date.now() - saved.at < 120000) {
        window.scrollTo(0, saved.y);
    }
    document.querySelectorAll('.kp-toast[data-autohide]').forEach(t => setTimeout(() => t.remove(), 9000));
});

document.querySelectorAll('form').forEach(form => {
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    form.addEventListener('submit', async function (e) {
        if (this.dataset.confirmed === '1') return;
        const action = kpFormAction(this, e.submitter);
        if (action === 'generate') return;
        e.preventDefault();

        const submitter = e.submitter;
        const buttonText = submitter ? submitter.textContent.trim() : '';
        const text = kpConfirmTexts[action] || {};
        const choice = kpSelectedChoice(this, action);
        const options = {
            title: text.title || (buttonText ? buttonText + '?' : 'Save this action?'),
            message: (text.message || 'This will be saved to the case record.').replace('{choice}', choice || 'as selected'),
            confirmText: text.confirmText || buttonText || 'Confirm',
            cancelText: 'Cancel',
            danger: !!text.danger
        };
        const ok = window.AdminConfirm
            ? await window.AdminConfirm.confirm(options)
            : window.confirm(options.title + '\n\n' + options.message);
        if (!ok) return;

        this.dataset.confirmed = '1';
        if (this.requestSubmit) {
            this.requestSubmit(submitter || undefined);
        } else {
            this.submit();
        }
    });
});
</script>

<style>
/* ═══════════════════════════════════════════════════════════════
   KP Case Process Workspace Styles
   ═══════════════════════════════════════════════════════════════ */

.kp-body { padding: 20px 24px 40px; }

/* ── Page Header ── */
.kp-page-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px; }
.kp-back-btn { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 600; text-decoration: none; color: #1d4ed8; background: #eff6ff; border: 1px solid #dbeafe; border-radius: 9px; padding: 8px 13px; transition: all .2s; }
.kp-back-btn:hover { background: #dbeafe; }
.kp-case-header { display: flex; align-items: center; gap: 12px; }
.kp-case-id { font-size: 18px; font-weight: 800; color: #1e293b; letter-spacing: -0.5px; }
.kp-status-badge { display: inline-flex; font-size: 11px; font-weight: 700; padding: 5px 12px; border-radius: 999px; letter-spacing: 0.3px; }

/* ── Deadline Alert ── */
.kp-deadline-alert { display: flex; align-items: center; gap: 10px; padding: 12px 16px; background: #fff7ed; border: 1px solid #fed7aa; border-radius: 10px; margin-bottom: 16px; font-size: 13px; font-weight: 600; color: #c2410c; animation: kp-pulse 2s infinite; }
@keyframes kp-pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.7; } }

/* ── Stage Progress Bar ── */
.kp-stage-bar { display: flex; align-items: center; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 20px; margin-bottom: 20px; overflow-x: auto; gap: 0; }
.kp-stage-item { display: flex; flex-direction: column; align-items: center; gap: 6px; min-width: 70px; flex-shrink: 0; }
.kp-stage-dot { width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 14px; transition: all .3s; }
.kp-stage-item.completed .kp-stage-dot { background: #dcfce7; color: #16a34a; }
.kp-stage-item.active .kp-stage-dot { background: #1d4ed8; color: #fff; box-shadow: 0 0 0 4px #dbeafe; }
.kp-stage-item.upcoming .kp-stage-dot { background: #f1f5f9; color: #94a3b8; }
.kp-stage-label { font-size: 10px; font-weight: 600; color: #64748b; text-align: center; white-space: nowrap; }
.kp-stage-item.active .kp-stage-label { color: #1d4ed8; font-weight: 700; }
.kp-stage-line { flex: 1; height: 2px; background: #e2e8f0; min-width: 16px; }
.kp-stage-line.completed { background: #86efac; }

/* ── Main Layout ── */
.kp-layout { display: grid; grid-template-columns: 280px 1fr; gap: 20px; }

/* ── Left Panel (Sidebar) ── */
.kp-sidebar-panel { display: flex; flex-direction: column; gap: 14px; }
.kp-panel-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; }
.kp-panel-title { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; color: #64748b; margin-bottom: 12px; }
.kp-info-row { display: flex; flex-direction: column; gap: 2px; margin-bottom: 8px; }
.kp-info-label { font-size: 10px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; color: #94a3b8; }
.kp-info-value { font-size: 13px; font-weight: 600; color: #1e293b; }
.kp-info-sm { font-size: 11.5px; font-weight: 400; color: #64748b; }
.kp-info-warn { color: #ea580c; }
.kp-divider { height: 1px; background: #f1f5f9; margin: 6px 0; }

.kp-quick-actions { display: flex; flex-direction: column; gap: 6px; }
.kp-action-btn { display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600; text-decoration: none; padding: 8px 12px; border-radius: 8px; transition: all .15s; }
.kp-action-view { color: #1d4ed8; background: #eff6ff; } .kp-action-view:hover { background: #dbeafe; }
.kp-action-edit { color: #0f766e; background: #f0fdf4; } .kp-action-edit:hover { background: #dcfce7; }

.kp-stats-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.kp-stat { text-align: center; padding: 8px; background: #f8fafc; border-radius: 8px; }
.kp-stat-num { display: block; font-size: 18px; font-weight: 800; color: #1e293b; }
.kp-stat-label { font-size: 10px; font-weight: 600; text-transform: uppercase; color: #94a3b8; }

/* ── Right Panel (Tabs) ── */
.kp-main-panel { min-width: 0; }

.kp-tabs { display: flex; gap: 2px; background: #f1f5f9; border-radius: 10px; padding: 4px; margin-bottom: 16px; overflow-x: auto; flex-wrap: nowrap; }
.kp-tab { display: inline-flex; align-items: center; gap: 5px; padding: 8px 14px; font-size: 12px; font-weight: 600; color: #64748b; background: transparent; border: none; border-radius: 8px; cursor: pointer; transition: all .2s; white-space: nowrap; }
.kp-tab:hover { color: #1e293b; background: #e2e8f0; }
.kp-tab.active { color: #1d4ed8; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
.kp-tab i { font-size: 14px; }

.kp-tab-content { display: none; }
.kp-tab-content.active { display: block; animation: kp-fadeIn .25s ease; }
@keyframes kp-fadeIn { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }

/* ── Section Cards ── */
.kp-section-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; margin-bottom: 16px; }
.kp-section-title { font-size: 15px; font-weight: 700; color: #1e293b; margin: 0 0 10px 0; display: flex; align-items: center; gap: 8px; }
.kp-section-desc { font-size: 13px; color: #64748b; margin-bottom: 16px; }
.kp-sub-title { font-size: 13px; font-weight: 700; color: #475569; margin: 20px 0 10px 0; padding-top: 14px; border-top: 1px solid #f1f5f9; }

/* ── Next Steps ── */
.kp-next-steps { border-left: 4px solid #1d4ed8; }
.kp-next-body { font-size: 13px; color: #374151; line-height: 1.6; }
.kp-next-body ol { padding-left: 18px; margin: 8px 0; }
.kp-next-action { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; padding: 9px 16px; font-size: 12.5px; font-weight: 600; color: #fff; background: #1d4ed8; border: none; border-radius: 9px; cursor: pointer; transition: all .2s; }
.kp-next-action:hover { background: #1e40af; }
.kp-action-row { display: flex; flex-wrap: wrap; gap: 8px; }

/* ── Forms ── */
.kp-field { display: flex; flex-direction: column; gap: 6px; margin-bottom: 14px; }
.kp-field label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: #475569; }
.kp-field label span { color: #dc2626; }
.kp-field input, .kp-field select, .kp-field textarea { width: 100%; padding: 9px 12px; font-size: 13px; border: 1px solid #e2e8f0; border-radius: 9px; background: #fafbff; color: #1f2937; outline: none; resize: vertical; box-sizing: border-box; }
.kp-field input:focus, .kp-field select:focus, .kp-field textarea:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px #dbeafe; }
.kp-field-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.kp-field .kp-check-label { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; text-transform: none; letter-spacing: 0; color: #1f2937; cursor: pointer; }
.kp-field .kp-check-label input { width: auto; margin: 0; }
.kp-field-hint { display: block; font-size: 11.5px; color: #64748b; }
.kp-field[hidden] { display: none; }
.kp-pay-sent { display: flex; gap: 16px; align-items: flex-start; margin: 4px 0 14px; flex-wrap: wrap; }
.kp-pay-shot { display: block; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; background: #f8fafc; }
.kp-pay-shot img { display: block; width: 170px; max-height: 300px; object-fit: contain; }
.kp-pay-facts { flex: 1; min-width: 220px; }
.kp-ex-choice input[type="text"] { width: 100%; padding: 8px 10px; font-size: 13px; border: 1px solid #e2e8f0; border-radius: 8px; box-sizing: border-box; }
.kp-pay-list { display: flex; flex-direction: column; gap: 8px; }
.kp-pay-item { display: flex; flex-wrap: wrap; gap: 6px 12px; align-items: center; font-size: 13px; padding: 9px 12px; border: 1px solid #e2e8f0; border-radius: 9px; background: #fafbff; }
.kp-pay-badge { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; padding: 3px 8px; border-radius: 999px; }
.kp-pay-submitted { background: #e0f2fe; color: #0369a1; }
.kp-pay-verified { background: #dcfce7; color: #15803d; }
.kp-pay-rejected { background: #fee2e2; color: #b91c1c; }

.kp-form-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 8px; }

.kp-btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 16px; font-size: 12.5px; font-weight: 600; border: none; border-radius: 9px; cursor: pointer; transition: all .15s; }
.kp-btn-primary { background: #1d4ed8; color: #fff; } .kp-btn-primary:hover { background: #1e40af; }
.kp-btn-sm { padding: 6px 10px; font-size: 11px; }
.kp-btn-outline { background: #fff; color: #1d4ed8; border: 1px solid #dbeafe; } .kp-btn-outline:hover { background: #eff6ff; }
.kp-select-sm { padding: 6px 10px; font-size: 12px; border: 1px solid #e2e8f0; border-radius: 7px; background: #fff; }

/* ── Info Boxes ── */
.kp-info-box { display: flex; gap: 12px; padding: 14px 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; font-size: 13px; align-items: flex-start; }
.kp-info-box i { font-size: 20px; color: #3b82f6; margin-top: 2px; }
.kp-info-box p { margin: 4px 0 0 0; font-size: 12px; color: #64748b; }
.kp-info-success { background: #f0fdf4; border-color: #bbf7d0; }
.kp-info-success i { color: #16a34a; }

/* ── Narrative ── */
.kp-update-tag { background: #fef3c7; color: #92400e; font-weight: 700; padding: 1px 6px; border-radius: 5px; }
.kp-resident-updates { margin-top: 12px; border: 1px solid #fde68a; background: #fffbeb; border-radius: 10px; padding: 12px 14px; }
.kp-ru-title { font-size: 13px; font-weight: 700; color: #92400e; display: flex; align-items: center; gap: 6px; margin-bottom: 8px; }
.kp-ru-item { padding: 8px 0; border-top: 1px dashed #fcd34d; }
.kp-ru-title + .kp-ru-item { border-top: 0; padding-top: 0; }
.kp-ru-date { display: inline-block; font-size: 11.5px; font-weight: 700; color: #92400e; background: #fef3c7; padding: 2px 8px; border-radius: 999px; margin-bottom: 5px; }
.kp-ru-text { font-size: 13px; line-height: 1.6; color: #422006; }
.kp-success-banner { display: flex; align-items: center; gap: 10px; padding: 12px 16px; margin-bottom: 14px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; border-radius: 10px; font-size: 13.5px; font-weight: 600; }
.kp-success-banner i { font-size: 20px; color: #059669; }
.kp-success-banner > span { flex: 1; }
.kp-toasts { position: fixed; right: 24px; bottom: 24px; z-index: 1200; display: flex; flex-direction: column; gap: 10px; max-width: min(460px, calc(100vw - 32px)); }
.kp-toasts .kp-toast { margin: 0; box-shadow: 0 12px 32px rgba(15, 34, 66, .18); animation: kpToastIn .25s ease-out; }
.kp-toasts .kp-error-card { display: flex; align-items: center; gap: 10px; text-align: left; padding: 12px 14px; border-color: #fecaca; background: #fef2f2; }
.kp-toasts .kp-error-card i { font-size: 20px; margin: 0; display: inline; }
.kp-toasts .kp-error-title { flex: 1; margin: 0; font-size: 13.5px; color: #7f1d1d; font-weight: 600; }
.kp-toast-close { background: none; border: 0; padding: 2px; cursor: pointer; color: inherit; opacity: .6; font-size: 18px; line-height: 1; }
.kp-toast-close:hover { opacity: 1; }
.kp-toast-close i { font-size: 18px !important; color: inherit !important; }
@keyframes kpToastIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }
.kp-fold { margin-top: 14px; border: 1px solid #e6edfa; border-radius: 12px; background: #fbfcff; }
.kp-fold > summary { cursor: pointer; list-style: none; padding: 11px 14px; font-size: 13px; font-weight: 700; color: #1e293b; display: flex; align-items: center; gap: 6px; }
.kp-fold > summary::-webkit-details-marker { display: none; }
.kp-fold > summary i { color: #1f5bc4; }
.kp-fold > summary span { margin-left: auto; font-size: 11.5px; font-weight: 600; color: #94a3b8; }
.kp-fold > summary::after { content: '\25BE'; color: #94a3b8; transition: transform .15s; }
.kp-fold[open] > summary::after { transform: rotate(180deg); }
.kp-fold[open] > summary span { visibility: hidden; }
.kp-fold-body { padding: 0 14px 14px; }
.kp-past-hearings { margin-top: 14px; border: 1px solid #e6edfa; border-radius: 12px; background: #fbfcff; }
.kp-past-hearings > summary { cursor: pointer; list-style: none; padding: 11px 14px; font-size: 13px; font-weight: 700; color: #1e293b; display: flex; align-items: center; gap: 6px; }
.kp-past-hearings > summary::-webkit-details-marker { display: none; }
.kp-past-hearings > summary span { margin-left: auto; font-size: 11.5px; font-weight: 600; color: #94a3b8; }
.kp-past-hearings > summary::after { content: '\25BE'; color: #94a3b8; transition: transform .15s; }
.kp-past-hearings[open] > summary::after { transform: rotate(180deg); }
.kp-past-hearings > .kp-hearing-list { padding: 0 12px 12px; }
.kp-moved-on { border-left: 3px solid #1f5bc4; }
.kp-next-bar { display: flex; align-items: center; gap: 12px; margin: 0 0 14px; padding: 12px 16px; background: #f2f6ff; border: 1px solid #c7d7f5; border-left: 4px solid #1f5bc4; border-radius: 12px; scroll-margin-top: 90px; }
.kp-next-bar > i { font-size: 22px; color: #1f5bc4; }
.kp-next-text { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.kp-next-text > span { font-size: 11px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: #1f5bc4; }
.kp-next-where { font-weight: 700; letter-spacing: 0; text-transform: none; color: #64748b; }
.kp-next-text strong { font-size: 14px; color: #0f2242; }
.kp-next-done { background: #ecfdf5; border-color: #a7f3d0; border-left-color: #059669; }
.kp-next-done > i, .kp-next-done .kp-next-text > span { color: #047857; }
.kp-next-bar .kp-btn i { color: #fff; }
.kp-next-bar[hidden], .kp-next-go[hidden] { display: none !important; }
.kp-ex-steps { display: flex; flex-direction: column; gap: 0; position: relative; }
.kp-ex-step { display: flex; gap: 12px; position: relative; padding-bottom: 16px; }
.kp-ex-step:not(:last-child)::before { content: ''; position: absolute; left: 14px; top: 30px; bottom: 0; width: 2px; background: #e6edfa; }
.kp-ex-num { flex: 0 0 30px; height: 30px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 800; background: #eef2f8; color: #94a3b8; position: relative; z-index: 1; }
.kp-ex-done .kp-ex-num { background: #dcfce7; color: #15803d; }
.kp-ex-current .kp-ex-num { background: #1f5bc4; color: #fff; box-shadow: 0 0 0 4px #e7effd; }
.kp-ex-skipped .kp-ex-num { background: #f1f5f9; color: #94a3b8; }
.kp-ex-main { flex: 1; min-width: 0; padding-top: 4px; }
.kp-ex-title { font-size: 13.5px; font-weight: 700; color: #1e293b; }
.kp-ex-todo .kp-ex-title, .kp-ex-skipped .kp-ex-title { color: #94a3b8; }
.kp-ex-meta { font-size: 12.5px; color: #64748b; margin-top: 2px; }
.kp-ex-current .kp-ex-main { padding: 10px 12px; border: 1px solid #c7d7f5; background: #fbfcff; border-radius: 10px; }
.kp-ex-form { margin-top: 10px; }
.kp-ex-choices { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 10px; margin-top: 10px; }
.kp-ex-choice { display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border: 1px solid #dfe6f2; border-radius: 10px; background: #fff; }
.kp-ex-choice strong { font-size: 13px; color: #1e293b; }
.kp-ex-choice small { font-size: 12px; color: #64748b; line-height: 1.45; }
.kp-ex-choice input[type=text], .kp-ex-choice textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 7px 9px; border: 1.5px solid #d6deea; border-radius: 8px; }
.kp-ex-choice .kp-btn { align-self: flex-start; }
.kp-meeting-choices { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.kp-meeting-choices form { margin: 0; }
.kp-meeting-choices .kp-btn-primary i { color: #fff !important; }
.kp-info-box .kp-btn-primary i, .kp-success-banner .kp-btn-primary i { color: #fff !important; font-size: 16px !important; margin: 0 !important; }
.kp-info-box .kp-btn-outline i { color: inherit; font-size: 16px; margin: 0; }
.kp-toast-close { order: 3; }
.kp-step-forms { border: 1px solid #dbe6fb; background: #f5f8ff; border-radius: 12px; padding: 12px 14px; margin-bottom: 16px; }
.kp-step-forms-title { font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #1f5bc4; display: flex; align-items: center; gap: 6px; margin-bottom: 8px; }
.kp-step-forms-list { display: flex; flex-direction: column; gap: 6px; }
.kp-step-form { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 10px; background: #fff; border: 1px solid #e6edfa; border-radius: 9px; }
.kp-step-form strong { font-size: 13px; color: #1e293b; margin-right: 8px; }
.kp-step-form span { font-size: 12.5px; color: #64748b; }
.kp-step-form-actions { display: flex; gap: 6px; flex-wrap: wrap; }
.kp-step-form-later { background: #f8fafc; border-style: dashed; }
.kp-step-form-later strong, .kp-step-form-later span { color: #94a3b8 !important; }
.kp-step-form-when { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; color: #64748b; }
.kp-hearing-pending { flex-wrap: wrap; border-color: #c7d7f5 !important; background: #fbfcff !important; }
.kp-hearing-waiting { display: inline-flex; align-items: center; gap: 4px; margin-top: 6px; font-size: 11.5px; font-weight: 700; color: #b45309; background: #fef3c7; padding: 2px 8px; border-radius: 999px; }
.kp-outcome-form { flex-basis: 100%; border-top: 1px solid #e6edfa; padding-top: 12px; margin-top: 2px; }
.kp-outcome-heading { font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 8px; }
.kp-outcome-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 8px; }
.kp-outcome-opt { cursor: pointer; display: block; }
.kp-outcome-opt input { position: absolute; opacity: 0; pointer-events: none; }
.kp-outcome-card { display: flex; flex-direction: column; gap: 4px; height: 100%; padding: 10px 12px 10px 34px; position: relative; background: #fff; border: 1.5px solid #dfe6f2; border-radius: 10px; transition: border-color .15s, background .15s, box-shadow .15s; }
.kp-outcome-card::before { content: ''; position: absolute; left: 12px; top: 12px; width: 14px; height: 14px; border-radius: 50%; border: 2px solid #b6c3d8; background: #fff; transition: border-color .15s, box-shadow .15s; }
.kp-outcome-card strong { font-size: 13px; color: #1e293b; }
.kp-outcome-card small { font-size: 12px; line-height: 1.45; color: #64748b; }
.kp-outcome-opt:hover .kp-outcome-card { border-color: #9db8ea; }
.kp-outcome-opt input:focus-visible + .kp-outcome-card { box-shadow: 0 0 0 3px rgba(31, 91, 196, .2); }
.kp-outcome-opt input:checked + .kp-outcome-card { border-color: #1f5bc4; background: #f2f6ff; box-shadow: 0 2px 10px rgba(31, 91, 196, .12); }
.kp-outcome-opt input:checked + .kp-outcome-card::before { border-color: #1f5bc4; box-shadow: inset 0 0 0 3px #fff; background: #1f5bc4; }
.kp-outcome-form .kp-form-actions { margin-top: 10px; }
.kp-service-list { display: flex; flex-direction: column; gap: 6px; margin-bottom: 10px; }
.kp-service-row { font-size: 13px; color: #334155; padding: 8px 12px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 9px; }
.kp-service-row i { color: #16a34a; }
.kp-narrative { font-size: 13px; line-height: 1.65; color: #374151; padding: 12px; background: #f8fafc; border-radius: 8px; border: 1px solid #f1f5f9; }

/* ── Review History ── */
.kp-review-history { display: flex; flex-direction: column; gap: 8px; }
.kp-review-item { padding: 12px; background: #f8fafc; border: 1px solid #f1f5f9; border-radius: 8px; }
.kp-review-decision { display: flex; justify-content: space-between; align-items: center; font-size: 13px; }
.kp-review-date { font-size: 11px; color: #94a3b8; }
.kp-review-notes { font-size: 12px; color: #475569; margin-top: 6px; }
.kp-rh-count { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; background: #eef2f8; color: #64748b; font-size: 11.5px; font-weight: 700; vertical-align: middle; }
.kp-rh { list-style: none; margin: 0; padding: 0; position: relative; }
.kp-rh::before { content: ''; position: absolute; left: 15px; top: 8px; bottom: 8px; width: 2px; background: #e6edfa; }
.kp-rh-item { position: relative; display: flex; gap: 12px; padding: 0 0 14px; }
.kp-rh-item:last-child { padding-bottom: 4px; }
.kp-rh-dot { position: relative; z-index: 1; flex: 0 0 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 16px; }
.kp-rh-barangay .kp-rh-dot { background: #e7effd; color: #1f5bc4; }
.kp-rh-resident .kp-rh-dot { background: #fef3c7; color: #b45309; }
.kp-rh-body { flex: 1; min-width: 0; padding: 9px 12px; border-radius: 10px; border: 1px solid #edf1f7; background: #fff; }
.kp-rh-resident .kp-rh-body { background: #fffdf5; border-color: #fbe7b0; }
.kp-rh-head { display: flex; align-items: baseline; gap: 8px; flex-wrap: wrap; }
.kp-rh-head strong { font-size: 13.5px; color: #1e293b; }
.kp-rh-who { font-size: 10.5px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: #94a3b8; }
.kp-rh-head time { margin-left: auto; font-size: 11.5px; color: #94a3b8; white-space: nowrap; }
.kp-rh-text { margin-top: 4px; font-size: 13px; line-height: 1.5; color: #475569; }
.kp-rh-required { margin-top: 6px; font-size: 13px; color: #9f1239; background: #fff1f2; border-radius: 7px; padding: 6px 9px; }
.kp-rh-files { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 7px; }
.kp-rh-files a { display: inline-flex; align-items: center; gap: 4px; max-width: 230px; font-size: 12px; font-weight: 600; color: #1d4ed8; text-decoration: none; padding: 3px 9px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 999px; }
.kp-rh-files a span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.kp-rh-files a:hover { background: #dbeafe; }
.kp-rh-more { margin-top: 2px; }
.kp-rh-more > summary { cursor: pointer; list-style: none; display: inline-flex; align-items: center; gap: 6px; margin: 0 0 12px 44px; font-size: 12.5px; font-weight: 700; color: #1f5bc4; }
.kp-rh-more > summary::-webkit-details-marker { display: none; }
.kp-rh-more[open] > summary { display: none; }
.kp-review-missing { font-size: 12px; color: #b91c1c; margin-top: 6px; padding: 8px; background: #fff1f2; border-radius: 6px; }

/* ── Hearing List ── */
.kp-hearing-list { display: flex; flex-direction: column; gap: 10px; }
.kp-hearing-item { display: flex; gap: 14px; padding: 12px; background: #f8fafc; border: 1px solid #f1f5f9; border-radius: 10px; align-items: flex-start; }
.kp-hearing-date-badge { display: flex; flex-direction: column; align-items: center; min-width: 44px; padding: 6px 8px; background: #1d4ed8; color: #fff; border-radius: 8px; }
.kp-hb-day { font-size: 16px; font-weight: 800; line-height: 1; }
.kp-hb-month { font-size: 9px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }
.kp-hearing-info { flex: 1; }
.kp-hearing-title { font-size: 13px; font-weight: 600; color: #1e293b; margin-bottom: 4px; }
.kp-hearing-meta { display: flex; gap: 14px; font-size: 11.5px; color: #64748b; }
.kp-hearing-meta i { font-size: 13px; }
.kp-hearing-outcome { font-size: 12px; color: #059669; margin-top: 6px; font-weight: 600; }
.kp-hearing-actions { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }

/* ── Pangkat Members ── */
.kp-pangkat-list { display: flex; flex-direction: column; gap: 8px; }
.kp-pangkat-member { display: flex; gap: 12px; align-items: center; padding: 10px; background: #f8fafc; border-radius: 8px; }
.kp-pm-avatar { width: 36px; height: 36px; background: #dbeafe; color: #1d4ed8; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 16px; }
.kp-pm-role { display: block; font-size: 11px; color: #64748b; }

/* ── Settlement Cards ── */
.kp-settlement-card { padding: 14px; background: #f8fafc; border: 1px solid #f1f5f9; border-radius: 10px; margin-bottom: 10px; }
.kp-stl-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; font-size: 13px; }
.kp-stl-date { font-size: 11px; color: #94a3b8; }
.kp-stl-terms { font-size: 12.5px; color: #374151; line-height: 1.5; margin-bottom: 10px; }
.kp-stl-footer { display: flex; justify-content: space-between; align-items: center; font-size: 11.5px; color: #64748b; }
.kp-badge-red { background: #fee2e2; color: #b91c1c; padding: 3px 10px; border-radius: 999px; font-weight: 700; font-size: 10px; }
.kp-badge-green { background: #dcfce7; color: #15803d; padding: 3px 10px; border-radius: 999px; font-weight: 700; font-size: 10px; }
.kp-badge-yellow { background: #fef3c7; color: #92400e; padding: 3px 10px; border-radius: 999px; font-weight: 700; font-size: 10px; }

/* ── Document Buttons ── */
.kp-doc-btn-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 10px; }
.kp-doc-btn { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; cursor: pointer; transition: all .15s; text-align: left; width: 100%; }
.kp-doc-btn:hover { background: #eff6ff; border-color: #93c5fd; }
.kp-doc-btn:disabled { opacity: .6; cursor: not-allowed; }
.kp-doc-btn:disabled:hover { background: #f8fafc; border-color: #e2e8f0; }
.kp-doc-btn i { font-size: 18px; color: #1d4ed8; }
.kp-doc-btn span { font-size: 12px; font-weight: 700; color: #1e293b; }
.kp-doc-btn small { font-size: 10.5px; color: #64748b; }

.kp-doc-list { display: flex; flex-direction: column; gap: 8px; }
.kp-doc-item { display: flex; gap: 12px; align-items: center; padding: 12px; background: #f8fafc; border: 1px solid #f1f5f9; border-radius: 10px; }
.kp-doc-icon { width: 36px; height: 36px; background: #dbeafe; color: #1d4ed8; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0; }
.kp-doc-info { flex: 1; }
.kp-doc-info strong { font-size: 13px; color: #1e293b; display: block; }
.kp-doc-info span { font-size: 12px; color: #64748b; }
.kp-doc-info small { display: block; font-size: 10.5px; color: #94a3b8; margin-top: 2px; }
.kp-doc-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.kp-doc-status { font-size: 10px; font-weight: 700; padding: 3px 10px; border-radius: 999px; text-transform: uppercase; }
.kp-doc-status.draft { background: #fef3c7; color: #92400e; }
.kp-doc-status.final { background: #dcfce7; color: #15803d; }

/* ── Timeline ── */
.kp-mini-timeline { display: flex; flex-direction: column; gap: 10px; }
.kp-tl-item { display: flex; gap: 10px; align-items: flex-start; }
.kp-tl-dot { width: 8px; height: 8px; background: #3b82f6; border-radius: 50%; margin-top: 5px; flex-shrink: 0; }
.kp-tl-title { font-size: 12.5px; font-weight: 600; color: #1e293b; }
.kp-tl-time { font-size: 10.5px; color: #94a3b8; }
.kp-see-all { background: none; border: none; color: #1d4ed8; font-size: 12px; font-weight: 600; cursor: pointer; margin-top: 6px; }

.kp-full-timeline { display: flex; flex-direction: column; gap: 0; }
.kp-ftl-item { display: flex; gap: 14px; }
.kp-ftl-line { display: flex; flex-direction: column; align-items: center; width: 20px; flex-shrink: 0; }
.kp-ftl-dot { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.kp-ftl-line::after { content: ''; width: 2px; flex: 1; background: #e2e8f0; margin-top: 4px; }
.kp-ftl-item:last-child .kp-ftl-line::after { display: none; }
.kp-ftl-content { padding-bottom: 18px; flex: 1; }
.kp-ftl-header { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; }
.kp-ftl-header strong { font-size: 13px; color: #1e293b; }
.kp-ftl-badge { font-size: 10px; font-weight: 600; padding: 2px 8px; background: #f1f5f9; color: #475569; border-radius: 999px; }
.kp-ftl-details { font-size: 12px; color: #64748b; margin-top: 4px; line-height: 1.5; }
.kp-ftl-time { font-size: 10.5px; color: #94a3b8; margin-top: 4px; }

/* ── Empty & Error States ── */
.kp-empty-state { text-align: center; padding: 32px 16px; }
.kp-empty-state i { font-size: 36px; color: #cbd5e1; display: block; margin-bottom: 8px; }
.kp-empty-state p { font-size: 13px; color: #64748b; }
.kp-error-card { text-align: center; padding: 40px 20px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; }
.kp-error-card i { font-size: 36px; color: #f87171; display: block; margin-bottom: 8px; }
.kp-error-title { font-size: 14px; color: #1e293b; margin-bottom: 10px; }
.kp-back-link { font-size: 12.5px; color: #1d4ed8; text-decoration: none; font-weight: 600; }
.kp-btn-ghost { background: #f1f5f9; color: #334155; text-decoration: none; } .kp-btn-ghost:hover { background: #e2e8f0; }
.kp-finder-form { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.kp-finder-input { flex: 1; min-width: 220px; margin: 0; }
.kp-finder-meta { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 14px 0 8px; font-size: 12.5px; color: #64748b; }
.kp-finder-meta a { color: #1d4ed8; text-decoration: none; font-weight: 600; }
.kp-finder-list { border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; }
.kp-finder-list + .gb-pg { border-top: 0; background: transparent; padding: 14px 0 0; }
.kp-finder-row { display: flex; align-items: center; gap: 14px; padding: 12px 14px; text-decoration: none; color: inherit; border-bottom: 1px solid #f1f5f9; transition: background .15s; }
.kp-finder-row:last-child { border-bottom: none; }
.kp-finder-row:hover { background: #f8fafc; }
.kp-finder-code { font-weight: 700; color: #1d4ed8; font-size: 13px; min-width: 64px; }
.kp-finder-parties { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.kp-finder-parties strong { font-size: 13px; color: #1e293b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.kp-finder-parties span { font-size: 12px; color: #64748b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.kp-finder-arrow { font-size: 20px; color: #94a3b8; }
.kp-finder-empty { text-align: center; padding: 28px 12px; color: #64748b; font-size: 13px; }
.kp-finder-empty i { font-size: 32px; color: #cbd5e1; display: block; margin-bottom: 6px; }
@media (max-width: 640px) { .kp-finder-row { flex-wrap: wrap; } .kp-finder-arrow { display: none; } }

.kp-current-status { display: flex; align-items: center; gap: 14px; }
.kp-big-badge { padding: 8px 18px; border-radius: 999px; font-size: 13px; font-weight: 700; }
.kp-stage-text { font-size: 12px; color: #64748b; }

/* ── Responsive ── */
@media (max-width: 1024px) {
    .kp-layout { grid-template-columns: 1fr; }
    .kp-sidebar-panel { order: 2; }
    .kp-main-panel { order: 1; }
}
@media (max-width: 768px) {
    .kp-body { padding: 14px; }
    .kp-page-head { flex-direction: column; align-items: flex-start; }
    .kp-field-row { grid-template-columns: 1fr; }
    .kp-tabs { gap: 1px; padding: 3px; }
    .kp-tab { padding: 7px 10px; font-size: 11px; }
    .kp-tab i { display: none; }
    .kp-doc-btn-grid { grid-template-columns: 1fr; }
    .kp-hearing-item { flex-direction: column; }
    .kp-hearing-actions { width: 100%; }
}

/* ═══ UI refresh (barangay theme): navy accents, larger text, all tabs visible ═══ */
.gb-ui .kp-body { padding: 26px 32px 44px; }
.gb-ui .kp-back-btn { color: #1a3a6b; background: #eef3fb; border-color: #d6e2f5; border-radius: 10px; padding: 9px 14px; font-size: 13px; }
.gb-ui .kp-back-btn:hover { background: #dfe8f7; }
.gb-ui .kp-case-id { font-family: 'Source Serif 4', serif; font-size: 24px; font-weight: 700; color: #0b1a33; letter-spacing: 0; }
.gb-ui .kp-status-badge { font-size: 12px; padding: 6px 13px; }
.gb-ui .kp-deadline-alert { border-radius: 12px; font-size: 13.5px; animation: none; }

/* Progress stepper */
.gb-ui .kp-stage-bar { border-radius: 14px; border-color: #e1e7f0; padding: 18px 22px; box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 8px 24px rgba(15,23,42,.045); }
.gb-ui .kp-stage-item { min-width: 84px; gap: 7px; }
.gb-ui .kp-stage-dot { width: 36px; height: 36px; font-size: 16px; }
.gb-ui .kp-stage-item.active .kp-stage-dot { background: linear-gradient(135deg, #24508f, #0e2242); box-shadow: 0 0 0 5px #dfe8f7; }
.gb-ui .kp-stage-label { font-size: 12px; color: #4f5f75; }
.gb-ui .kp-stage-item.active .kp-stage-label { color: #0e2242; }

/* Left panel */
.gb-ui .kp-layout { grid-template-columns: 300px 1fr; gap: 22px; }
.gb-ui .kp-panel-card, .gb-ui .kp-section-card { border-radius: 14px; border-color: #e1e7f0; box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 8px 24px rgba(15,23,42,.045); }
.gb-ui .kp-panel-card { padding: 18px; }
.gb-ui .kp-panel-title { font-size: 12.5px; color: #1a3a6b; letter-spacing: .7px; }
.gb-ui .kp-info-row { margin-bottom: 10px; }
.gb-ui .kp-info-label { font-size: 11px; font-weight: 700; color: #6f7f96; }
.gb-ui .kp-info-value { font-size: 14px; color: #14213a; }
.gb-ui .kp-info-sm { font-size: 12.5px; color: #4f5f75; line-height: 1.45; }
.gb-ui .kp-action-btn { font-size: 13px; padding: 10px 12px; border-radius: 10px; }
.gb-ui .kp-action-view { color: #1a3a6b; background: #eef3fb; } .gb-ui .kp-action-view:hover { background: #dfe8f7; }
.gb-ui .kp-stat { padding: 10px 8px; border-radius: 10px; background: #f5f7fb; }
.gb-ui .kp-stat-num { font-size: 20px; color: #0b1a33; }
.gb-ui .kp-stat-label { font-size: 11px; color: #6f7f96; }

/* Tabs: wrap so every tab is visible; the active one is a navy pill */
.gb-ui .kp-tabs { flex-wrap: wrap; gap: 4px; padding: 6px; background: #fff; border: 1px solid #e1e7f0; border-radius: 14px; overflow: visible; box-shadow: 0 1px 2px rgba(15,23,42,.04); }
.gb-ui .kp-tab { padding: 9px 14px; font-size: 13px; color: #4f5f75; border-radius: 10px; }
.gb-ui .kp-tab:hover { color: #0e2242; background: #eef3fb; }
.gb-ui .kp-tab.active { color: #fff; background: linear-gradient(135deg, #24508f, #0e2242); box-shadow: 0 4px 12px rgba(26,58,107,.25); }
.gb-ui .kp-tab i { font-size: 15px; }

/* Section cards and text */
.gb-ui .kp-section-card { padding: 22px 24px; }
.gb-ui .kp-section-title { font-size: 16px; color: #14213a; }
.gb-ui .kp-section-desc { font-size: 13.5px; color: #4f5f75; line-height: 1.55; }
.gb-ui .kp-sub-title { font-size: 14px; color: #1a3a6b; }
.gb-ui .kp-next-steps { border-left-color: #1a3a6b; }
.gb-ui .kp-next-body { font-size: 14px; line-height: 1.7; color: #1f2937; }
.gb-ui .kp-narrative { font-size: 14.5px; line-height: 1.75; color: #1f2937; padding: 14px 16px; border-radius: 12px; }
.gb-ui .kp-big-badge { font-size: 13.5px; }
.gb-ui .kp-stage-text { font-size: 13px; color: #4f5f75; }

/* Forms */
.gb-ui .kp-field { gap: 7px; }
.gb-ui .kp-field label { font-size: 13px; text-transform: none; letter-spacing: .1px; color: #334155; }
.gb-ui .kp-field input, .gb-ui .kp-field select, .gb-ui .kp-field textarea { min-height: 42px; padding: 10px 12px; font-size: 14px; background: #fff; border: 1.5px solid #d6deea; border-radius: 10px; color: #14213a; }
.gb-ui .kp-field input:focus, .gb-ui .kp-field select:focus, .gb-ui .kp-field textarea:focus { border-color: #24508f; box-shadow: 0 0 0 4px rgba(36,80,143,.12); }

/* Buttons */
.gb-ui .kp-btn, .gb-ui .kp-next-action { padding: 10px 16px; font-size: 13.5px; font-weight: 700; border-radius: 10px; }
.gb-ui .kp-btn-sm { padding: 7px 11px; font-size: 12.5px; }
.gb-ui .kp-btn-primary, .gb-ui .kp-next-action { background: linear-gradient(135deg, #24508f, #0e2242); color: #fff; box-shadow: 0 6px 14px rgba(26,58,107,.2); }
.gb-ui .kp-btn-primary:hover, .gb-ui .kp-next-action:hover { background: linear-gradient(135deg, #24508f, #0e2242); filter: brightness(1.08); }
.gb-ui .kp-btn-outline { color: #1a3a6b; border: 1.5px solid #c9d6ea; } .gb-ui .kp-btn-outline:hover { background: #f6f9ff; border-color: #1a3a6b; }
.gb-ui .kp-select-sm { font-size: 13px; padding: 7px 10px; border-radius: 9px; border: 1.5px solid #d6deea; }
/* Drop-downs: one look across the case page (chevron, hover, chosen state). */
.gb-ui .kp-field select, .gb-ui .kp-select-sm { appearance: none; -webkit-appearance: none; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2324508f' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 12px center; background-size: 15px; padding-right: 38px; cursor: pointer; color: #1f2937; font-weight: 500; transition: border-color .15s, box-shadow .15s, background-color .15s; }
.gb-ui .kp-select-sm { padding-right: 32px; background-position: right 9px center; background-size: 13px; }
.gb-ui .kp-field select:hover, .gb-ui .kp-select-sm:hover { border-color: #9fb3d1; background-color: #f8fbff; }
.gb-ui .kp-field select:has(option[value=""]:checked) { color: #94a3b8; font-weight: 400; }
.gb-ui .kp-field select:not(:has(option[value=""]:checked)) { border-color: #b9cbe6; background-color: #f5f8fe; }
.gb-ui .kp-field select:focus, .gb-ui .kp-select-sm:focus { border-color: #24508f; box-shadow: 0 0 0 4px rgba(36,80,143,.12); background-color: #fff; }
.gb-ui .kp-field select option { color: #1f2937; font-weight: 400; }
.gb-ui .kp-field select:disabled { cursor: not-allowed; opacity: .6; }

/* Info boxes, lists, documents, timeline */
.gb-ui .kp-info-box { border-radius: 12px; font-size: 13.5px; }
.gb-ui .kp-info-box i { color: #1a3a6b; }
.gb-ui .kp-info-box p { font-size: 13px; color: #4f5f75; }
.gb-ui .kp-review-decision { font-size: 14px; }
.gb-ui .kp-review-date, .gb-ui .kp-stl-date { font-size: 12px; color: #6f7f96; }
.gb-ui .kp-review-notes, .gb-ui .kp-review-missing { font-size: 13px; }
.gb-ui .kp-hearing-item, .gb-ui .kp-settlement-card, .gb-ui .kp-doc-item { border-radius: 12px; border-color: #edf1f7; }
.gb-ui .kp-hearing-date-badge { background: linear-gradient(135deg, #24508f, #0e2242); border-radius: 10px; min-width: 50px; }
.gb-ui .kp-hb-month { font-size: 10px; }
.gb-ui .kp-hearing-title { font-size: 14px; }
.gb-ui .kp-hearing-meta { font-size: 12.5px; }
.gb-ui .kp-hearing-outcome { font-size: 13px; }
.gb-ui .kp-pm-avatar, .gb-ui .kp-doc-icon { background: #eef3fb; color: #1a3a6b; }
.gb-ui .kp-pm-role { font-size: 12px; }
.gb-ui .kp-stl-terms { font-size: 13.5px; line-height: 1.6; }
.gb-ui .kp-stl-footer { font-size: 12.5px; }
.gb-ui .kp-badge-red, .gb-ui .kp-badge-green, .gb-ui .kp-badge-yellow, .gb-ui .kp-doc-status { font-size: 11px; }
.gb-ui .kp-doc-btn { padding: 14px; border-radius: 12px; border-color: #e1e7f0; background: #fff; }
.gb-ui .kp-doc-btn:hover { background: #f6f9ff; border-color: #1a3a6b; }
.gb-ui .kp-doc-btn i { font-size: 20px; color: #1a3a6b; }
.gb-ui .kp-doc-btn span { font-size: 13.5px; color: #14213a; }
.gb-ui .kp-doc-btn small { font-size: 12px; color: #6f7f96; line-height: 1.4; }
.gb-ui .kp-doc-info strong { font-size: 14px; }
.gb-ui .kp-doc-info span { font-size: 12.5px; }
.gb-ui .kp-doc-info small { font-size: 12px; }
.gb-ui .kp-tl-dot { background: #1a3a6b; }
.gb-ui .kp-tl-title { font-size: 13.5px; }
.gb-ui .kp-tl-time, .gb-ui .kp-ftl-time { font-size: 12px; color: #6f7f96; }
.gb-ui .kp-see-all, .gb-ui .kp-back-link, .gb-ui .kp-finder-meta a { color: #1a3a6b; font-size: 13px; }
.gb-ui .kp-ftl-header strong { font-size: 14px; }
.gb-ui .kp-ftl-badge { font-size: 11px; }
.gb-ui .kp-ftl-details { font-size: 13px; }
.gb-ui .kp-empty-state p { font-size: 14px; }
.gb-ui .kp-finder-list { border-radius: 12px; }
.gb-ui .kp-finder-row { padding: 14px 16px; }
.gb-ui .kp-finder-code { color: #1a3a6b; font-size: 14px; }
.gb-ui .kp-finder-parties strong { font-size: 14px; }
.gb-ui .kp-finder-parties span { font-size: 12.5px; }
.kp-doc-input { width: 100%; font-size: 12px; padding: 4px 6px; }
.gb-ui .kp-doc-input { min-height: 38px; padding: 8px 10px; font-size: 13.5px; font-family: inherit; color: #14213a; background: #fff; border: 1.5px solid #d6deea; border-radius: 9px; outline: none; box-sizing: border-box; }
.gb-ui .kp-doc-input:focus { border-color: #24508f; box-shadow: 0 0 0 4px rgba(36,80,143,.12); }
.gb-ui .kp-doc-btn, .gb-ui .kp-tab, .gb-ui .kp-btn, .gb-ui .kp-next-action, .gb-ui .kp-see-all { font-family: inherit; }
.gb-ui .kp-doc-btn span { display: flex; align-items: center; gap: 6px; }
.gb-ui .kp-doc-actions a, .gb-ui a.kp-btn { text-decoration: none; }
@media (max-width: 1200px) { .gb-ui .kp-layout { grid-template-columns: 260px 1fr; } }
@media (max-width: 1024px) { .gb-ui .kp-layout { grid-template-columns: 1fr; } }

/* ── Print Media Styles ── */
@media print {
    body { background: #fff !important; color: #000 !important; font-size: 11pt !important; }
    .sidebar, .topbar, .kp-back-btn, .kp-tabs, .kp-doc-btn-grid, .kp-form-actions, form, .kp-next-action, .kp-next-steps, footer, .main-footer { display: none !important; }
    .main { margin-left: 0 !important; width: 100% !important; padding: 0 !important; }
    .kp-body { padding: 0 !important; }
    .kp-layout { display: block !important; }
    .kp-sidebar-panel { width: 100% !important; margin-bottom: 20px !important; }
    .kp-panel-card, .kp-section-card { border: 1px solid #94a3b8 !important; box-shadow: none !important; margin-bottom: 16px !important; break-inside: avoid; }
    .kp-tab-content { display: none !important; }
    .kp-tab-content#tab-overview { display: block !important; }
    .kp-status-badge { border: 1px solid #000 !important; color: #000 !important; background: none !important; }
}
</style>
