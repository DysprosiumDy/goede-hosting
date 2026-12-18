# Goede Hosting plugin

Basic functionality for every WordPress site Goede Hosting builds. Generic: no client details, texts or design
are built in; every site fills its own details and every theme can adapt fields, markup and styling.

Requires WordPress 6.6+ and PHP 8.5+. Updates itself from the latest GitHub Release (asset `goede-hosting.zip`, checked at most every
six hours; *Dashboard > Updates > Opnieuw controleren* checks right away).

**Signed updates.** A site only installs a release that also has `goede-hosting.zip.sig`: an Ed25519 signature over
`goede-hosting|<version>|<sha256 of the zip>`, checked against the public key in `includes/updater.php`
(`GOEDE_HOSTING_SIGNING_KEY`), and only from this repository's release downloads. Someone with access to the GitHub
account can't push code to the sites without the secret key, and can't offer an old zip as a new version.
`bin/build-zip.py` signs automatically (`bin/sign-zip.php`, PHP with sodium) when the secret key is at
`~/.goede-hosting/release-signing.key` (or the file in `GOEDE_HOSTING_SIGNING_KEY_FILE`). Never commit that key; keep a
backup. Without it, a new key can only reach the sites through a release signed with the old one, or by uploading the
plugin by hand.

## Modules
Every feature is a module. Switch them on or off in **Goede Hosting > Modules** (administrators). A module that needs
another one brings it along when switched on, and is switched off with it. Data and settings stay when a module is off.

| Module | What | Admin |
| --- | --- | --- |
| `company` | Company details, shortcodes, block bindings | Instellingen > Bedrijfsgegevens (Editors too) |
| `contact-form` | Forms built in the editor, the theme's contact form, stored submissions, privacy tools, daily cleanup | Goede Hosting > Formulieren, Inzendingen (+ Instellingen) |
| `seo` | Titles, descriptions, previews, robots, canonical, Open Graph / X, sitemap, robots.txt, llms.txt | Goede Hosting > SEO and SEO-overzicht (Editors too), editor panel SEO |
| `importer` | Imports a content package (pages, media, company details) and exports the site's content as one; administrators only | Weergave > Goede Hosting Importeer Inhoud |
| `whatsapp-button` | Floating WhatsApp button (needs `company`) | checkbox in Bedrijfsgegevens |
| `images` | WebP copies of JPEG and PNG images, served to visitors; originals untouched (off by default) | Goede Hosting > Afbeeldingen |

Code has the last word: a theme or must-use plugin can switch modules off for good (the Modules page then shows them
as "uitgezet in code"):

```php
add_filter( 'goede_hosting_modules', function ( $modules ) {
	return array_diff( $modules, array( 'whatsapp-button' ) );
} );
```

A theme that still contains one of these features itself (older Goede Hosting themes) is detected: that module stays
off and the admin sees a notice, so updating the plugin before the theme is safe.

### Adding a module (also from another plugin)

```php
add_action( 'goede_hosting_register_modules', function () {
	goede_hosting_register_module( 'mijn-module', array(
		'label'       => 'Mijn module',
		'description' => 'Wat de module doet.',
		'file'        => __DIR__ . '/mijn-module.php', // absolute, or relative to this plugin's includes/
		'requires'    => array( 'company' ),         // other modules it needs
		'settings'    => 'admin.php?page=mijn-module', // link on the Modules page
		'admin_only'  => false,                      // load only in the admin (and cron)
		'default'     => true,                       // on for sites that never saved the Modules page
	) );
} );
```

The module's file is loaded on `after_setup_theme` (priority 1) when the module is on; then the action
`goede_hosting_module_loaded` fires with its name. `goede_hosting_module_active( 'mijn-module' )` tells whether it runs.
Put its admin page under the **Goede Hosting** menu (`add_submenu_page( 'goede-hosting', … )`). On plugin deactivation
the action `goede_hosting_deactivate` fires (clear your cron jobs there).

## Who may do what
Clients are usually Editors ("Redacteur"), not administrators. Everyone who can edit pages (`edit_pages`: Editors and
Administrators) may view and save **Bedrijfsgegevens**, the **SEO settings** and the **SEO-overzicht** (with its
Yoast / Rank Math import tab). One capability per area, from a filterable function (`includes/capabilities.php`);
nothing is stored in the roles:

| Area | Function | Filter | Default |
| --- | --- | --- | --- |
| Bedrijfsgegevens (incl. saving through `options.php`) | `goede_hosting_company_capability()` | `goede_hosting_company_capability` | `edit_pages` |
| SEO settings, SEO-overzicht and its import tab | `goede_hosting_seo_capability()` | `goede_hosting_seo_capability` | `edit_pages` |

```php
// Only administrators again, on one site:
add_filter( 'goede_hosting_company_capability', fn() => 'manage_options' );
add_filter( 'goede_hosting_seo_capability', fn() => 'manage_options' );
```

Editors find Bedrijfsgegevens under **Instellingen** (WordPress shows that menu with only the entries they may open)
and SEO under **Goede Hosting**. On those screens these parts stay for administrators (`manage_options`):
the Google / Bing **verification codes** (they prove ownership of the site to Search Console and Bing; shown read-only,
kept on save), **Instellingen overzetten** (settings download and upload, which can bring redirects), and in the import
tab the **redirects** and the noindex of categories and tags. In the SEO-overzicht **noindex** follows the advanced
capability (`goede_hosting_seo_advanced_capability`, default `manage_options`), as in the editor panel, and a row is
only saved when the user may edit that post. Everything else stays for administrators: Modules, the forms' recipients,
notifications and webhooks, Inzendingen and its settings, Doorverwijzingen, Search Console, the SEO-alarm, the importer
and exporter, importing SEO change files, and plugin updates.

