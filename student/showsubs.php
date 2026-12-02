<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');

function enrollment_load_selection($conn, $profile, $termId, $offeringIds, &$error, $lockRows)
{
    $items = array();
    $lockClause = $lockRows ? ' FOR UPDATE' : '';
    $sql = "SELECT o.id, o.capacity, o.instructor, o.room, o.day_name, o.starts_at, o.ends_at,
                s.ID AS subject_id, s.subjectcode, s.subjecttitle, s.numofunits, s.islab, s.istutorial,
                p.section_name,
                (SELECT COUNT(*) FROM enrollment_items ei WHERE ei.offering_id = o.id AND ei.status IN ('pending', 'enrolled')) AS seats_taken,
                (SELECT COUNT(*) FROM subject_prerequisites sp
                 LEFT JOIN completed_subjects cs ON cs.student_id = ? AND cs.subject_id = sp.prerequisite_subject_id
                 WHERE sp.subject_id = s.ID AND cs.subject_id IS NULL) AS missing_prerequisites
            FROM term_offerings o
            JOIN subjecttbl s ON s.ID = o.subject_id
            JOIN portal_sections p ON p.id = o.section_id
            WHERE o.id = ? AND o.term_id = ? AND o.active = 1
              AND LOWER(p.course_code) = LOWER(?) AND p.year_level = ?" . $lockClause;
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        error_log('Could not prepare enrollment selection check: ' . mysqli_error($conn));
        $error = 'Your selection could not be checked. Please try again.';
        return null;
    }

    $studentId = (int) $profile['ID'];
    $courseCode = (string) $profile['course'];
    $yearLevel = (string) $profile['yearlvl'];
    foreach ($offeringIds as $offeringId) {
        $offeringId = (int) $offeringId;
        $stmt->bind_param('iiiss', $studentId, $offeringId, $termId, $courseCode, $yearLevel);
        if (!$stmt->execute()) {
            error_log('Could not validate selected offering: ' . $stmt->error);
            $error = 'Your selection could not be checked. Please try again.';
            break;
        }
        $result = $stmt->get_result();
        $item = $result ? $result->fetch_assoc() : null;
        if (!$item) {
            $error = 'One of the selected subjects is no longer available for your course and year level.';
            break;
        }
        if ((int) $item['missing_prerequisites'] > 0) {
            $error = 'A selected subject requires a prerequisite that is not recorded as completed.';
            break;
        }
        if (!is_numeric($item['numofunits']) || (float) $item['numofunits'] <= 0) {
            $error = 'A selected subject has invalid unit information. Please contact the registrar.';
            break;
        }
        $items[] = $item;
    }
    $stmt->close();

    if ($error !== '') {
        return null;
    }

    $seenSubjects = array();
    foreach ($items as $item) {
        $subjectId = (int) $item['subject_id'];
        if (isset($seenSubjects[$subjectId])) {
            $error = 'Choose a subject only once, even if it has more than one section.';
            return null;
        }
        $seenSubjects[$subjectId] = true;
    }

    for ($i = 0; $i < count($items); $i++) {
        for ($j = $i + 1; $j < count($items); $j++) {
            $firstDay = strtolower(trim((string) $items[$i]['day_name']));
            $secondDay = strtolower(trim((string) $items[$j]['day_name']));
            if ($firstDay !== '' && $firstDay === $secondDay &&
                $items[$i]['starts_at'] && $items[$i]['ends_at'] &&
                $items[$j]['starts_at'] && $items[$j]['ends_at'] &&
                $items[$i]['starts_at'] < $items[$j]['ends_at'] &&
                $items[$j]['starts_at'] < $items[$i]['ends_at']) {
                $error = 'The selected subjects have overlapping schedules. Update your selection and try again.';
                return null;
            }
        }
    }

    return $items;
}

