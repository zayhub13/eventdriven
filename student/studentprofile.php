<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');
$profile = app_student_profile($conn, (int) $_SESSION['userID']);

app_page_start('My profile', 'student', 'profile');
?>
<?php if (!$profile): ?>
    <p class="form-error" role="alert">Your profile is not linked to this account. Contact the registrar.</p>
<?php else: ?>
    <section class="card">
        <div class="section-heading"><div><h2><?php echo app_escape(trim($profile['fname'] . ' ' . $profile['minitial'] . ' ' . $profile['lname'])); ?></h2><p class="muted">Student number <?php echo app_escape($profile['studnum']); ?></p></div><a class="secondary-button" href="changepass.php">Change password</a></div>
        <dl class="profile-grid">
            <div><dt>Course</dt><dd><?php echo app_escape(strtoupper($profile['course'])); ?></dd></div>
            <div><dt>Year / section</dt><dd><?php echo app_escape($profile['yearlvl']); ?></dd></div>
            <div><dt>Email</dt><dd><?php echo app_escape($profile['emailaddress']); ?></dd></div>
            <div><dt>Contact</dt><dd><?php echo app_escape($profile['contact']); ?></dd></div>
            <div><dt>Birth date</dt><dd><?php echo app_escape($profile['birthdate']); ?></dd></div>
            <div><dt>Gender</dt><dd><?php echo app_escape($profile['gender']); ?></dd></div>
            <div class="profile-wide"><dt>Address</dt><dd><?php echo app_escape($profile['address']); ?></dd></div>
            <div><dt>Civil status</dt><dd><?php echo app_escape($profile['civilstatus']); ?></dd></div>
            <div><dt>Guardian</dt><dd><?php echo app_escape($profile['guardianname']); ?></dd></div>
            <div><dt>Father</dt><dd><?php echo app_escape($profile['fathername']); ?></dd></div>
            <div><dt>Mother</dt><dd><?php echo app_escape($profile['mothername']); ?></dd></div>
            <div><dt>Birth place</dt><dd><?php echo app_escape($profile['birthplace']); ?></dd></div>
            <div><dt>Elementary school</dt><dd><?php echo app_escape($profile['elemschool']); ?></dd></div>
            <div><dt>High school</dt><dd><?php echo app_escape($profile['hsschool']); ?></dd></div>
            <div><dt>Last school attended</dt><dd><?php echo app_escape($profile['lastgrad']); ?></dd></div>
        </dl>
        <p class="muted">For changes to your student information, please contact the registrar.</p>
    </section>
<?php endif; ?>
<?php app_page_end(); ?>
