<?php
/**
 * Parsers for opening hours and profile links. Always loaded: the company
 * details, the SEO module and themes read the same lines, whichever modules
 * are on.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Opening hours from lines like "ma-vr 09:00-17:00", "za 10:00-14:00" or "ma, wo 9.00-12.00".
 * A closed day is a line of its own: "wo gesloten" (also "dicht", "closed"); it gives no
 * node (closed is what the structured data assumes for days without hours).
 *
 * @param string $text    One rule per line.
 * @param array  $invalid Gets the lines that could not be read.
 * @param array  $closed  Gets the days marked closed (Monday … Sunday), in week order.
 * @return array OpeningHoursSpecification nodes.
 */
function goede_hosting_seo_parse_hours( $text, &$invalid = array(), &$closed = array() ) {
	$names   = array(
		'ma' => 'Monday',
		'di' => 'Tuesday',
		'wo' => 'Wednesday',
		'do' => 'Thursday',
		'vr' => 'Friday',
		'za' => 'Saturday',
		'zo' => 'Sunday',
		'mo' => 'Monday',
		'tu' => 'Tuesday',
		'we' => 'Wednesday',
		'th' => 'Thursday',
		'fr' => 'Friday',
		'sa' => 'Saturday',
		'su' => 'Sunday',
	);
	$order   = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );
	$out     = array();
	$invalid = array();
	$closed  = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		if ( preg_match( '/^([\p{L} ,\-–]+?)\s*:?\s+(?:gesloten|dicht|closed)$/iu', $line, $c ) ) {
			$c[1] .= ' 00:00-00:00'; // Read the days like any other line.
			$days  = goede_hosting_seo_parse_hours( $c[1] );
			if ( ! $days ) {
				$invalid[] = $line;
				continue;
			}
			$closed = array_merge( $closed, $days[0]['dayOfWeek'] );
			continue;
		}
		if ( ! preg_match( '/^([\p{L} ,\-–]+?)\s*:?\s+(\d{1,2})[:.](\d{2})\s*[-–]\s*(\d{1,2})[:.](\d{2})$/u', $line, $m ) ) {
			$invalid[] = $line;
			continue;
		}
		$days = array();
		foreach ( explode( ',', mb_strtolower( $m[1] ) ) as $part ) {
			$range = array_map( fn( $d ) => mb_substr( trim( $d ), 0, 2 ), preg_split( '/[-–]/u', $part ) );
			if ( ! isset( $names[ $range[0] ] ) || ( isset( $range[1] ) && ! isset( $names[ $range[1] ] ) ) ) {
				$days = array();
				break;
			}
			$from = array_search( $names[ $range[0] ], $order, true );
			$to   = isset( $range[1] ) ? array_search( $names[ $range[1] ], $order, true ) : $from;
			for ( $i = $from; $i <= $to; $i++ ) {
				$days[] = $order[ $i ];
			}
		}
		if ( ! $days || (int) $m[2] > 24 || (int) $m[4] > 24 || (int) $m[3] > 59 || (int) $m[5] > 59 ) {
			$invalid[] = $line;
			continue;
		}
		$out[] = array(
			'@type'     => 'OpeningHoursSpecification',
			'dayOfWeek' => array_values( array_unique( $days ) ),
			'opens'     => sprintf( '%02d:%s', $m[2], $m[3] ),
			'closes'    => sprintf( '%02d:%s', $m[4], $m[5] ),
		);
	}
	$closed = array_values( array_intersect( $order, $closed ) );
	return $out;
}

/**
 * Profile links (one per line), only real https/http URLs.
 *
 * @param string $text    Lines.
 * @param array  $invalid Gets the lines that are not a URL.
 * @return string[]
 */
function goede_hosting_seo_same_as( $text, &$invalid = array() ) {
	$out     = array();
	$invalid = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		$url = preg_match( '#^https?://\S+$#i', $line ) ? esc_url_raw( $line, array( 'https', 'http' ) ) : '';
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			$invalid[] = $line;
			continue;
		}
		$out[] = $url;
	}
	return array_values( array_unique( $out ) );
}
