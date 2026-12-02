<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');

$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$error = '';
$success = '';

if (isset($_POST['drop_subject']) && $profile) {
    app_verify_csrf();
    $itemId = isset($_POST['item_id']) ? (int) $_POST['item_id'] : 0;
    mysqli_begin_transaction($conn);
    $lookup = mysqli_prepare(
        $conn,
        "SELECT ei.id, ei.offering_id, ei.enrollment_id, e.status AS enrollment_status, e.student_id, e.term_id, t.add_drop_until
         FROM enrollment_items ei JOIN enrollment_records e ON e.id = ei.enrollment_id
         JOIN academic_terms t ON t.id = e.term_id
         WHERE ei.id = ? AND e.student_id = ? AND ei.status IN ('pending', 'enrolled')
         AND e.status IN ('pending', 'approved') AND t.add_drop_until >= NOW()
         LIMIT 1 FOR UPDATE"
    );
    if (!$lookup) {
        error_log('Could not prepare add/drop eligibility check: ' . mysqli_error($conn));
        $error = 'The subject could not be dropped. Please try again.';
    } else {
        $studentId = (int) $profile['ID'];
        $lookup->bind_param('ii', $itemId, $studentId);
        $lookup->execute();
        $item = $lookup->get_result()->fetch_assoc();
        $lookup->close();
        if (!$item) {
            $error = 'The add/drop deadline has passed or this subject is not eligible to drop.';
        } else {
            $drop = mysqli_prepare($conn, "UPDATE enrollment_items SET status = 'dropped' WHERE id = ? AND status IN ('pending', 'enrolled')");
            if (!$drop) {
                error_log('Could not prepare subject drop: ' . mysqli_error($conn));
                $error = 'The subject could not be dropped. Please try again.';
            } else {
                $drop->bind_param('i', $itemId);
                if (!$drop->execute() || $drop->affected_rows !== 1) {
                    $error = 'The subject could not be dropped. Reload and try again.';
                    error_log('Could not update dropped subject: ' . $drop->error);
                }
                $drop->close();
            }

            if ($error === '') {
                try {
                    app_promote_waitlist($conn, (int) $item['offering_id']);
                } catch (RuntimeException $exception) {
                    error_log('Could not promote waitlisted student after drop: ' . $exception->getMessage());
                    $error = 'The subject could not be dropped because the waitlist update failed.';
                }
            }
        }
    }

    if ($error === '') {
        $summary = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS remaining, COALESCE(SUM(CAST(s.numofunits AS DECIMAL(6,2))), 0) AS total_units,
                    COALESCE(SUM(CAST(s.numofunits AS DECIMAL(6,2)) * t.tuition_per_unit
                        + s.islab * t.lab_fee + s.istutorial * t.tutorial_fee), 0) AS variable_fees,
                    t.entrance_fee, t.internet_fee, t.miscellaneous_fee
             FROM enrollment_items ei
             JOIN enrollment_records e ON e.id = ei.enrollment_id
             JOIN academic_terms t ON t.id = e.term_id
             JOIN term_offerings o ON o.id = ei.offering_id
             JOIN subjecttbl s ON s.ID = o.subject_id
             WHERE ei.enrollment_id = ? AND ei.status IN ('pending', 'enrolled', 'waitlisted')
             GROUP BY e.id"
        );
        if (!$summary) {
            error_log('Could not prepare updated enrollment fee summary: ' . mysqli_error($conn));
            $error = 'The subject could not be dropped. Please try again.';
        } else {
            $summary->bind_param('i', $item['enrollment_id']);
            $summary->execute();
            $updatedTotals = $summary->get_result()->fetch_assoc();
            $summary->close();
            $remaining = $updatedTotals ? (int) $updatedTotals['remaining'] : 0;
            $units = $updatedTotals ? (float) $updatedTotals['total_units'] : 0;
            $fees = $updatedTotals
                ? (float) $updatedTotals['variable_fees'] + (float) $updatedTotals['entrance_fee'] + (float) $updatedTotals['internet_fee'] + (float) $updatedTotals['miscellaneous_fee']
                : 0;
            $newStatus = $remaining === 0 ? 'dropped' : $item['enrollment_status'];
            $updateRecord = mysqli_prepare($conn, 'UPDATE enrollment_records SET status = ?, total_units = ?, total_fee = ? WHERE id = ?');
            if (!$updateRecord) {
                error_log('Could not prepare enrollment total update: ' . mysqli_error($conn));
                $error = 'The subject could not be dropped. Please try again.';
            } else {
                $updateRecord->bind_param('sddi', $newStatus, $units, $fees, $item['enrollment_id']);
                if (!$updateRecord->execute()) {
                    error_log('Could not update enrollment totals after drop: ' . $updateRecord->error);
                    $error = 'The subject could not be dropped. Please try again.';
                }
                $updateRecord->close();
            }
        }

        if ($error === '') {
            try {
                app_notify($conn, (int) $_SESSION['userID'], 'Subject dropped', 'A subject was dropped from your enrollment. Check your updated enrollment details.', 'history.php');
                app_audit($conn, (int) $_SESSION['userID'], 'drop', 'enrollment_item', $itemId);
                if (!mysqli_commit($conn)) {
                    throw new RuntimeException('Could not save the add/drop transaction.');
                }
                $success = 'The subject was dropped. If a seat was available, the next student was moved from the waitlist.';
            } catch (RuntimeException $exception) {
                mysqli_rollback($conn);
                error_log('Could not finish student add/drop: ' . $exception->getMessage());
                $error = 'The subject could not be dropped. Please try again.';
            }
        }
    }
    if ($error !== '') {
        mysqli_rollback($conn);
    }
}

