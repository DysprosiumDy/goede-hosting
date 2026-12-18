<?php
/**
 * Tests for the pure functions of the SEO module (no WordPress needed).
 *
 *     php tests/php/run.php
 *
 * Exits with 1 when a test fails. Fixtures shared with the JS tests live in
 * tests/fixtures/ (so PHP and JS measure and fill the same way).
 *
 * @package GoedeHosting
 */

// phpcs:disable -- test code.

require __DIR__ . '/bootstrap.php';
require dirname( __DIR__, 2 ) . '/includes/capabilities.php';
$seo = dirname( __DIR__, 2 ) . '/includes/seo/';
require $seo . 'lib/text.php';
require $seo . 'lib/paths.php';
require $seo . 'lib/store.php';
require $seo . 'lib/render.php';
require $seo . 'meta.php';
require $seo . 'schema/schema.php';
require dirname( __DIR__, 2 ) . '/includes/parsers.php';
require dirname( __DIR__, 2 ) . '/includes/company.php';
require $seo . 'import.php';
require $seo . 'redirects/admin.php';
require $seo . 'changes.php';
require dirname( __DIR__, 2 ) . '/includes/contact-form/client-ip.php';
require $seo . 'search-console/api.php';
require $seo . 'settings.php';
require $seo . 'sitemap.php';
require dirname( __DIR__, 2 ) . '/includes/footer-blocks.php';
require dirname( __DIR__, 2 ) . '/includes/images/lib.php';

