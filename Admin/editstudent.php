<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('students.manage');

$studentId = isset($_POST['student_id'])
    ? (int) $_POST['student_id']
    : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
if ($studentId < 1) {
    http_response_code(400);
    exit('A valid student record is required.');
}

$studentStmt = mysqli_prepare(
    $conn,
    'SELECT s.ID, s.accountID, s.studnum, s.fname, s.minitial, s.lname, s.address,
            s.contact, s.emailaddress, s.birthdate, s.course, s.yearlvl, s.gender,
            s.fathername, s.mothername, s.guardianname, s.birthplace, s.civilstatus,
            s.elemschool, s.dategradelem, s.hsschool, s.datehsgrad, s.lastgrad,
            s.datelastgrad, s.addresslastgrad, u.username, u.fullname
     FROM studenttbl s
     JOIN usertbl u ON u.ID = s.accountID
     WHERE s.ID = ? LIMIT 1'
);
if (!$studentStmt) {
    error_log('Could not prepare student profile lookup: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Student profile is currently unavailable.');
}
$studentStmt->bind_param('i', $studentId);
if (!$studentStmt->execute()) {
    error_log('Could not load student profile: ' . $studentStmt->error);
    http_response_code(500);
    exit('Student profile is currently unavailable.');
}
$student = $studentStmt->get_result()->fetch_assoc();
$studentStmt->close();
if (!$student) {
    http_response_code(404);
    exit('Student profile was not found.');
}

$fieldMap = array(
    'student_number' => 'studnum',
    'first_name' => 'fname',
    'middle_initial' => 'minitial',
    'last_name' => 'lname',
    'address' => 'address',
    'contact' => 'contact',
    'email' => 'emailaddress',
    'birthdate' => 'birthdate',
    'course' => 'course',
    'year_level' => 'yearlvl',
    'gender' => 'gender',
    'father_name' => 'fathername',
    'mother_name' => 'mothername',
    'guardian_name' => 'guardianname',
    'birthplace' => 'birthplace',
    'civil_status' => 'civilstatus',
    'elementary_school' => 'elemschool',
    'elementary_completion' => 'dategradelem',
    'high_school' => 'hsschool',
    'high_school_completion' => 'datehsgrad',
    'last_school' => 'lastgrad',
    'last_school_completion' => 'datelastgrad',
    'last_school_address' => 'addresslastgrad',
);
$values = array('username' => $student['username']);
foreach ($fieldMap as $formField => $column) {
    $values[$formField] = $student[$column];
}

