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
 * Page types that can be chosen per page (editor panel SEO).
 *
 * @return array<string, string> schema.org type => label ('' = automatic).
 */
function goede_hosting_seo_page_types() {
	return array(
		''               => __( 'Automatisch', 'goede-hosting' ),
		'WebPage'        => __( 'Gewone pagina', 'goede-hosting' ),
		'AboutPage'      => __( 'Over ons', 'goede-hosting' ),
		'ContactPage'    => __( 'Contact', 'goede-hosting' ),
		'FAQPage'        => __( 'Veelgestelde vragen', 'goede-hosting' ),
		'CollectionPage' => __( 'Overzicht', 'goede-hosting' ),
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
 *
 * @param string $text    One rule per line.
 * @param array  $invalid Gets the lines that could not be read.
 * @return array OpeningHoursSpecification nodes.
 */
function goede_hosting_seo_parse_hours( $text, &$invalid = array() ) {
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
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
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
 * All blocks of a post, flattened (inner blocks and synced patterns included).
 *
 * @param WP_Post|int     $post  Post.
 * @param string|string[] $names Only these block names (empty: all).
 * @return array Parsed blocks.
 */
function goede_hosting_seo_blocks( $post, $names = array() ) {
	$post = get_post( $post );
	if ( ! $post || ! has_blocks( $post->post_content ) ) {
		return array();
	}
	$names = (array) $names;
	$found = array();
	$seen  = array();
	$walk  = function ( $blocks, $depth ) use ( &$walk, &$found, &$seen, $names ) {
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			if ( ! $names || in_array( $block['blockName'], $names, true ) ) {
				$found[] = $block;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$walk( $block['innerBlocks'], $depth + 1 );
			}
			// A synced pattern: its own blocks count as well (published ones, once each).
			$ref = (int) ( $block['attrs']['ref'] ?? 0 );
			if ( 'core/block' === $block['blockName'] && $ref && $depth < 5 && ! isset( $seen[ $ref ] ) ) {
				$seen[ $ref ] = true;
				$pattern      = get_post( $ref );
				if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status ) {
					$walk( parse_blocks( $pattern->post_content ), $depth + 1 );
				}
			}
		}
	};
	$walk( parse_blocks( $post->post_content ), 0 );
	return $found;
}

/**
 * Questions and answers from Details blocks whose summary is a question.
 *
 * @param WP_Post $post Post.
 * @return array Question nodes.
 */
function goede_hosting_seo_faq( $post ) {
	$questions = array();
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
	$type = array_key_exists( $sc['type'], goede_hosting_seo_org_types() ) ? $sc['type'] : 'Organization';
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
				'addressCountry'  => strtoupper( (string) $sc['country'] ),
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
	$same_as = goede_hosting_seo_same_as( $sc['same_as'] );
	if ( $same_as ) {
		$node['sameAs'] = $same_as;
	}
	if ( goede_hosting_seo_is_local( $type ) ) {
		$hours = goede_hosting_seo_parse_hours( $sc['hours'] );
		if ( $hours ) {
			$node['openingHoursSpecification'] = $hours;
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
		$own = $post ? (string) get_post_meta( $post->ID, '_gh_seo_schema', true ) : '';
		if ( '' !== $own && array_key_exists( $own, goede_hosting_seo_page_types() ) ) {
			$type = $own;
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
				$graph[] = $person;
			}
			$graph[] = $article;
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
	$local   = goede_hosting_seo_is_local( (string) $sc['type'] );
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
	}
	$invalid = array();
	goede_hosting_seo_same_as( $sc['same_as'], $invalid );
	if ( $invalid ) {
		/* translators: %s: lines that are not a web address. */
		$add( false, '', sprintf( __( 'Geen geldig webadres: %s', 'goede-hosting' ), implode( '; ', $invalid ) ) );
	}
	return $checks;
}
