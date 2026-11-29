<?php
/**
 * NEXERA AFRICA - DEPRECATED COMPATIBILITY STUB
 * ------------------------------------------------------------------
 * db_fixed.php was a byte-identical copy of db.php. Two "sources of
 * truth" for the database connection is an architectural defect, so this
 * file now simply loads the one canonical bootstrap:
 *
 *     config/db.php
 *
 * Existing code that still references db_fixed.php keeps working, but all
 * new code must include config/db.php (or config/bootstrap.php) directly.
 */
require_once __DIR__ . '/db.php';
