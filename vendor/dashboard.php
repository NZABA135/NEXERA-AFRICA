<?php
/**
 * NEXERA AFRICA - DEPRECATED ORPHAN (vendor/dashboard.php)
 * ------------------------------------------------------------------
 * This was a stale duplicate of the administrative dashboard whose
 * config path never resolved from this directory (fatal on load) and
 * whose role-update POST lacked CSRF protection. It is now a permanent
 * redirect to the one canonical dashboard so old links keep working.
 */
require_once dirname(__DIR__) . '/config/bootstrap.php';
require_admin();
header('Location: ../admin_dashboard.php');
exit;
