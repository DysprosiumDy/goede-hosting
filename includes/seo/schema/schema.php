<?php
/**
 * SEO module: structured data (schema.org) as one JSON-LD graph per page.
 *
 * Every page gets the organisation (or person) behind the site, the website with
 * its search, the page itself and its breadcrumbs. Posts get an Article with the
 * author; questions in "Details" blocks (a summary ending in "?") become an FAQ.
 * The organisation is filled from Bedrijfsgegevens (company module): address,
 * phone, e-mail and KvK number, plus logo, profiles and opening hours from
 * Goede Hosting > SEO. All nodes refer to each other by @id, the way Google
 * prefers it.
 *
 * Themes and plugins add nodes with the filter goede_hosting_seo_schema_graph
 * (for example services with their prices); goede_hosting_seo_blocks() finds the
 * blocks of the page for that.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Types for the organisation behind the site.
 *
 * @return array<string, string> schema.org type => label.
 */
function goede_hosting_seo_org_types() {
	return array(
		'Organization'                => __( 'Organisatie (geen bezoekadres)', 'goede-hosting' ),
		'LocalBusiness'               => __( 'Lokaal bedrijf', 'goede-hosting' ),
		'ProfessionalService'         => __( 'Zakelijke dienstverlening', 'goede-hosting' ),
		'Store'                       => __( 'Winkel', 'goede-hosting' ),
		'FoodEstablishment'           => __( 'Horeca', 'goede-hosting' ),
		'HealthAndBeautyBusiness'     => __( 'Schoonheid en verzorging', 'goede-hosting' ),
		'MedicalBusiness'             => __( 'Zorg (praktijk, therapeut)', 'goede-hosting' ),
		'HomeAndConstructionBusiness' => __( 'Bouw, klussen en installatie', 'goede-hosting' ),
		'LegalService'                => __( 'Juridisch', 'goede-hosting' ),
		'AccountingService'           => __( 'Administratie en boekhouding', 'goede-hosting' ),
		'Person'                      => __( 'Persoon (zzp zonder bedrijfsnaam)', 'goede-hosting' ),
	);
}

/**
 * Whether the organisation type is a place visitors can go to (address matters).
 *
 * @param string $type schema.org type.
 * @return bool
 */
function goede_hosting_seo_is_local( $type ) {
	return ! in_array( $type, array( 'Organization', 'Person' ), true );
}

/**
 * A company detail from the company module ('' when the module is off).
 *
 * @param string $key Detail key.
 * @return string
 */
function goede_hosting_seo_company( $key ) {
	return function_exists( 'goede_hosting_company' ) ? trim( (string) goede_hosting_company( $key ) ) : '';
}

/**
 * The organisation type: chosen in the settings, else LocalBusiness when there is
 * an address (Bedrijfsgegevens), else Organization.
 *
 * @return string
 */
function goede_hosting_seo_org_type() {
	$type = (string) goede_hosting_seo_settings()['schema']['type'];
	if ( '' !== $type && array_key_exists( $type, goede_hosting_seo_org_types() ) ) {
		return $type;
	}
	return goede_hosting_seo_org_type_auto();
}

/**
 * The organisation type "automatic" gives: LocalBusiness with an address, else Organization.
 *
 * @return string
 */
function goede_hosting_seo_org_type_auto() {
	return '' !== goede_hosting_seo_company( 'address1' ) && '' !== goede_hosting_seo_company( 'address2' ) ? 'LocalBusiness' : 'Organization';
}

/**
 * The country (two letters): chosen in the settings, else from the postal code
 * (1234 AB is Dutch, 1234 Belgian), else from the site language (nl_BE), else NL.
 *
 * @return string
 */
function goede_hosting_seo_country() {
	$own = strtoupper( (string) goede_hosting_seo_settings()['schema']['country'] );
	if ( preg_match( '/^[A-Z]{2}$/', $own ) ) {
		return $own;
	}
	$postal = goede_hosting_seo_split_city( goede_hosting_seo_company( 'address2' ) )['postal'];
	if ( preg_match( '/^\d{4} [A-Z]{2}$/', $postal ) ) {
		return 'NL';
	}
	if ( preg_match( '/^\d{4}$/', $postal ) ) {
		return 'BE';
	}
	$locale = (string) get_locale();
	return preg_match( '/^[a-z]{2,3}_([A-Z]{2})/', $locale, $m ) ? $m[1] : 'NL';
}

