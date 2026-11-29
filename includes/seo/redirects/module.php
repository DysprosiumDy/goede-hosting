<?php
/**
 * SEO sub-module "seo-redirects": redirects, automatic redirects and the 404 list.
 * Switched on and off in Goede Hosting > Modules (needs the module "seo").
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/redirects.php';
if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}
