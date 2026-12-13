<?php
/**
 * Titan Zero UI pack bootstrap (scheduling). Loads the shared shell, this app's class and its read-only data.
 * Include once from the plugin main file. Does nothing outside wp-admin. The plugin works without this file.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/tz-app-core.php';
require_once __DIR__ . '/tz-app-scheduling-reads.php';
require_once __DIR__ . '/tz-app-scheduling.php';

if ( is_admin() ) {
	TZSEM_UI_Scheduling::boot();
}
