<?php
/**
 * SEO module: the alarm for the costliest mistake, a live site that search
 * engines may not index. Shown to administrators on every admin screen:
 *  - "Zoekmachines ontmoedigen" (Instellingen > Lezen) is on, on a real domain;
 *  - the front page, or a page in the menu, is set to noindex.
 * Dismissible for a week per user.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The problems to warn about.
 *
 * @return string[]
 */
function goede_hosting_seo_alarms() {
	$alarms = array();
	if ( ! get_option( 'blog_public' ) && ! goede_hosting_seo_is_test_site() ) {
		$alarms[] = __( 'Zoekmachines worden ontmoedigd (Instellingen > Lezen): deze site komt niet in Google. Is de site live? Zet het dan uit.', 'goede-hosting' );
	}
	$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	if ( $front && get_post_meta( $front, '_gh_seo_noindex', true ) ) {
		$alarms[] = __( 'De homepage staat op "niet in zoekmachines" (noindex).', 'goede-hosting' );
	}
	$menu = array();
	foreach ( array_keys( goede_hosting_seo_site_links() ) as $path ) {
		$id = (int) url_to_postid( home_url( $path ) );
		if ( $id && $id !== $front && 'publish' === get_post_status( $id ) && get_post_meta( $id, '_gh_seo_noindex', true ) ) {
			$menu[] = get_the_title( $id );
		}
	}
	if ( $menu ) {
		/* translators: %s: page titles. */
		$alarms[] = sprintf( __( 'Pagina\'s in het menu staan op "niet in zoekmachines": %s.', 'goede-hosting' ), implode( ', ', array_slice( $menu, 0, 5 ) ) );
	}
	return $alarms;
}

/**
 * The notice.
 */
function goede_hosting_seo_alarm_notice() {
	if ( ! current_user_can( 'manage_options' ) || '' !== goede_hosting_seo_conflict() ) {
		return;
	}
	if ( (int) get_user_meta( get_current_user_id(), 'gh_seo_alarm_dismissed', true ) > time() ) {
		return;
	}
	$alarms = goede_hosting_seo_alarms();
	if ( ! $alarms ) {
		return;
	}
	$dismiss = wp_nonce_url( add_query_arg( 'action', 'gh_seo_alarm_dismiss', admin_url( 'admin-post.php' ) ), 'gh_seo_alarm_dismiss' );
	echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'SEO-alarm', 'goede-hosting' ) . '</strong></p><ul style="list-style:disc;margin-left:20px">';
	foreach ( $alarms as $alarm ) {
		echo '<li>' . esc_html( $alarm ) . '</li>';
	}
	echo '</ul><p><a class="button" href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">' . esc_html__( 'Instellingen > Lezen', 'goede-hosting' ) . '</a> <a href="' . esc_url( admin_url( 'admin.php?page=goede-hosting-seo-overview&issue=noindex' ) ) . '">' . esc_html__( 'Pagina\'s op noindex', 'goede-hosting' ) . '</a> · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Een week niet meer tonen', 'goede-hosting' ) . '</a></p></div>';
}
add_action( 'admin_notices', 'goede_hosting_seo_alarm_notice' );

/**
 * "Een week niet meer tonen".
 */
function goede_hosting_seo_alarm_dismiss() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Je mag dit niet doen.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( 'gh_seo_alarm_dismiss' );
	update_user_meta( get_current_user_id(), 'gh_seo_alarm_dismissed', time() + WEEK_IN_SECONDS );
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	exit;
}
add_action( 'admin_post_gh_seo_alarm_dismiss', 'goede_hosting_seo_alarm_dismiss' );