$failed = 0;
$passed = 0;
function check( $name, $actual, $expected ) {
	global $failed, $passed;
	if ( $actual === $expected ) {
		++$passed;
		return;
	}
	++$failed;
	echo "FAIL  $name\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}

// --- Templates and lengths ---------------------------------------------------
check( 'fill: title template', goede_hosting_seo_fill( '{titel} {scheiding} {sitenaam}', array( 'titel' => 'Contact' ) ), 'Contact · Goede Hosting' );
check( 'fill: empty slogan leaves no dangling separator', goede_hosting_seo_fill( '{sitenaam} {scheiding} {slogan}' ), 'Goede Hosting' );
check( 'fill: unknown variables disappear', goede_hosting_seo_fill( '{titel} {onbekend}', array( 'titel' => 'A' ) ), 'A' );
check( 'trim: short text unchanged', goede_hosting_seo_trim( 'Korte tekst.', 155 ), 'Korte tekst.' );
check( 'trim: ends at a sentence', goede_hosting_seo_trim( 'Eerste zin is hier lang genoeg om te tellen. Tweede zin gaat nog veel verder door en is te lang.', 60 ), 'Eerste zin is hier lang genoeg om te tellen.' );
check( 'trim: cuts at a word with an ellipsis', goede_hosting_seo_trim( 'een twee drie vier vijf zes zeven acht negen tien', 30 ), 'een twee drie vier vijf zes…' );
check( 'word count: accents count as letters', goede_hosting_seo_word_count( '<p>Één twee drieën</p>' ), 3 );

$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/title-width.json' ), true );
check( 'width table: PHP and fixture are the same', json_decode( json_encode( goede_hosting_seo_width_table() ), true ), $fixture['table'] ); // Through JSON: 10.0 and 10 are the same there.
foreach ( $fixture['cases'] as $case ) {
	check( 'title width: ' . $case['text'], round( goede_hosting_seo_title_width( $case['text'] ), 1 ), (float) $case['width'] );
}

// --- Paths --------------------------------------------------------------------
check( 'path: full URL of this site', goede_hosting_redirect_normalize( 'https://example.org/Diensten/seo/?x=1' ), '/Diensten/seo?x=1' );
check( 'path: double slashes and trailing slash', goede_hosting_redirect_normalize( '//a//b/' ), '//a//b/' ); // Another site (protocol-relative).
check( 'path: plain path', goede_hosting_redirect_normalize( 'oude-pagina//sub/' ), '/oude-pagina/sub' );
check( 'path: another site stays as it is', goede_hosting_redirect_normalize( 'https://other.example/x' ), 'https://other.example/x' );
check( 'path: decoded', goede_hosting_redirect_normalize( '/caf%C3%A9/' ), '/café' );
check( 'external: protocol-relative', goede_hosting_seo_is_external( '//evil.example' ), true );
check( 'external: path', goede_hosting_seo_is_external( '/contact/' ), false );

// --- Settings store -------------------------------------------------------------
$defaults = array(
	'sep'     => '·',
	'titles'  => array(
		'home'   => '{sitenaam}',
		'single' => '{titel}',
	),
	'exclude' => array(),
	'llms'    => true,
);
check(
	'diff: only what differs is stored',
	goede_hosting_seo_settings_diff(
		array(
			'sep'     => '|',
			'titles'  => array(
				'home'   => '{sitenaam}',
				'single' => 'Eigen {titel}',
			),
			'exclude' => array( 'post_type:post' ),
			'llms'    => true,
		),
		$defaults
	),
	array(
		'sep'     => '|',
		'titles'  => array( 'single' => 'Eigen {titel}' ),
		'exclude' => array( 'post_type:post' ),
	)
);
check( 'diff: all defaults store nothing', goede_hosting_seo_settings_diff( $defaults, $defaults ), array() );
check( 'to input: stored list becomes form map', goede_hosting_seo_settings_to_input( array( 'exclude' => array( 'post_type:post' ) ) ), array( 'exclude' => array( 'post' => 1 ) ) );
check( 'to input: form map stays', goede_hosting_seo_settings_to_input( array( 'exclude' => array( 'page' => '1' ) ) ), array( 'exclude' => array( 'page' => 1 ) ) );

// --- Visitor IP behind proxies --------------------------------------------------
$cf = GOEDE_HOSTING_CLOUDFLARE_RANGES;
check( 'ip range: IPv4 inside', goede_hosting_ip_in_range( '104.16.5.9', '104.16.0.0/13' ), true );
check( 'ip range: IPv4 just outside', goede_hosting_ip_in_range( '104.24.0.1', '104.16.0.0/13' ), false );
check( 'ip range: IPv6 /29', goede_hosting_ip_in_range( '2a06:98c7::1', '2a06:98c0::/29' ), true );
check( 'ip range: IPv6 outside /29', goede_hosting_ip_in_range( '2a06:98c8::1', '2a06:98c0::/29' ), false );
check( 'ip range: v4 never matches v6', goede_hosting_ip_in_range( '1.2.3.4', '2400:cb00::/32' ), false );
check( 'client ip: Cloudflare recognised without config', goede_hosting_pick_client_ip( '162.158.1.1', '198.51.100.7', '', $cf, $cf ), '198.51.100.7' );
check( 'client ip: fake CF header from a normal address ignored', goede_hosting_pick_client_ip( '198.51.100.9', '1.1.1.1', '', $cf, $cf ), '198.51.100.9' );
check( 'client ip: proxy header ignored from an untrusted address', goede_hosting_pick_client_ip( '198.51.100.9', '', '1.1.1.1', $cf, $cf ), '198.51.100.9' );
check( 'client ip: load balancer in the network, last untrusted entry wins', goede_hosting_pick_client_ip( '10.0.0.2', '', '6.6.6.6, 198.51.100.7, 10.0.0.1', $cf, $cf ), '198.51.100.7' );
check( 'client ip: own trusted proxy', goede_hosting_pick_client_ip( '203.0.113.5', '', '198.51.100.7', $cf, array_merge( array( '203.0.113.0/24' ), $cf ) ), '198.51.100.7' );

// --- Search Console ------------------------------------------------------------------
check( 'gsc: domain property first, then the URL prefix, other sites left out', goede_hosting_gsc_sort_properties( array( 'https://example.org/', 'https://other.example/', 'sc-domain:example.org', 'http://www.example.org/' ), 'https://example.org/' ), array( 'sc-domain:example.org', 'https://example.org/', 'http://www.example.org/' ) );
check( 'gsc: path of a page', goede_hosting_gsc_path( 'https://example.org/contact/?a=1' ), '/contact/?a=1' );
check( 'gsc: home page', goede_hosting_gsc_path( 'https://example.org' ), '/' );
check( 'gsc: numbers rounded, CTR in percent', goede_hosting_gsc_numbers( array( 'clicks' => 3, 'impressions' => 120, 'ctr' => 0.025, 'position' => 8.456 ) ), array( 3, 120, 2.5, 8.5 ) );

// --- Schema helpers ----------------------------------------------------------------
$invalid = array();
$closed  = array();
$hours   = goede_hosting_seo_parse_hours( "ma-vr 09:00-17:00\nza 10.00-14.00\nzondag dicht\nkerst", $invalid, $closed );
check( 'hours: two rules', count( $hours ), 2 );
check( 'hours: weekdays', $hours[0]['dayOfWeek'], array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ) );
check( 'hours: dot as time separator', $hours[1]['opens'], '10:00' );
check( 'hours: unreadable line reported', $invalid, array( 'kerst' ) );
check( 'hours: closed day', $closed, array( 'Sunday' ) );
$hours = goede_hosting_seo_parse_hours( "Ma 10:00-17:00\nDi 10:00-17:00\nWo Gesloten\nDo 10:00-17:00\nVr 10:00-14:30\nza-zo: closed\nfeestdag gesloten", $invalid, $closed );
check( 'hours: one line per day, capitals', array( count( $hours ), $hours[3]['dayOfWeek'], $hours[3]['closes'] ), array( 4, array( 'Friday' ), '14:30' ) );
check( 'hours: closed days in week order, ranges', $closed, array( 'Wednesday', 'Saturday', 'Sunday' ) );
check( 'hours: unknown day before gesloten reported', $invalid, array( 'feestdag gesloten' ) );
$special = goede_hosting_seo_parse_special_hours( "25-12 gesloten\nOudjaarsdag: 31-12 09:00-14:00\n27-12 t/m 02-01 dicht\n01-03-2026 gesloten\n11-11 gesloten\n30-02 gesloten\nkerst", $invalid, '2026-11-29' );
check( 'special hours: past dated line dropped, four kept', count( $special ), 4 );
check( 'special hours: closed all day', array( $special[0]['opens'], $special[0]['closes'], $special[0]['validFrom'], $special[0]['validThrough'] ), array( '00:00', '00:00', '2026-12-25', '2026-12-25' ) );
check( 'special hours: name before the date, own hours', array( $special[1]['opens'], $special[1]['closes'], $special[1]['validFrom'] ), array( '09:00', '14:00', '2026-12-31' ) );
check( 'special hours: period into the next year', array( $special[2]['validFrom'], $special[2]['validThrough'] ), array( '2026-12-27', '2027-01-02' ) );
check( 'special hours: no year and past this year means next year', $special[3]['validFrom'], '2027-11-11' );
check( 'special hours: unreadable and impossible dates reported', $invalid, array( '30-02 gesloten', 'kerst' ) );
check( 'city: Dutch postal code', goede_hosting_seo_split_city( '6546 VD Nijmegen' ), array( 'postal' => '6546 VD', 'city' => 'Nijmegen' ) );
check( 'city: Belgian postal code', goede_hosting_seo_split_city( '9000 Gent' ), array( 'postal' => '9000', 'city' => 'Gent' ) );

