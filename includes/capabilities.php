<?php
/**
 * Who may use which plugin screens. One capability per area, filterable, so a
 * site can tighten (or widen) it in code; nothing is stored in the roles.
 *
 *  - Bedrijfsgegevens: goede_hosting_company_capability(), filter
 *    goede_hosting_company_capability (default edit_pages: Editors and Administrators).
 *  - SEO settings and SEO-overzicht: goede_hosting_seo_capability(), filter
 *    goede_hosting_seo_capability (default edit_pages).
 *
 * Parts of those screens that stay for administrators only (Search Console
 * verification codes, moving settings between sites, importing redirects)
 * check manage_options themselves. All other plugin screens keep manage_options.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns a filtered capability into a usable one: an empty or non-string value
 * falls back to the default.
 *
 * @param mixed  $capability Filtered value.
 * @param string $fallback   Default capability.
 * @return string
 */
function goede_hosting_capability_clean( $capability, $fallback ) {
	return is_string( $capability ) && '' !== trim( $capability ) ? trim( $capability ) : $fallback;
}

/**
 * The capability to view and save Bedrijfsgegevens.
 *
 * @return string
 */
function goede_hosting_company_capability() {
	return goede_hosting_capability_clean( apply_filters( 'goede_hosting_company_capability', 'edit_pages' ), 'edit_pages' );
}

/**
 * The capability to view and save the SEO settings and the SEO-overzicht.
 *
 * @return string
 */
function goede_hosting_seo_capability() {
	return goede_hosting_capability_clean( apply_filters( 'goede_hosting_seo_capability', 'edit_pages' ), 'edit_pages' );
}
