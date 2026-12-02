<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('academic.manage');

$error = '';
$success = '';
$schoolYear = '';
$semester = '';
$opensAt = '';
$closesAt = '';
$addDropUntil = '';
$tuitionPerUnit = '0.00';
$entranceFee = '0.00';
$internetFee = '0.00';
$miscellaneousFee = '0.00';
$labFee = '0.00';
$tutorialFee = '0.00';
$status = 'draft';

if (isset($_POST['save_term'])) {
    app_verify_csrf();
    $termId = isset($_POST['term_id']) ? (int) $_POST['term_id'] : 0;
    $schoolYear = trim(isset($_POST['school_year']) ? $_POST['school_year'] : '');
    $semester = trim(isset($_POST['semester']) ? $_POST['semester'] : '');
    $opensAt = trim(isset($_POST['opens_at']) ? $_POST['opens_at'] : '');
    $closesAt = trim(isset($_POST['closes_at']) ? $_POST['closes_at'] : '');
    $addDropUntil = trim(isset($_POST['add_drop_until']) ? $_POST['add_drop_until'] : '');
    $opensAt = str_replace('T', ' ', $opensAt);
    $closesAt = str_replace('T', ' ', $closesAt);
    $addDropUntil = str_replace('T', ' ', $addDropUntil);
    $tuitionPerUnit = trim(isset($_POST['tuition_per_unit']) ? $_POST['tuition_per_unit'] : '');
    $entranceFee = trim(isset($_POST['entrance_fee']) ? $_POST['entrance_fee'] : '');
    $internetFee = trim(isset($_POST['internet_fee']) ? $_POST['internet_fee'] : '');
    $miscellaneousFee = trim(isset($_POST['miscellaneous_fee']) ? $_POST['miscellaneous_fee'] : '');
    $labFee = trim(isset($_POST['lab_fee']) ? $_POST['lab_fee'] : '');
    $tutorialFee = trim(isset($_POST['tutorial_fee']) ? $_POST['tutorial_fee'] : '');
    $status = isset($_POST['status']) ? $_POST['status'] : 'draft';

    $fees = array($tuitionPerUnit, $entranceFee, $internetFee, $miscellaneousFee, $labFee, $tutorialFee);
    $opensTimestamp = strtotime($opensAt);
    $closesTimestamp = strtotime($closesAt);
    $addDropTimestamp = $addDropUntil === '' ? false : strtotime($addDropUntil);
    $datesValid = $opensAt !== '' && $closesAt !== '' && $opensTimestamp !== false &&
        $closesTimestamp !== false && $closesTimestamp > $opensTimestamp;
    $addDropValid = $addDropUntil === '' ||
        $addDropTimestamp !== false && $closesTimestamp !== false &&
        $addDropTimestamp >= $closesTimestamp;
    $feesValid = true;
    foreach ($fees as $fee) {
        if (!is_numeric($fee) || (float) $fee < 0) {
            $feesValid = false;
        }
    }

    if ($schoolYear === '' || $semester === '' || !$datesValid || !$addDropValid || !$feesValid ||
        !in_array($status, array('draft', 'open', 'closed'), true)) {
        $error = 'Enter a school year, semester, valid enrollment dates, an add/drop deadline at or after enrollment closes, and non-negative fees.';
    } else {
        $openConflict = false;
        if ($status === 'open') {
            if ($termId > 0) {
                $conflict = mysqli_prepare($conn, "SELECT id FROM academic_terms WHERE status = 'open' AND id <> ? LIMIT 1");
            } else {
                $conflict = mysqli_prepare($conn, "SELECT id FROM academic_terms WHERE status = 'open' LIMIT 1");
            }
            if (!$conflict) {
                error_log('Could not prepare active term check: ' . mysqli_error($conn));
                $error = 'The term could not be saved. Please try again.';
            } else {
                if ($termId > 0) {
                    $conflict->bind_param('i', $termId);
                }
                $conflict->execute();
                $conflictResult = $conflict->get_result();
                $openConflict = $conflictResult && $conflictResult->num_rows > 0;
                $conflict->close();
                if ($openConflict) {
                    $error = 'Close the currently open term before opening another one.';
                }
            }
        }

        if ($error === '') {
            if ($termId > 0) {
                $stmt = mysqli_prepare(
                    $conn,
                    'UPDATE academic_terms SET school_year = ?, semester = ?, opens_at = ?, closes_at = ?, add_drop_until = ?, tuition_per_unit = ?, entrance_fee = ?, internet_fee = ?, miscellaneous_fee = ?, lab_fee = ?, tutorial_fee = ?, status = ? WHERE id = ?'
                );
                if ($stmt) {
                    $tuitionValue = (float) $tuitionPerUnit;
                    $entranceValue = (float) $entranceFee;
                    $internetValue = (float) $internetFee;
                    $miscValue = (float) $miscellaneousFee;
                    $labValue = (float) $labFee;
                    $tutorialValue = (float) $tutorialFee;
                    $stmt->bind_param('sssssddddddsi', $schoolYear, $semester, $opensAt, $closesAt, $addDropUntil, $tuitionValue, $entranceValue, $internetValue, $miscValue, $labValue, $tutorialValue, $status, $termId);
                }
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    'INSERT INTO academic_terms (school_year, semester, opens_at, closes_at, add_drop_until, tuition_per_unit, entrance_fee, internet_fee, miscellaneous_fee, lab_fee, tutorial_fee, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
                );
                if ($stmt) {
                    $tuitionValue = (float) $tuitionPerUnit;
                    $entranceValue = (float) $entranceFee;
                    $internetValue = (float) $internetFee;
                    $miscValue = (float) $miscellaneousFee;
                    $labValue = (float) $labFee;
                    $tutorialValue = (float) $tutorialFee;
                    $actorId = (int) $_SESSION['userID'];
                    $stmt->bind_param('sssssddddddsi', $schoolYear, $semester, $opensAt, $closesAt, $addDropUntil, $tuitionValue, $entranceValue, $internetValue, $miscValue, $labValue, $tutorialValue, $status, $actorId);
                }
            }

            if (!$stmt) {
                error_log('Could not prepare term save: ' . mysqli_error($conn));
                $error = 'The term could not be saved. Please try again.';
            } elseif (!$stmt->execute()) {
                error_log('Could not save term: ' . $stmt->error);
                $error = 'The term could not be saved. Check that the year and semester are not already listed.';
                $stmt->close();
            } else {
                $termId = $termId > 0 ? $termId : mysqli_insert_id($conn);
                $stmt->close();
                app_audit($conn, (int) $_SESSION['userID'], 'save', 'academic_term', $termId, $schoolYear . ' ' . $semester);
                $success = 'Academic term saved.';
            }
        }
    }
}