// --- Keyphrase suggestion ------------------------------------------------------------
check( 'keyphrase: from title', goede_hosting_seo_suggest_keyphrase( 'De beste webhosting van Nijmegen voor jou' ), 'beste webhosting van nijmegen' );
check( 'keyphrase: punctuation goes', goede_hosting_seo_suggest_keyphrase( 'Contact & route!' ), 'contact route' );

// --- Import --------------------------------------------------------------------------
check( 'yoast vars', goede_hosting_seo_import_vars( '%%title%% %%sep%% %%sitename%% %%onbekend%%', 'yoast' ), '{titel} {scheiding} {sitenaam}' );
check( 'rank math vars', goede_hosting_seo_import_vars( '%title% %sep% %sitename%', 'rankmath' ), '{titel} {scheiding} {sitenaam}' );
check( 'import regex: leading slash added', goede_hosting_seo_import_regex( '^blog/(.*)' ), '^/blog/(.*)' );
check( 'import regex: slash kept', goede_hosting_seo_import_regex( '^/ok' ), '^/ok' );
check( 'import array: never an object (object injection)', goede_hosting_seo_import_array( 'O:8:"stdClass":0:{}' ), array() );
check( 'import array: plain array read', goede_hosting_seo_import_array( 'a:1:{i:0;s:7:"noindex";}' ), array( 'noindex' ) );

// --- Redirect import formats -------------------------------------------------------------
$rows = goede_hosting_redirect_parse_import(
	implode(
		"\n",
		array(
			'oud,nieuw,code',
			'/csv-oud,/csv-nieuw/,302',
			'Redirect 301 /apache-oud /apache-nieuw/',
			'RedirectMatch 301 ^/am/(.*)$ /am-nieuw/$1',
			'Redirect gone /weg',
			'RewriteRule ^rw-oud/?$ /rw-nieuw/ [R=301,L]',
			'RewriteRule ^intern$ /index.php [L]',
			'rewrite ^/ng-oud$ /ng-nieuw/ permanent;',
			'location = /ng2 { return 301 /ng2-nieuw/; }',
		)
	)
);
check( 'import: rows found (header and internal rewrite skipped)', count( $rows ), 7 );
check( 'import: CSV', $rows[0], array( 'source' => '/csv-oud', 'target' => '/csv-nieuw/', 'code' => 302, 'regex' => false ) );
check( 'import: RedirectMatch is a pattern', $rows[2]['regex'], true );
check( 'import: gone is 410', $rows[3]['code'], 410 );
check( 'import: simple RewriteRule becomes an address', array( $rows[4]['source'], $rows[4]['regex'] ), array( '/rw-oud', false ) );
check( 'import: nginx location', $rows[6]['source'], '/ng2' );

// --- Profile links and company details -------------------------------------------
$invalid = array();
check( 'same_as: urls kept, others reported', array( goede_hosting_seo_same_as( "https://www.facebook.com/x\n\nfacebook.com/y\nhttps://www.facebook.com/x", $invalid ), $invalid ), array( array( 'https://www.facebook.com/x' ), array( 'facebook.com/y' ) ) );
check( 'company field: phone_e164', goede_hosting_company_sanitize_field( 'phone_e164', '+31 (0)6 1234 5678', array() ), '+31612345678' );
check( 'company field: whatsapp digits', goede_hosting_company_sanitize_field( 'whatsapp', '+31 6-12', array() ), '31612' );
check( 'company field: textarea keeps lines, max', goede_hosting_company_sanitize_field( 'hours', "ma 9:00-12:00\nwo gesloten", array( 'type' => 'textarea', 'max' => 15 ) ), "ma 9:00-12:00\nw" );
check( 'company field: checkbox', array( goede_hosting_company_sanitize_field( 'x', '0', array( 'type' => 'checkbox' ) ), goede_hosting_company_sanitize_field( 'x', 'on', array( 'type' => 'checkbox' ) ) ), array( '', '1' ) );
check( 'shared_read: nested, missing, non-scalar', array( goede_hosting_company_shared_read( array( 'schema' => array( 'hours' => 'x' ) ), array( 'schema', 'hours' ) ), goede_hosting_company_shared_read( 'goede_hosting_seo', array( 'schema', 'hours' ) ), goede_hosting_company_shared_read( array( 'hours' => array( 1 ) ), array( 'hours' ) ) ), array( 'x', '', '' ) );

