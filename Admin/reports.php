<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('reports.view');

$termId = isset($_GET['term_id']) ? (int) $_GET['term_id'] : 0;
$terms = mysqli_query($conn, 'SELECT id, school_year, semester FROM academic_terms ORDER BY id DESC');
if (!$terms) {
    error_log('Could not load report term filters: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Report filters are currently unavailable.');
}

$sql = 'SELECT t.school_year, t.semester, s.course, s.yearlvl, e.status,
            COUNT(DISTINCT e.id) AS enrollment_count, SUM(e.total_units) AS total_units, SUM(e.total_fee) AS estimated_fees
        FROM enrollment_records e JOIN academic_terms t ON t.id = e.term_id
        JOIN studenttbl s ON s.ID = e.student_id';
if ($termId > 0) {
    $stmt = mysqli_prepare($conn, $sql . ' WHERE e.term_id = ? GROUP BY t.id, s.course, s.yearlvl, e.status ORDER BY s.course, s.yearlvl, e.status');
    if (!$stmt) {
        error_log('Could not prepare filtered enrollment report: ' . mysqli_error($conn));
        http_response_code(500);
        exit('The report is currently unavailable.');
    }
    $stmt->bind_param('i', $termId);
    $stmt->execute();
    $reportRows = $stmt->get_result();
} else {
    $reportRows = mysqli_query($conn, $sql . ' GROUP BY t.id, s.course, s.yearlvl, e.status ORDER BY t.id DESC, s.course, s.yearlvl, e.status');
}
if (!$reportRows) {
    error_log('Could not load enrollment report: ' . mysqli_error($conn));
    http_response_code(500);
    exit('The report is currently unavailable.');
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="enrollment-report.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, array('School year', 'Semester', 'Course', 'Year level', 'Status', 'Enrollments', 'Units', 'Estimated fees'));
    while ($row = $reportRows->fetch_assoc()) {
        $values = array(
            $row['school_year'],
            $row['semester'],
            $row['course'],
            $row['yearlvl'],
            $row['status'],
            $row['enrollment_count'],
            $row['total_units'],
            $row['estimated_fees'],
        );
        foreach ($values as &$value) {
            $value = (string) $value;
            if ($value !== '' && preg_match('/^[=+\-@]/', $value)) {
                $value = "'" . $value;
            }
        }
        unset($value);
        fputcsv($output, $values);
    }
    fclose($output);
    exit;
}

$pendingSql = "SELECT COUNT(*) AS pending_count,
                      COALESCE(MAX(TIMESTAMPDIFF(HOUR, submitted_at, NOW())), 0) AS oldest_hours
               FROM enrollment_records WHERE status = 'pending'";
$capacitySql = 'SELECT o.id, t.school_year, t.semester, s.subjectcode, s.subjecttitle, p.course_code, p.year_level, p.section_name, o.capacity,
                       SUM(CASE WHEN ei.status IN ("pending", "enrolled") THEN 1 ELSE 0 END) AS seats_taken,
                       SUM(CASE WHEN ei.status = "waitlisted" THEN 1 ELSE 0 END) AS waitlisted
                FROM term_offerings o
                JOIN academic_terms t ON t.id = o.term_id
                JOIN subjecttbl s ON s.ID = o.subject_id
                JOIN portal_sections p ON p.id = o.section_id
                LEFT JOIN enrollment_items ei ON ei.offering_id = o.id
                WHERE o.active = 1';