/**
 * Splits "6546 VD Nijmegen" into postal code and place.
 *
 * @param string $line Second address line.
 * @return array{postal: string, city: string}
 */
function goede_hosting_seo_split_city( $line ) {
	$line = trim( (string) $line );
	if ( preg_match( '/^(\d{4}\s?[A-Za-z]{2})\s+(.+)$/u', $line, $m ) ) {
		return array(
			'postal' => strtoupper( preg_replace( '/^(\d{4})\s?/', '$1 ', $m[1] ) ),
			'city'   => trim( $m[2] ),
		);
	}
	if ( preg_match( '/^(\d{4,5})\s+(.+)$/u', $line, $m ) ) { // Belgium, Germany.
		return array(
			'postal' => $m[1],
			'city'   => trim( $m[2] ),
		);
	}
	return array(
		'postal' => '',
		'city'   => $line,
	);
}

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
 * Parses holiday and other special opening hours, one day or period per line:
 * "25-12 gesloten", "24-12 09:00-14:00", "27-12 t/m 02-01 gesloten",
 * "31-12-2026 10:00-16:00", optionally after a name ("Tweede Kerstdag 26-12
 * gesloten"). Without a year: the next time that date comes. Past dates are left
 * out. Closed all day is opens = closes = 00:00 (as Google documents it).
 *
 * @param string   $text    Lines.
 * @param string[] $invalid Lines that could not be read (out).
 * @param string   $today   Date to count from (Y-m-d); default today on the site.
 * @return array OpeningHoursSpecification nodes with validFrom / validThrough.
 */
function goede_hosting_seo_parse_special_hours( $text, &$invalid = array(), $today = '' ) {
	$today   = '' !== $today ? $today : ( function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
	$year    = (int) substr( $today, 0, 4 );
	$out     = array();
	$invalid = array();
	$date    = '(\d{1,2})[-\/.](\d{1,2})(?:[-\/.](\d{4}))?';
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		$ok   = preg_match( '/^(?:[\p{L}\' ]+?:?\s+)?' . $date . '(?:\s*(?:t\/m|tot en met|tot|\s[-–]\s)\s*' . $date . ')?\s*:?\s+(.+)$/u', $line, $m );
		$when = $ok ? mb_strtolower( trim( $m[7] ) ) : '';
		if ( $ok && in_array( $when, array( 'gesloten', 'dicht', 'closed' ), true ) ) {
			$opens  = '00:00';
			$closes = '00:00';
		} elseif ( $ok && preg_match( '/^(\d{1,2})[:.](\d{2})\s*[-–]\s*(\d{1,2})[:.](\d{2})$/u', $when, $t ) && (int) $t[1] <= 24 && (int) $t[3] <= 24 && (int) $t[2] <= 59 && (int) $t[4] <= 59 ) {
			$opens  = sprintf( '%02d:%s', $t[1], $t[2] );
			$closes = sprintf( '%02d:%s', $t[3], $t[4] );
		} else {
			$invalid[] = $line;
			continue;
		}
		$own_year = '' !== $m[3];
		$from_y   = $own_year ? (int) $m[3] : $year;
		$has_to   = '' !== $m[4];
		$to_d     = $has_to ? (int) $m[4] : (int) $m[1];
		$to_m     = $has_to ? (int) $m[5] : (int) $m[2];
		$to_year  = $has_to && '' !== $m[6];
		$to_y     = $to_year ? (int) $m[6] : $from_y;
		if ( ! checkdate( (int) $m[2], (int) $m[1], $from_y ) || ! checkdate( $to_m, $to_d, $to_y ) ) {
			$invalid[] = $line;
			continue;
		}
		$from = sprintf( '%04d-%02d-%02d', $from_y, $m[2], $m[1] );
		$to   = sprintf( '%04d-%02d-%02d', $to_y, $to_m, $to_d );
		if ( $to < $from && ! $to_year ) {
			// "27-12 t/m 02-01": the end is in the next year.
			$to = sprintf( '%04d-%02d-%02d', $to_y + 1, $to_m, $to_d );
		}
		if ( $to < $from ) {
			$invalid[] = $line;
			continue;
		}
		if ( ! $own_year && $to < $today ) {
			// No year and already past this year: next year.
			$from = ( (int) substr( $from, 0, 4 ) + 1 ) . substr( $from, 4 );
			$to   = ( (int) substr( $to, 0, 4 ) + 1 ) . substr( $to, 4 );
		}
		if ( $to < $today ) {
			continue;
		}
		$out[] = array(
			'@type'        => 'OpeningHoursSpecification',
			'opens'        => $opens,
			'closes'       => $closes,
			'validFrom'    => $from,
			'validThrough' => $to,
		);
	}
	return $out;
}

/**
 * The logo for the schema: own choice, else the theme's custom logo, else the site icon.
 *
 * @return array Image data (url, width, height) or empty.
 */
function goede_hosting_seo_logo() {
	$s = goede_hosting_seo_settings()['schema'];
	foreach ( array( (int) $s['logo'], (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ) ) as $id ) {
		if ( $id && wp_attachment_is_image( $id ) ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src ) {
				return array(
					'url'    => (string) $src[0],
					'width'  => (int) $src[1],
					'height' => (int) $src[2],
				);
			}
		}
	}
	return array();
}

