<?php
/**
 * SEO module: IndexNow (opt-in, Goede Hosting > SEO).
 *
 * When a page or post is published or changed, Bing, Yandex, Seznam, Naver and
 * the other IndexNow engines hear about it right away (Google reads the sitemap).
 * The addresses are collected and sent in the background a minute later, in one
 * request to api.indexnow.org. The key is made once and served at /{key}.txt.
 * Nothing is sent from a site that discourages search engines, from a local or
 * test address, or for noindex content.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The key, or '' when IndexNow is off.
 *
 * @return string
 */
function goede_hosting_indexnow_key() {
	$s = goede_hosting_seo_settings()['indexnow'];
	if ( empty( $s['on'] ) ) {
		return '';
	}
	if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $s['key'] ) ) {
		// On by default: the key is made the first time it is needed (the sanitiser makes it).
		goede_hosting_seo_update_settings( array( 'indexnow' => array( 'on' => true ) ) );
		$s = goede_hosting_seo_settings()['indexnow'];
	}
	return preg_match( '/^[a-f0-9]{32}$/', (string) $s['key'] ) ? (string) $s['key'] : '';
}

/**
 * Whether this site may send (public, real domain, no other SEO plugin doing it).
 *
 * @return bool
 */
function goede_hosting_indexnow_allowed() {
	return ! goede_hosting_seo_is_test_site() && get_option( 'blog_public' ) && '' === goede_hosting_seo_conflict() && '' !== goede_hosting_indexnow_key();
}

/**
 * Serves the key file /{key}.txt.
 *
 * @param WP $wp Current request.
 */
function goede_hosting_indexnow_key_file( $wp ) {
	$key = goede_hosting_indexnow_key();
	if ( '' === $key || $key . '.txt' !== $wp->request ) {
		return;
	}
	status_header( 200 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'X-Robots-Tag: noindex' );
	echo esc_html( $key );
	exit;
}
add_action( 'parse_request', 'goede_hosting_indexnow_key_file', 1 );

/**
 * Queues the address of a post that was published or changed.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       Post.
 */
function goede_hosting_indexnow_queue_post( $new_status, $old_status, $post ) {
	unset( $old_status );
	if ( 'publish' !== $new_status || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ! goede_hosting_indexnow_allowed() ) {
		return;
	}
	if ( ! in_array( $post->post_type, goede_hosting_seo_post_types(), true ) ) {
		return;
	}
	// noindex and the password are checked when sending: the editor saves the SEO fields after this.
	goede_hosting_indexnow_queue( (int) $post->ID );
}
add_action( 'transition_post_status', 'goede_hosting_indexnow_queue_post', 20, 3 );

/**
 * Adds a post to the queue and plans the sending.
 *
 * @param int $post_id Post ID.
 */
function goede_hosting_indexnow_queue( $post_id ) {
	if ( ! $post_id ) {
		return;
	}
	$queue   = (array) get_option( 'goede_hosting_indexnow_queue', array() );
	$queue[] = (int) $post_id;
	update_option( 'goede_hosting_indexnow_queue', array_slice( array_values( array_unique( $queue ) ), -500 ), false );
	if ( ! wp_next_scheduled( 'goede_hosting_indexnow_send' ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'goede_hosting_indexnow_send' );
	}
}

/**
 * Sends the queue (background).
 */
function goede_hosting_indexnow_send() {
	$ids = (array) get_option( 'goede_hosting_indexnow_queue', array() );
	delete_option( 'goede_hosting_indexnow_queue' );
	if ( ! $ids || ! goede_hosting_indexnow_allowed() ) {
		return;
	}
	$exclude = (array) goede_hosting_seo_settings()['exclude'];
	$queue   = array();
	foreach ( array_map( 'absint', $ids ) as $id ) {
		$post = get_post( $id );
		if ( $post && 'publish' === $post->post_status && '' === $post->post_password && ! get_post_meta( $id, '_gh_seo_noindex', true ) && ! in_array( 'post_type:' . $post->post_type, $exclude, true ) ) {
			$queue[] = (string) get_permalink( $post );
		}
	}
	if ( ! $queue ) {
		return;
	}
	$key      = goede_hosting_indexnow_key();
	$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$response = wp_safe_remote_post(
		'https://api.indexnow.org/indexnow',
		array(
			'timeout' => 10,
			'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'    => wp_json_encode(
				array(
					'host'        => $host,
					'key'         => $key,
					'keyLocation' => home_url( '/' . $key . '.txt' ),
					'urlList'     => array_values( $queue ),
				)
			),
		)
	);
	update_option(
		'goede_hosting_indexnow_last',
		array(
			'time'  => time(),
			'count' => count( $queue ),
			'code'  => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
			'error' => is_wp_error( $response ) ? $response->get_error_message() : '',
		),
		false
	);
}
add_action( 'goede_hosting_indexnow_send', 'goede_hosting_indexnow_send' );

/**
 * Line for the settings page: when it last sent and what came back.
 *
 * @return string Plain text.
 */
function goede_hosting_indexnow_status() {
	$last = get_option( 'goede_hosting_indexnow_last' );
	if ( '' === goede_hosting_indexnow_key() ) {
		return '';
	}
	if ( ! goede_hosting_indexnow_allowed() ) {
		return __( 'Staat aan, maar verstuurt niets: de site ontmoedigt zoekmachines, draait op een test- of lokaal adres, of een andere SEO-plugin doet het al.', 'goede-hosting' );
	}
	if ( ! is_array( $last ) ) {
		return __( 'Nog niets verstuurd. Dat gebeurt bij de eerstvolgende publicatie of wijziging.', 'goede-hosting' );
	}
	$ok = in_array( (int) $last['code'], array( 200, 202 ), true );
	return sprintf(
		/* translators: 1: number of addresses, 2: time ago, 3: result. */
		__( 'Laatst: %1$d adres(sen), %2$s geleden: %3$s', 'goede-hosting' ),
		(int) $last['count'],
		human_time_diff( (int) $last['time'] ),
		$ok ? __( 'ontvangen', 'goede-hosting' ) : ( '' !== $last['error'] ? $last['error'] : sprintf( 'HTTP %d', (int) $last['code'] ) )
	);
}
