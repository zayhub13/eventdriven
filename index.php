<?php
require_once __DIR__ . '/includes/app.php';

if (isset($_SESSION['logcheck'], $_SESSION['type']) && $_SESSION['logcheck'] === 1) {
    if (!empty($_SESSION['must_change_password'])) {
        header('Location: ' . ($_SESSION['type'] === 'student' ? 'student/changepass.php' : 'Admin/changepass.php'));
    } else {
        header('Location: ' . ($_SESSION['type'] === 'student' ? 'student/studentindex.php' : 'Admin/adminindex.php'));
    }
    exit;
}

$loginError = '';
$resetSuccess = !empty($_SESSION['password_reset_success']);
unset($_SESSION['password_reset_success']);
if (isset($_POST['submit'])) {
    $username = trim(isset($_POST['username']) ? $_POST['username'] : '');
    $password = isset($_POST['password']) ? (string) $_POST['password'] : '';

    if ($username === '' || $password === '') {
        $loginError = 'Enter both your username and password.';
    } else {
        $stmt = mysqli_prepare($conn, 'SELECT ID, username, password, user_type, must_change_password FROM usertbl WHERE username = ? LIMIT 1');
        if (!$stmt) {
            error_log('Online enrollment login query could not be prepared: ' . mysqli_error($conn));
            http_response_code(500);
            exit('Login is temporarily unavailable. Please try again later.');
        }

        mysqli_stmt_bind_param($stmt, 's', $username);
        if (!mysqli_stmt_execute($stmt)) {
            error_log('Online enrollment login query failed: ' . mysqli_stmt_error($stmt));
            mysqli_stmt_close($stmt);
            http_response_code(500);
            exit('Login is temporarily unavailable. Please try again later.');
        }
        $result = mysqli_stmt_get_result($stmt);
        $account = $result ? mysqli_fetch_assoc($result) : null;
        mysqli_stmt_close($stmt);

        $validPassword = false;
        if ($account) {
            $storedPassword = (string) $account['password'];
            $validPassword = password_verify($password, $storedPassword);
            $isLegacyPassword = !$validPassword && hash_equals($storedPassword, $password);

            if ($isLegacyPassword) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                mysqli_begin_transaction($conn);
                $update = mysqli_prepare($conn, 'UPDATE usertbl SET password = ? WHERE ID = ?');
                if (!$update) {
                    mysqli_rollback($conn);
                    error_log('Online enrollment password migration query could not be prepared: ' . mysqli_error($conn));
                    http_response_code(500);
                    exit('Login is temporarily unavailable. Please try again later.');
                }
                mysqli_stmt_bind_param($update, 'si', $newHash, $account['ID']);
                if (!mysqli_stmt_execute($update)) {
                    mysqli_rollback($conn);
                    error_log('Could not upgrade legacy password hash: ' . mysqli_stmt_error($update));
                    mysqli_stmt_close($update);
                    http_response_code(500);
                    exit('Login is temporarily unavailable. Please try again later.');
                }
                mysqli_stmt_close($update);
                $verify = mysqli_prepare($conn, 'SELECT password FROM usertbl WHERE ID = ? LIMIT 1');
                if (!$verify) {
                    mysqli_rollback($conn);
                    error_log('Could not verify upgraded password hash: ' . mysqli_error($conn));
                    http_response_code(500);
                    exit('Login is temporarily unavailable. Please try again later.');
                }
                mysqli_stmt_bind_param($verify, 'i', $account['ID']);
                mysqli_stmt_execute($verify);
                $storedResult = mysqli_stmt_get_result($verify);
                $updatedPassword = $storedResult ? mysqli_fetch_assoc($storedResult) : null;
                mysqli_stmt_close($verify);
                if (!$updatedPassword || !password_verify($password, (string) $updatedPassword['password'])) {
                    mysqli_rollback($conn);
                    $loginError = 'The database needs its password-column upgrade before accounts can sign in. Ask the administrator to apply the enrollment portal migration.';
                } elseif (!mysqli_commit($conn)) {
                    mysqli_rollback($conn);
                    error_log('Could not commit legacy password upgrade: ' . mysqli_error($conn));
                    http_response_code(500);
                    exit('Login is temporarily unavailable. Please try again later.');
                } else {
                    $validPassword = true;
                }
            }
        }

        if ($account && $validPassword && in_array($account['user_type'], array('admin', 'student', 'staff'), true)) {
            $roles = array();
            if ($account['user_type'] === 'staff') {
                $roleStmt = mysqli_prepare($conn, 'SELECT role_name FROM portal_user_roles WHERE user_id = ?');
                if (!$roleStmt) {
                    error_log('Could not prepare staff role lookup: ' . mysqli_error($conn));
                    http_response_code(500);
                    exit('Login is temporarily unavailable. Please try again later.');
                }
                $roleStmt->bind_param('i', $account['ID']);
                if (!$roleStmt->execute()) {
                    error_log('Could not load staff account roles: ' . $roleStmt->error);
                    $roleStmt->close();
                    http_response_code(500);
                    exit('Login is temporarily unavailable. Please try again later.');
                }
                $roleResult = $roleStmt->get_result();
                while ($role = $roleResult->fetch_assoc()) {
                    if (in_array($role['role_name'], array('registrar', 'advisor'), true)) {
                        $roles[] = $role['role_name'];
                    }
                }
                $roleStmt->close();
                if (!$roles) {
                    $loginError = 'This staff account has no assigned access role. Contact an administrator.';
                }
            } else {
                $roles[] = $account['user_type'];
            }

            if ($roles) {
                session_regenerate_id(true);
                $_SESSION['username'] = $account['username'];
                $_SESSION['type'] = $account['user_type'] === 'staff' ? $roles[0] : $account['user_type'];
                $_SESSION['roles'] = $roles;
                $_SESSION['logcheck'] = 1;
                $_SESSION['userID'] = (int) $account['ID'];
                $_SESSION['must_change_password'] = (int) $account['must_change_password'] === 1;

                if ($_SESSION['must_change_password']) {
                    header('Location: ' . ($account['user_type'] === 'student' ? 'student/changepass.php' : 'Admin/changepass.php'));
                } else {
                    header('Location: ' . ($account['user_type'] === 'student' ? 'student/studentindex.php' : 'Admin/adminindex.php'));
                }
                exit;
            }
        }

        if ($loginError === '') {
            $loginError = 'We could not sign you in with those details. Please check and try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | <?php echo app_escape(app_brand_name()); ?></title>
    <link href="style.css" rel="stylesheet" type="text/css">
</head>
<body class="login-page">
<main class="login-layout">
    <section class="login-visual">
        <div class="login-brand">
            <img src="assets/images/transylvania-logo.png" alt="<?php echo app_escape(app_brand_name()); ?> crest and wordmark">
        </div>
        <div class="login-message">
            <p class="login-motto">Learn in Tenebris</p>
            <img class="heading-ornament" src="assets/images/heading-ornament.svg" alt="">
            <h1>Where every story begins.</h1>
            <p>A thoughtful, welcoming place to plan your studies and take the next step in your academic journey.</p>
        </div>
        <p class="login-footnote">Students · Advisers · Administration</p>
    </section>
    <section class="loginForm" aria-labelledby="login-heading">
        <p class="eyebrow">University portal</p>
        <h2 id="login-heading">Welcome back</h2>
        <p class="login-instruction">Sign in to continue to your secure enrollment space.</p>
        <?php if ($resetSuccess): ?><p class="notice-success" role="status">Your password has been updated. Sign in with your new password.</p><?php endif; ?>
        <?php if ($loginError !== ''): ?>
            <p class="form-error" role="alert"><?php echo htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8'); ?></p>
        <?php endif; ?>
        <form method="post" autocomplete="on">
            <label for="username">Username</label>
            <input id="username" type="text" class="text" required maxlength="100" name="username" autocomplete="username">
            <label for="password">Password</label>
            <input id="password" type="password" class="text" required name="password" autocomplete="current-password">
            <input type="submit" name="submit" value="Sign in" class="btn">
        </form>
        <p class="login-help">Need access? <a href="forgot-password.php">Request password help</a> or contact the registrar.</p>
    </section>
</main>
</body>
</html>
