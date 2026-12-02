<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');

$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$termResult = mysqli_query(
    $conn,
    "SELECT *, (NOW() BETWEEN opens_at AND closes_at) AS enrollment_window_open,
        (add_drop_until IS NOT NULL AND add_drop_until >= NOW()) AS add_drop_window_open
     FROM academic_terms WHERE status = 'open'
       AND (NOW() BETWEEN opens_at AND closes_at OR add_drop_until >= NOW())
     ORDER BY id DESC LIMIT 1"
);
if (!$termResult) {
    error_log('Could not load open academic term: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Enrollment information is currently unavailable. Apply the enrollment portal migration and try again.');
}
$term = mysqli_fetch_assoc($termResult);
$existingEnrollment = null;
if ($term && $profile) {
    $existingStmt = mysqli_prepare($conn, 'SELECT id, status FROM enrollment_records WHERE student_id = ? AND term_id = ? LIMIT 1');
    if (!$existingStmt) {
        error_log('Could not prepare existing enrollment lookup: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Enrollment information is currently unavailable.');
    }
    $studentId = (int) $profile['ID'];
    $termId = (int) $term['id'];
    $existingStmt->bind_param('ii', $studentId, $termId);
    if (!$existingStmt->execute()) {
        error_log('Could not load existing enrollment: ' . $existingStmt->error);
        http_response_code(500);
        exit('Enrollment information is currently unavailable.');
    }
    $existingEnrollment = $existingStmt->get_result()->fetch_assoc();
    $existingStmt->close();
}

$offerings = false;
$isAdding = $term && $existingEnrollment && $existingEnrollment['status'] === 'approved' &&
    (int) $term['add_drop_window_open'] === 1;
$canResubmit = $term && $existingEnrollment && $existingEnrollment['status'] === 'changes_requested' &&
    ((int) $term['enrollment_window_open'] === 1 || (int) $term['add_drop_window_open'] === 1);
$canStart = $term && !$existingEnrollment && (int) $term['enrollment_window_open'] === 1;
$canChoose = $isAdding || $canResubmit || $canStart;
if ($term && $profile && $canChoose) {
    $offerings = mysqli_prepare(
        $conn,
        'SELECT o.id, o.capacity, o.instructor, o.room, o.day_name, o.starts_at, o.ends_at,
            s.subjectcode, s.subjecttitle, s.subject_type, s.description, s.numofunits, s.islab, s.istutorial,
            p.section_name,
            (SELECT COUNT(*) FROM enrollment_items ei WHERE ei.offering_id = o.id AND ei.status IN ("pending", "enrolled")) AS seats_taken,
            (SELECT COUNT(*) FROM subject_prerequisites sp
             LEFT JOIN completed_subjects cs ON cs.student_id = ? AND cs.subject_id = sp.prerequisite_subject_id
             WHERE sp.subject_id = s.ID AND cs.subject_id IS NULL) AS missing_prerequisites
         FROM term_offerings o
         JOIN subjecttbl s ON s.ID = o.subject_id
         JOIN portal_sections p ON p.id = o.section_id
         WHERE o.term_id = ? AND o.active = 1 AND LOWER(p.course_code) = LOWER(?) AND p.year_level = ?
           AND (s.subject_type = "minor" OR LOWER(s.course_con) = LOWER(p.course_code))
           AND NOT EXISTS (
               SELECT 1 FROM enrollment_items ei JOIN enrollment_records er ON er.id = ei.enrollment_id
               JOIN term_offerings prior_o ON prior_o.id = ei.offering_id
               WHERE ei.enrollment_id = ? AND er.status = "approved"
                 AND prior_o.subject_id = s.ID AND ei.status IN ("pending", "enrolled", "waitlisted")
           )
         ORDER BY s.subjectcode, p.section_name'
    );
    if (!$offerings) {
        error_log('Could not prepare available subject query: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Available subjects could not be loaded.');
    }
    $courseCode = (string) $profile['course'];
    $yearLevel = (string) $profile['yearlvl'];
    $studentId = (int) $profile['ID'];
    $termId = (int) $term['id'];
    $existingId = $existingEnrollment ? (int) $existingEnrollment['id'] : 0;
    $offerings->bind_param('iissi', $studentId, $termId, $courseCode, $yearLevel, $existingId);
    if (!$offerings->execute()) {
        error_log('Could not load available offerings: ' . $offerings->error);
        http_response_code(500);
        exit('Available subjects could not be loaded.');
    }
    $offeringRows = $offerings->get_result();
}

