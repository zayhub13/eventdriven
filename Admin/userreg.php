<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('students.manage');

$search = trim(isset($_GET['q']) ? $_GET['q'] : '');
$searchTerm = '%' . $search . '%';
$export = isset($_GET['export']) && $_GET['export'] === 'csv';
$stmt = mysqli_prepare(
    $conn,
    'SELECT ID, studnum, fname, minitial, lname, course, yearlvl, emailaddress
     FROM studenttbl
     WHERE (? = "" OR studnum LIKE ? OR fname LIKE ? OR lname LIKE ? OR course LIKE ?)
     ORDER BY lname, fname LIMIT 500'
);
if (!$stmt) {
    error_log('Could not prepare student list: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Student records are currently unavailable.');
}
$stmt->bind_param('sssss', $search, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
$stmt->execute();
$students = $stmt->get_result();

if ($export) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student-roster.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, array('Student number', 'First name', 'Middle initial', 'Last name', 'Course', 'Year / section', 'Email'));
    while ($student = $students->fetch_assoc()) {
        $values = array(
            $student['studnum'],
            $student['fname'],
            $student['minitial'],
            $student['lname'],
            $student['course'],
            $student['yearlvl'],
            $student['emailaddress'],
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
    $stmt->close();
    exit;
}

app_page_start('Student records', 'admin', 'students');
?>
<section class="card">
    <div class="section-heading"><div><h2>Student directory</h2><p class="muted">Search student records, import a roster, or add an account.</p></div><div class="action-row"><a class="secondary-button" href="import-students.php">Import CSV</a><a class="secondary-button" href="userreg.php?export=csv">Export CSV</a><a class="button" href="addnewuser.php">Add student</a></div></div>
    <form method="get" class="filter-form">
        <label for="q">Search</label><input id="q" name="q" value="<?php echo app_escape($search); ?>" placeholder="Student number, name, or course">
        <button type="submit">Search</button>
    </form>
    <div class="table-wrap">
        <table><thead><tr><th>Student number</th><th>Name</th><th>Course</th><th>Year / section</th><th>Email</th><th>Actions</th></tr></thead><tbody>
            <?php if ($students->num_rows === 0): ?><tr><td colspan="6">No students matched that search.</td></tr>
            <?php else: while ($student = $students->fetch_assoc()): ?>
                <tr><td><?php echo app_escape($student['studnum']); ?></td><td><?php echo app_escape(trim($student['fname'] . ' ' . $student['minitial'] . ' ' . $student['lname'])); ?></td>
                    <td><?php echo app_escape(strtoupper($student['course'])); ?></td><td><?php echo app_escape($student['yearlvl']); ?></td><td><?php echo app_escape($student['emailaddress']); ?></td>
                    <td><a class="small-button" href="editstudent.php?id=<?php echo (int) $student['ID']; ?>">Edit profile</a></td></tr>
            <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