$error = '';
$success = '';
if (isset($_POST['save_student'])) {
    app_verify_csrf();
    $values['username'] = trim(isset($_POST['username']) ? $_POST['username'] : '');
    foreach ($fieldMap as $formField => $unusedColumn) {
        $values[$formField] = trim(isset($_POST[$formField]) ? $_POST[$formField] : '');
    }

    $limits = array(
        'username' => 100,
        'student_number' => 30,
        'first_name' => 100,
        'middle_initial' => 100,
        'last_name' => 100,
        'address' => 500,
        'contact' => 32,
        'email' => 254,
        'birthdate' => 100,
        'course' => 100,
        'year_level' => 100,
        'gender' => 11,
        'father_name' => 100,
        'mother_name' => 100,
        'guardian_name' => 100,
        'birthplace' => 100,
        'civil_status' => 100,
        'elementary_school' => 100,
        'elementary_completion' => 100,
        'high_school' => 100,
        'high_school_completion' => 100,
        'last_school' => 100,
        'last_school_completion' => 100,
        'last_school_address' => 100,
    );
    $invalidLength = false;
    foreach ($limits as $field => $limit) {
        if (strlen($values[$field]) > $limit) {
            $invalidLength = true;
            break;
        }
    }
    $emailValid = $values['email'] === '' || filter_var($values['email'], FILTER_VALIDATE_EMAIL);
    $fullName = trim($values['first_name'] . ' ' . $values['middle_initial'] . ' ' . $values['last_name']);

    if ($values['username'] === '' || strlen($values['username']) < 3 ||
        $values['student_number'] === '' || $values['first_name'] === '' ||
        $values['last_name'] === '' || $values['course'] === '' ||
        $values['year_level'] === '' || !$emailValid || $invalidLength ||
        strlen($fullName) > 200) {
        $error = 'Complete required fields, use a valid email address, and check the field length limits.';
    } else {
        $accountId = (int) $student['accountID'];
        $usernameCheck = mysqli_prepare($conn, 'SELECT ID FROM usertbl WHERE username = ? AND ID <> ? LIMIT 1');
        if (!$usernameCheck) {
            error_log('Could not prepare student username check: ' . mysqli_error($conn));
            $error = 'Student account could not be updated. Please try again.';
        } else {
            $usernameCheck->bind_param('si', $values['username'], $accountId);
            if (!$usernameCheck->execute()) {
                error_log('Could not check student username: ' . $usernameCheck->error);
                $error = 'Student account could not be updated. Please try again.';
            } elseif ($usernameCheck->get_result()->num_rows > 0) {
                $error = 'That username is already in use.';
            }
            $usernameCheck->close();
        }

        if ($error === '') {
            $numberCheck = mysqli_prepare($conn, 'SELECT ID FROM studenttbl WHERE studnum = ? AND ID <> ? LIMIT 1');
            if (!$numberCheck) {
                error_log('Could not prepare student number check: ' . mysqli_error($conn));
                $error = 'Student profile could not be updated. Please try again.';
            } else {
                $numberCheck->bind_param('si', $values['student_number'], $studentId);
                if (!$numberCheck->execute()) {
                    error_log('Could not check student number: ' . $numberCheck->error);
                    $error = 'Student profile could not be updated. Please try again.';
                } elseif ($numberCheck->get_result()->num_rows > 0) {
                    $error = 'That student number is already in use.';
                }
                $numberCheck->close();
            }
        }

        if ($error === '') {
            $accountUpdate = mysqli_prepare($conn, 'UPDATE usertbl SET username = ?, fullname = ? WHERE ID = ?');
            $profileUpdate = mysqli_prepare(
                $conn,
                'UPDATE studenttbl SET studnum = ?, fname = ?, minitial = ?, lname = ?, address = ?,
                    contact = ?, emailaddress = ?, birthdate = ?, course = ?, yearlvl = ?, gender = ?,
                    fathername = ?, mothername = ?, guardianname = ?, birthplace = ?, civilstatus = ?,
                    elemschool = ?, dategradelem = ?, hsschool = ?, datehsgrad = ?, lastgrad = ?,
                    datelastgrad = ?, addresslastgrad = ? WHERE ID = ?'
            );
            if (!$accountUpdate || !$profileUpdate) {
                error_log('Could not prepare student profile updates: ' . mysqli_error($conn));
                $error = 'Student profile could not be updated. Please try again.';
                if ($accountUpdate) {
                    $accountUpdate->close();
                }
                if ($profileUpdate) {
                    $profileUpdate->close();
                }
            } else {
                $accountUpdate->bind_param('ssi', $values['username'], $fullName, $accountId);
                $profileUpdate->bind_param(
                    'sssssssssssssssssssssssi',
                    $values['student_number'],
                    $values['first_name'],
                    $values['middle_initial'],
                    $values['last_name'],
                    $values['address'],
                    $values['contact'],
                    $values['email'],
                    $values['birthdate'],
                    $values['course'],
                    $values['year_level'],
                    $values['gender'],
                    $values['father_name'],
                    $values['mother_name'],
                    $values['guardian_name'],
                    $values['birthplace'],
                    $values['civil_status'],
                    $values['elementary_school'],
                    $values['elementary_completion'],
                    $values['high_school'],
                    $values['high_school_completion'],
                    $values['last_school'],
                    $values['last_school_completion'],
                    $values['last_school_address'],
                    $studentId
                );

                if (!$accountUpdate->execute()) {
                    error_log('Could not update student account: ' . $accountUpdate->error);
                    $error = 'Student account could not be updated. Please try again.';
                } elseif (!$profileUpdate->execute()) {
                    error_log('Could not update student profile: ' . $profileUpdate->error);
                    $restore = mysqli_prepare($conn, 'UPDATE usertbl SET username = ?, fullname = ? WHERE ID = ?');
                    if ($restore) {
                        $restore->bind_param('ssi', $student['username'], $student['fullname'], $accountId);
                    }
                    if (!$restore || !$restore->execute()) {
                        error_log('Could not restore student account after profile update failure.');
                        $error = 'The profile update failed and account details could not be restored. Contact the administrator.';
                    } else {
                        $error = 'Student profile could not be updated; account changes were restored.';
                    }
                    if ($restore) {
                        $restore->close();
                    }
                } else {
                    try {
                        app_audit($conn, (int) $_SESSION['userID'], 'update', 'student', $studentId, $values['student_number']);
                        $success = 'Student account and profile updated.';
                    } catch (RuntimeException $exception) {
                        error_log('Student profile update audit failed: ' . $exception->getMessage());
                        $error = 'Changes were saved, but the audit log could not be recorded. Notify the administrator.';
                    }
                }
                $accountUpdate->close();
                $profileUpdate->close();
            }
        }
    }
}

