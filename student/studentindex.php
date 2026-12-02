<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');

$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$notificationStmt = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM portal_notifications WHERE user_id = ? AND is_read = 0');
if (!$notificationStmt) {
    error_log('Could not prepare student notification count: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Dashboard data is currently unavailable.');
}
$accountId = (int) $_SESSION['userID'];
$notificationStmt->bind_param('i', $accountId);
$notificationStmt->execute();
$notificationRow = $notificationStmt->get_result()->fetch_assoc();
$notificationStmt->close();

$documentChecklist = null;
if ($profile) {
    $documentChecklistStmt = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN NOT EXISTS (
                    SELECT 1 FROM portal_documents d
                    WHERE d.student_id = ? AND LOWER(TRIM(d.document_type)) = LOWER(TRIM(r.document_type))
                      AND d.status = 'accepted'
                ) THEN 1 ELSE 0 END), 0) AS outstanding
         FROM portal_document_requirements r
         WHERE r.active = 1 AND (r.course_code = '' OR LOWER(r.course_code) = LOWER(?))"
    );
    if (!$documentChecklistStmt) {
        error_log('Could not prepare student document reminder count: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Dashboard data is currently unavailable.');
    }
    $studentIdForDocs = (int) $profile['ID'];
    $courseCodeForDocs = (string) $profile['course'];
    $documentChecklistStmt->bind_param('is', $studentIdForDocs, $courseCodeForDocs);
    if (!$documentChecklistStmt->execute()) {
        error_log('Could not load student document reminder count: ' . $documentChecklistStmt->error);
        http_response_code(500);
        exit('Dashboard data is currently unavailable.');
    }
    $documentChecklist = $documentChecklistStmt->get_result()->fetch_assoc();
    $documentChecklistStmt->close();
}

$recent = mysqli_prepare(
    $conn,
    'SELECT e.id, e.status, e.total_units, e.total_fee, e.submitted_at, t.school_year, t.semester
     FROM enrollment_records e JOIN academic_terms t ON t.id = e.term_id
     JOIN studenttbl s ON s.ID = e.student_id WHERE s.accountID = ?
     ORDER BY e.submitted_at DESC LIMIT 3'
);
if (!$recent) {
    error_log('Could not prepare student enrollment summary: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Dashboard data is currently unavailable. Apply the enrollment portal migration and try again.');
}
$accountIdString = (string) $accountId;
$recent->bind_param('s', $accountIdString);
$recent->execute();
$recentEnrollments = $recent->get_result();

app_page_start('Student dashboard', 'student', 'dashboard');
?>
<section class="campus-hero">
    <div>
        <h2>Your next chapter starts here</h2>
        <p>Plan your term, follow enrollment updates, and keep your student information close at hand.</p>
        <img class="heading-ornament" src="../assets/images/heading-ornament.svg" alt="">
    </div>
</section>
<?php if ($profile): ?>
    <p class="welcome-line">Welcome, <strong><?php echo app_escape(trim($profile['fname'] . ' ' . $profile['lname'])); ?></strong>. Here’s what’s happening with your enrollment.</p>
<?php else: ?>
    <p class="form-error" role="alert">Your student profile is not linked to this account yet. Please contact the registrar.</p>
<?php endif; ?>
<section class="card-grid">
    <article class="card">
        <h2>Start or continue enrollment</h2>
        <p>Choose subjects for the open term, review units and fees, then submit your request for approval.</p>
        <a class="button" href="enroll.php">View available subjects</a>
    </article>
    <article class="card">
        <h2>Enrollment history</h2>
        <p>Check prior submissions, approval decisions, and your current enrollment details.</p>
        <a class="secondary-button" href="history.php">View my enrollments</a>
    </article>
    <article class="card">
        <h2>Notifications</h2>
        <p>You have <strong><?php echo (int) $notificationRow['total']; ?></strong> unread updates.</p>
        <a class="secondary-button" href="notifications.php">View notifications</a>
    </article>
    <article class="card">
        <h2>Required documents</h2>
        <?php if (!$documentChecklist || (int) $documentChecklist['total'] === 0): ?>
            <p>The registrar has not configured document requirements yet.</p>
        <?php else: ?>
            <p><strong><?php echo (int) $documentChecklist['outstanding']; ?></strong> of <?php echo (int) $documentChecklist['total']; ?> required documents need attention.</p>
        <?php endif; ?>
        <a class="secondary-button" href="documents.php">View checklist</a>
    </article>
    <article class="card">
        <h2>Weekly timetable</h2>
        <p>View the class schedule from your latest pending or approved enrollment.</p>
        <a class="secondary-button" href="timetable.php">View timetable</a>
    </article>
    <article class="card">
        <h2>Fees &amp; payments</h2>
        <p>Review your fee estimates, recorded payments, and remaining balances.</p>
        <a class="secondary-button" href="fees.php">View fee statement</a>
    </article>
</section>
<section class="card">
    <div class="section-heading"><div><h2>Recent enrollments</h2><p class="muted">Your latest enrollment requests.</p></div><a class="text-action" href="history.php">View all</a></div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Academic term</th><th>Submitted</th><th>Units</th><th>Estimated fees</th><th>Status</th></tr></thead>
            <tbody>
            <?php if ($recentEnrollments->num_rows === 0): ?>
                <tr><td colspan="5">No enrollment requests yet. Start by viewing the available subjects.</td></tr>
            <?php else: ?>
                <?php while ($entry = $recentEnrollments->fetch_assoc()): ?>
                    <tr>
                        <td><?php echo app_escape($entry['school_year'] . ' · ' . $entry['semester']); ?></td>
                        <td><?php echo app_escape($entry['submitted_at']); ?></td>
                        <td><?php echo app_escape($entry['total_units']); ?></td>
                        <td><?php echo number_format((float) $entry['total_fee'], 2); ?></td>
                        <td><span class="status-badge is-<?php echo app_escape($entry['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $entry['status'])); ?></span></td>
                    </tr>
                <?php endwhile; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
$recent->close();
app_page_end();
?>