if ($termId > 0) {
    $pendingStmt = mysqli_prepare($conn, $pendingSql . ' AND term_id = ?');
    $capacityStmt = mysqli_prepare(
        $conn,
        $capacitySql . ' AND o.term_id = ? GROUP BY o.id, t.school_year, t.semester, s.subjectcode, s.subjecttitle, p.course_code, p.year_level, p.section_name, o.capacity ORDER BY p.course_code, p.year_level, p.section_name, s.subjectcode'
    );
    if (!$pendingStmt || !$capacityStmt) {
        error_log('Could not prepare filtered enrollment analytics: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Enrollment analytics are currently unavailable.');
    }
    $pendingStmt->bind_param('i', $termId);
    $capacityStmt->bind_param('i', $termId);
    if (!$pendingStmt->execute()) {
        error_log('Could not load filtered pending enrollment analytics: ' . $pendingStmt->error);
        http_response_code(500);
        exit('Enrollment analytics are currently unavailable.');
    }
    $pendingSummary = $pendingStmt->get_result()->fetch_assoc();
    if (!$capacityStmt->execute()) {
        error_log('Could not load filtered section capacity analytics: ' . $capacityStmt->error);
        http_response_code(500);
        exit('Enrollment analytics are currently unavailable.');
    }
    $capacityRows = $capacityStmt->get_result();
} else {
    $pendingSummaryResult = mysqli_query($conn, $pendingSql);
    $capacityRows = mysqli_query(
        $conn,
        $capacitySql . ' GROUP BY o.id, t.school_year, t.semester, s.subjectcode, s.subjecttitle, p.course_code, p.year_level, p.section_name, o.capacity ORDER BY t.id DESC, p.course_code, p.year_level, p.section_name, s.subjectcode'
    );
    if (!$pendingSummaryResult || !$capacityRows) {
        error_log('Could not load enrollment analytics: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Enrollment analytics are currently unavailable.');
    }
    $pendingSummary = mysqli_fetch_assoc($pendingSummaryResult);
}

$sectionAnalytics = array();
$openSeats = 0;
$waitlistedCount = 0;
while ($section = $capacityRows->fetch_assoc()) {
    $section['seats_taken'] = (int) $section['seats_taken'];
    $section['waitlisted'] = (int) $section['waitlisted'];
    $section['open_seats'] = max(0, (int) $section['capacity'] - $section['seats_taken']);
    $openSeats += $section['open_seats'];
    $waitlistedCount += $section['waitlisted'];
    $sectionAnalytics[] = $section;
}

$paymentStmt = mysqli_prepare(
    $conn,
    'SELECT COALESCE(SUM(p.amount), 0) AS collected
     FROM portal_payments p JOIN enrollment_records e ON e.id = p.enrollment_id
     WHERE p.voided_at IS NULL' . ($termId > 0 ? ' AND e.term_id = ?' : '')
);
$balanceStmt = mysqli_prepare(
    $conn,
    'SELECT COALESCE(SUM(GREATEST(e.total_fee - COALESCE(p.paid_total, 0), 0)), 0) AS outstanding
     FROM enrollment_records e
     LEFT JOIN (
         SELECT enrollment_id, SUM(amount) AS paid_total
         FROM portal_payments WHERE voided_at IS NULL GROUP BY enrollment_id
     ) p ON p.enrollment_id = e.id
     WHERE e.status = "approved"' . ($termId > 0 ? ' AND e.term_id = ?' : '')
);
if (!$paymentStmt || !$balanceStmt) {
    error_log('Could not prepare payment analytics: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Payment analytics are currently unavailable.');
}
if ($termId > 0) {
    $paymentStmt->bind_param('i', $termId);
    $balanceStmt->bind_param('i', $termId);
}
if (!$paymentStmt->execute()) {
    error_log('Could not load collected payment analytics: ' . $paymentStmt->error);
    http_response_code(500);
    exit('Payment analytics are currently unavailable.');
}
$collectedTotal = (float) $paymentStmt->get_result()->fetch_assoc()['collected'];
if (!$balanceStmt->execute()) {
    error_log('Could not load outstanding balance analytics: ' . $balanceStmt->error);
    http_response_code(500);
    exit('Payment analytics are currently unavailable.');
}
$outstandingTotal = (float) $balanceStmt->get_result()->fetch_assoc()['outstanding'];

$auditRows = mysqli_query($conn, 'SELECT action, entity_type, entity_id, details, created_at FROM portal_audit_log ORDER BY created_at DESC LIMIT 20');
if (!$auditRows) {
    error_log('Could not load audit activity report: ' . mysqli_error($conn));
    http_response_code(500);
    exit('The audit report is currently unavailable.');
}

