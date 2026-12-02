<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('payments.manage');

$error = '';
$success = '';
if (isset($_POST['record_payment'])) {
    app_verify_csrf();
    $enrollmentId = isset($_POST['enrollment_id']) ? (int) $_POST['enrollment_id'] : 0;
    $amountInput = trim(isset($_POST['amount']) ? (string) $_POST['amount'] : '');
    $method = isset($_POST['payment_method']) ? (string) $_POST['payment_method'] : '';
    $externalReference = trim(isset($_POST['external_reference']) ? (string) $_POST['external_reference'] : '');
    $notes = trim(isset($_POST['notes']) ? (string) $_POST['notes'] : '');
    $paidAt = str_replace('T', ' ', trim(isset($_POST['paid_at']) ? (string) $_POST['paid_at'] : ''));
    $paidTimestamp = strtotime($paidAt);
    if ($enrollmentId < 1 || !is_numeric($amountInput) || (float) $amountInput <= 0 ||
        (float) $amountInput > 99999999.99 || !in_array($method, array('cash', 'bank_transfer', 'cheque', 'other'), true) ||
        strlen($externalReference) > 100 || strlen($notes) > 2000 ||
        $paidTimestamp === false || $paidTimestamp > time() + 300) {
        $error = 'Enter a valid approved enrollment, amount, payment method, reference, and payment date.';
    } else {
        $amount = round((float) $amountInput, 2);
        $actorId = (int) $_SESSION['userID'];
        $referenceCode = 'TU-PAY-' . strtoupper(bin2hex(random_bytes(6)));
        mysqli_begin_transaction($conn);
        $enrollment = mysqli_prepare(
            $conn,
            "SELECT e.id, e.student_id, e.total_fee, s.accountID
             FROM enrollment_records e JOIN studenttbl s ON s.ID = e.student_id
             WHERE e.id = ? AND e.status = 'approved' LIMIT 1 FOR UPDATE"
        );
        if (!$enrollment) {
            $error = 'The payment could not be recorded. Please try again.';
            error_log('Could not prepare payment enrollment lookup: ' . mysqli_error($conn));
        } else {
            $enrollment->bind_param('i', $enrollmentId);
            if (!$enrollment->execute()) {
                $error = 'The payment could not be recorded. Please try again.';
                error_log('Could not load payment enrollment: ' . $enrollment->error);
            } else {
                $enrollmentRow = $enrollment->get_result()->fetch_assoc();
            }
            $enrollment->close();
            if ($error === '' && !$enrollmentRow) {
                $error = 'Payments can only be recorded for an approved enrollment.';
            }
        }

        if ($error === '') {
            $paidLookup = mysqli_prepare(
                $conn,
                'SELECT COALESCE(SUM(amount), 0) AS paid_total
                 FROM portal_payments WHERE enrollment_id = ? AND voided_at IS NULL'
            );
            if (!$paidLookup) {
                $error = 'The payment could not be recorded. Please try again.';
                error_log('Could not prepare payment balance lookup: ' . mysqli_error($conn));
            } else {
                $paidLookup->bind_param('i', $enrollmentId);
                if (!$paidLookup->execute()) {
                    $error = 'The payment could not be recorded. Please try again.';
                    error_log('Could not calculate current payment balance: ' . $paidLookup->error);
                } else {
                    $paidTotal = (float) $paidLookup->get_result()->fetch_assoc()['paid_total'];
                    $balance = round((float) $enrollmentRow['total_fee'] - $paidTotal, 2);
                    if ($amount > $balance) {
                        $error = 'The amount exceeds the remaining balance of ' . number_format(max(0, $balance), 2) . '.';
                    }
                }
                $paidLookup->close();
            }
        }

        if ($error === '') {
            $insert = mysqli_prepare(
                $conn,
                'INSERT INTO portal_payments
                 (enrollment_id, reference_code, amount, payment_method, external_reference, notes, paid_at, recorded_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            if (!$insert) {
                $error = 'The payment could not be recorded. Please try again.';
                error_log('Could not prepare payment record insert: ' . mysqli_error($conn));
            } else {
                $insert->bind_param('isdssssi', $enrollmentId, $referenceCode, $amount, $method, $externalReference, $notes, $paidAt, $actorId);
                if (!$insert->execute()) {
                    $error = 'The payment could not be recorded. Please try again.';
                    error_log('Could not save payment record: ' . $insert->error);
                }
                $paymentId = (int) $insert->insert_id;
                $insert->close();
            }
        }

        if ($error === '') {
            try {
                app_notify(
                    $conn,
                    (int) $enrollmentRow['accountID'],
                    'Payment recorded',
                    'A payment of ' . number_format($amount, 2) . ' was recorded for your enrollment. Receipt ' . $referenceCode . '.',
                    'fees.php'
                );
                app_audit($conn, $actorId, 'record', 'payment', $paymentId, $referenceCode);
                if (!mysqli_commit($conn)) {
                    throw new RuntimeException('Could not commit payment record.');
                }
                $success = 'Payment recorded. Receipt reference: ' . $referenceCode . '.';
            } catch (RuntimeException $exception) {
                mysqli_rollback($conn);
                error_log('Could not finish payment record: ' . $exception->getMessage());
                $error = 'The payment could not be recorded. Please try again.';
            }
        } else {
            mysqli_rollback($conn);
        }
    }
}

if (isset($_POST['void_payment'])) {
    app_verify_csrf();
    $paymentId = isset($_POST['payment_id']) ? (int) $_POST['payment_id'] : 0;
    $voidReason = trim(isset($_POST['void_reason']) ? (string) $_POST['void_reason'] : '');
    if ($paymentId < 1 || $voidReason === '' || strlen($voidReason) > 255) {
        $error = 'Enter a reason to void this payment.';
    } else {
        mysqli_begin_transaction($conn);
        $lookup = mysqli_prepare(
            $conn,
            'SELECT p.enrollment_id, s.accountID, p.reference_code
             FROM portal_payments p
             JOIN enrollment_records e ON e.id = p.enrollment_id
             JOIN studenttbl s ON s.ID = e.student_id
             WHERE p.id = ? AND p.voided_at IS NULL LIMIT 1 FOR UPDATE'
        );
        if (!$lookup) {
            $error = 'The payment could not be voided. Please try again.';
            error_log('Could not prepare payment void lookup: ' . mysqli_error($conn));
        } else {
            $lookup->bind_param('i', $paymentId);
            if (!$lookup->execute()) {
                $error = 'The payment could not be voided. Please try again.';
                error_log('Could not load payment for voiding: ' . $lookup->error);
            } else {
                $payment = $lookup->get_result()->fetch_assoc();
            }
            $lookup->close();
            if ($error === '' && !$payment) {
                $error = 'The payment is already void or was not found.';
            }
        }
        if ($error === '') {
            $actorId = (int) $_SESSION['userID'];
            $void = mysqli_prepare(
                $conn,
                'UPDATE portal_payments SET voided_at = NOW(), voided_by = ?, void_reason = ?
                 WHERE id = ? AND voided_at IS NULL'
            );
            if (!$void) {
                $error = 'The payment could not be voided. Please try again.';
                error_log('Could not prepare payment void update: ' . mysqli_error($conn));
            } else {
                $void->bind_param('isi', $actorId, $voidReason, $paymentId);
                if (!$void->execute() || $void->affected_rows !== 1) {
                    $error = 'The payment could not be voided. Reload and try again.';
                    error_log('Could not void payment record: ' . $void->error);
                }
                $void->close();
            }
        }
        if ($error === '') {
            try {
                app_notify($conn, (int) $payment['accountID'], 'Payment updated', 'Payment ' . $payment['reference_code'] . ' was voided. Check your updated balance.', 'fees.php');
                app_audit($conn, (int) $_SESSION['userID'], 'void', 'payment', $paymentId, $payment['reference_code'] . ': ' . $voidReason);
                if (!mysqli_commit($conn)) {
                    throw new RuntimeException('Could not commit payment void.');
                }
                $success = 'Payment voided and the student was notified.';
            } catch (RuntimeException $exception) {
                mysqli_rollback($conn);
                error_log('Could not finish payment void: ' . $exception->getMessage());
                $error = 'The payment could not be voided. Please try again.';
            }
        } else {
            mysqli_rollback($conn);
        }
    }
}

$availableEnrollments = mysqli_query(
    $conn,
    "SELECT e.id, e.total_fee, s.studnum, s.fname, s.lname, t.school_year, t.semester,
            e.total_fee - COALESCE((SELECT SUM(p.amount) FROM portal_payments p WHERE p.enrollment_id = e.id AND p.voided_at IS NULL), 0) AS balance
     FROM enrollment_records e
     JOIN studenttbl s ON s.ID = e.student_id
     JOIN academic_terms t ON t.id = e.term_id
     WHERE e.status = 'approved'
       AND e.total_fee > COALESCE((SELECT SUM(p.amount) FROM portal_payments p WHERE p.enrollment_id = e.id AND p.voided_at IS NULL), 0)
     ORDER BY e.submitted_at DESC"
);
$payments = mysqli_query(
    $conn,
    'SELECT p.id, p.reference_code, p.amount, p.payment_method, p.external_reference, p.notes,
            p.paid_at, p.voided_at, p.void_reason, s.fname, s.lname, s.studnum, t.school_year, t.semester
     FROM portal_payments p
     JOIN enrollment_records e ON e.id = p.enrollment_id
     JOIN studenttbl s ON s.ID = e.student_id
     JOIN academic_terms t ON t.id = e.term_id
     ORDER BY p.created_at DESC LIMIT 200'
);
if (!$availableEnrollments || !$payments) {
    error_log('Could not load payment records: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Payment information is currently unavailable.');
}

app_page_start('Payment tracking', 'admin', 'payments');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Record a manual payment</h2>
    <p class="muted">Only approved enrollments with a remaining balance are listed. No online payment is processed here.</p>
    <?php if ($availableEnrollments->num_rows === 0): ?>
        <p>There are no approved enrollments with an unpaid balance.</p>
    <?php else: ?>
        <form method="post" class="portal-form">
            <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
            <div class="form-grid">
                <label>Enrollment<select name="enrollment_id" required>
                    <?php while ($enrollment = $availableEnrollments->fetch_assoc()): ?>
                        <option value="<?php echo (int) $enrollment['id']; ?>"><?php echo app_escape($enrollment['fname'] . ' ' . $enrollment['lname'] . ' · ' . $enrollment['studnum'] . ' · ' . $enrollment['school_year'] . ' ' . $enrollment['semester'] . ' · balance ' . number_format((float) $enrollment['balance'], 2)); ?></option>
                    <?php endwhile; ?>
                </select></label>
                <label>Amount<input type="number" name="amount" min="0.01" step="0.01" required></label>
                <label>Payment method<select name="payment_method" required>
                    <option value="cash">Cash</option><option value="bank_transfer">Bank transfer</option>
                    <option value="cheque">Cheque</option><option value="other">Other</option>
                </select></label>
                <label>Payment date and time<input type="datetime-local" name="paid_at" required value="<?php echo app_escape(date('Y-m-d\TH:i')); ?>"></label>
                <label>External reference (optional)<input name="external_reference" maxlength="100"></label>
                <label>Notes (optional)<textarea name="notes" maxlength="2000"></textarea></label>
            </div>
            <div class="action-row"><button type="submit" name="record_payment" value="1">Record payment</button></div>
        </form>
    <?php endif; ?>
</section>
<section class="card">
    <h2>Payment ledger</h2>
    <div class="table-wrap">
        <table><thead><tr><th>Receipt</th><th>Student</th><th>Term</th><th>Amount</th><th>Method / date</th><th>Status</th><th>Action</th></tr></thead><tbody>
        <?php if ($payments->num_rows === 0): ?><tr><td colspan="7">No payments recorded.</td></tr>
        <?php else: while ($payment = $payments->fetch_assoc()): ?>
            <tr>
                <td><?php echo app_escape($payment['reference_code']); ?><?php if ($payment['external_reference'] !== ''): ?><br><span class="muted"><?php echo app_escape($payment['external_reference']); ?></span><?php endif; ?></td>
                <td><?php echo app_escape(trim($payment['fname'] . ' ' . $payment['lname'])); ?><br><span class="muted"><?php echo app_escape($payment['studnum']); ?></span></td>
                <td><?php echo app_escape($payment['school_year'] . ' · ' . $payment['semester']); ?></td>
                <td><?php echo number_format((float) $payment['amount'], 2); ?></td>
                <td><?php echo app_escape(str_replace('_', ' ', $payment['payment_method'])); ?><br><span class="muted"><?php echo app_escape($payment['paid_at']); ?></span></td>
                <td><?php echo $payment['voided_at'] ? 'Voided · ' . app_escape($payment['void_reason']) : 'Recorded'; ?></td>
                <td><?php if (!$payment['voided_at']): ?>
                    <form method="post" class="filter-form" onsubmit="return confirm('Void this payment record? The student balance will increase.');">
                        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                        <input type="hidden" name="payment_id" value="<?php echo (int) $payment['id']; ?>">
                        <input name="void_reason" required maxlength="255" placeholder="Reason">
                        <button class="danger-button" type="submit" name="void_payment" value="1">Void</button>
                    </form>
                <?php else: ?><span class="muted">—</span><?php endif; ?></td>
            </tr>
        <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
