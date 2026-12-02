<?php
require_once __DIR__ . '/includes/app.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, max-age=0');
$token = isset($_POST['token']) ? (string) $_POST['token'] : (isset($_GET['token']) ? (string) $_GET['token'] : '');
$tokenValidFormat = preg_match('/\A[a-f0-9]{64}\z/i', $token) === 1;
$error = '';
$success = false;

if (isset($_POST['reset_password'])) {
    app_verify_csrf();
    $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
    $confirmation = isset($_POST['confirm_password']) ? (string) $_POST['confirm_password'] : '';
    if (!$tokenValidFormat) {
        $error = 'This reset link is invalid or has expired. Ask the registrar for a new one.';
    } elseif (strlen($password) < 12 || !hash_equals($password, $confirmation)) {
        $error = 'Choose a matching password of at least 12 characters.';
    } else {
        $tokenHash = hash('sha256', $token);
        mysqli_begin_transaction($conn);
        $lookup = mysqli_prepare(
            $conn,
            'SELECT id, user_id FROM portal_password_reset_tokens
             WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
             LIMIT 1 FOR UPDATE'
        );
        if (!$lookup) {
            mysqli_rollback($conn);
            error_log('Could not prepare reset token lookup: ' . mysqli_error($conn));
            http_response_code(500);
            exit('Password reset is temporarily unavailable.');
        }
        $lookup->bind_param('s', $tokenHash);
        if (!$lookup->execute()) {
            mysqli_rollback($conn);
            error_log('Could not execute reset token lookup: ' . $lookup->error);
            $lookup->close();
            http_response_code(500);
            exit('Password reset is temporarily unavailable.');
        }
        $reset = $lookup->get_result()->fetch_assoc();
        $lookup->close();

        if (!$reset) {
            mysqli_rollback($conn);
            $error = 'This reset link is invalid or has expired. Ask the registrar for a new one.';
        } else {
            $userId = (int) $reset['user_id'];
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $update = mysqli_prepare(
                $conn,
                'UPDATE usertbl SET password = ?, must_change_password = 0 WHERE ID = ?'
            );
            if (!$update) {
                mysqli_rollback($conn);
                error_log('Could not prepare password reset update: ' . mysqli_error($conn));
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $update->bind_param('si', $passwordHash, $userId);
            if (!$update->execute() || $update->affected_rows !== 1) {
                mysqli_rollback($conn);
                error_log('Could not save password reset: ' . $update->error);
                $update->close();
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $update->close();

            $consume = mysqli_prepare(
                $conn,
                'UPDATE portal_password_reset_tokens SET used_at = NOW()
                 WHERE user_id = ? AND used_at IS NULL'
            );
            if (!$consume) {
                mysqli_rollback($conn);
                error_log('Could not prepare reset token consumption: ' . mysqli_error($conn));
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $consume->bind_param('i', $userId);
            if (!$consume->execute()) {
                mysqli_rollback($conn);
                error_log('Could not consume reset tokens: ' . $consume->error);
                $consume->close();
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $consume->close();

            if (!mysqli_commit($conn)) {
                mysqli_rollback($conn);
                error_log('Could not commit password reset: ' . mysqli_error($conn));
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $resettingCurrentSession = isset($_SESSION['userID']) && (int) $_SESSION['userID'] === $userId;
            if ($resettingCurrentSession) {
                $_SESSION = array();
                session_regenerate_id(true);
            } elseif (empty($_SESSION['logcheck'])) {
                $_SESSION = array();
            }
            if ($resettingCurrentSession || empty($_SESSION['logcheck'])) {
                $_SESSION['password_reset_success'] = true;
            }
            header('Location: index.php');
            exit;
        }
    }
}

$accountAvailable = false;
if ($tokenValidFormat) {
    $tokenHash = hash('sha256', $token);
    $check = mysqli_prepare(
        $conn,
        'SELECT id FROM portal_password_reset_tokens
         WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1'
    );
    if (!$check) {
        error_log('Could not prepare reset link validation: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Password reset is temporarily unavailable.');
    }
    $check->bind_param('s', $tokenHash);
    if (!$check->execute()) {
        error_log('Could not validate reset link: ' . $check->error);
        $check->close();
        http_response_code(500);
        exit('Password reset is temporarily unavailable.');
    }
    $accountAvailable = $check->get_result()->num_rows === 1;
    $check->close();
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Set password | <?php echo app_escape(app_brand_name()); ?></title>
    <link href="style.css" rel="stylesheet" type="text/css">
</head>
<body class="login-page">
<main class="login-layout">
    <section class="login-visual">
        <div class="login-brand"><img src="assets/images/transylvania-logo.png" alt="<?php echo app_escape(app_brand_name()); ?> crest and wordmark"></div>
        <div class="login-message"><p class="login-motto">Account assistance</p><h1>Choose a new password.</h1><p>This one-time link can be used once and expires after one hour.</p></div>
        <p class="login-footnote"><?php echo app_escape(app_brand_name()); ?> · Online enrollment</p>
    </section>
    <section class="loginForm" aria-labelledby="reset-heading">
        <p class="eyebrow">Account recovery</p>
        <h2 id="reset-heading">Set a new password</h2>
        <?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
        <?php if (!$accountAvailable): ?>
            <p class="login-instruction">This reset link is invalid or has expired. Contact the registrar for a new one.</p>
        <?php else: ?>
            <p class="login-instruction">Use a unique password with at least 12 characters.</p>
            <form method="post" autocomplete="new-password">
                <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                <input type="hidden" name="token" value="<?php echo app_escape($token); ?>">
                <label for="password">New password</label>
                <input id="password" type="password" class="text" name="password" required minlength="12" autocomplete="new-password">
                <label for="confirm_password">Confirm new password</label>
                <input id="confirm_password" type="password" class="text" name="confirm_password" required minlength="12" autocomplete="new-password">
                <input type="submit" name="reset_password" value="Set password" class="btn">
            </form>
        <?php endif; ?>
        <p class="login-help"><a href="index.php">Back to sign in</a></p>
    </section>
</main>
</body>
</html>
