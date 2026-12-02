<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('students.manage');

$error = '';
$success = '';
$values = array(
    'username' => '',
    'student_number' => '',
    'first_name' => '',
    'middle_initial' => '',
    'last_name' => '',
    'course' => '',
    'year_level' => '',
    'email' => '',
    'contact' => '',
);

if (isset($_POST['create_student'])) {
    app_verify_csrf();
    foreach ($values as $key => $unused) {
        $values[$key] = trim(isset($_POST[$key]) ? $_POST[$key] : '');
    }
    $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
    $confirmPassword = isset($_POST['confirm_password']) ? (string) $_POST['confirm_password'] : '';
    $emailValid = $values['email'] === '' || filter_var($values['email'], FILTER_VALIDATE_EMAIL);

    if (strlen($values['username']) < 3 || strlen($values['username']) > 100 ||
        $values['student_number'] === '' || strlen($values['student_number']) > 30 ||
        $values['first_name'] === '' || $values['last_name'] === '' ||
        $values['course'] === '' || $values['year_level'] === '' ||
        strlen($password) < 12 || !hash_equals($password, $confirmPassword) || !$emailValid) {
        $error = 'Complete the required fields, use a valid email address, and choose a password of at least 12 characters.';
    } else {
        $duplicate = mysqli_prepare($conn, 'SELECT ID FROM usertbl WHERE username = ? LIMIT 1');
        if (!$duplicate) {
            error_log('Could not prepare username uniqueness check: ' . mysqli_error($conn));
            $error = 'Student account could not be created. Please try again.';
        } else {
            $duplicate->bind_param('s', $values['username']);
            $duplicate->execute();
            $usernameExists = $duplicate->get_result()->num_rows > 0;
            $duplicate->close();
            $studentDuplicate = mysqli_prepare($conn, 'SELECT ID FROM studenttbl WHERE studnum = ? LIMIT 1');
            if (!$studentDuplicate) {
                error_log('Could not prepare student number uniqueness check: ' . mysqli_error($conn));
                $error = 'Student account could not be created. Please try again.';
            } else {
                $studentDuplicate->bind_param('s', $values['student_number']);
                $studentDuplicate->execute();
                $studentNumberExists = $studentDuplicate->get_result()->num_rows > 0;
                $studentDuplicate->close();
                if ($usernameExists || $studentNumberExists) {
                    $error = $usernameExists ? 'That username is already in use.' : 'That student number is already in use.';
                }
            }
        }

        if ($error === '') {
            mysqli_begin_transaction($conn);
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $fullName = trim($values['first_name'] . ' ' . $values['middle_initial'] . ' ' . $values['last_name']);
            $accountInsert = mysqli_prepare(
                $conn,
                "INSERT INTO usertbl (username, password, fullname, user_type, must_change_password) VALUES (?, ?, ?, 'student', 1)"
            );
            if (!$accountInsert) {
                error_log('Could not prepare student account insert: ' . mysqli_error($conn));
                $error = 'Student account could not be created. Please try again.';
            } else {
                $accountInsert->bind_param('sss', $values['username'], $passwordHash, $fullName);
                if (!$accountInsert->execute()) {
                    error_log('Could not create student account: ' . $accountInsert->error);
                    $error = 'Student account could not be created. Check that the username is unique.';
                } else {
                    $accountId = (string) mysqli_insert_id($conn);
                }
                $accountInsert->close();
            }

            if ($error === '') {
                $studentInsert = mysqli_prepare(
                    $conn,
                    'INSERT INTO studenttbl
                    (accountID, studnum, fname, minitial, lname, address, contact, emailaddress, birthdate, course, yearlvl, gender, fathername, mothername, guardianname, birthplace, civilstatus, elemschool, dategradelem, hsschool, datehsgrad, lastgrad, datelastgrad, addresslastgrad)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                if (!$studentInsert) {
                    error_log('Could not prepare student profile insert: ' . mysqli_error($conn));
                    $error = 'Student profile could not be created. Please try again.';
                } else {
                    $empty = '';
                    $gender = '';
                    $birthdate = '';
                    $civilStatus = '';
                    $studentInsert->bind_param(
                        'ssssssssssssssssssssssss',
                        $accountId,
                        $values['student_number'],
                        $values['first_name'],
                        $values['middle_initial'],
                        $values['last_name'],
                        $empty,
                        $values['contact'],
                        $values['email'],
                        $birthdate,
                        $values['course'],
                        $values['year_level'],
                        $gender,
                        $empty,
                        $empty,
                        $empty,
                        $empty,
                        $civilStatus,
                        $empty,
                        $empty,
                        $empty,
                        $empty,
                        $empty,
                        $empty,
                        $empty
                    );
                    if (!$studentInsert->execute()) {
                        error_log('Could not create student profile: ' . $studentInsert->error);
                        $error = 'Student profile could not be created. Check that the student number is unique.';
                    } else {
                        $studentId = (int) mysqli_insert_id($conn);
                    }
                    $studentInsert->close();
                }
            }

            if ($error === '') {
                try {
                    app_audit($conn, (int) $_SESSION['userID'], 'create', 'student', $studentId, $values['student_number']);
                    if (!mysqli_commit($conn)) {
                        throw new RuntimeException('Could not commit student account.');
                    }
                    $success = 'Student account created. Share the temporary password securely with the student.';
                    foreach ($values as $key => $unused) {
                        $values[$key] = '';
                    }
                } catch (RuntimeException $exception) {
                    mysqli_rollback($conn);
                    error_log('Student account creation could not be completed: ' . $exception->getMessage());
                    $error = 'Student account could not be completed. Please try again.';
                }
            } else {
                mysqli_rollback($conn);
            }
        }
    }
}

app_page_start('Add student', 'admin', 'students');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Student account details</h2>
    <p>New accounts use a hashed password. Ask the student to change the temporary password after signing in.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <div class="form-grid">
            <label>Username<input name="username" required minlength="3" maxlength="100" value="<?php echo app_escape($values['username']); ?>"></label>
            <label>Temporary password<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>
            <label>Confirm password<input type="password" name="confirm_password" required minlength="12" autocomplete="new-password"></label>
            <label>Student number<input name="student_number" required maxlength="30" value="<?php echo app_escape($values['student_number']); ?>"></label>
            <label>First name<input name="first_name" required maxlength="100" value="<?php echo app_escape($values['first_name']); ?>"></label>
            <label>Middle initial<input name="middle_initial" maxlength="100" value="<?php echo app_escape($values['middle_initial']); ?>"></label>
            <label>Last name<input name="last_name" required maxlength="100" value="<?php echo app_escape($values['last_name']); ?>"></label>
            <label>Course code<input name="course" required maxlength="100" placeholder="bsit" value="<?php echo app_escape($values['course']); ?>"></label>
            <label>Year / section<input name="year_level" required maxlength="100" placeholder="1" value="<?php echo app_escape($values['year_level']); ?>"></label>
            <label>Email<input type="email" name="email" maxlength="254" value="<?php echo app_escape($values['email']); ?>"></label>
            <label>Contact number<input name="contact" maxlength="32" value="<?php echo app_escape($values['contact']); ?>"></label>
        </div>
        <div class="action-row"><button type="submit" name="create_student" value="1">Create student</button><a class="secondary-button" href="userreg.php">Cancel</a></div>
    </form>
</section>
<?php app_page_end(); ?>