function enrollment_validate_additions($conn, $profile, $termId, $items, &$error)
{
    $stmt = mysqli_prepare(
        $conn,
        "SELECT s.ID AS subject_id, o.day_name, o.starts_at, o.ends_at
         FROM enrollment_records e
         JOIN enrollment_items ei ON ei.enrollment_id = e.id
         JOIN term_offerings o ON o.id = ei.offering_id
         JOIN subjecttbl s ON s.ID = o.subject_id
         WHERE e.student_id = ? AND e.term_id = ? AND e.status = 'approved'
           AND ei.status IN ('enrolled', 'pending', 'waitlisted')"
    );
    if (!$stmt) {
        error_log('Could not prepare add/drop conflict check: ' . mysqli_error($conn));
        $error = 'Your existing schedule could not be checked.';
        return false;
    }

    $studentId = (int) $profile['ID'];
    $stmt->bind_param('ii', $studentId, $termId);
    if (!$stmt->execute()) {
        error_log('Could not check existing student schedule: ' . $stmt->error);
        $stmt->close();
        $error = 'Your existing schedule could not be checked.';
        return false;
    }
    $result = $stmt->get_result();
    $existingItems = array();
    while ($existing = $result->fetch_assoc()) {
        $existingItems[] = $existing;
    }
    $stmt->close();

    foreach ($items as $item) {
        foreach ($existingItems as $existing) {
            if ((int) $item['subject_id'] === (int) $existing['subject_id']) {
                $error = 'That subject is already included in your approved enrollment.';
                return false;
            }
            $firstDay = strtolower(trim((string) $item['day_name']));
            $secondDay = strtolower(trim((string) $existing['day_name']));
            if ($firstDay !== '' && $firstDay === $secondDay &&
                $item['starts_at'] && $item['ends_at'] &&
                $existing['starts_at'] && $existing['ends_at'] &&
                $item['starts_at'] < $existing['ends_at'] &&
                $existing['starts_at'] < $item['ends_at']) {
                $error = 'An added subject conflicts with your approved schedule.';
                return false;
            }
        }
    }

    return true;
}

$error = '';
$success = '';
$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$preview = null;
$term = null;
$items = array();
$totalUnits = 0.0;
$totalFee = 0.0;