// --- Profielen and Openingstijden: stored in Bedrijfsgegevens ----------------------
$GLOBALS['gh_test_options'] = array(
	'goedehosting_company' => array( 'email' => 'a@b.nl' ),
	'goede_hosting_seo'    => array( '_v' => 2, 'home_desc' => 'Eigen', 'schema' => array( 'name' => 'X', 'hours' => "ma 10:00-17:00\nwo gesloten", 'same_as' => '' ) ),
);
goede_hosting_company_shared_adopt();
check( 'adopt: SEO hours move to Bedrijfsgegevens', $GLOBALS['gh_test_options']['goedehosting_company'], array( 'email' => 'a@b.nl', 'hours' => "ma 10:00-17:00\nwo gesloten" ) );
check( 'adopt: SEO option keeps the rest, without the shared keys', $GLOBALS['gh_test_options']['goede_hosting_seo'], array( '_v' => 2, 'home_desc' => 'Eigen', 'schema' => array( 'name' => 'X' ) ) );
$before = $GLOBALS['gh_test_options'];
goede_hosting_company_shared_adopt();
check( 'adopt: nothing left to move the second time', $GLOBALS['gh_test_options'], $before );
$GLOBALS['gh_test_options']['goede_hosting_seo']['schema']['hours'] = 'vr 09:00-12:00';
goede_hosting_company_shared_adopt();
check( 'adopt: a filled-in company value wins', array( $GLOBALS['gh_test_options']['goedehosting_company']['hours'], isset( $GLOBALS['gh_test_options']['goede_hosting_seo']['schema']['hours'] ) ), array( "ma 10:00-17:00\nwo gesloten", false ) );
check( 'overlay: SEO settings show the company values', goede_hosting_company_shared_overlay( array( 'schema' => array( 'name' => 'X', 'hours' => 'oud', 'same_as' => 'oud' ) ) ), array( 'schema' => array( 'name' => 'X', 'hours' => "ma 10:00-17:00\nwo gesloten", 'same_as' => '' ) ) );
goede_hosting_company_shared_store( array( 'same_as' => 'https://www.facebook.com/x' ) );
check( 'store: only the keys sent change', $GLOBALS['gh_test_options']['goedehosting_company'], array( 'email' => 'a@b.nl', 'hours' => "ma 10:00-17:00\nwo gesloten", 'profiles' => 'https://www.facebook.com/x' ) );
goede_hosting_company_shared_store( array( 'hours' => '' ) );
check( 'store: emptied is emptied', $GLOBALS['gh_test_options']['goedehosting_company']['hours'], '' );
$GLOBALS['gh_test_options']['goede_hosting_seo'] = 'kapot';
goede_hosting_company_shared_adopt();
check( 'adopt: a broken SEO option is left alone', $GLOBALS['gh_test_options']['goede_hosting_seo'], 'kapot' );

// --- Capabilities: Bedrijfsgegevens and SEO for everyone who can edit pages ---------
check( 'capability: company default is edit_pages', goede_hosting_company_capability(), 'edit_pages' );
check( 'capability: SEO default is edit_pages', goede_hosting_seo_capability(), 'edit_pages' );
check( 'capability: options.php saves Bedrijfsgegevens with the company capability', goede_hosting_company_option_page_capability(), 'edit_pages' );
check( 'capability: options.php saves the SEO settings with the SEO capability', goede_hosting_seo_option_page_capability(), 'edit_pages' );
$GLOBALS['gh_test_filters']['goede_hosting_company_capability'] = fn() => 'manage_options';
$GLOBALS['gh_test_filters']['goede_hosting_seo_capability']     = fn() => 'edit_others_pages';
check( 'capability: a site can tighten Bedrijfsgegevens', array( goede_hosting_company_capability(), goede_hosting_company_option_page_capability() ), array( 'manage_options', 'manage_options' ) );
check( 'capability: a site can change the SEO capability', array( goede_hosting_seo_capability(), goede_hosting_seo_option_page_capability() ), array( 'edit_others_pages', 'edit_others_pages' ) );
$GLOBALS['gh_test_filters']['goede_hosting_company_capability'] = fn() => '';
$GLOBALS['gh_test_filters']['goede_hosting_seo_capability']     = fn() => null;
check( 'capability: an empty filter result falls back to edit_pages', array( goede_hosting_company_capability(), goede_hosting_seo_capability() ), array( 'edit_pages', 'edit_pages' ) );
$GLOBALS['gh_test_filters'] = array();
$GLOBALS['gh_test_caps']    = array( 'edit_pages' );
check( 'capability: an Editor is no SEO administrator (verification codes, transfer)', goede_hosting_seo_can_admin(), false );
$GLOBALS['gh_test_caps'] = array( 'edit_pages', 'manage_options' );
check( 'capability: an administrator is', goede_hosting_seo_can_admin(), true );
$GLOBALS['gh_test_caps'] = array();