## SEO (`seo`)
Works the moment it is on, without configuration. Stays silent (nothing in `<head>`, no sitemap changes) when another SEO
plugin is active: Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework or Slim SEO.

Five parts are sub-modules that can be switched off on their own in Goede Hosting > Modules (each needs `seo`):
`seo-schema` (schema and breadcrumbs, `includes/seo/schema/`), `seo-redirects` (redirects and the 404 list,
`includes/seo/redirects/`), `seo-analysis` (the editor panel SEO-analyse, `includes/seo/analysis/`), `seo-indexnow` and
`seo-search-console` (`includes/seo/search-console/`, see below).
The file layout is listed at the top of `includes/seo/seo.php`.

**Search Console** (`seo-search-console`, Goede Hosting > Search Console). Clicks, impressions, CTR and position per
page over the last 28 days with data, the search queries per page and for the site, and "Bijna op pagina 1" (queries on
position 8-20 with impressions). Shown on its own page, as a column in the SEO-overzicht and as the editor panel
"Google Search Console" (with "+ zoekwoord" to use a query as keyphrase). Synced daily with WP-Cron and on "Nu
bijwerken"; stored in the option `goede_hosting_gsc_data`. The API is free. Connecting:
1. Google Cloud Console: a project with the "Google Search Console API" on, a service account without roles, a JSON key.
2. Search Console: add the service account's e-mail address as a user of the property, permission "Beperkt".
3. The key: `define( 'GOEDE_HOSTING_GSC_KEY_FILE', '/path/outside/the/web/root/key.json' );` in wp-config.php (best), or
   paste it on the page (non-autoloaded option, never shown again). One service account per client site keeps a leaked
   key limited to that site's numbers.
The property is found by itself (domain property, else the URL prefix of the home page; a choice when there are more).
Only the read-only scope is asked for, and requests only go to fixed Google addresses (`token_uri` in the key is ignored).

**Automatic vs own values.** An empty field is automatic and follows the content and the defaults; only what someone
changed is stored (settings: only what differs from the defaults, so better defaults or a preset reach the site later).
Everywhere a value is shown with a label: *Automatisch*, *Zelf ingevuld*, *Geïmporteerd (Yoast / Rank Math)*, *Uit
inhoudspakket*, *Uit SEO-wijzigingen*, *Automatische tekst* (a copied automatic description; *Verouderd* once the content changed), with
"Terug naar automatisch". Per post the origin of non-typed values is in `_gh_seo_src`. Automatic values:
- organisation type (LocalBusiness with an address, else Organization), country (postal code, else the site language),
  profiles (social links in the header and footer), X account (from an x.com / twitter.com profile);
- keyphrase (from the title; for a front page called Home, from the tagline or site name), page type (Contact, About,
  FAQ from the address, a contact form or three questions), "hoeft niet te scoren" (contact, privacy, terms …);