if (!$profile) {
    $error = 'Your student profile is not linked to this account. Contact the registrar.';
} elseif (isset($_POST['preview'])) {
    app_verify_csrf();
    $termId = isset($_POST['term_id']) ? (int) $_POST['term_id'] : 0;
    $rawIds = isset($_POST['offering_ids']) && is_array($_POST['offering_ids']) ? $_POST['offering_ids'] : array();
    $offeringIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), function ($id) {
        return $id > 0;
    })));

    if ($termId < 1 || count($offeringIds) < 1 || count($offeringIds) > 30) {
        $error = 'Select between 1 and 30 subjects to continue.';
    } else {
        $termStmt = mysqli_prepare(
            $conn,
            "SELECT *, (NOW() BETWEEN opens_at AND closes_at) AS enrollment_window_open,
                (add_drop_until IS NOT NULL AND add_drop_until >= NOW()) AS add_drop_window_open
             FROM academic_terms WHERE id = ? AND status = 'open'
               AND (NOW() BETWEEN opens_at AND closes_at OR add_drop_until >= NOW()) LIMIT 1"
        );
        if (!$termStmt) {
            error_log('Could not prepare term validation: ' . mysqli_error($conn));
            $error = 'The active enrollment period could not be checked.';
        } else {
            $termStmt->bind_param('i', $termId);
            if (!$termStmt->execute()) {
                error_log('Could not validate enrollment term: ' . $termStmt->error);
                $error = 'The active enrollment period could not be checked.';
            }
            $term = $error === '' ? $termStmt->get_result()->fetch_assoc() : null;
            $termStmt->close();
            if (!$term) {
                $error = 'This enrollment period is no longer open.';
            } else {
                $mode = 'new';
                $studentId = (int) $profile['ID'];
                $existingStmt = mysqli_prepare(
                    $conn,
                    'SELECT id, status FROM enrollment_records WHERE student_id = ? AND term_id = ? LIMIT 1'
                );
                if (!$existingStmt) {
                    error_log('Could not prepare enrollment mode check: ' . mysqli_error($conn));
                    $error = 'Your enrollment status could not be checked.';
                } else {
                    $existingStmt->bind_param('ii', $studentId, $termId);
                    if (!$existingStmt->execute()) {
                        error_log('Could not check existing enrollment mode: ' . $existingStmt->error);
                        $error = 'Your enrollment status could not be checked.';
                    }
                    $existing = $error === '' ? $existingStmt->get_result()->fetch_assoc() : null;
                    $existingStmt->close();
                    if ($error === '' && $existing && $existing['status'] === 'approved' && (int) $term['add_drop_window_open'] === 1) {
                        $mode = 'add';
                    } elseif ($error === '' && $existing && $existing['status'] === 'changes_requested' &&
                        ((int) $term['enrollment_window_open'] === 1 || (int) $term['add_drop_window_open'] === 1)) {
                        $mode = 'resubmit';
                    } elseif ($error === '' && $existing) {
                        $error = 'An enrollment request already exists for this term.';
                    } elseif ($error === '' && (int) $term['enrollment_window_open'] !== 1) {
                        $error = 'The enrollment submission window has closed.';
                    }
                }

                if ($error === '') {
                    $items = enrollment_load_selection($conn, $profile, $termId, $offeringIds, $error, false);
                }
                if ($items !== null && $mode === 'add' && $error === '') {
                    enrollment_validate_additions($conn, $profile, $termId, $items, $error);
                }
                if ($items !== null && $error === '') {
                    $_SESSION['enrollment_preview'] = array('term_id' => $termId, 'offering_ids' => $offeringIds, 'mode' => $mode);
                    $preview = $_SESSION['enrollment_preview'];
                } else {
                    unset($_SESSION['enrollment_preview']);
                }
            }
        }
    }
} elseif (isset($_POST['confirm_enrollment'])) {
    app_verify_csrf();
    $preview = isset($_SESSION['enrollment_preview']) ? $_SESSION['enrollment_preview'] : null;
    if (!$preview || empty($preview['term_id']) || empty($preview['offering_ids'])) {
        $error = 'Your review has expired. Select subjects again to continue.';
    } else {
        $termId = (int) $preview['term_id'];
        $offeringIds = array_map('intval', $preview['offering_ids']);
        $mode = isset($preview['mode']) ? $preview['mode'] : 'new';
        mysqli_begin_transaction($conn);
        $termStmt = mysqli_prepare(
            $conn,
            "SELECT *, (NOW() BETWEEN opens_at AND closes_at) AS enrollment_window_open,
                (add_drop_until IS NOT NULL AND add_drop_until >= NOW()) AS add_drop_window_open
             FROM academic_terms WHERE id = ? AND status = 'open'
               AND (NOW() BETWEEN opens_at AND closes_at OR add_drop_until >= NOW()) LIMIT 1 FOR UPDATE"
        );
        if (!$termStmt) {
            error_log('Could not prepare enrollment term lock: ' . mysqli_error($conn));
            $error = 'Enrollment could not be submitted. Please try again.';
        } else {
            $termStmt->bind_param('i', $termId);
            if (!$termStmt->execute()) {
                error_log('Could not lock enrollment term: ' . $termStmt->error);
                $error = 'Enrollment could not be submitted. Please try again.';
            }
            $term = $error === '' ? $termStmt->get_result()->fetch_assoc() : null;
            $termStmt->close();
            if (!$term) {
                $error = 'The enrollment period closed before you submitted the form.';
            }
        }

        if ($error === '') {
            $items = enrollment_load_selection($conn, $profile, $termId, $offeringIds, $error, true);
        }
        if ($error === '' && $mode === 'add') {
            enrollment_validate_additions($conn, $profile, $termId, $items, $error);
        }

        if ($error === '') {
            foreach ($items as $item) {
                $totalUnits += (float) $item['numofunits'];
                $totalFee += (float) $item['numofunits'] * (float) $term['tuition_per_unit'];
                if ((int) $item['islab'] === 1) {
                    $totalFee += (float) $term['lab_fee'];
                }
                if ((int) $item['istutorial'] === 1) {
                    $totalFee += (float) $term['tutorial_fee'];
                }
            }
        }

        $enrollmentId = 0;
        $parentStatus = $mode === 'add' ? 'approved' : 'pending';
        if ($error === '') {
            $studentId = (int) $profile['ID'];
            $existingStmt = mysqli_prepare(
                $conn,
                'SELECT id, status, total_units, total_fee FROM enrollment_records WHERE student_id = ? AND term_id = ? LIMIT 1 FOR UPDATE'
            );
            if (!$existingStmt) {
                error_log('Could not prepare enrollment uniqueness check: ' . mysqli_error($conn));
                $error = 'Enrollment could not be submitted. Please try again.';
            } else {
                $existingStmt->bind_param('ii', $studentId, $termId);
                if (!$existingStmt->execute()) {
                    error_log('Could not check enrollment uniqueness: ' . $existingStmt->error);
                    $error = 'Enrollment could not be submitted. Please try again.';
                }
                $existing = $error === '' ? $existingStmt->get_result()->fetch_assoc() : null;
                $existingStmt->close();
                if ($error === '' && $existing && $existing['status'] === 'approved' && $mode === 'add' &&
                    (int) $term['add_drop_window_open'] === 1) {
                    $enrollmentId = (int) $existing['id'];
                    $parentStatus = 'approved';
                    $totalUnits += (float) $existing['total_units'];
                    $totalFee += (float) $existing['total_fee'];
                    $updateEnrollment = mysqli_prepare(
                        $conn,
                        'UPDATE enrollment_records SET total_units = ?, total_fee = ? WHERE id = ? AND status = "approved"'
                    );
                    if (!$updateEnrollment) {
                        error_log('Could not prepare approved enrollment update: ' . mysqli_error($conn));
                        $error = 'The added subjects could not be saved.';
                    } else {
                        $updateEnrollment->bind_param('ddi', $totalUnits, $totalFee, $enrollmentId);
                        if (!$updateEnrollment->execute()) {
                            error_log('Could not update approved enrollment totals: ' . $updateEnrollment->error);
                            $error = 'The added subjects could not be saved.';
                        }
                        $updateEnrollment->close();
                    }
                } elseif ($error === '' && $existing && $existing['status'] === 'changes_requested' && $mode === 'resubmit' &&
                    ((int) $term['enrollment_window_open'] === 1 || (int) $term['add_drop_window_open'] === 1)) {
                    $enrollmentId = (int) $existing['id'];
                    $totalFee += (float) $term['entrance_fee'] + (float) $term['internet_fee'] + (float) $term['miscellaneous_fee'];
                    $deleteItems = mysqli_prepare($conn, 'DELETE FROM enrollment_items WHERE enrollment_id = ?');
                    if (!$deleteItems) {
                        error_log('Could not prepare resubmission item replacement: ' . mysqli_error($conn));
                        $error = 'Enrollment could not be submitted. Please try again.';
                    } else {
                        $deleteItems->bind_param('i', $enrollmentId);
                        if (!$deleteItems->execute()) {
                            $error = 'Enrollment could not be submitted. Please try again.';
                            error_log('Could not replace enrollment items: ' . $deleteItems->error);
                        }
                        $deleteItems->close();
                    }
                    if ($error === '') {
                        $updateEnrollment = mysqli_prepare(
                            $conn,
                            "UPDATE enrollment_records SET status = 'pending', total_units = ?, total_fee = ?, submitted_at = NOW(), reviewed_by = NULL, reviewed_at = NULL, review_note = NULL WHERE id = ? AND status = 'changes_requested'"
                        );
                        if (!$updateEnrollment) {
                            error_log('Could not prepare enrollment resubmission: ' . mysqli_error($conn));
                            $error = 'Enrollment could not be submitted. Please try again.';
                        } else {
                            $updateEnrollment->bind_param('ddi', $totalUnits, $totalFee, $enrollmentId);
                            if (!$updateEnrollment->execute()) {
                                $error = 'Enrollment could not be submitted. Please try again.';
                                error_log('Could not update enrollment resubmission: ' . $updateEnrollment->error);
                            }
                            $updateEnrollment->close();
                        }
                    }
                } elseif ($error === '' && !$existing && $mode === 'new' && (int) $term['enrollment_window_open'] === 1) {
                    $totalFee += (float) $term['entrance_fee'] + (float) $term['internet_fee'] + (float) $term['miscellaneous_fee'];
                    $insertEnrollment = mysqli_prepare(
                        $conn,
                        "INSERT INTO enrollment_records (student_id, term_id, status, total_units, total_fee, submitted_at) VALUES (?, ?, 'pending', ?, ?, NOW())"
                    );
                    if (!$insertEnrollment) {
                        error_log('Could not prepare enrollment insert: ' . mysqli_error($conn));
                        $error = 'Enrollment could not be submitted. Please try again.';
                    } else {
                        $insertEnrollment->bind_param('iidd', $studentId, $termId, $totalUnits, $totalFee);
                        if (!$insertEnrollment->execute()) {
                            error_log('Could not create enrollment record: ' . $insertEnrollment->error);
                            $error = 'Enrollment could not be submitted. Reload and try again.';
                        } else {
                            $enrollmentId = (int) mysqli_insert_id($conn);
                        }
                        $insertEnrollment->close();
                    }
                } elseif ($error === '') {
                    $error = 'Your enrollment status changed. Reload your enrollment page and try again.';
                }
            }
        }

        if ($error === '') {
            $insertItem = mysqli_prepare(
                $conn,
                'INSERT INTO enrollment_items (enrollment_id, offering_id, status, created_at) VALUES (?, ?, ?, NOW())'
            );
            if (!$insertItem) {
                error_log('Could not prepare enrollment item insert: ' . mysqli_error($conn));
                $error = 'Enrollment could not be submitted. Please try again.';
            } else {
                foreach ($items as $item) {
                    $offeringId = (int) $item['id'];
                    $countStmt = mysqli_prepare(
                        $conn,
                        'SELECT COUNT(*) AS seats_taken FROM enrollment_items WHERE offering_id = ? AND status IN ("pending", "enrolled")'
                    );
                    if (!$countStmt) {
                        error_log('Could not prepare seat count: ' . mysqli_error($conn));
                        $error = 'Seat availability could not be checked.';
                        break;
                    }
                    $countStmt->bind_param('i', $offeringId);
                    $countStmt->execute();
                    $count = (int) $countStmt->get_result()->fetch_assoc()['seats_taken'];
                    $countStmt->close();
                    $itemStatus = $count >= (int) $item['capacity']
                        ? 'waitlisted'
                        : ($parentStatus === 'approved' ? 'enrolled' : 'pending');
                    $insertItem->bind_param('iis', $enrollmentId, $offeringId, $itemStatus);
                    if (!$insertItem->execute()) {
                        error_log('Could not save selected enrollment item: ' . $insertItem->error);
                        $error = 'One of your selected subjects could not be reserved. Please try again.';
                        break;
                    }
                }
                $insertItem->close();
            }
        }

        if ($error === '') {
            try {
                $admins = mysqli_query(
                    $conn,
                    "SELECT DISTINCT u.ID FROM usertbl u LEFT JOIN portal_user_roles r ON r.user_id = u.ID
                     WHERE u.user_type = 'admin' OR r.role_name IN ('registrar', 'advisor')"
                );
                if (!$admins) {
                    error_log('Could not load administrators for enrollment notification: ' . mysqli_error($conn));
                    throw new RuntimeException('Could not notify the registrar.');
                }
                while ($admin = mysqli_fetch_assoc($admins)) {
                    app_notify(
                        $conn,
                        (int) $admin['ID'],
                        $mode === 'add' ? 'Subjects added to enrollment' : 'Enrollment submitted',
                        $mode === 'add' ? 'A student added subjects during the add/drop period.' : 'A student submitted an enrollment request for review.',
                        '../Admin/enrollments.php'
                    );
                }
                app_audit($conn, (int) $_SESSION['userID'], $mode === 'add' ? 'add_subjects' : 'submit', 'enrollment', $enrollmentId, 'Term ID ' . $termId);
                if (!mysqli_commit($conn)) {
                    throw new RuntimeException('Could not save the enrollment transaction.');
                }
                unset($_SESSION['enrollment_preview']);
                $success = $mode === 'add'
                    ? 'Your additional subjects were added to your approved enrollment.'
                    : 'Your enrollment request was submitted. You can follow its progress in My enrollments.';
            } catch (RuntimeException $exception) {
                mysqli_rollback($conn);
                error_log('Enrollment side effect failed: ' . $exception->getMessage());
                $error = 'Enrollment could not be completed. Please try again or contact the registrar.';
            }
        } else {
            mysqli_rollback($conn);
        }
    }
}

