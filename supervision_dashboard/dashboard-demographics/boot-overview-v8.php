<?php
/**
 * Masakhane V1514 — complete replacement of the historical project-wide
 * Overview demographics bootstrap. The supported replacement is the server-
 * rendered, cohort-scoped Speaker characteristics in overview_phase_v1490.php.
 *
 * Do not enqueue the old 57-hour project snapshot: its API is not cohort-scoped.
 * Keep the legacy definition for compatibility with existing includes.
 * No DB, QC, contributor, or audio code is modified by this file.
 */
if (!defined('MASAKHANE_DEMOGRAPHICS_V8_BOOTED')) {
    define('MASAKHANE_DEMOGRAPHICS_V8_BOOTED', true);
}
