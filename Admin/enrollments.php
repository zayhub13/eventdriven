<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('enrollment.review');

$error = '';
$success = '';
if (isset($_POST['review_enrollment'])) {
    app_verify_csrf();
    $enrollmentId = isset($_POST['enrollment_id']) ? (int) $_POST['enrollment_id'] : 0;
    $newStatus = isset($_POST['decision']) ? $_POST['decision'] : '';
    $reviewNote = trim(isset($_POST['review_note']) ? $_POST['review_note'] : '');

    if ($enrollmentId < 1 || !in_array($newStatus, array('approved', 'changes_requested', 'rejected'), true)) {
        $error = 'Choose a valid enrollment decision.';
    } else {
        $lookup = mysqli_prepare(
            $conn,
            'SELECT e.student_id, e.status, s.accountID FROM enrollment_records e JOIN studenttbl s ON s.ID = e.student_id WHERE e.id = ? LIMIT 1'
        );
        if (!$lookup) {
            error_log('Could not prepare enrollment review lookup: ' . mysqli_error($conn));
            $error = 'The enrollment could not be reviewed. Please try again.';
        } else {
            $lookup->bind_param('i', $enrollmentId);
            $lookup->execute();
            $result = $lookup->get_result();
            $record = $result ? $result->fetch_assoc() : null;
            $lookup->close();

            if (!$record || $record['status'] !== 'pending') {
                $error = 'This enrollment is no longer waiting for review.';
            } else {
                mysqli_begin_transaction($conn);
                $review = mysqli_prepare(
                    $conn,
                    'UPDATE enrollment_records SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ? AND status = "pending"'
                );
                if (!$review) {
                    $error = 'The enrollment could not be reviewed. Please try again.';
                    error_log('Could not prepare enrollment review update: ' . mysqli_error($conn));
                } else {
                    $reviewerId = (int) $_SESSION['userID'];
                    $review->bind_param('sisi', $newStatus, $reviewerId, $reviewNote, $enrollmentId);
                    if (!$review->execute() || $review->affected_rows !== 1) {
                        $error = 'The enrollment changed while you were reviewing it. Reload and try again.';
                        error_log('Could not save enrollment review: ' . $review->error);
                    }
                    $review->close();
                }

                if ($error === '') {
                    try {
                        if ($newStatus === 'approved') {
                            $approveItems = mysqli_prepare($conn, "UPDATE enrollment_items SET status = 'enrolled' WHERE enrollment_id = ? AND status = 'pending'");
                            if (!$approveItems) {
                                error_log('Could not prepare enrollment item approval: ' . mysqli_error($conn));
                                throw new RuntimeException('Could not approve enrollment items.');
                            }
                            $approveItems->bind_param('i', $enrollmentId);
                            if (!$approveItems->execute()) {
                                error_log('Could not approve enrollment items: ' . $approveItems->error);
                                $approveItems->close();
                                throw new RuntimeException('Could not approve enrollment items.');
                            }
                            $approveItems->close();
                        } else {
                            $offeringStmt = mysqli_prepare(
                                $conn,
                                "SELECT offering_id FROM enrollment_items WHERE enrollment_id = ? AND status = 'pending' FOR UPDATE"
                            );
                            if (!$offeringStmt) {
                                error_log('Could not prepare reservation release query: ' . mysqli_error($conn));
                                throw new RuntimeException('Could not release enrollment reservations.');
                            }
                            $offeringStmt->bind_param('i', $enrollmentId);
                            $offeringStmt->execute();
                            $offeringResult = $offeringStmt->get_result();
                            $offeringIds = array();
                            while ($offering = $offeringResult->fetch_assoc()) {
                                $offeringIds[] = (int) $offering['offering_id'];
                            }
                            $offeringStmt->close();
                            $releaseItems = mysqli_prepare($conn, "UPDATE enrollment_items SET status = 'dropped' WHERE enrollment_id = ? AND status = 'pending'");
                            if (!$releaseItems) {
                                error_log('Could not prepare enrollment reservation release: ' . mysqli_error($conn));
                                throw new RuntimeException('Could not release enrollment reservations.');
                            }
                            $releaseItems->bind_param('i', $enrollmentId);
                            if (!$releaseItems->execute()) {
                                error_log('Could not release enrollment reservations: ' . $releaseItems->error);
                                $releaseItems->close();
                                throw new RuntimeException('Could not release enrollment reservations.');
                            }
                            $releaseItems->close();
                            foreach (array_unique($offeringIds) as $offeringId) {
                                app_promote_waitlist($conn, $offeringId);
                            }
                        }
                        $notificationText = $newStatus === 'approved'
                            ? 'Your enrollment was approved.'
                            : ($newStatus === 'rejected' ? 'Your enrollment was not approved.' : 'Your enrollment needs changes.');
                        app_notify($conn, (int) $record['accountID'], 'Enrollment update', $notificationText . ($reviewNote !== '' ? ' ' . $reviewNote : ''), 'history.php');
                        app_audit($conn, (int) $_SESSION['userID'], 'review', 'enrollment', $enrollmentId, $newStatus);
                        if (!mysqli_commit($conn)) {
                            throw new RuntimeException('Could not save enrollment review.');
                        }
                        $success = 'Enrollment review saved and the student was notified.';
                    } catch (RuntimeException $exception) {
                        mysqli_rollback($conn);
                        error_log('Enrollment review failed: ' . $exception->getMessage());
                        $error = 'The review could not be completed. Please try again.';
                    }
                } else {
                    mysqli_rollback($conn);
                }
            }
        }
    }
}