$termsResult = mysqli_query($conn, 'SELECT * FROM academic_terms ORDER BY id DESC');
if (!$termsResult) {
    error_log('Could not load academic terms: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Academic terms are currently unavailable.');
}

app_page_start('Academic terms & fees', 'admin', 'terms');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>

<section class="card">
    <h2>Create or update a term</h2>
    <p class="muted">Set the enrollment window and fees here. Only one term can be open at a time.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <div class="form-grid">
            <label>School year<input name="school_year" required maxlength="20" placeholder="2026-2027" value="<?php echo app_escape($schoolYear); ?>"></label>
            <label>Semester<select name="semester" required>
                <option value="1st Semester" <?php echo $semester === '1st Semester' ? 'selected' : ''; ?>>1st Semester</option>
                <option value="2nd Semester" <?php echo $semester === '2nd Semester' ? 'selected' : ''; ?>>2nd Semester</option>
                <option value="Summer" <?php echo $semester === 'Summer' ? 'selected' : ''; ?>>Summer</option>
            </select></label>
            <label>Enrollment opens<input type="datetime-local" name="opens_at" required value="<?php echo app_escape(str_replace(' ', 'T', $opensAt)); ?>"></label>
            <label>Enrollment closes<input type="datetime-local" name="closes_at" required value="<?php echo app_escape(str_replace(' ', 'T', $closesAt)); ?>"></label>
            <label>Add/drop deadline (optional)<input type="datetime-local" name="add_drop_until" value="<?php echo app_escape(str_replace(' ', 'T', $addDropUntil)); ?>"></label>
            <label>Tuition per unit<input type="number" min="0" step="0.01" name="tuition_per_unit" required value="<?php echo app_escape($tuitionPerUnit); ?>"></label>
            <label>Entrance fee<input type="number" min="0" step="0.01" name="entrance_fee" required value="<?php echo app_escape($entranceFee); ?>"></label>
            <label>Internet fee<input type="number" min="0" step="0.01" name="internet_fee" required value="<?php echo app_escape($internetFee); ?>"></label>
            <label>Miscellaneous fee<input type="number" min="0" step="0.01" name="miscellaneous_fee" required value="<?php echo app_escape($miscellaneousFee); ?>"></label>
            <label>Lab fee<input type="number" min="0" step="0.01" name="lab_fee" required value="<?php echo app_escape($labFee); ?>"></label>
            <label>Tutorial fee<input type="number" min="0" step="0.01" name="tutorial_fee" required value="<?php echo app_escape($tutorialFee); ?>"></label>
            <label>Term status<select name="status">
                <option value="draft" <?php echo $status === 'draft' ? 'selected' : ''; ?>>Draft</option>
                <option value="open" <?php echo $status === 'open' ? 'selected' : ''; ?>>Open for enrollment</option>
                <option value="closed" <?php echo $status === 'closed' ? 'selected' : ''; ?>>Closed</option>
            </select></label>
        </div>
        <div class="action-row"><button type="submit" name="save_term" value="1">Save term</button></div>
    </form>
