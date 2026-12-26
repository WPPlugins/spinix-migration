<?php
/**
 * Loads all plugin classes.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spinix_classes = array(
	'class-spinix-error.php',
	'class-spinix-env.php',
	'class-spinix-paths.php',
	'class-spinix-storage.php',
	'class-spinix-log.php',
	'class-spinix-db.php',
	'class-spinix-crypto.php',
	'class-spinix-archive.php',
	'class-spinix-zip-writer.php',
	'class-spinix-file-scanner.php',
	'class-spinix-db-exporter.php',
	'class-spinix-db-importer.php',
	'class-spinix-search-replace.php',
	'class-spinix-health.php',
	'class-spinix-job.php',
	'class-spinix-backup-job.php',
	'class-spinix-restore-job.php',
	'class-spinix-rollback-job.php',
	'class-spinix-export-job.php',
	'class-spinix-verify-job.php',
	'class-spinix-repair.php',
	'class-spinix-repair-job.php',
	'class-spinix-uploader.php',
	'class-spinix-scheduler.php',
	'class-spinix-ajax.php',
	'class-spinix-admin.php',
	'class-spinix-plugin.php',
);

foreach ( $spinix_classes as $spinix_class_file ) {
	require_once __DIR__ . '/' . $spinix_class_file;
}
unset( $spinix_classes, $spinix_class_file );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/class-spinix-cli.php';
}