/**
 * The @ids of the graph of the current page.
 *
 * @return array{home: string, organization: string, website: string, url: string, webpage: string}
 */
function goede_hosting_seo_schema_ids() {
	$home    = home_url( '/' );
	$context = goede_hosting_seo_context();
	$url     = '' !== $context['canonical'] ? $context['canonical'] : goede_hosting_seo_current_url();
	return array(
		'home'         => $home,
		'organization' => $home . '#organization',
		'website'      => $home . '#website',
		'url'          => $url,
		'webpage'      => $url . '#webpage',
	);
}

/**
 * Questions and answers from Details blocks whose summary is a question.
 *
 * @param WP_Post $post Post.
 * @return array Question nodes.
 */
function goede_hosting_seo_faq( $post ) {
	$questions = array();
	// No Details block and no synced pattern (which may hold one): nothing to parse.
	if ( false === strpos( (string) $post->post_content, '<!-- wp:details' ) && false === strpos( (string) $post->post_content, '<!-- wp:block ' ) ) {
		return $questions;
	}
	foreach ( goede_hosting_seo_blocks( $post, 'core/details' ) as $block ) {
		$html = render_block( $block );
		if ( ! preg_match( '#<summary[^>]*>(.*?)</summary>#is', $html, $m ) ) {
			continue;
		}
		$question = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$answer   = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( str_replace( $m[0], '', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		if ( '' === $question || '' === $answer || ! preg_match( '/\?\s*$/u', $question ) ) {
			continue;
		}
		$questions[] = array(
			'@type'          => 'Question',
			'name'           => $question,
			'acceptedAnswer' => array(
				'@type' => 'Answer',
				'text'  => $answer,
			),
		);
	}
	return $questions;
}

/**
 * The organisation (or person) node.
 *
 * @param array $ids Graph ids.
 * @return array
 */
function goede_hosting_seo_org_node( $ids ) {
	$s    = goede_hosting_seo_settings();
	$sc   = $s['schema'];
	$type = goede_hosting_seo_org_type();
	$name = '' !== trim( (string) $sc['name'] ) ? trim( (string) $sc['name'] ) : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$node = array(
		'@type' => $type,
		'@id'   => $ids['organization'],
		'name'  => $name,
		'url'   => $ids['home'],
	);
	$logo = goede_hosting_seo_logo();
	if ( $logo ) {
		$image = array(
			'@type'      => 'ImageObject',
			'@id'        => $ids['home'] . '#logo',
			'url'        => $logo['url'],
			'contentUrl' => $logo['url'],
			'width'      => $logo['width'],
			'height'     => $logo['height'],
			'caption'    => $name,
		);
		if ( 'Person' === $type ) {
			$node['image'] = $image;
		} else {
			$node['logo']  = $image;
			$node['image'] = array( '@id' => $ids['home'] . '#logo' );
		}
	}
	$email = goede_hosting_seo_company( 'email' );
	if ( is_email( $email ) ) {
		$node['email'] = $email;
	}
	$phone = goede_hosting_seo_company( 'phone_e164' );
	$phone = '' !== $phone ? $phone : goede_hosting_seo_company( 'phone' );
	if ( '' !== $phone ) {
		$node['telephone'] = $phone;
	}
	$street = goede_hosting_seo_company( 'address1' );
	$city   = goede_hosting_seo_split_city( goede_hosting_seo_company( 'address2' ) );
	if ( '' !== $street || '' !== $city['city'] ) {
		$node['address'] = array_filter(
			array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => $street,
				'postalCode'      => $city['postal'],
				'addressLocality' => $city['city'],
				'addressCountry'  => goede_hosting_seo_country(),
			)
		);
	}
	$kvk = preg_replace( '/\D/', '', goede_hosting_seo_company( 'kvk' ) );
	if ( '' !== $kvk && 'Person' !== $type ) {
		$node['identifier'] = array(
			'@type'      => 'PropertyValue',
			'propertyID' => 'KvK',
			'value'      => $kvk,
		);
	}
	$same_as = goede_hosting_seo_profiles();
	if ( $same_as ) {
		$node['sameAs'] = $same_as;
	}
	if ( goede_hosting_seo_is_local( $type ) ) {
		$hours = array_merge( goede_hosting_seo_parse_hours( $sc['hours'] ), goede_hosting_seo_parse_special_hours( $sc['special'] ) );
		if ( $hours ) {
			$node['openingHoursSpecification'] = $hours;
		}
		$map = goede_hosting_seo_map_url();
		if ( '' !== $map ) {
			$node['hasMap'] = $map;
		}
		if ( '' !== trim( (string) $sc['price_range'] ) ) {
			$node['priceRange'] = trim( (string) $sc['price_range'] );
		}
	}
	return (array) apply_filters( 'goede_hosting_seo_schema_organization', $node, $ids );
}

/**
 * The whole graph of the current page.
 *
 * @return array Nodes.
 */
function goede_hosting_seo_schema_graph() {
	$c     = goede_hosting_seo_context();
	$ids   = goede_hosting_seo_schema_ids();
	$lang  = get_bloginfo( 'language' );
	$graph = array();

	$graph[] = goede_hosting_seo_org_node( $ids );
	$graph[] = array_filter(
		array(
			'@type'       => 'WebSite',
			'@id'         => $ids['website'],
			'url'         => $ids['home'],
			'name'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'description' => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'publisher'   => array( '@id' => $ids['organization'] ),
			'inLanguage'  => $lang,
		)
	);

	if ( ! is_404() ) {
		$post = $c['post'] instanceof WP_Post ? $c['post'] : null;
		$type = 'WebPage';
		if ( is_search() ) {
			$type = 'SearchResultsPage';
		} elseif ( is_author() ) {
			$type = 'ProfilePage';
		} elseif ( ( is_archive() || is_home() ) && ! is_front_page() ) {
			$type = 'CollectionPage';
		}
		if ( $post && is_singular() ) {
			$type = goede_hosting_seo_page_type( $post, $type );
		}
		$faq = $post && is_singular() && ! post_password_required( $post ) ? goede_hosting_seo_faq( $post ) : array();
		if ( $faq && 'FAQPage' !== $type ) {
			$type = array( $type, 'FAQPage' );
		}
		$page = array(
			'@type'       => $type,
			'@id'         => $ids['webpage'],
			'url'         => $ids['url'],
			'name'        => $c['title'],
			'description' => $c['description'],
			'isPartOf'    => array( '@id' => $ids['website'] ),
			'inLanguage'  => $lang,
		);
		if ( is_front_page() ) {
			$page['about'] = array( '@id' => $ids['organization'] );
		}
		if ( $post && is_singular() ) {
			$page['datePublished'] = get_post_time( 'c', true, $post );
			$page['dateModified']  = get_post_modified_time( 'c', true, $post );
		}
		if ( $c['image'] ) {
			$graph[]                    = array(
				'@type'      => 'ImageObject',
				'@id'        => $ids['url'] . '#primaryimage',
				'url'        => $c['image']['url'],
				'contentUrl' => $c['image']['url'],
				'width'      => $c['image']['width'],
				'height'     => $c['image']['height'],
				'caption'    => $c['image']['alt'],
			);
			$page['primaryImageOfPage'] = array( '@id' => $ids['url'] . '#primaryimage' );
		}
		$crumbs = goede_hosting_seo_breadcrumbs();
		if ( count( $crumbs ) > 1 ) {
			$page['breadcrumb'] = array( '@id' => $ids['url'] . '#breadcrumb' );
			$items              = array();
			foreach ( $crumbs as $i => $crumb ) {
				$items[] = array(
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => $crumb['name'],
					'item'     => $crumb['url'],
				);
			}
			$graph[] = array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $ids['url'] . '#breadcrumb',
				'itemListElement' => $items,
			);
		}
		if ( $faq ) {
			$page['mainEntity'] = $faq;
		}
		$graph[] = array_filter( $page, fn( $v ) => '' !== $v && array() !== $v );

		if ( $post && is_singular() && 'article' === $c['type'] ) {
			$graph = array_merge( $graph, goede_hosting_seo_article_nodes( $post, $c, $ids, $lang ) );
		}
	}

	return array_values( array_filter( (array) apply_filters( 'goede_hosting_seo_schema_graph', $graph, $c, $ids ) ) );
}

