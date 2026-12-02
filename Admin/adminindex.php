<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('dashboard.view');

$queries = array(
    'students' => 'SELECT COUNT(*) AS total FROM studenttbl',
    'pending' => "SELECT COUNT(*) AS total FROM enrollment_records WHERE status = 'pending'",
    'terms' => "SELECT COUNT(*) AS total FROM academic_terms WHERE status = 'open'",
    'offerings' => 'SELECT COUNT(*) AS total FROM term_offerings WHERE active = 1',
);
$counts = array();
foreach ($queries as $key => $sql) {
    $result = mysqli_query($conn, $sql);
    if (!$result) {
        error_log('Could not load admin dashboard summary (' . $key . '): ' . mysqli_error($conn));
        http_response_code(500);
        exit('Dashboard data is currently unavailable. Apply the enrollment portal migration and try again.');
    }
    $row = mysqli_fetch_assoc($result);
    $counts[$key] = (int) $row['total'];
}

$latest = mysqli_query(
    $conn,
    'SELECT e.status, e.submitted_at, t.school_year, t.semester, s.studnum, s.fname, s.lname
     FROM enrollment_records e JOIN academic_terms t ON t.id = e.term_id
     JOIN studenttbl s ON s.ID = e.student_id
     ORDER BY e.submitted_at DESC LIMIT 5'
);
if (!$latest) {
    error_log('Could not load recent enrollments: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Dashboard data is currently unavailable.');
}

app_page_start('Admin dashboard', 'admin', 'dashboard');
?>
<section class="campus-hero">
    <div>
        <h2>Welcome to your campus workspace</h2>
        <p>Keep academic setup, student support, and enrollment decisions moving from one place.</p>
        <img class="heading-ornament" src="../assets/images/heading-ornament.svg" alt="">
    </div>
</section>
<section class="stat-grid" aria-label="Enrollment summary">
    <div class="stat-card"><strong><?php echo $counts['students']; ?></strong><span>Student records</span></div>
    <div class="stat-card"><strong><?php echo $counts['pending']; ?></strong><span>Enrollments awaiting review</span></div>
    <div class="stat-card"><strong><?php echo $counts['terms']; ?></strong><span>Open academic terms</span></div>
    <div class="stat-card"><strong><?php echo $counts['offerings']; ?></strong><span>Active program schedules</span></div>
</section>
<section class="card">
    <div class="section-heading">
        <div><h2>Recent enrollment activity</h2><p class="muted">Latest submissions across terms.</p></div>
        <a class="text-action" href="enrollments.php">Review enrollments</a>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Student</th><th>Term</th><th>Submitted</th><th>Status</th></tr></thead>
            <tbody>
            <?php while ($entry = mysqli_fetch_assoc($latest)): ?>
                <tr>
                    <td><?php echo app_escape(trim($entry['fname'] . ' ' . $entry['lname'])); ?><br><span class="muted"><?php echo app_escape($entry['studnum']); ?></span></td>
                    <td><?php echo app_escape($entry['school_year'] . ' · ' . $entry['semester']); ?></td>
                    <td><?php echo app_escape($entry['submitted_at']); ?></td>
                    <td><span class="status-badge is-<?php echo app_escape($entry['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $entry['status'])); ?></span></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</section>
<section class="card-grid">
    <article class="card"><h2>Academic setup</h2><p>Configure enrollment dates, fees, sections, subjects, schedules, and seat limits.</p><div class="action-row"><a class="button" href="terms.php">Manage terms</a><a class="secondary-button" href="offerings.php">Manage programs</a></div></article>
    <article class="card"><h2>Student support</h2><p>Review submitted enrollment documents and student records.</p><div class="action-row"><a class="button" href="documents.php">Review documents</a><a class="secondary-button" href="userreg.php">Student list</a></div></article>
    <?php if (app_has_permission('payments.manage')): ?><article class="card"><h2>Payments</h2><p>Record manual payments, issue receipt references, and track outstanding balances.</p><a class="secondary-button" href="payments.php">Open payment ledger</a></article><?php endif; ?>
    <?php if (app_has_permission('system.manage')): ?><article class="card"><h2>Account access</h2><p>Review recovery requests and issue expiring one-time password reset links.</p><a class="secondary-button" href="account-access.php">Manage account recovery</a></article><?php endif; ?>
</section>
<?php app_page_end(); ?>
