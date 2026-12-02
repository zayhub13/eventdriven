<?php
require_once __DIR__ . '/includes/app.php';

$submitted = isset($_POST['request_reset']);
$error = '';
if ($submitted) {
    app_verify_csrf();
    $username = trim(isset($_POST['username']) ? (string) $_POST['username'] : '');
    if (strlen($username) >= 3 && strlen($username) <= 100) {
        $lookup = mysqli_prepare(
            $conn,
            "SELECT ID FROM usertbl WHERE username = ? AND user_type IN ('student', 'staff', 'admin') LIMIT 1"
        );
        if (!$lookup) {
            error_log('Could not prepare password reset request lookup: ' . mysqli_error($conn));
            http_response_code(500);
            exit('Password reset is temporarily unavailable.');
        }
        $lookup->bind_param('s', $username);
        if (!$lookup->execute()) {
            error_log('Could not execute password reset request lookup: ' . $lookup->error);
            $lookup->close();
            http_response_code(500);
            exit('Password reset is temporarily unavailable.');
        }
        $account = $lookup->get_result()->fetch_assoc();
        $lookup->close();

        if ($account) {
            $userId = (int) $account['ID'];
            $recent = mysqli_prepare(
                $conn,
                "SELECT id FROM portal_password_reset_requests
                 WHERE user_id = ? AND status = 'pending'
                   AND requested_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
                 LIMIT 1"
            );
            if (!$recent) {
                error_log('Could not prepare password reset rate limit: ' . mysqli_error($conn));
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $recent->bind_param('i', $userId);
            if (!$recent->execute()) {
                error_log('Could not check recent password reset requests: ' . $recent->error);
                $recent->close();
                http_response_code(500);
                exit('Password reset is temporarily unavailable.');
            }
            $alreadyRequested = $recent->get_result()->num_rows > 0;
            $recent->close();

            if (!$alreadyRequested) {
                $request = mysqli_prepare(
                    $conn,
                    "INSERT INTO portal_password_reset_requests (user_id, status, requested_at)
                     VALUES (?, 'pending', NOW())"
                );
                if (!$request) {
                    error_log('Could not prepare password reset request insert: ' . mysqli_error($conn));
                    http_response_code(500);
                    exit('Password reset is temporarily unavailable.');
                }
                $request->bind_param('i', $userId);
                if (!$request->execute()) {
                    error_log('Could not save password reset request: ' . $request->error);
                    $request->close();
                    http_response_code(500);
                    exit('Password reset is temporarily unavailable.');
                }
                $request->close();
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Password help | <?php echo app_escape(app_brand_name()); ?></title>
    <link href="style.css" rel="stylesheet" type="text/css">
</head>
<body class="login-page">
<main class="login-layout">
    <section class="login-visual">
        <div class="login-brand"><img src="assets/images/transylvania-logo.png" alt="<?php echo app_escape(app_brand_name()); ?> crest and wordmark"></div>
        <div class="login-message"><p class="login-motto">Account assistance</p><h1>Secure access, with help.</h1><p>Reset requests are reviewed by the registrar before a one-time link is issued.</p></div>
        <p class="login-footnote"><?php echo app_escape(app_brand_name()); ?> · Online enrollment</p>
    </section>
    <section class="loginForm" aria-labelledby="reset-heading">
        <p class="eyebrow">Account recovery</p>
        <h2 id="reset-heading">Request a reset link</h2>
        <?php if ($submitted): ?>
            <p class="notice-success" role="status">If the account exists, your request has been recorded. Contact the registrar through an official channel to receive the one-time reset link.</p>
        <?php else: ?>
            <p class="login-instruction">Enter your username. The response is the same whether or not an account is found.</p>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                <label for="username">Username</label>
                <input id="username" type="text" class="text" name="username" minlength="3" maxlength="100" required autocomplete="username">
                <input type="submit" name="request_reset" value="Request reset" class="btn">
            </form>
        <?php endif; ?>
        <p class="login-help"><a href="index.php">Back to sign in</a></p>
    </section>
</main>
</body>
</html>
