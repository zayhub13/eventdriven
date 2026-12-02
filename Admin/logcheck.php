<?php
if (
    !isset($_SESSION['logcheck'], $_SESSION['type']) ||
    $_SESSION['logcheck'] !== 1 ||
    $_SESSION['type'] !== 'admin'
) {
    header('Location: ../index.php');
    exit;
}