- default social image (the front page's featured image, then the logo), image alt texts from the media library
  (filter `goede_hosting_seo_alt_fallback`), the home page description from the front page itself;
- IndexNow on, its key made when first needed.

- **Titles** from templates per kind of page (Goede Hosting > SEO) with `{titel}`, `{sitenaam}`, `{scheiding}`,
  `{slogan}`, `{samenvatting}`, `{zoekterm}`, `{pagina}`, `{jaar}`; empty variables leave no dangling separator.
- **Descriptions**: written per page, else automatic from the excerpt or the first real paragraphs of the content
  (navigation, headings and forms skipped; ends at a full sentence where possible). Worked out when the page is saved,
  not on every visit. Home page: its own field in the settings.
- **Editor panel "SEO"** (every public post type): Google preview for desktop and phone with length meters, social
  preview, and the fields SEO title, description, noindex, nofollow, canonical URL, social title, description and image.
  Categories and tags get SEO title, description and noindex on their edit screen.
- **Robots**: through WordPress' `wp_robots`. noindex per page and term; for author pages, date archives, page 2+ of
  overviews and per taxonomy (settings); search results and 404 always. A site that discourages search engines gets
  noindex everywhere.
- **Canonical**: WordPress' own on single pages (override per page), ours on the home page, archives and terms.
- **Open Graph / X**: title, description, URL, type, dates, image (own social image, featured image, default image from
  the settings, first image on the page, logo or site icon), `twitter:card`, optional `twitter:site`.
- **Sitemap**: WordPress' own `/wp-sitemap.xml`, tuned: noindex pages and terms and excluded post types left out, the
  static front page not listed twice, `lastmod` on every entry, the author sitemap only when author pages are indexed.
  The old addresses `/sitemap_index.xml` (Yoast SEO, Rank Math) and `/sitemap.xml` redirect to it (301) when they
  would give 404, so a site that moved from Yoast or Rank Math needs no manual redirect for the address Google knows.
- **SEO-alarm**: a notice for administrators on every admin screen when a live site discourages search engines, or
  the home page or a page in the menu is noindex (not on test, staging or local addresses; hidden for a week on request).
- **Broken internal links**: links through a redirect, to a removed, trashed or unpublished page, or to an address in
  the 404 list; in the editor's analysis and in the overview (worked out when a page is saved).
- **robots.txt**: extra lines from the settings (a real `robots.txt` file on the server wins). **llms.txt**:
  `/llms.txt` with the site description and the indexable pages with their descriptions (cached a day).
- **Verification**: Google Search Console and Bing codes (pasting the whole meta tag works).
- **Schema (JSON-LD)**: one `@graph` per page, nodes linked by `@id`: the organisation (type chosen in the settings:
  Organization, LocalBusiness and sub-types, or Person) with logo, e-mail, phone, address and KvK number from
  Bedrijfsgegevens, profiles (`sameAs`), opening hours ("ma-vr 09:00-17:00"), special opening hours for holidays ("25-12 gesloten", "27-12 t/m
  02-01 gesloten"; without a year every year again), `hasMap` (setting "Kaartlink", else a Google Maps link from the
  profiles or the footer) and price range; WebSite;
  WebPage (CollectionPage, SearchResultsPage, ProfilePage automatically, or a type chosen per page: Over ons, Contact,
  Veelgestelde vragen …); BreadcrumbList; Article with author on posts; FAQ from Details blocks whose summary ends in
  "?" (Google shows FAQ results only for a few kinds of sites; other search engines and AI assistants still read it).
  Password-protected pages give nothing of their content away (no FAQ, word count or automatic description). The settings page lists what is still missing (logo, phone, address, unreadable opening hours …). Add nodes with
  `goede_hosting_seo_schema_graph` (`$graph, $context, $ids`); `goede_hosting_seo_blocks( $post, $names )` returns the
  page's blocks (inner blocks and synced patterns included). The goedehosting-nl theme adds its services and packages
  as Service + Offer this way. Off: `add_filter( 'goede_hosting_seo_schema_enabled', '__return_false' )`.
- **Breadcrumbs**: block **Kruimelpad** (`goede-hosting/kruimelpad`, options: show home, show current page) and
  `[goedehosting_kruimelpad]`. Home > parent pages > page; posts: posts page > first category; terms: their parents.
  Same trail as in the schema. Filter `goede_hosting_seo_breadcrumbs`; label of the first step in the settings.
- **Redirects** (Goede Hosting > Doorverwijzingen, administrators; work even next to another SEO plugin): 301, 302, 307
  and 410, exact (case and trailing slash don't matter; the visitor's query string goes along) or a regular expression
  (`^/blog/(.*)$` to `/nieuws/$1`; at most 250 characters, run with a low backtrack limit; a target without its own
  host always stays on the site; a rule whose result would match itself again is skipped, and A → B is refused when
  B → A exists). Only GET/HEAD requests; never wp-admin, the REST API, the sitemap, robots.txt, llms.txt or the
  IndexNow key file. Hits and last use per redirect.
  Stored in the table `{prefix}gh_redirects`.
  - **Automatic**: when the address of a published page, post, category or tag changes, the old address redirects
    (children of a moved page too); chains are shortened and moving back removes the redirect away from it. A new
    page that gets an address used before frees it. A published page or post that goes to the trash redirects to its
    parent page (posts: the first category or the posts page), otherwise 410; a notice says so, with a link to change
    it. Restoring it removes that redirect.
  - **Niet gevonden**: addresses that gave a 404, with count, referring site (host only) and last time; no IP addresses
    or browsers. Bot probes (`.env`, `*.php`, `wp-admin/…`, `phpmyadmin` …) are not recorded (filter
    `goede_hosting_seo_404_is_probe`); visits with a referring site come first. "Doorverwijzen" opens the form with a
    suggested page. At most 1000 rows: when full the least seen entry makes room; cleaned up daily (90 days).
    Table `{prefix}gh_404`. Both can be switched off in the SEO settings.
  - **Import / export**: CSV, Apache (`Redirect`, `RedirectMatch`, `RewriteRule … [R=301]`) and nginx (`rewrite`,
    `location … { return 301 … }`), pasted or as a file (max 1 MB); export as CSV (formula injection blocked), Apache or
    nginx.
- **Content analysis** (editor panel "SEO-analyse", its score in the title; the same summary in the pre-publish
  check): the page is rendered on the server as visitors see it (unsaved content included; REST route
  `goede-hosting/v1/seo/analyse`, only for users who may edit the post) and checked in the browser. The server also
  sends the automatic description of the unsaved content, whether the theme's template prints an H1 itself, and
  whether the header, footer or a menu links to the page (counts as linked; cached, cleared when a template part,
  navigation or menu changes).
  - SEO: keyphrases (field "Zoekwoorden" as tags, at most 5, the first is the main one; a suggestion from the title)
    in the SEO title (best at the start), description, address, first paragraph, a subheading, an image alt text and
    the text (density 0.5–3 %, counted per occurrence), with Dutch word endings; the same keyphrase on another page; text length; description and title
    length; internal and outgoing links; images without alt text; more than one H1; skipped heading levels; how many
    pages link here.
  - Readability (Dutch): sentences over 20 words, paragraphs over 150 words, text over 300 words without a subheading,
    passive voice (worden/werd, and is/zijn with a -d/-t participle; not "is gegaan", "wordt gezond"), transition
    words, three sentences in a row with the same start, Flesch-Douma reading ease.
  - Scores for SEO and readability and "Eerst doen" (the three most important points) with fix buttons: choose a
    keyphrase, suggest a title with it, take over and edit the automatic description, point out the image without alt
    text, the long paragraph or the extra H1, show link suggestions. Link suggestions can be inserted ("Lees ook: …"
    after the selected block) or copied.
  - "Hoeft niet te scoren": contact, privacy, terms, thank-you pages and the like (recognised by their address, the
    WordPress privacy page or page type Contact; filter `goede_hosting_seo_light_slugs`) skip the keyphrase, length
    and link checks, here and in the overview. A toggle per page overrides it (`_gh_seo_profile`).
  - The same limits everywhere: title 580 pixels (Arial 20px, also in the overview), text 250 words for pages and 300
    for posts ("little text" in the overview below half of that).
  - Keyphrases are only in the editor's REST data, not public.
- **Advanced fields** (page type, noindex, nofollow, canonical) are in a collapsed group "Geavanceerd" for users with
  `manage_options` (filter `goede_hosting_seo_advanced_capability`); others don't see them and can't change them
  through the REST API either. A page on noindex shows a notice to everyone.
- **SEO-overzicht** (Goede Hosting > SEO-overzicht, Editors and Administrators, see "Who may do what"): all pages and posts in one table with SEO title,
  description, keyphrase and noindex editable in bulk (each field labelled automatic / own / imported), and per page what
  needs attention: too long, little text, images without alt, no page linking to it (menu links count), broken links,
  the same title or description as another page, noindex; automatic keyphrase and description are shown in grey. Click a problem to filter;
  the number of images in the media library without alt text.
- **Import from Yoast SEO and Rank Math** (tab in SEO-overzicht): SEO title and description (variables converted),
  keyphrases, noindex/nofollow, canonical, social title/description/image, page type, categories and tags, and
  redirects (Yoast Premium, Rank Math). Fills only empty fields unless "Bestaande overschrijven" is ticked; the other
  plugin's data stays.
- **Wijzigingen importeren** (tab in SEO-overzicht, administrators only; `changes.php`, `changes-admin.php`): applies
  an SEO change file from the analysis tools (`seo.py changes` in goede-hosting-tools; format in its
  `docs/seo-changes.md`): SEO title, description and noindex, alt texts in the media library, redirects, an exact text
  replacement in a page, a page's whole content and new pages (draft by default), plus tasks done by hand. Every change
  carries the value it expects (`old`, or for page content the sha1 of the exported content); the preview (kept 3 hours)
  shows per change *Klaar*, *Al gedaan*, *Gewijzigd* (applied only when ticked), *Kan niet* or *Taak*.
  - Refused: a text replacement that doesn't match exactly once, changes the page's blocks or makes their attributes
    invalid JSON; an empty alt text; a redirect code other than 301, 302, 307 or 410; an id used more than once; two
    changes of the same field, alt text, redirect source or page content; a field of the wrong type; a page address
    that is only a query or anchor; a redirect that makes a loop (also over several of the site's redirects); a new
    page whose address WordPress would write differently (`/über-ons/` → `/uber-ons/`). Rights as by hand: editing the
    page or image; redirects need `manage_options`, noindex the advanced SEO capability, new pages `edit_pages` (as a
    draft without `publish_pages`); undo checks the same (a new page: `delete_post`). A new page at a published
    post's address is *Gewijzigd*.
  - *Gewijzigd* with a reason: another SEO plugin is active (Yoast etc. override title, description and noindex),
    someone has the page open in the editor, a redirect from an address where a published page lives (it would hide
    it). A change that turned into *Gewijzigd* after the preview is skipped (the preview posts what it showed).
  - Pages are found by path (also on a site in a subfolder) and images by any of their addresses (a size, `-scaled`, a
    `.jpg.webp` copy), so a file also works on a copy of the site (after confirming the other address).
  - One run at a time (option `goede_hosting_seo_changes_lock`; a lock older than ten minutes, left by a run that
    stopped, is taken over with a compare-and-set). A page's content is checked after saving, also a new page's: when
    WordPress filtered it (a user without `unfiltered_html`), the page is put back (a new page deleted) and the change
    fails. Values are stored with their backslashes. During a run pages make
    no revision per change: the version from before the run and the result are kept as revisions.
  - Every applied change is logged at once (option `goede_hosting_seo_changes_log`, last 20 imports, at most 2 MB): a
    field's previous value, a replacement's place and old text (not the page), a content change's previous content
    (gzip-compressed from 2 KB). A page change is logged just *before* the page is saved, so a run that stops halfway
    can always be undone (an item whose save never happened shows as already undone). When the log can't be written,
    that change is put back and the run stops. When a run pushes older imports out of the log, the result says which. Changes are matched to the log by id
    and a fingerprint of what they do, so a later file reusing an id isn't taken as done.
  - Undo per change, newest first, each checked again just before; the undo screen judges changes on one page as undo
    will (the second of two replacements first; the first can also be undone alone). A replacement changed since puts
    back only its own text. A change that failed to undo stays in the log, with its reason shown. A second click on
    *Toepassen* shows the first click's result.
    Fields set this way are marked *Uit SEO-wijzigingen*.
- **Go-live checklist** at the top of Goede Hosting > SEO: search engines allowed, permalinks, Search Console code,
  home page description, social image, site icon, privacy page, company details for the schema; links to fix each,
  and to submit the sitemap in Search Console and Bing.
- **Settings to another site**: download them as JSON (optionally with the redirects) and import them on another
  site. Images, logo, verification codes and the IndexNow key stay per site. For new sites: an `"seo"` object in a
  content package's `manifest.json` (applied when the site has no SEO settings yet, or with "overschrijven"), or the
  filter `goede_hosting_seo_defaults`. Per page a package can bring `"seo": { "title", "description", "keyphrases",
  "og_title", "og_description" }` (marked *Uit inhoudspakket*; noindex and canonical never come from a package).
- **Archive page 2, 3 …** always get "Pagina 2" in the title (no duplicate titles).
- **IndexNow** (on by default, can be switched off): new and changed pages are sent to api.indexnow.org a minute after saving (Bing, Yandex,
  Seznam, Naver …), in the background; the key is made once and served at `/{key}.txt`. Nothing is sent for noindex
  pages, from a site that discourages search engines, from a local/test address or when another SEO plugin is active.
  The settings page shows the last result.
- Filters: `goede_hosting_seo_post_types`, `goede_hosting_seo_taxonomies`, `goede_hosting_seo_context` (everything that
  goes into the head, per request), `goede_hosting_seo_schema_graph`, `goede_hosting_seo_schema_organization`,
  `goede_hosting_seo_schema_enabled`, `goede_hosting_seo_breadcrumbs`, `goede_hosting_seo_log_404`,
  `goede_hosting_seo_404_is_probe`, `goede_hosting_seo_light_slugs`, `goede_hosting_seo_advanced_capability`,
  `goede_hosting_seo_defaults`.

## Company details (`company`)
All empty until filled in (or set by a content package). Fields: `email`, `phone`, `phone_e164`, `whatsapp`, `address1`,
`address2`, `kvk`, `profiles`, `hours` (+ `whatsapp_button`). More fields: filter `goede_hosting_company_fields`
(`key => array( 'label', 'type' => text|email|tel|checkbox|textarea, 'help', 'codes', 'max' )`).
`profiles` (Sociale media en profielen, one URL per line) and `hours` (Openingstijden, "ma-vr 09:00-17:00", one
block per line, a closed day as "wo gesloten") are stored here only. The SEO settings show them as Profielen and
Openingstijden (`schema.same_as`, `schema.hours`) and save those form fields here (`goede_hosting_company_shared()`);
values the SEO option still held from before 1.2.5 move here on the first request (a filled-in value here wins).
With the company module off, the SEO module stores them itself. A content package may set them in `company` or in
`seo.schema`; without "overschrijven" a filled-in value stays.
Their parsers are always loaded (`includes/parsers.php`), whichever modules are on:
`goede_hosting_seo_parse_hours( $text, &$invalid, &$closed )` (OpeningHoursSpecification nodes; `$closed` gets the
days marked closed) and `goede_hosting_seo_same_as( $text, &$invalid )` (the URLs).

- PHP: `goede_hosting_company( 'email' )`, `goede_hosting_company_link( 'email' | 'phone' | 'whatsapp' )`.
- Shortcodes: `[goedehosting_email]`, `[goedehosting_telefoon]`, `[goedehosting_whatsapp tekst="…"]`, `[goedehosting_kvk]`,
  `[goedehosting_adres]` (`scheiding="<br>"` for two lines), `[goedehosting_jaar]`; `link="nee"` for plain text.
- Block bindings source `goedehosting/company` (keys `email`, `email_link`, `telefoon`, `telefoon_link`, `whatsapp_link`,
  `kvk`, plus extra fields), e.g. a Button with `{"source":"goedehosting/company","args":{"key":"whatsapp_link","tekst":"Hallo"}}`.

## Forms (`contact-form`)
**Goede Hosting > Formulieren** (editors and administrators): every form is built in the block editor.

- Block **Formulierveld** per field. Types: text, textarea, e-mail, phone, URL, number (min/max), dropdown, radio
  buttons, checkboxes, date (min/max), file upload, consent checkbox, hidden field. Per field: label, technical name
  (used in conditions and submissions), required, placeholder, help text, options (one per line), default value, half
  width, "show in the submission title".
- **Conditions** (sidebar "Voorwaarden"): show or hide a field when other answers match (`is`, `is niet`, `bevat`,
  `is leeg`, `is ingevuld`, `groter`, `kleiner`; all or any of the rules). Evaluated in the browser and again on the
  server: a hidden field is never required and its answer is dropped.
- Block **Volgende stap** splits a form into steps (progress bar, each step is checked before the next; steps whose
  fields are all hidden are skipped). Without JavaScript all steps show at once.
- Headings, paragraphs, lists and separators can sit between fields.
- Sidebar panel **Formulier**: button text, confirmation text, and (administrators only) the recipient.
- Place a form with the block **Goede Hosting Formulier** or `[goedehosting_formulier id="123"]`. Only published
  forms are shown and accepted.
- Markup: `templates/form.php`, override in `<theme>/goede-hosting/form.php`. Styling: `assets/css/forms.css` (follows
  the theme's colours; custom properties `--gh-form-accent`, `--gh-form-radius` …), off with
  `add_filter( 'goede_hosting_form_css', '__return_false' )`.
- File uploads: allowed types per field, always within a safe list (filter `goede_hosting_form_upload_extensions`;
  never SVG, HTML, JS, PHP …); size per field up to the server's upload limit. Extension and real content are checked
  before anything is stored; files are stored only when the whole submission is valid, under random names in
  `uploads/.ht-goedehosting-formulieren` (denied by `.htaccess` and the usual nginx rules), downloadable only by
  administrators from the submission (nonce, always as attachment), and deleted with the submission.
- Sidebar panel **Sjabloon**: start from Contact, Offerte aanvragen, Terugbelverzoek or Afspraak maken (more: filter
  `goede_hosting_form_templates`).
- **After sending**: the confirmation message, a page, or (administrators) an external URL.
- **Notifications** (panel "Meldingen", administrators): up to five e-mails, each with recipients (addresses, or
  subject, message and Reply-To field. Recipients are fixed addresses only: there is no confirmation mail to the
  visitor, because an address typed into the form would let anyone make the site mail any address, with their own text,
  from the client's domain. Variables: `{veld:<naam>}`, `{alle_velden}` (only filled-in answers), `{formulier}`,
  `{pagina}`, `{datum}`, `{inzending}`. Without notifications the standard mail goes to the recipient.
- **Webhook** (panel "Webhook", administrators): an https URL that gets every submission as JSON, sent in the background
  (WP-Cron) with `wp_safe_remote_post()` (no local or private addresses), one retry after five minutes, result in the
  submission. Headers `X-GoedeHosting-Event: inzending`, `X-GoedeHosting-Timestamp`, and
  `X-GoedeHosting-Signature: sha256=<hex>` = HMAC-SHA256 of `<timestamp>.<body>` with the form's secret (box "Webhook"
  under the form, administrators only; never in the editor's REST data). Body: `event`, `form` (id, title), `entry` (id),
  `submitted_at`, `page`, `fields` (key: label, value), `files` (key: file name; no contents or links).
- Submissions land in **Inzendingen** (column and filter "Formulier"); the same spam protection, limits, privacy
  export/erase and retention apply as for the contact form below. More field types: filter
  `goede_hosting_form_field_types`.

## Submissions (Inzendingen)
- Read / unread: opening one marks it read; new ones are bold with "Nieuw"; row action "Markeer als ongelezen".
- Star (column ★), notes per submission (box "Notities"), views "Ongelezen" and "Met ster".
- The search box also searches the answers.
- **Exporteren (CSV)** exports the current selection (form filter): semicolon-separated UTF-8 with BOM (opens correctly in
  Excel with Dutch settings); values starting with `=`, `+`, `-`, `@` or a tab get a leading apostrophe (no formulas).
- Every action checks the right to edit the submission (administrators) and a nonce.

## Spam (Inzendingen > Instellingen)
Every form has a honeypot, a minimum fill time and per-hour limits. On top of that, optionally:
- **CAPTCHA**: Cloudflare Turnstile or hCaptcha for all forms (site key + secret key from the provider; the secret is
  never shown again). Checked on the server; a failed check sends the visitor back with their answers.
- **Akismet** (when the Akismet plugin is active, opt-in): answers and IP address are checked by Akismet.
- **Blocked words** and **blocked e-mail domains** (subdomains too).
Akismet and the block lists give the normal confirmation but store and send nothing; the settings page counts them.
Mention the CAPTCHA provider and Akismet in the privacy statement before switching them on.

## Contact form (`contact-form`)
Block **Goede Hosting Contactformulier** (`goede-hosting/contact-form`: button text, confirmation) or
`goede_hosting_contact_form( array( 'button_text' => '', 'success_text' => '' ) )` in PHP.

- Fields: filter `goede_hosting_contact_fields`. Default: `naam`, `email`, `bericht`. Per field: `label`, `type`
  (text, email, tel, url, textarea), `required`, `maxlength`, `autocomplete` (name / given-name / family-name make up the
  sender's name), `placeholder`, `summary` (shown in the submission title), `group` + `group_label` (fields side by side
  under one legend), `error`. The first email field is the sender (Reply-To, privacy tools).
- Markup: copy `templates/contact-form.php` to `<theme>/goede-hosting/contact-form.php`.
  Helpers: `goede_hosting_contact_control( $field, $attrs )`, `goede_hosting_contact_error( $field, $class )`.
- Styling: `assets/css/contact-form.css` (neutral). Off: `add_filter( 'goede_hosting_contact_form_css', '__return_false' );`
- Recipient: Inzendingen > Instellingen, else the company e-mail, else the admin e-mail (filter
  `goede_hosting_contact_recipient`). An address in the page content is never used (editors can change blocks).
- Spam protection: nonce, honeypot, minimum fill time (3 s), form valid for 2 hours, 5 attempts per IP per hour
  (IPv6 per /64; every attempt counts). Site-wide, only 30 per hour are mailed: the rest is stored without mail
  (marked in the submission), so a flood can't block the form. An expired session or too fast submission sends the
  visitor back with what they typed (kept 15 minutes).
- Visitor IP behind a proxy (`includes/contact-form/client-ip.php`): Cloudflare is recognised by itself
  (`CF-Connecting-IP` only counts when the request comes from Cloudflare's ranges, built in and refreshed weekly from
  api.cloudflare.com). Another proxy or load balancer: `define( 'GOEDE_HOSTING_PROXY_IP_HEADER', 'HTTP_X_FORWARDED_FOR' );`
  in wp-config.php; it is believed when the request comes from a private address or from
  `GOEDE_HOSTING_TRUSTED_PROXIES` (`'203.0.113.0/24, …'`, filter `goede_hosting_trusted_proxies`), and in a list the
  last address that isn't one of those proxies is the visitor. Nobody can pick their own address by sending a header.
- Field names that the submission itself uses (`gelezen`, `ster`, `notities`, `webhook`, `pagina` …, and anything
  starting with `gh_` or `webhook_`) are refused; the form editor adds "-veld" to such a name made from a label.
- Submissions: post type `gh_inzending`, read-only, admins only, deleted after the retention period
  (Inzendingen > Instellingen, default 24 months), included in WordPress' personal data export/erase. The IP address
  is only used (hashed) for the limit and not stored with a submission.
- Mail: From "<site name>" with the company e-mail when it is on the site's domain, else `wordpress@<domain>`
  (filter `goede_hosting_contact_from_email`; '' leaves it to WordPress / an SMTP plugin). Reply-To is the sender.
  Make sure the host (or an SMTP plugin) sends with SPF/DKIM for that domain.
- Privacy link under the form: the WordPress privacy page (filter `goede_hosting_contact_privacy_url`).
- Other hooks: `goede_hosting_contact_errors` (extra validation), `goede_hosting_contact_recipient`,
  `goede_hosting_contact_submitted` (action), `goede_hosting_contact_anchor`.
- Page caching: exclude the contact page if you can; a cached form still works once (the visitor is sent back with
  their text and a fresh form).

## Content package (`importer`)
A zip with `manifest.json`, `pages/<key>.html` (block markup) and `media/<file>` (jpg, png, webp, svg; max 20 MB in total).
Forms (Goede Hosting > Formulieren, module `contact-form`): `"forms"` in `manifest.json`, each
`{ "key", "slug", "title", "button", "success", "fields": [ { "key", "label", "type", "required", "placeholder", "help",
"options", "default", "width", "summary" } ] }`. The importer writes the field blocks itself (no HTML from a package).
Found by slug: created when missing, updated when unchanged since the last import, left alone when changed by hand
(fields, button or confirmation). Recipient, notifications, webhook and external redirect never come from a package.
SVGs are cleaned with an allowlist: only SVG elements in the SVG namespace (no script, foreignObject, HTML forms or meta,
animations), attributes without a namespace plus `xlink:href`, links only inside the SVG (`#id`) or an embedded raster
image, no CSS `url()` outside the SVG.

```json
{
  "format": 1,
  "pages": [ { "key": "contact", "title": "Contact", "slug": "contact", "parent": null, "menu_order": 4, "front_page": false, "file": "pages/contact.html" } ],
  "media": [ { "file": "team.webp", "alt": "…", "title": "…" } ],
  "company": { "email": "info@example.nl" }
}
```

In the page markup `{{media:<file>}}` becomes the media URL and `{{media-id:<file>}}` its ID. Pages are matched by path
(parent slug + slug): running it again updates instead of duplicating; pages edited by hand since the last import are
only overwritten when ticked. Media are matched by content hash. Company details only fill empty fields unless
"overwrite" is ticked. The package is unpacked into the system temp dir and nothing in it is executed.

The importer module also resets page templates the active theme doesn't have (left behind by a previous theme), once
per theme, so pages can be saved again.

### Export (`includes/exporter.php`)
**Inhoud exporteren** (same page, administrators only) downloads the site's current content as a content package
(`<host>-inhoud-export-<date>.zip`): every published page (block markup, title, slug, parent, order, front page, SEO
fields), the images those pages use (jpg, png, webp, svg, with alt text and title), the company details, the SEO
settings (as the SEO export: without verification codes, IndexNow key and images) and the forms (fields, button,
confirmation; never recipients, notifications, webhooks or submissions). Use it before content is changed outside
WordPress, so the work starts from what is live, including edits made in WordPress.

- In the markup, image URLs (full size) and IDs (`"id"`, `"…Id"` attributes, `wp-image-<id>`) become `{{media:…}}` /
  `{{media-id:…}}`, so the export imports again, on this site or another. Images keep the file name they were imported
  with (meta `_goedehosting_import_file`), so a page that was not edited exports exactly as it was imported.
- Extra keys the importer ignores: `export` in the manifest (site, date, plugin version, theme, images left out and
  why) and per page `export` (`id`, `modified`, `sha1` of the content, `status`: `as_imported`, `changed_by_hand` or
  `never_imported`). Forms with conditions or steps get `export.other_blocks` (those are not part of the format).
- The only write: exported images without `_goedehosting_import_hash` get it, so importing the export again matches
  them instead of uploading them twice. Identical files are one image, as on import.

## WhatsApp button (`whatsapp-button`)
Off until *Zwevende WhatsApp-knop tonen* is ticked in Bedrijfsgegevens and a WhatsApp number is set. Class
`.gh-whatsapp-button` (stylesheet handle `goede-hosting-whatsapp`); filters `goede_hosting_whatsapp_button_link`,
`goede_hosting_whatsapp_button_html`.

## Images (`images`, off by default)
Goede Hosting > Afbeeldingen (administrators). Lighter images through **WebP copies**; nothing else changes:
- Each JPEG and PNG in the media library gets a WebP copy of its full size and of every size WordPress made, next to
  the file, with `.webp` added to the whole name (`photo-300x200.jpg.webp`). JPEG copies are lossy (quality 80 by
  default, 50–95); PNG copies lossless (logos, screenshots and text stay sharp; Imagick or GD directly, as WordPress'
  editor can't write lossless WebP). A copy is kept only when it is smaller. GIF, WebP, AVIF and SVG are left alone.
  The copies are not media items: the library shows each image once; its edit screen shows *WebP-kopie: 774 KB → 363 KB*.
- **When:** when WordPress saves an image's data (upload, edit, regenerate, media replace) the image goes in a queue
  (option `goede_hosting_images_queue`); one WP-Cron job (`goede_hosting_images_drain`) converts for ~20 seconds per run
  and plans its next run *before* converting (so PHP stopping on an image doesn't stop the queue), so uploading is
  not slower. New images only with *Nieuwe uploads* on;
  an image that already has copies always, so its copies never show an old picture: it is marked `stale` at that
  moment (and `changed` counts up, so a conversion running meanwhile keeps the mark and the image is queued once
  more), and until the new copies are there visitors get the original. Page views need no extra file checks for this.
  The page shows images waiting for new copies, and puts them back in the queue when needed (e.g. after the module
  was off).
  (A file overwritten outside WordPress, e.g. by FTP, isn't noticed until *Alles opnieuw maken*.) Without visitors WP-Cron doesn't
  run; on Plesk a real cron for `wp-cron.php` avoids that.
- **Buttons** (REST `POST goede-hosting/v1/images/batch`, about 8 seconds a call, a second's pause between calls):
  *Bestaande afbeeldingen lichter maken* (images without copies), *Mislukte afbeeldingen opnieuw proberen*, *Alles
  opnieuw maken* (every image again: after a quality change, the page counts images made with another quality, or after
  a move without the `.webp` files) and *Alle WebP-kopieën verwijderen*.
- **Failures:** an image is marked busy while it is converted; for two minutes no other request converts it. One whose
  conversion keeps stopping PHP (memory, time) is given up after two tries (*Afgebroken*), also during *opnieuw
  proberen* and *Alles opnieuw maken*, so those always get past it; clicking a stopped batch again goes on where it
  stopped. A missing size file is reported but doesn't stop the other copies being served. A missing
  file is reported. Uploads may not take a copy's name (`foto.jpg.webp` becomes `foto-jpg.webp`; also `.jpe`, `.png`,
  `.gif`); a file at a copy's name is only replaced or deleted when no other media item owns it. Copies of an earlier
  version whose original is gone are removed.
- **Originals are never changed** and keep their addresses (links in e-mails, Google Images).
- **Visitors get the copies**: the filters `wp_get_attachment_image_src`, `wp_calculate_image_srcset` and
  `wp_content_img_tag` (content, templates and template parts) put the `.webp` address in the page, only while the
  image isn't marked stale and the copy of its full size is on disk (one file check per image per page view). An
  `<img>` in content without its `wp-image-<id>` class is matched to its media item once (option
  `goede_hosting_images_urls`, forgotten when images change), so it costs no file checks either. Not in the admin, the REST API (the editor keeps storing
  the original addresses), AJAX, cron, feeds (e-mail programs) or `<head>` (social previews and schema keep the JPEG).
  A `.webp` address still gets its width, height and srcset (`wp_image_src_get_dimensions`). Filter
  `goede_hosting_images_serve_webp` (false: originals). Images that don't go through WordPress (CSS backgrounds such
  as a Cover block with a fixed background, theme files) stay as they are.
- **The way back:** switch the module off (pages show the originals again at once; the copies stay on disk until
  *Alle WebP-kopieën verwijderen*, which only exists while the module is on), or that button. Always, also with the
  module off (`includes/images/cleanup.php`): a deleted image takes its copies with it, and an image changed while the
  module is off loses its copies. **Deleting the plugin** removes all copies, records and the module's options
  (`uninstall.php`; it also removes the SEO change log; settings, forms, SEO fields and redirects stay). Nginx's page
  cache needs no clearing (Plesk keeps pages ~5 seconds).
- The record per image is post meta `_goede_hosting_webp` (`q`: quality; `files`: name → bytes before, bytes after
  (0 = not kept) and the original's mtime; `old`: files of an earlier version of an edited image, whose copies stay
  for old links; `error`; `busy`/`tries` while converting; `stale`/`changed` after a change until the new copies
  are made; `q` only for images with JPEG files). Records of images no longer in the database don't count. Counts are SQL counts; the status page reads the records
  in chunks of 500. Needs GD or Imagick with WebP; without it the page says so and nothing is made.

## Footer blocks (always on)
`includes/footer-blocks.php`, not a module (it can't be switched off in Modules). Both blocks render on the server,
so the Site Editor shows them as the site does; the plugin's CSS only lays the icons out, the theme styles them.
- **Gebouwd door Goede Hosting** (`goede-hosting/credit`, shortcode `[goedehosting_credit]`): `<p class="goedehosting-credit">`
  with a link (`goedehosting-credit-link`) to https://goedehosting.nl/ in a new tab. Inserted **locked against
  removal** (the block's `lock` defaults to `{"remove": true}`): it can be moved anywhere, deleting it takes a
  deliberate unlock first. Every theme's default footer contains it (goede-hosting-tools, AGENTS.md §6); where it ends
  up on a live site, or whether it stays, is up to the client.
- **Sociale media** (`goede-hosting/sociale-media`, shortcode `[goedehosting_sociale_media]`): `<ul class="gh-social">`
  with an icon link (`gh-social-link gh-social-<platform>`, new tab, aria-label "<site> op Instagram …") for each
  profile in Bedrijfsgegevens > Sociale media en profielen that is Instagram, YouTube, Facebook, LinkedIn, X, TikTok or
  Pinterest (one per platform, in the order typed). Other profiles get no icon. Without any it renders nothing (the
  editor shows a hint).

## Development
WordPress Coding Standards + PHP 8.5 compatibility: `phpcs` in this folder (`phpcs.xml.dist`), `phpcbf` fixes spacing.
Tests (no WordPress or build step needed): `php tests/php/run.php` for the pure SEO functions (templates, paths, the
settings store, opening hours, import parsing, change files, image address swapping) and `node --test tests/js/` for the analyzer. `tests/fixtures/` is
shared, so PHP and JS measure titles the same way. The plugin zip leaves `tests/` out.
Integration tests in a real WordPress (change files: apply and undo; Afbeeldingen: conversion, serving, retry,
cleanup), with WordPress Playground from goede-hosting-tools (about a minute):
`node ../goede-hosting-tools/playground/node_modules/@wp-playground/cli/wp-playground.js php --php 8.5 --blueprint
tests/wp/blueprint.json --mount-dir "<this folder>" /wordpress/wp-content/plugins/goede-hosting --
/wordpress/wp-content/plugins/goede-hosting/tests/wp/run.php` (in Git Bash prefix `MSYS_NO_PATHCONV=1`).
Release: bump `Version` in `goede-hosting.php` and `GOEDE_HOSTING_VERSION`, zip the folder as `goede-hosting/…` into
`goede-hosting.zip`, and publish a GitHub Release `v<version>` with that asset.
