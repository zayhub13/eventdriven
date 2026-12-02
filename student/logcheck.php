<?php
if (
    !isset($_SESSION['logcheck'], $_SESSION['type']) ||
    $_SESSION['logcheck'] !== 1 ||
    $_SESSION['type'] !== 'student'
) {
    header('Location: ../index.php');
    exit;
}