$records = false;
if ($profile) {
    $records = mysqli_prepare(
        $conn,
        'SELECT e.id, e.term_id, e.status, e.total_units, e.total_fee, e.submitted_at, e.review_note,
                t.school_year, t.semester, t.add_drop_until
         FROM enrollment_records e JOIN academic_terms t ON t.id = e.term_id
         WHERE e.student_id = ? ORDER BY e.submitted_at DESC'
    );
    if (!$records) {
        error_log('Could not prepare enrollment history query: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Enrollment history is currently unavailable.');
    }
    $studentId = (int) $profile['ID'];
    $records->bind_param('i', $studentId);
    $records->execute();
    $recordRows = $records->get_result();
    $legacy = mysqli_prepare(
        $conn,
        'SELECT subjects, totalunits, approved FROM student_subject WHERE studentID = ? ORDER BY ID DESC'
    );
    if (!$legacy) {
        error_log('Could not prepare legacy enrollment history query: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Legacy enrollment history is currently unavailable.');
    }
    $studentNumber = (string) $profile['studnum'];
    $legacy->bind_param('s', $studentNumber);
    $legacy->execute();
    $legacyRows = $legacy->get_result();
}

app_page_start('My enrollments', 'student', 'history');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<?php if (!$profile): ?>
    <p class="form-error" role="alert">Your profile is not linked to this account. Contact the registrar.</p>
<?php elseif ($recordRows->num_rows === 0 && $legacyRows->num_rows === 0): ?>
    <section class="card empty-state"><h2>No enrollment history yet</h2><p>Your submitted enrollment requests will appear here.</p><a class="button" href="enroll.php">Start enrollment</a></section>
<?php else: ?>
    <?php while ($record = $recordRows->fetch_assoc()): ?>
        <?php
        $itemsStmt = mysqli_prepare(
            $conn,
            'SELECT ei.id, ei.status AS item_status, s.subjectcode, s.subjecttitle, s.numofunits, p.section_name, o.day_name, o.starts_at, o.ends_at, o.room
             FROM enrollment_items ei JOIN term_offerings o ON o.id = ei.offering_id
             JOIN subjecttbl s ON s.ID = o.subject_id JOIN portal_sections p ON p.id = o.section_id
             WHERE ei.enrollment_id = ? ORDER BY s.subjectcode'
        );
        $itemsStmt->bind_param('i', $record['id']);
        $itemsStmt->execute();
        $recordItems = $itemsStmt->get_result();
        ?>
        <section class="card enrollment-card">
            <div class="section-heading">
                <div><h2><?php echo app_escape($record['school_year'] . ' · ' . $record['semester']); ?></h2><p class="muted">Submitted <?php echo app_escape($record['submitted_at']); ?></p></div>
                <span class="status-badge is-<?php echo app_escape($record['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $record['status'])); ?></span>
            </div>
            <?php if (!empty($record['review_note'])): ?><p class="review-note"><strong>Registrar note:</strong> <?php echo app_escape($record['review_note']); ?></p><?php endif; ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Subject</th><th>Units</th><th>Section</th><th>Schedule</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php while ($item = $recordItems->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo app_escape($item['subjectcode'] . ' — ' . $item['subjecttitle']); ?></td>
                            <td><?php echo app_escape($item['numofunits']); ?></td>
                            <td><?php echo app_escape($item['section_name']); ?></td>
                            <td><?php echo app_escape(trim($item['day_name'] . ' ' . $item['starts_at'] . '–' . $item['ends_at'] . ' · ' . $item['room'])); ?></td>
                            <td><span class="status-badge is-<?php echo app_escape($item['item_status']); ?>"><?php echo app_escape($item['item_status']); ?></span></td>
                            <td>
                                <?php if (in_array($record['status'], array('pending', 'approved'), true) && in_array($item['item_status'], array('pending', 'enrolled'), true) && !empty($record['add_drop_until']) && strtotime($record['add_drop_until']) >= time()): ?>
                                    <form method="post" onsubmit="return confirm('Drop this subject from your enrollment?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                                        <input type="hidden" name="item_id" value="<?php echo (int) $item['id']; ?>">
                                        <button class="danger-button" type="submit" name="drop_subject" value="1">Drop subject</button>
                                    </form>
                                <?php else: ?><span class="muted">—</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <p class="summary-line"><strong><?php echo app_escape($record['total_units']); ?> units</strong><span>Estimated fees: <?php echo number_format((float) $record['total_fee'], 2); ?></span></p>
        </section>
        <?php $itemsStmt->close(); ?>
    <?php endwhile; ?>
    <?php if ($legacyRows->num_rows > 0): ?>
        <section class="card">
            <h2>Legacy enrollment archive</h2>
            <p class="muted">These records were submitted in the previous system and did not include a term date.</p>
            <div class="table-wrap">
                <table><thead><tr><th>Legacy subjects</th><th>Units</th><th>Recorded status</th></tr></thead><tbody>
                    <?php while ($legacyRecord = $legacyRows->fetch_assoc()): ?>
                        <?php $legacySubjects = array_filter(array_map('trim', explode(',', (string) $legacyRecord['subjects']))); ?>
                        <tr><td><?php echo app_escape(implode(', ', $legacySubjects)); ?></td><td><?php echo app_escape($legacyRecord['totalunits']); ?></td>
                            <td><?php echo app_escape($legacyRecord['approved'] === '1' ? 'Approved' : 'Unverified / pending'); ?></td></tr>
                    <?php endwhile; ?>
                </tbody></table>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>
<?php app_page_end(); ?>