// --- Footer blocks: credit and social media icons ------------------------------------------
check( 'credit: link to goedehosting.nl in a new tab', goede_hosting_credit_link(), '<a class="goedehosting-credit-link" href="https://goedehosting.nl/" target="_blank" rel="noopener">Gebouwd door Goede Hosting</a>' );
$links = goede_hosting_social_links( "https://www.youtube.com/@chiropro4435\r\n https://www.instagram.com/chiroprolent/ \nhttps://g.page/r/abc\nhttps://instagram.com/second\nhttps://nl.linkedin.com/company/x\nniet-een-adres\nhttps://evil.com/instagram.com" );
check( 'social: platforms in the order typed, one per platform, no icon for others', array_column( $links, 'slug' ), array( 'youtube', 'instagram', 'linkedin' ) );
check( 'social: the first URL of a platform is kept', $links[1]['url'], 'https://www.instagram.com/chiroprolent/' );
check( 'social: no profiles, no links', goede_hosting_social_links( '' ), array() );
check( 'social: only http(s)', goede_hosting_social_links( "javascript:alert(1)//instagram.com\nftp://instagram.com/x" ), array() );

// --- Old sitemap addresses ------------------------------------------------------------------
check( 'old sitemap: Yoast / Rank Math index', goede_hosting_seo_sitemap_is_old_address( '/sitemap_index.xml' ), true );
check( 'old sitemap: sitemap.xml, any case', goede_hosting_seo_sitemap_is_old_address( '/Sitemap.XML' ), true );
check( 'old sitemap: not the WordPress sitemap', goede_hosting_seo_sitemap_is_old_address( '/wp-sitemap.xml' ), false );
check( 'old sitemap: not a Yoast sub-sitemap', goede_hosting_seo_sitemap_is_old_address( '/page-sitemap.xml' ), false );
$GLOBALS['gh_test_options']['home'] = 'https://example.org';
$_SERVER['REQUEST_URI'] = '/sitemap_index.xml?x=1';
check( 'old sitemap: request path of the site', goede_hosting_seo_sitemap_is_old_address( goede_hosting_seo_request_path()['path'] ), true );
unset( $_SERVER['REQUEST_URI'] );

// --- Automatic description ------------------------------------------------------------------
$intro = '<p>Hieronder vind je antwoorden op de vragen die we het vaakst horen.</p>';
check( 'auto description: hidden paragraph left out', goede_hosting_seo_auto_from_html( $intro . '<p class="faq-no-results" role="status" hidden>Geen vragen gevonden. Neem gerust contact met ons op.</p>' ), 'Hieronder vind je antwoorden op de vragen die we het vaakst horen.' );
check( 'auto description: aria-hidden paragraph left out', goede_hosting_seo_auto_from_html( $intro . '<p aria-hidden="true">Deze tekst is alleen voor de vorm en wordt niet voorgelezen.</p>' ), 'Hieronder vind je antwoorden op de vragen die we het vaakst horen.' );
check( 'auto description: class with "hidden" in its name still counts', goede_hosting_seo_auto_from_html( '<p class="is-hidden-mobile">Deze alinea is gewoon zichtbaar op een computer.</p>' ), 'Deze alinea is gewoon zichtbaar op een computer.' );
check( 'auto description: excerpt goes first', goede_hosting_seo_auto_from_html( $intro, 'Eigen samenvatting.' ), 'Eigen samenvatting.' );

