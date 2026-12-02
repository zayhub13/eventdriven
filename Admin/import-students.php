<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('students.manage');

$headers = array('username', 'temporary_password', 'student_number', 'first_name', 'middle_initial', 'last_name', 'course', 'year_level', 'email', 'contact');
if (isset($_GET['template']) && $_GET['template'] === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student-import-template.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, $headers);
    fclose($output);
    exit;
}

$errors = array();
$importedCount = 0;
if (isset($_POST['import_csv'])) {
    app_verify_csrf();
    $upload = isset($_FILES['student_csv']) ? $_FILES['student_csv'] : null;
    if (!$upload || $upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
        $errors[] = 'Choose a CSV file to import.';
    } elseif ($upload['size'] < 1 || $upload['size'] > 2 * 1024 * 1024 ||
        strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv') {
        $errors[] = 'The import must be a CSV file no larger than 2 MB.';
    } else {
        $handle = fopen($upload['tmp_name'], 'rb');
        if (!$handle) {
            $errors[] = 'The uploaded CSV could not be read.';
        } else {
            $headerRow = fgetcsv($handle, 0, ',', '"', '\\');
            $normalizedHeaders = is_array($headerRow)
                ? array_map(function ($value) {
                    return strtolower(trim((string) $value));
                }, $headerRow)
                : array();
            if ($normalizedHeaders !== $headers) {
                $errors[] = 'CSV columns must match the downloaded template exactly and in order.';
            } else {
                $rows = array();
                $rowNumber = 1;
                $seenUsernames = array();
                $seenStudentNumbers = array();
                while (($cells = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                    $rowNumber++;
                    if (count($cells) === 1 && trim((string) $cells[0]) === '') {
                        continue;
                    }
                    if ($rowNumber > 501) {
                        $errors[] = 'The file exceeds the 500-student limit.';
                        break;
                    }
                    if (count($cells) !== count($headers)) {
                        $errors[] = 'Row ' . $rowNumber . ' must contain exactly ' . count($headers) . ' columns.';
                        continue;
                    }
                    $row = array();
                    foreach ($headers as $index => $key) {
                        $row[$key] = isset($cells[$index]) ? (string) $cells[$index] : '';
                    }
                    foreach ($row as $key => $value) {
                        if ($key !== 'temporary_password') {
                            $row[$key] = trim($value);
                        }
                    }
                    $rowErrors = array();
                    if (strlen($row['username']) < 3 || strlen($row['username']) > 100) {
                        $rowErrors[] = 'username must be 3–100 characters';
                    }
                    if (strlen($row['temporary_password']) < 12 || strlen($row['temporary_password']) > 255) {
                        $rowErrors[] = 'temporary password must be 12–255 characters';
                    }
                    if ($row['student_number'] === '' || strlen($row['student_number']) > 30) {
                        $rowErrors[] = 'student number is required and must be at most 30 characters';
                    }
                    if ($row['first_name'] === '' || strlen($row['first_name']) > 100 ||
                        $row['last_name'] === '' || strlen($row['last_name']) > 100) {
                        $rowErrors[] = 'first and last name are required and must be at most 100 characters';
                    }
                    if (strlen($row['middle_initial']) > 100 || $row['course'] === '' || strlen($row['course']) > 100 ||
                        $row['year_level'] === '' || strlen($row['year_level']) > 100 ||
                        strlen($row['contact']) > 32 || strlen($row['email']) > 254) {
                        $rowErrors[] = 'course, year, contact, or email exceeds the allowed length or is missing';
                    }
                    if ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                        $rowErrors[] = 'email address is invalid';
                    }
                    $usernameKey = strtolower($row['username']);
                    $studentNumberKey = strtolower($row['student_number']);
                    if (isset($seenUsernames[$usernameKey])) {
                        $rowErrors[] = 'username is duplicated in the file';
                    }
                    if (isset($seenStudentNumbers[$studentNumberKey])) {
                        $rowErrors[] = 'student number is duplicated in the file';
                    }
                    $seenUsernames[$usernameKey] = true;
                    $seenStudentNumbers[$studentNumberKey] = true;
                    if ($rowErrors) {
                        $errors[] = 'Row ' . $rowNumber . ': ' . implode('; ', $rowErrors) . '.';
                    }
                    $rows[] = $row;
                }

                if (!$rows && !$errors) {
                    $errors[] = 'The CSV contains no student rows.';
                }

                if (!$errors && $rows) {
                    $usernameCheck = mysqli_prepare($conn, 'SELECT ID FROM usertbl WHERE username = ? LIMIT 1');
                    $numberCheck = mysqli_prepare($conn, 'SELECT ID FROM studenttbl WHERE studnum = ? LIMIT 1');
                    if (!$usernameCheck || !$numberCheck) {
                        error_log('Could not prepare CSV duplicate checks: ' . mysqli_error($conn));
                        $errors[] = 'The roster could not be validated. Please try again.';
                    } else {
                        foreach ($rows as $index => $row) {
                            $line = $index + 2;
                            $usernameCheck->bind_param('s', $row['username']);
                            $numberCheck->bind_param('s', $row['student_number']);
                            if (!$usernameCheck->execute() || !$numberCheck->execute()) {
                                error_log('Could not check CSV roster duplicates.');
                                $errors[] = 'The roster could not be validated. Please try again.';
                                break;
                            }
                            if ($usernameCheck->get_result()->num_rows > 0) {
                                $errors[] = 'Row ' . $line . ': username already exists.';
                            }
                            if ($numberCheck->get_result()->num_rows > 0) {
                                $errors[] = 'Row ' . $line . ': student number already exists.';
                            }
                        }
                        $usernameCheck->close();
                        $numberCheck->close();
                    }
                }

                if (!$errors && $rows) {
                    $userInsert = mysqli_prepare(
                        $conn,
                        "INSERT INTO usertbl (username, password, fullname, user_type, must_change_password)
                         VALUES (?, ?, ?, 'student', 1)"
                    );
                    $studentInsert = mysqli_prepare(
                        $conn,
                        'INSERT INTO studenttbl
                         (accountID, studnum, fname, minitial, lname, address, contact, emailaddress, birthdate, course, yearlvl, gender, fathername, mothername, guardianname, birthplace, civilstatus, elemschool, dategradelem, hsschool, datehsgrad, lastgrad, datelastgrad, addresslastgrad)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    if (!$userInsert || !$studentInsert) {
                        error_log('Could not prepare CSV student inserts: ' . mysqli_error($conn));
                        $errors[] = 'The roster could not be imported. Please try again.';
                    } else {
                        mysqli_begin_transaction($conn);
                        $empty = '';
                        $gender = '';
                        $birthdate = '';
                        $civilStatus = '';
                        try {
                            foreach ($rows as $row) {
                                $passwordHash = password_hash($row['temporary_password'], PASSWORD_DEFAULT);
                                $fullName = trim($row['first_name'] . ' ' . $row['middle_initial'] . ' ' . $row['last_name']);
                                $userInsert->bind_param('sss', $row['username'], $passwordHash, $fullName);
                                if (!$userInsert->execute()) {
                                    error_log('Could not import student login: ' . $userInsert->error);
                                    throw new RuntimeException('Student accounts could not be imported.');
                                }
                                $accountId = (string) mysqli_insert_id($conn);
                                $studentInsert->bind_param(
                                    'ssssssssssssssssssssssss',
                                    $accountId,
                                    $row['student_number'],
                                    $row['first_name'],
                                    $row['middle_initial'],
                                    $row['last_name'],
                                    $empty,
                                    $row['contact'],
                                    $row['email'],
                                    $birthdate,
                                    $row['course'],
                                    $row['year_level'],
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
                                    error_log('Could not import student profile: ' . $studentInsert->error);
                                    throw new RuntimeException('Student records could not be imported.');
                                }
                                app_audit($conn, (int) $_SESSION['userID'], 'import', 'student', (int) mysqli_insert_id($conn), $row['student_number']);
                                $importedCount++;
                            }
                            if (!mysqli_commit($conn)) {
                                throw new RuntimeException('Could not commit student roster import.');
                            }
                        } catch (RuntimeException $exception) {
                            mysqli_rollback($conn);
                            error_log('Student CSV import failed: ' . $exception->getMessage());
                            $errors[] = 'The roster was not imported. Check for duplicate data and try again.';
                            $importedCount = 0;
                        }
                        $userInsert->close();
                        $studentInsert->close();
                    }
                }
            }
            fclose($handle);
        }
    }
}

app_page_start('Import student roster', 'admin', 'students');
?>
<?php if ($importedCount > 0): ?><p class="notice-success" role="status"><?php echo (int) $importedCount; ?> student accounts imported. Each account must change its temporary password at first sign-in.</p><?php endif; ?>
<?php foreach ($errors as $error): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endforeach; ?>
<section class="card">
    <h2>Import student accounts</h2>
    <p>Upload a CSV with the exact template columns. Imports are all-or-nothing, limited to 500 students and 2 MB. Temporary passwords are hashed and never exported.</p>
    <p><a class="secondary-button" href="import-students.php?template=1">Download CSV template</a></p>
    <form method="post" enctype="multipart/form-data" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <label>Student CSV<input type="file" name="student_csv" required accept=".csv,text/csv"></label>
        <div class="action-row"><button type="submit" name="import_csv" value="1">Validate and import</button><a class="secondary-button" href="userreg.php">Cancel</a></div>
    </form>
</section>
<?php app_page_end(); ?>
