<?php
/**
 * Deleting the plugin: removes what can't be found or used without it. The WebP copies of the module Afbeeldingen
 * (files next to the originals, and their records) and the log of SEO change imports. Settings, forms,
 * submissions, SEO fields and redirects stay, so reinstalling brings the site back as it was.
 *
 * @package GoedeHosting
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/images/cleanup.php';

goede_hosting_images_uninstall();
delete_option( 'goede_hosting_seo_changes_log' );
delete_option( 'goede_hosting_seo_changes_lock' );