app_page_start('Choose your subjects', 'student', 'enroll');
?>
<?php if (!$profile): ?>
    <p class="form-error" role="alert">Your student profile is not linked to this account. Contact the registrar to continue.</p>
<?php elseif (!$term): ?>
    <section class="card empty-state">
        <h2>Enrollment is not open</h2>
        <p>There is no active enrollment period right now. Check your notifications or contact the registrar for the next enrollment date.</p>
        <a class="secondary-button" href="notifications.php">View notifications</a>
    </section>
<?php elseif (!$canChoose): ?>
    <section class="card">
        <h2>You already have a request for this term</h2>
        <p>Your current enrollment status is <span class="status-badge is-<?php echo app_escape($existingEnrollment['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $existingEnrollment['status'])); ?></span>.</p>
        <a class="button" href="history.php">View enrollment details</a>
    </section>
<?php else: ?>
    <?php if (!$isAdding && (int) $term['enrollment_window_open'] === 1): ?>
        <img class="enrollment-announcement" src="../assets/images/now-enrolling.svg" alt="Now enrolling">
    <?php endif; ?>
    <section class="card">
        <div class="section-heading">
            <div><h2><?php echo app_escape($isAdding ? 'Add subjects to your enrollment' : $term['school_year'] . ' · ' . $term['semester']); ?></h2>
                <p class="muted">For <?php echo app_escape(strtoupper($profile['course']) . ' · Year ' . $profile['yearlvl']); ?>. <?php echo $isAdding ? 'Add/drop closes ' . app_escape($term['add_drop_until']) . '.' : 'Enrollment closes ' . app_escape($term['closes_at']) . '.'; ?></p></div>
            <span class="status-badge is-approved"><?php echo $isAdding ? 'Add/drop open' : 'Open'; ?></span>
        </div>
        <p><?php echo $isAdding ? 'Choose additional subjects for your approved enrollment.' : 'Select the subjects you want.'; ?> The next screen checks prerequisites, schedule conflicts, seat availability, units, and estimated fees.</p>
    </section>
    <?php if ($offeringRows->num_rows === 0): ?>
        <section class="card"><h2>No subjects available yet</h2><p>There are no active subject schedules configured for your program and year level.</p></section>
    <?php else: ?>
        <form method="post" action="showsubs.php" class="card">
            <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
            <input type="hidden" name="term_id" value="<?php echo (int) $term['id']; ?>">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Select</th><th>Subject</th><th>Units</th><th>Section & schedule</th><th>Seats</th><th>Requirements</th></tr></thead>
                    <tbody>
                    <?php while ($offering = $offeringRows->fetch_assoc()): ?>
                        <?php
                        $isFull = (int) $offering['seats_taken'] >= (int) $offering['capacity'];
                        $hasMissingPrerequisites = (int) $offering['missing_prerequisites'] > 0;
                        ?>
                        <tr>
                            <td><input type="checkbox" name="offering_ids[]" value="<?php echo (int) $offering['id']; ?>" <?php echo $hasMissingPrerequisites ? 'disabled' : ''; ?>></td>
                            <td><strong><?php echo app_escape($offering['subjectcode']); ?></strong> <span class="muted"><?php echo app_escape(ucfirst($offering['subject_type'])); ?></span><br><?php echo app_escape($offering['subjecttitle']); ?><br><span class="muted"><?php echo app_escape($offering['description']); ?></span></td>
                            <td><?php echo app_escape($offering['numofunits']); ?></td>
                            <td><?php echo app_escape($offering['section_name']); ?><br><span class="muted"><?php echo app_escape(trim($offering['day_name'] . ' ' . $offering['starts_at'] . '–' . $offering['ends_at'] . ' · ' . $offering['room'])); ?></span><br><span class="muted"><?php echo app_escape($offering['instructor']); ?></span></td>
                            <td><?php echo (int) $offering['seats_taken']; ?> / <?php echo (int) $offering['capacity']; ?><?php echo $isFull ? ' · Waitlist available' : ''; ?></td>
                            <td><?php echo $hasMissingPrerequisites ? '<span class="status-badge is-rejected">Prerequisite incomplete</span>' : '<span class="status-badge is-approved">Eligible</span>'; ?></td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <div class="action-row"><button type="submit" name="preview" value="1"><?php echo $isAdding ? 'Review added subjects' : 'Review selection'; ?></button><a class="secondary-button" href="studentindex.php">Cancel</a></div>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php
if ($offerings instanceof mysqli_stmt) {
    $offerings->close();
}
app_page_end();
?>
