<?php
/**
 * includes/version.php — Single source of truth for the Kali dashboard version.
 *
 * Reads the repo-root VERSION file at include time and defines two constants:
 *   KALI_VERSION          — bare semver string ('10.7.5')
 *   KALI_VERSION_DISPLAY  — with the leading 'v' ('v10.7.5')
 *
 * Falls back to a compile-time default if VERSION is unreadable so the
 * dashboard never crashes on a missing file.
 *
 * To cut a new release, edit the repo-root VERSION file. Everywhere the
 * dashboard shows the version (topbar pill, login footer, chat sidebar,
 * What's New modal) pulls from here.
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

if (!defined('KALI_VERSION')) {
    // dashboard/includes/version.php → dashboard/ → workspace/ → repo root
    $__kv_file = dirname(__DIR__, 3) . '/VERSION';
    $__kv      = @file_get_contents($__kv_file);
    $__kv      = ($__kv !== false) ? trim($__kv) : '';
    if ($__kv === '') {
        // Compile-time fallback used only when VERSION is unreadable
        $__kv = '10.7.5';
    }
    // Strip any accidental leading 'v' from the file
    $__kv = ltrim($__kv, 'vV');

    define('KALI_VERSION',         $__kv);
    define('KALI_VERSION_DISPLAY', 'v' . $__kv);
}
