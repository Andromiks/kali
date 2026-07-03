<?php
// Redirect to KALI HOME if logged in, else to login
require_once 'config.php';
require_once __DIR__ . '/includes/settings_manager.php';

// First-run setup: if setup hasn't been completed, send the user to the welcome
// screen first (one-time slides). Once dismissed, route to the setup wizard.
$setup_cfg = sm_load_settings();
if (empty($setup_cfg['setup']['completed'])) {
    if (empty($setup_cfg['setup']['welcome_seen'])) {
        header('Location: welcome.php');
    } else {
        header('Location: setup.php');
    }
    exit;
}

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: kali_mirror.php');
} else {
    header('Location: login.php');
}
exit;
?>