app_page_start('Enrollment reports', 'admin', 'reports');
?>
<section class="card">
    <div class="section-heading"><div><h2>Enrollment summary</h2><p class="muted">Counts and estimated fees by course, year level, term, and status.</p></div>
        <a class="button" href="reports.php?term_id=<?php echo $termId; ?>&amp;export=csv">Download CSV</a></div>
    <form method="get" class="filter-form">
        <label for="term_id">Academic term</label>
        <select id="term_id" name="term_id">
            <option value="0">All terms</option>
            <?php while ($term = mysqli_fetch_assoc($terms)): ?>
                <option value="<?php echo (int) $term['id']; ?>" <?php echo $termId === (int) $term['id'] ? 'selected' : ''; ?>><?php echo app_escape($term['school_year'] . ' · ' . $term['semester']); ?></option>
            <?php endwhile; ?>
        </select>
        <button type="submit">Apply filter</button>
    </form>
    <div class="stat-grid" aria-label="Operational analytics">
        <div class="stat-card"><strong><?php echo (int) $pendingSummary['pending_count']; ?></strong><span>Requests awaiting review</span></div>
        <div class="stat-card"><strong><?php echo (int) $pendingSummary['oldest_hours']; ?>h</strong><span>Oldest pending request</span></div>
        <div class="stat-card"><strong><?php echo (int) $openSeats; ?></strong><span>Open seats in program schedules</span></div>
        <div class="stat-card"><strong><?php echo (int) $waitlistedCount; ?></strong><span>Waitlisted subject requests</span></div>
        <div class="stat-card"><strong><?php echo number_format($collectedTotal, 2); ?></strong><span>Payments recorded</span></div>
        <div class="stat-card"><strong><?php echo number_format($outstandingTotal, 2); ?></strong><span>Approved enrollment balances</span></div>
    </div>
    <div class="table-wrap">
        <table><thead><tr><th>Academic term</th><th>Course</th><th>Year level</th><th>Status</th><th>Enrollments</th><th>Units</th><th>Estimated fees</th></tr></thead>
            <tbody>
            <?php if ($reportRows->num_rows === 0): ?><tr><td colspan="7">No enrollment data for this filter.</td></tr>
            <?php else: while ($row = $reportRows->fetch_assoc()): ?>
                <tr><td><?php echo app_escape($row['school_year'] . ' · ' . $row['semester']); ?></td><td><?php echo app_escape(strtoupper($row['course'])); ?></td><td><?php echo app_escape($row['yearlvl']); ?></td>
                    <td><span class="status-badge is-<?php echo app_escape($row['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $row['status'])); ?></span></td>
                    <td><?php echo (int) $row['enrollment_count']; ?></td><td><?php echo number_format((float) $row['total_units'], 2); ?></td><td><?php echo number_format((float) $row['estimated_fees'], 2); ?></td></tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</section>
<section class="card">
    <h2>Section capacity &amp; waitlists</h2>
    <div class="table-wrap">
        <table><thead><tr><th>Term</th><th>Subject</th><th>Course / section</th><th>Seats used</th><th>Open seats</th><th>Waitlist</th></tr></thead><tbody>
        <?php if (!$sectionAnalytics): ?><tr><td colspan="6">No program schedules for this filter.</td></tr>
        <?php else: foreach ($sectionAnalytics as $section): ?>
            <tr>
                <td><?php echo app_escape($section['school_year'] . ' · ' . $section['semester']); ?></td>
                <td><?php echo app_escape($section['subjectcode'] . ' — ' . $section['subjecttitle']); ?></td>
                <td><?php echo app_escape(strtoupper($section['course_code']) . ' · ' . $section['year_level'] . ' · ' . $section['section_name']); ?></td>
                <td><?php echo (int) $section['seats_taken']; ?> / <?php echo (int) $section['capacity']; ?></td>
                <td><?php echo (int) $section['open_seats']; ?></td>
                <td><?php echo (int) $section['waitlisted']; ?></td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody></table>
    </div>
</section>
<section class="card">
    <h2>Recent system activity</h2>
    <div class="table-wrap">
        <table><thead><tr><th>When</th><th>Action</th><th>Record</th><th>Details</th></tr></thead><tbody>
            <?php if ($auditRows->num_rows === 0): ?><tr><td colspan="4">No activity recorded yet.</td></tr>
            <?php else: while ($audit = mysqli_fetch_assoc($auditRows)): ?>
                <tr><td><?php echo app_escape($audit['created_at']); ?></td><td><?php echo app_escape($audit['action']); ?></td>
                    <td><?php echo app_escape($audit['entity_type'] . ' #' . $audit['entity_id']); ?></td><td><?php echo app_escape($audit['details']); ?></td></tr>
            <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