</section>

<section class="card">
    <h2>Configured terms</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>School year</th><th>Semester</th><th>Enrollment window</th><th>Add/drop deadline</th><th>Status</th><th>Unit fee</th><th>Action</th></tr></thead>
            <tbody>
            <?php while ($term = mysqli_fetch_assoc($termsResult)): ?>
                <tr>
                    <td><?php echo app_escape($term['school_year']); ?></td>
                    <td><?php echo app_escape($term['semester']); ?></td>
                    <td><?php echo app_escape($term['opens_at']); ?> – <?php echo app_escape($term['closes_at']); ?></td>
                    <td><?php echo app_escape($term['add_drop_until'] ? $term['add_drop_until'] : 'Not set'); ?></td>
                    <td><span class="status-badge is-<?php echo app_escape($term['status']); ?>"><?php echo app_escape($term['status']); ?></span></td>
                    <td><?php echo number_format((float) $term['tuition_per_unit'], 2); ?></td>
                    <td><button type="button" class="secondary-button" onclick="fillTerm(this)" data-term="<?php echo app_escape(json_encode($term, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)); ?>">Edit</button></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</section>
<script>
function fillTerm(button) {
    var term = JSON.parse(button.getAttribute('data-term'));
    var form = document.querySelector('.portal-form');
    form.querySelector('[name="school_year"]').value = term.school_year;
    form.querySelector('[name="semester"]').value = term.semester;
    form.querySelector('[name="opens_at"]').value = term.opens_at.replace(' ', 'T').slice(0, 16);
    form.querySelector('[name="closes_at"]').value = term.closes_at.replace(' ', 'T').slice(0, 16);
    form.querySelector('[name="add_drop_until"]').value = term.add_drop_until ? term.add_drop_until.replace(' ', 'T').slice(0, 16) : '';
    form.querySelector('[name="tuition_per_unit"]').value = term.tuition_per_unit;
    form.querySelector('[name="entrance_fee"]').value = term.entrance_fee;
    form.querySelector('[name="internet_fee"]').value = term.internet_fee;
    form.querySelector('[name="miscellaneous_fee"]').value = term.miscellaneous_fee;
    form.querySelector('[name="lab_fee"]').value = term.lab_fee;
    form.querySelector('[name="tutorial_fee"]').value = term.tutorial_fee;
    form.querySelector('[name="status"]').value = term.status;
    var hidden = form.querySelector('[name="term_id"]');
    if (!hidden) {
        hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'term_id';
        form.appendChild(hidden);
    }
    hidden.value = term.id;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
</script>
<?php app_page_end(); ?>