// --- SEO change file ------------------------------------------------------------------------
$file = goede_hosting_seo_changes_parse( json_encode( array(
	'format'  => 'goede-hosting-seo-changes',
	'version' => 1,
	'site'    => 'https://www.chiropro.nl/',
	'title'   => 'Fase 1',
	'media'   => array( 'a.jpg' => str_repeat( 'a', 40 ), 'b.jpg' => 'geen-sha1' ),
	'changes' => array(
		array( 'id' => 't1', 'type' => 'seo_title', 'page' => 'https://chiropro.nl/baby-kind/?x=1', 'old' => ' Oud ', 'new' => 'Nieuw' ),
		array( 'id' => 'n1', 'type' => 'noindex', 'page' => '/bedankt/', 'new' => true ),
		array( 'id' => 'r1', 'type' => 'redirect', 'from' => '/oud/', 'to' => 'nieuw/', 'code' => 404 ),
		array( 'id' => 'r2', 'type' => 'redirect', 'from' => '/', 'to' => '/x/' ),
		array( 'id' => 'p1', 'type' => 'new_page', 'path' => '/klachten/scoliose', 'title' => 'Scoliose', 'content' => 'x', 'seo' => array( 'title' => 'S' ) ),
		array( 'id' => 'c1', 'type' => 'content', 'page' => '/', 'old_sha1' => 'abc', 'new' => 'x' ),
		array( 'id' => 'x1', 'type' => 'verwijderen', 'page' => '/' ),
		array( 'id' => 't1', 'type' => 'task', 'title' => 'Twee keer' ),
		array( 'type' => 'alt', 'image' => '/wp-content/uploads/a.jpg' ),
	),
) ) );
check( 'changes: file read', is_array( $file ) ? count( $file['changes'] ) : $file, 9 );
check( 'changes: only valid sha1s in the media list', $file['media'], array( 'a.jpg' => str_repeat( 'a', 40 ) ) );
check( 'changes: page from a full URL, without query', $file['changes'][0]['page'], '/baby-kind/' );
check( 'changes: old and new trimmed', array( $file['changes'][0]['old'], $file['changes'][0]['new'], $file['changes'][0]['has_old'] ), array( 'Oud', 'Nieuw', true ) );
check( 'changes: noindex without old', array( $file['changes'][1]['new'], $file['changes'][1]['has_old'] ), array( true, false ) );
check( 'changes: redirect target made a path, unknown code refused', array( $file['changes'][2]['to'], $file['changes'][2]['code'], isset( $file['changes'][2]['error'] ) ), array( '/nieuw/', 404, true ) );
check( 'changes: no redirect from the front page', isset( $file['changes'][3]['error'] ), true );
check( 'changes: new page path gets a slash, draft by default', array( $file['changes'][4]['path'], $file['changes'][4]['post_status'], $file['changes'][4]['seo']['title'] ), array( '/klachten/scoliose/', 'draft', 'S' ) );
check( 'changes: old_sha1 must be a sha1', isset( $file['changes'][5]['error'] ), true );
check( 'changes: unknown type refused', isset( $file['changes'][6]['error'] ), true );
check( 'changes: an id used twice refused, both times', array( isset( $file['changes'][7]['error'] ), isset( $file['changes'][0]['error'] ) ), array( true, true ) );
check( 'changes: a missing field refused, missing id numbered', array( $file['changes'][8]['id'], isset( $file['changes'][8]['error'] ) ), array( 'wijziging-9', true ) );
$file = goede_hosting_seo_changes_parse( json_encode( array(
	'format'  => 'goede-hosting-seo-changes',
	'version' => 1,
	'changes' => array(
		array( 'id' => 'a', 'type' => 'alt', 'image' => '/u/a.jpg', 'new' => ' ' ),
		array( 'id' => 'g', 'type' => 'redirect', 'from' => 'https://example.org/Oud/?p=12', 'code' => 410 ),
		array( 'id' => 'q', 'type' => 'redirect', 'from' => '/oud/', 'to' => 'https://example.org/nieuw/?x=1' ),
		array( 'id' => 'e', 'type' => 'redirect', 'from' => '/weg/', 'to' => 'https://elders.nl/a/' ),
	),
) ) );
check( 'changes: an empty alt text is refused', isset( $file['changes'][0]['error'] ), true );
check( 'changes: 410 needs no target, from keeps its query', array( $file['changes'][1]['from'], $file['changes'][1]['to'], isset( $file['changes'][1]['error'] ) ), array( '/Oud?p=12', '', false ) );
check( 'changes: redirect to this site becomes a path with its query', array( $file['changes'][2]['from'], $file['changes'][2]['to'] ), array( '/oud', '/nieuw/?x=1' ) );
check( 'changes: redirect to another site stays a URL', $file['changes'][3]['to'], 'https://elders.nl/a/' );
$GLOBALS['gh_test_options']['home'] = 'https://example.org/site';
check( 'changes: page URL of a site in a subfolder', array( goede_hosting_seo_changes_path( 'https://example.org/site/over/?a=1' ), goede_hosting_seo_changes_path( 'https://example.org/site' ), goede_hosting_seo_changes_path( '/over/' ) ), array( '/over/', '/', '/over/' ) );
$GLOBALS['gh_test_options']['home'] = 'https://example.org';
check( 'changes: not a change file', is_wp_error( goede_hosting_seo_changes_parse( '{"format":"iets anders"}' ) ), true );
check( 'changes: newer version refused', is_wp_error( goede_hosting_seo_changes_parse( '{"format":"goede-hosting-seo-changes","version":2,"changes":[{}]}' ) ), true );