/**
 * Prints the graph.
 */
function goede_hosting_seo_schema_head() {
	if ( ! goede_hosting_seo_active() || ! apply_filters( 'goede_hosting_seo_schema_enabled', true ) ) {
		return;
	}
	$json = wp_json_encode(
		array(
			'@context' => 'https://schema.org',
			'@graph'   => goede_hosting_seo_schema_graph(),
		),
		// JSON_HEX_TAG turns < and > into < / >: no "</script>" can end the tag early.
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
	);
	if ( $json ) {
		echo '<script type="application/ld+json" class="goede-hosting-schema">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with < and > hex-encoded.
	}
}
add_action( 'wp_head', 'goede_hosting_seo_schema_head', 3 );

/**
 * What is still missing for a complete organisation in search results.
 *
 * @return array<int, array{ok: bool, text: string}>
 */
function goede_hosting_seo_schema_checks() {
	$sc      = goede_hosting_seo_settings()['schema'];
	$local   = goede_hosting_seo_is_local( goede_hosting_seo_org_type() );
	$company = function_exists( 'goede_hosting_company' );
	$checks  = array();
	$add     = function ( $ok, $good, $bad ) use ( &$checks ) {
		$checks[] = array(
			'ok'   => (bool) $ok,
			'text' => $ok ? $good : $bad,
		);
	};
	$add( (bool) goede_hosting_seo_logo(), __( 'Logo gevonden.', 'goede-hosting' ), __( 'Geen logo: kies er hieronder een (vierkant of breed, minstens 112 × 112 pixels).', 'goede-hosting' ) );
	if ( ! $company ) {
		$checks[] = array(
			'ok'   => false,
			'text' => __( 'Module Bedrijfsgegevens staat uit: adres, telefoon, e-mail en KvK-nummer komen daar vandaan.', 'goede-hosting' ),
		);
	} else {
		$add( '' !== goede_hosting_seo_company( 'phone' ) || '' !== goede_hosting_seo_company( 'phone_e164' ), __( 'Telefoonnummer staat erin.', 'goede-hosting' ), __( 'Geen telefoonnummer in Bedrijfsgegevens.', 'goede-hosting' ) );
		$add( is_email( goede_hosting_seo_company( 'email' ) ), __( 'E-mailadres staat erin.', 'goede-hosting' ), __( 'Geen geldig e-mailadres in Bedrijfsgegevens.', 'goede-hosting' ) );
		if ( $local ) {
			$city = goede_hosting_seo_split_city( goede_hosting_seo_company( 'address2' ) );
			$add( '' !== goede_hosting_seo_company( 'address1' ) && '' !== $city['postal'], __( 'Adres met postcode staat erin.', 'goede-hosting' ), __( 'Adres onvolledig: vul in Bedrijfsgegevens straat + huisnummer en "postcode plaats" in.', 'goede-hosting' ) );
		}
	}
	if ( $local ) {
		$invalid = array();
		$hours   = goede_hosting_seo_parse_hours( $sc['hours'], $invalid );
		if ( $invalid ) {
			/* translators: %s: the lines that could not be read. */
			$add( false, '', sprintf( __( 'Openingstijden niet te lezen: %s', 'goede-hosting' ), implode( '; ', $invalid ) ) );
		} else {
			$add( (bool) $hours, __( 'Openingstijden staan erin.', 'goede-hosting' ), __( 'Geen openingstijden (handig voor Google Maps).', 'goede-hosting' ) );
		}
		$invalid = array();
		goede_hosting_seo_parse_special_hours( $sc['special'], $invalid );
		if ( $invalid ) {
			/* translators: %s: the lines that could not be read. */
			$add( false, '', sprintf( __( 'Afwijkende openingstijden niet te lezen: %s', 'goede-hosting' ), implode( '; ', $invalid ) ) );
		}
		$add( '' !== goede_hosting_seo_map_url(), __( 'Link naar Google Maps staat erin.', 'goede-hosting' ), __( 'Geen link naar je Google Bedrijfsprofiel: vul die in bij Kaartlink, of zet hem in de footer.', 'goede-hosting' ) );
	}
	$invalid = array();
	goede_hosting_seo_same_as( $sc['same_as'], $invalid );
	if ( $invalid ) {
		/* translators: %s: lines that are not a web address. */
		$add( false, '', sprintf( __( 'Geen geldig webadres: %s', 'goede-hosting' ), implode( '; ', $invalid ) ) );
	}
	return $checks;
}