$enrollments = mysqli_query(
    $conn,
    'SELECT e.id, e.student_id, e.status, e.total_units, e.total_fee, e.submitted_at, e.review_note,
        t.school_year, t.semester, s.studnum, s.fname, s.minitial, s.lname, s.course, s.yearlvl
     FROM enrollment_records e
     JOIN academic_terms t ON t.id = e.term_id
     JOIN studenttbl s ON s.ID = e.student_id
     ORDER BY CASE WHEN e.status = "pending" THEN 0 ELSE 1 END, e.submitted_at DESC'
);
if (!$enrollments) {
    error_log('Could not load enrollment review list: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Enrollment records are currently unavailable.');
}

app_page_start('Enrollment review', 'admin', 'enrollments');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Submitted enrollments</h2>
    <p class="muted">Review selected subjects, units, and estimated fees. Students receive an in-portal notification after a decision.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Student</th><th>Term</th><th>Requested subjects</th><th>Units / estimate</th><th>Status</th><th>Submitted</th><th>Review</th></tr></thead>
            <tbody>
            <?php while ($enrollment = mysqli_fetch_assoc($enrollments)): ?>
                <?php
                $itemStmt = mysqli_prepare(
                    $conn,
                    'SELECT s.subjectcode, s.subjecttitle, ei.status AS item_status FROM enrollment_items ei JOIN term_offerings o ON o.id = ei.offering_id JOIN subjecttbl s ON s.ID = o.subject_id WHERE ei.enrollment_id = ? ORDER BY s.subjectcode'
                );
                if (!$itemStmt) {
                    error_log('Could not prepare enrollment item list: ' . mysqli_error($conn));
                    exit('Enrollment details are currently unavailable.');
                }
                $itemStmt->bind_param('i', $enrollment['id']);
                $itemStmt->execute();
                $itemResult = $itemStmt->get_result();
                $itemLabels = array();
                while ($item = $itemResult->fetch_assoc()) {
                    $itemLabels[] = app_escape($item['subjectcode'] . ' (' . $item['item_status'] . ')');
                }
                $itemStmt->close();
                ?>
                <tr>
                    <td><?php echo app_escape(trim($enrollment['fname'] . ' ' . $enrollment['minitial'] . ' ' . $enrollment['lname'])); ?><br><span class="muted"><?php echo app_escape($enrollment['studnum'] . ' · ' . strtoupper($enrollment['course']) . ' · ' . $enrollment['yearlvl']); ?></span></td>
                    <td><?php echo app_escape($enrollment['school_year'] . ' · ' . $enrollment['semester']); ?></td>
                    <td><?php echo $itemLabels ? implode(', ', $itemLabels) : 'No subjects listed'; ?></td>
                    <td><?php echo app_escape($enrollment['total_units']); ?> units<br><?php echo number_format((float) $enrollment['total_fee'], 2); ?></td>
                    <td><span class="status-badge is-<?php echo app_escape($enrollment['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $enrollment['status'])); ?></span></td>
                    <td><?php echo app_escape($enrollment['submitted_at']); ?></td>
                    <td>
                        <?php if ($enrollment['status'] === 'pending'): ?>
                            <form method="post" class="review-form">
                                <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                                <input type="hidden" name="enrollment_id" value="<?php echo (int) $enrollment['id']; ?>">
                                <label class="sr-only" for="note-<?php echo (int) $enrollment['id']; ?>">Review note</label>
                                <textarea id="note-<?php echo (int) $enrollment['id']; ?>" name="review_note" rows="2" placeholder="Optional note for student"></textarea>
                                <div class="action-row">
                                    <button name="decision" value="approved" type="submit" class="small-button">Approve</button>
                                    <button name="decision" value="changes_requested" type="submit" class="secondary-button">Request changes</button>
                                    <button name="decision" value="rejected" type="submit" class="danger-button">Reject</button>
                                </div>
                                <input type="hidden" name="review_enrollment" value="1">
                            </form>
                        <?php elseif (!empty($enrollment['review_note'])): ?>
                            <span class="muted"><?php echo app_escape($enrollment['review_note']); ?></span>
                        <?php else: ?>
                            <span class="muted">Reviewed</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</section>
<?php app_page_end(); ?>