if ($preview && !$success && $profile) {
    $termId = (int) $preview['term_id'];
    if (!$term) {
        $termStmt = mysqli_prepare($conn, 'SELECT * FROM academic_terms WHERE id = ? LIMIT 1');
        if (!$termStmt) {
            error_log('Could not prepare enrollment preview term lookup: ' . mysqli_error($conn));
            $error = 'The enrollment preview could not be loaded.';
        } else {
            $termStmt->bind_param('i', $termId);
            if (!$termStmt->execute()) {
                error_log('Could not load enrollment preview term: ' . $termStmt->error);
                $error = 'The enrollment preview could not be loaded.';
            } else {
                $term = $termStmt->get_result()->fetch_assoc();
            }
            $termStmt->close();
        }
    }
    if ($term && !$items) {
        $items = enrollment_load_selection($conn, $profile, $termId, $preview['offering_ids'], $error, false);
    }
    if ($term && $items) {
        foreach ($items as $item) {
            $totalUnits += (float) $item['numofunits'];
            $totalFee += (float) $item['numofunits'] * (float) $term['tuition_per_unit'];
            if ((int) $item['islab'] === 1) {
                $totalFee += (float) $term['lab_fee'];
            }
            if ((int) $item['istutorial'] === 1) {
                $totalFee += (float) $term['tutorial_fee'];
            }
        }
        if (!isset($preview['mode']) || $preview['mode'] !== 'add') {
            $totalFee += (float) $term['entrance_fee'] + (float) $term['internet_fee'] + (float) $term['miscellaneous_fee'];
        }
    }
}