$field = array( 'has_old' => true, 'old' => 'Oud', 'new' => 'Nieuw' );
check( 'field status: old value still there', goede_hosting_seo_changes_field_status( 'Oud', $field ), 'ready' );
check( 'field status: already the new value', goede_hosting_seo_changes_field_status( ' Nieuw', $field ), 'done' );
check( 'field status: changed since', goede_hosting_seo_changes_field_status( 'Iets anders', $field ), 'conflict' );
check( 'field status: no old means the field must be empty', goede_hosting_seo_changes_field_status( '', array( 'has_old' => false, 'old' => '', 'new' => 'X' ) ), 'ready' );
check( 'field status: no old and filled in', goede_hosting_seo_changes_field_status( 'Eigen', array( 'has_old' => false, 'old' => '', 'new' => 'X' ) ), 'conflict' );
check( 'field status: noindex stored as "1"', goede_hosting_seo_changes_field_status( '1', array( 'has_old' => false, 'old' => false, 'new' => true ) ), 'done' );

$page = "<!-- wp:heading {\"level\":1} -->\n<h1>Chiropractor in Lent</h1>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p>Lees <a href=\"/x/\">hier</a> meer. Hier ook.</p>\n<!-- /wp:paragraph -->";
check( 'replace: once, ready', goede_hosting_seo_changes_replace_status( $page, 'Chiropractor in Lent', 'Chiropractor in Nijmegen-Lent' ), array( 'ready', '' ) );
check( 'replace: done when the new text is there', goede_hosting_seo_changes_replace_status( str_replace( 'in Lent', 'in Nijmegen-Lent', $page ), 'Chiropractor in Lent', 'Chiropractor in Nijmegen-Lent' )[0], 'done' );
check( 'replace: new text containing the old one counts as done', goede_hosting_seo_changes_replace_status( str_replace( 'Lent<', 'Lent en Nijmegen<', $page ), 'in Lent', 'in Lent en Nijmegen' )[0], 'done' );
check( 'replace: not found', goede_hosting_seo_changes_replace_status( $page, 'Bestaat niet', 'X' )[0], 'blocked' );
check( 'replace: more than once', goede_hosting_seo_changes_replace_status( $page, 'ier', 'X' )[0], 'blocked' );
check( 'replace: replaced', goede_hosting_seo_changes_replace( $page, '>hier</a>', '>meer over nekklachten</a>' ), str_replace( '>hier</a>', '>meer over nekklachten</a>', $page ) );
check( 'replace: may not touch the blocks', is_wp_error( goede_hosting_seo_changes_replace( $page, '<!-- /wp:heading -->', '' ) ), true );
check( 'replace: shortening is ready, not done', goede_hosting_seo_changes_replace_status( '<h1>Chiropractor in Lent | Chiropro</h1>', 'Chiropractor in Lent | Chiropro', 'Chiropractor in Lent' )[0], 'ready' );
check( 'replace: shortened text counts as done afterwards', goede_hosting_seo_changes_replace_status( '<h1>Chiropractor in Lent</h1>', 'Chiropractor in Lent | Chiropro', 'Chiropractor in Lent' )[0], 'done' );
check( 'yes/no values', array_map( 'goede_hosting_seo_changes_bool', array( true, 'false', '0', 1, 'ja', 'misschien', null ) ), array( true, false, false, true, true, null, null ) );
check( 'replace: may not break block attributes', is_wp_error( goede_hosting_seo_changes_replace( '<!-- wp:x/y {"t":"Oud"} /-->', 'Oud"', 'Oud' ) ), true );
check( 'replace: attribute text may change', goede_hosting_seo_changes_replace( '<!-- wp:x/y {"t":"Oud"} /-->', '"Oud"', '"Nieuw"' ), '<!-- wp:x/y {"t":"Nieuw"} /-->' );
check( 'replace: empty new text means deleting', goede_hosting_seo_changes_replace( '<p>Weg ermee. Blijft.</p>', 'Weg ermee. ', '' ), '<p>Blijft.</p>' );
check( 'replace: may not add a block', is_wp_error( goede_hosting_seo_changes_replace( $page, '<p>Lees', '<!-- wp:paragraph --><p>Lees' ) ), true );
check( 'block names', goede_hosting_seo_changes_block_names( $page . '<!-- wp:chiropro/hero {"a":1} /-->' ), array( 'heading', 'paragraph', 'chiropro/hero' ) );