app_page_start('Edit student profile', 'admin', 'students');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2><?php echo app_escape(trim($values['first_name'] . ' ' . $values['middle_initial'] . ' ' . $values['last_name'])); ?></h2>
    <p class="muted">Update the student's login username and profile. Tell the student if their username changes; password resets are handled separately through Account access.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <input type="hidden" name="student_id" value="<?php echo $studentId; ?>">
        <h3>Account</h3>
        <div class="form-grid">
            <label>Username<input name="username" required minlength="3" maxlength="100" value="<?php echo app_escape($values['username']); ?>"></label>
        </div>
        <h3>Student information</h3>
        <div class="form-grid">
            <label>Student number<input name="student_number" required maxlength="30" value="<?php echo app_escape($values['student_number']); ?>"></label>
            <label>First name<input name="first_name" required maxlength="100" value="<?php echo app_escape($values['first_name']); ?>"></label>
            <label>Middle initial<input name="middle_initial" maxlength="100" value="<?php echo app_escape($values['middle_initial']); ?>"></label>
            <label>Last name<input name="last_name" required maxlength="100" value="<?php echo app_escape($values['last_name']); ?>"></label>
            <label>Course / program<input name="course" required maxlength="100" value="<?php echo app_escape($values['course']); ?>"></label>
            <label>Year / section<input name="year_level" required maxlength="100" value="<?php echo app_escape($values['year_level']); ?>"></label>
            <label>Email<input type="email" name="email" maxlength="254" value="<?php echo app_escape($values['email']); ?>"></label>
            <label>Contact number<input name="contact" maxlength="32" value="<?php echo app_escape($values['contact']); ?>"></label>
            <label>Birth date<input name="birthdate" maxlength="100" value="<?php echo app_escape($values['birthdate']); ?>"></label>
            <label>Gender<input name="gender" maxlength="11" value="<?php echo app_escape($values['gender']); ?>"></label>
            <label>Civil status<input name="civil_status" maxlength="100" value="<?php echo app_escape($values['civil_status']); ?>"></label>
            <label>Birthplace<input name="birthplace" maxlength="100" value="<?php echo app_escape($values['birthplace']); ?>"></label>
            <label>Address<textarea name="address" maxlength="500"><?php echo app_escape($values['address']); ?></textarea></label>
            <label>Father's name<input name="father_name" maxlength="100" value="<?php echo app_escape($values['father_name']); ?>"></label>
            <label>Mother's name<input name="mother_name" maxlength="100" value="<?php echo app_escape($values['mother_name']); ?>"></label>
            <label>Guardian's name<input name="guardian_name" maxlength="100" value="<?php echo app_escape($values['guardian_name']); ?>"></label>
        </div>
        <h3>Education history</h3>
        <div class="form-grid">
            <label>Elementary school<input name="elementary_school" maxlength="100" value="<?php echo app_escape($values['elementary_school']); ?>"></label>
            <label>Elementary completion<input name="elementary_completion" maxlength="100" value="<?php echo app_escape($values['elementary_completion']); ?>"></label>
            <label>High school<input name="high_school" maxlength="100" value="<?php echo app_escape($values['high_school']); ?>"></label>
            <label>High school completion<input name="high_school_completion" maxlength="100" value="<?php echo app_escape($values['high_school_completion']); ?>"></label>
            <label>Last school attended<input name="last_school" maxlength="100" value="<?php echo app_escape($values['last_school']); ?>"></label>
            <label>Last school completion<input name="last_school_completion" maxlength="100" value="<?php echo app_escape($values['last_school_completion']); ?>"></label>
            <label>Last school address<input name="last_school_address" maxlength="100" value="<?php echo app_escape($values['last_school_address']); ?>"></label>
        </div>
        <div class="action-row"><button type="submit" name="save_student" value="1">Save changes</button><a class="secondary-button" href="userreg.php">Cancel</a></div>
    </form>
</section>
<?php app_page_end(); ?>