app_page_start('Review enrollment', 'student', 'enroll');
?>
<?php if ($error !== ''): ?>
    <p class="form-error" role="alert"><?php echo app_escape($error); ?></p>
    <a class="secondary-button" href="enroll.php">Return to subject selection</a>
<?php elseif ($success !== ''): ?>
    <section class="card"><span class="status-badge is-<?php echo $mode === 'add' ? 'approved' : 'pending'; ?>"><?php echo $mode === 'add' ? 'Approved' : 'Pending review'; ?></span><h2><?php echo $mode === 'add' ? 'Subjects added' : 'Request received'; ?></h2><p><?php echo app_escape($success); ?></p><a class="button" href="history.php">View my enrollment</a></section>
<?php elseif ($term && $items): ?>
    <section class="card">
        <h2><?php echo app_escape($term['school_year'] . ' · ' . $term['semester']); ?></h2>
        <p>Review your subjects and estimated fees before submitting. Fees are calculated from the settings for this term.</p>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Subject</th><th>Units</th><th>Section</th><th>Schedule</th><th>Seat note</th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <?php $full = (int) $item['seats_taken'] >= (int) $item['capacity']; ?>
                    <tr>
                        <td><?php echo app_escape($item['subjectcode'] . ' — ' . $item['subjecttitle']); ?></td>
                        <td><?php echo app_escape($item['numofunits']); ?></td>
                        <td><?php echo app_escape($item['section_name']); ?></td>
                        <td><?php echo app_escape(trim($item['day_name'] . ' ' . $item['starts_at'] . '–' . $item['ends_at'] . ' · ' . $item['room'])); ?></td>
                        <td><?php echo $full ? 'Waitlist may apply' : 'Seat reserved while pending review'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="fee-summary">
            <p>Total selected units <strong><?php echo app_escape(number_format($totalUnits, 2)); ?></strong></p>
            <p><?php echo isset($preview['mode']) && $preview['mode'] === 'add' ? 'Estimated added fees' : 'Estimated total'; ?> <strong><?php echo number_format($totalFee, 2); ?></strong></p>
            <p class="muted"><?php echo isset($preview['mode']) && $preview['mode'] === 'add' ? 'Available seats are added immediately; full sections remain waitlisted.' : 'The registrar will review your request. A full section places you on its waitlist.'; ?></p>
        </div>
        <form method="post" class="action-row">
            <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
            <button type="submit" name="confirm_enrollment" value="1"><?php echo isset($preview['mode']) && $preview['mode'] === 'add' ? 'Add subjects to enrollment' : 'Submit enrollment request'; ?></button>
            <a class="secondary-button" href="enroll.php">Go back</a>
        </form>
    </section>
<?php else: ?>
    <section class="card"><p>Your selection is not available. Return to subject selection and try again.</p><a class="button" href="enroll.php">Choose subjects</a></section>
<?php endif; ?>
<?php app_page_end(); ?>