/**
 * The Article of a post and its author (Person).
 *
 * @param WP_Post $post Post.
 * @param array   $c    SEO context.
 * @param array   $ids  Graph ids.
 * @param string  $lang Language.
 * @return array Nodes.
 */
function goede_hosting_seo_article_nodes( $post, $c, $ids, $lang ) {
	$nodes       = array();
		$author  = get_userdata( (int) $post->post_author );
		$article = array(
			'@type'            => 'Article',
			'@id'              => $ids['url'] . '#article',
			'isPartOf'         => array( '@id' => $ids['webpage'] ),
			'mainEntityOfPage' => array( '@id' => $ids['webpage'] ),
			'headline'         => mb_substr( wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ), 0, 110 ),
			'datePublished'    => get_post_time( 'c', true, $post ),
			'dateModified'     => get_post_modified_time( 'c', true, $post ),
			'publisher'        => array( '@id' => $ids['organization'] ),
			'inLanguage'       => $lang,
			'wordCount'        => post_password_required( $post ) ? null : goede_hosting_seo_word_count( $post->post_content ),
		);
		$article = array_filter( $article, fn( $v ) => null !== $v );
		if ( $c['image'] ) {
			$article['image'] = array( '@id' => $ids['url'] . '#primaryimage' );
		}
		$sections = wp_list_pluck( (array) get_the_category( $post->ID ), 'name' );
		if ( $sections ) {
			$article['articleSection'] = array_values( $sections );
		}
		$tags = get_the_tags( $post->ID );
		if ( $tags && ! is_wp_error( $tags ) ) {
			$article['keywords'] = array_values( wp_list_pluck( $tags, 'name' ) );
		}
		if ( $author ) {
			$person_id         = $ids['home'] . '#/schema/person/' . $author->ID;
			$article['author'] = array(
				'@id'  => $person_id,
				'name' => $author->display_name,
			);
			$person            = array(
				'@type' => 'Person',
				'@id'   => $person_id,
				'name'  => $author->display_name,
			);
			if ( empty( goede_hosting_seo_settings()['noindex']['author'] ) ) {
				$person['url'] = get_author_posts_url( $author->ID );
			}
			if ( '' !== (string) $author->description ) {
				$person['description'] = wp_strip_all_tags( $author->description );
			}
			$nodes[] = $person;
		}
		$nodes[] = $article;
		return $nodes;
}