$map = array( 'a.jpg' => array( 'id' => 12, 'url' => 'https://example.org/wp-content/uploads/a.jpg' ) );
check( 'tokens: id in attributes, URL in markup', goede_hosting_seo_changes_tokens( '<!-- wp:image {"id":"{{media-id:a.jpg}}"} --><img src="{{media:a.jpg}}" class="wp-image-{{media-id:a.jpg}}"/>', $map ), '<!-- wp:image {"id":12} --><img src="https://example.org/wp-content/uploads/a.jpg" class="wp-image-12"/>' );
check( 'tokens: files used', goede_hosting_seo_changes_token_files( '{{media:a.jpg}} "{{media-id:a.jpg}}" {{media:b.png}}' ), array( 'a.jpg', 'b.png' ) );
check( 'image: size variant to the original', goede_hosting_seo_changes_original_image( '/wp-content/uploads/2026/11/team-300x200.jpg' ), '/wp-content/uploads/2026/11/team.jpg' );
check( 'image: WebP copy to the original', goede_hosting_seo_changes_original_image( '/u/team-300x200.jpg.webp' ), '/u/team.jpg' );
check( 'image: .jpe WebP copy', goede_hosting_seo_changes_original_image( '/u/oud.jpe.webp' ), '/u/oud.jpe' );
check( 'image: a real .webp upload stays', goede_hosting_seo_changes_original_image( '/u/foto.webp' ), '/u/foto.webp' );
check( 'image: paths to try include -scaled', goede_hosting_seo_changes_image_paths( '/u/foto-300x200.jpg' ), array( '/u/foto-300x200.jpg', '/u/foto.jpg', '/u/foto-scaled.jpg' ) );
check( 'image: scaled to the original', goede_hosting_seo_changes_original_image( '/wp-content/uploads/foto-scaled.JPG' ), '/wp-content/uploads/foto.JPG' );
check( 'parent path', array( goede_hosting_seo_changes_parent_path( '/a/b/' ), goede_hosting_seo_changes_parent_path( '/a/' ) ), array( '/a/', '/' ) );
check( 'host: www and case ignored', goede_hosting_seo_changes_host( 'https://WWW.Chiropro.nl/' ), goede_hosting_seo_changes_host( 'https://chiropro.nl' ) );

// --- Afbeeldingen (WebP copies) ------------------------------------------------
check( 'images: copy name adds .webp', goede_hosting_images_copy_name( '/up/2026/11/foto-300x200.jpg' ), '/up/2026/11/foto-300x200.jpg.webp' );
check( 'images: copy name keeps the query at the end', goede_hosting_images_copy_name( 'https://x.nl/a.jpg?v=2' ), 'https://x.nl/a.jpg.webp?v=2' );
check( 'images: JPEG and PNG only', array_map( 'goede_hosting_images_mime_ok', array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml' ) ), array( true, true, false, false, false ) );
$gh_lookup = function ( $url ) {
	return false !== strpos( $url, 'geen-kopie' ) ? '' : goede_hosting_images_copy_name( $url );
};
check(
	'images: src and srcset swapped, data-src and others left alone',
	goede_hosting_images_swap_tag( '<img data-src="/u/a.jpg" src="/u/a.jpg" srcset="/u/a-300x200.jpg 300w, /u/geen-kopie.jpg 600w" alt="a.jpg">', $gh_lookup ),
	'<img data-src="/u/a.jpg" src="/u/a.jpg.webp" srcset="/u/a-300x200.jpg.webp 300w, /u/geen-kopie.jpg 600w" alt="a.jpg">'
);
check( 'images: nothing to swap leaves the tag as it was', goede_hosting_images_swap_tag( '<img src="/u/geen-kopie.jpg" srcset="/u/geen-kopie.jpg 1x,/u/geen-kopie-2.jpg 2x">', $gh_lookup ), '<img src="/u/geen-kopie.jpg" srcset="/u/geen-kopie.jpg 1x,/u/geen-kopie-2.jpg 2x">' );
check(
	'images: a comma inside an address does not split the srcset',
	goede_hosting_images_swap_tag( '<img srcset="https://cdn.nl/w_300,h_200/a.jpg 300w, https://cdn.nl/w_600,h_400/a.jpg 600w">', $gh_lookup ),
	'<img srcset="https://cdn.nl/w_300,h_200/a.jpg.webp 300w, https://cdn.nl/w_600,h_400/a.jpg.webp 600w">'
);
check( 'images: needs a copy when there is no entry', goede_hosting_images_needs_copy( null, 100, 5, false ), true );
check( 'images: no new copy when nothing changed', goede_hosting_images_needs_copy( array( 100, 40, 5 ), 100, 5, true ), false );
check( 'images: new copy when the original was replaced', array( goede_hosting_images_needs_copy( array( 100, 40, 5 ), 120, 5, true ), goede_hosting_images_needs_copy( array( 100, 40, 5 ), 100, 9, true ) ), array( true, true ) );
check( 'images: new copy when the copy is gone', goede_hosting_images_needs_copy( array( 100, 40, 5 ), 100, 5, false ), true );
check( 'images: no copy kept (not smaller) is not retried', goede_hosting_images_needs_copy( array( 100, 0, 5 ), 100, 5, false ), false );
check( 'images: single quotes', goede_hosting_images_swap_tag( "<img src='/u/b.png'>", $gh_lookup ), "<img src='/u/b.png.webp'>" );
check(
	'images: totals count copies and skipped files',
	goede_hosting_images_totals( array( array( 'files' => array( 'a.jpg' => array( 1000, 300 ), 'a-150x150.jpg' => array( 100, 0 ) ) ), array( 'files' => array( 'b.png' => array( 500, 200 ) ) ), array() ) ),
	array( 'from' => 1500, 'to' => 500, 'copies' => 2, 'skipped' => 1 )
);


echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
