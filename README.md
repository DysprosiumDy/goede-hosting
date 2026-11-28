# Goede Hosting plugin

Basic functionality for every WordPress site Goede Hosting builds. Generic: no client details, texts or design
are built in; every site fills its own details and every theme can adapt fields, markup and styling.

Requires WordPress 6.6+ and PHP 8.5+. Updates itself from the latest GitHub Release (asset `goede-hosting.zip`, checked at most every
six hours; *Dashboard > Updates > Opnieuw controleren* checks right away).

## Modules
Every feature is a module. Switch them on or off in **Goede Hosting > Modules** (administrators). A module that needs
another one brings it along when switched on, and is switched off with it. Data and settings stay when a module is off.

| Module | What | Admin |
| --- | --- | --- |
| `company` | Company details, shortcodes, block bindings | Instellingen > Bedrijfsgegevens |
| `contact-form` | Forms built in the editor, the theme's contact form, stored submissions, privacy tools, daily cleanup | Goede Hosting > Formulieren, Inzendingen (+ Instellingen) |
| `seo` | Titles, descriptions, previews, robots, canonical, Open Graph / X, sitemap, robots.txt, llms.txt | Goede Hosting > SEO, editor panel SEO |
| `importer` | Imports a content package (pages, media, company details) | Weergave > Goede Hosting Importeer Inhoud |
| `whatsapp-button` | Floating WhatsApp button (needs `company`) | checkbox in Bedrijfsgegevens |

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

## SEO (`seo`)
Works the moment it is on, without configuration. Stays silent (nothing in `<head>`, no sitemap changes) when another SEO
plugin is active: Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework or Slim SEO.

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
- **robots.txt**: extra lines from the settings (a real `robots.txt` file on the server wins). **llms.txt**:
  `/llms.txt` with the site description and the indexable pages with their descriptions (cached a day).
- **Verification**: Google Search Console and Bing codes (pasting the whole meta tag works).
- Filters: `goede_hosting_seo_post_types`, `goede_hosting_seo_taxonomies`, `goede_hosting_seo_context` (everything that
  goes into the head, per request).

## Company details (`company`)
All empty until filled in (or set by a content package). Fields: `email`, `phone`, `phone_e164`, `whatsapp`, `address1`,
`address2`, `kvk` (+ `whatsapp_button`). More fields: filter `goede_hosting_company_fields`
(`key => array( 'label', 'type' => text|email|tel|checkbox, 'help', 'codes' )`).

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
  `{veld:email}` for a confirmation to the sender), subject, message and Reply-To field. Variables: `{veld:<naam>}`,
  `{alle_velden}` (only filled-in answers), `{formulier}`, `{pagina}`, `{datum}`, `{inzending}`. Without notifications the
  standard mail goes to the recipient. A confirmation to the sender can carry what the visitor typed (their name, for
  instance) to any address they enter; the per-IP and site-wide limits keep that from being abused.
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
Block **Goede Hosting Contactformulier** (`goede-hosting/contact-form`: button text, confirmation, optional recipient) or
`goede_hosting_contact_form( array( 'button_text' => '', 'success_text' => '' ) )` in PHP.

- Fields: filter `goede_hosting_contact_fields`. Default: `naam`, `email`, `bericht`. Per field: `label`, `type`
  (text, email, tel, url, textarea), `required`, `maxlength`, `autocomplete` (name / given-name / family-name make up the
  sender's name), `placeholder`, `summary` (shown in the submission title), `group` + `group_label` (fields side by side
  under one legend), `error`. The first email field is the sender (Reply-To, privacy tools).
- Markup: copy `templates/contact-form.php` to `<theme>/goede-hosting/contact-form.php`.
  Helpers: `goede_hosting_contact_control( $field, $attrs )`, `goede_hosting_contact_error( $field, $class )`.
- Styling: `assets/css/contact-form.css` (neutral). Off: `add_filter( 'goede_hosting_contact_form_css', '__return_false' );`
- Recipient: the block's own address (only on pages written and last edited by an administrator), else
  Inzendingen > Instellingen, else the company e-mail, else the admin e-mail. A theme block can carry a recipient too:
  filter `goede_hosting_contact_form_blocks`.
- Spam protection: nonce, honeypot, minimum fill time (3 s), form valid for 2 hours, 5 attempts per IP per hour
  (IPv6 per /64; every attempt counts). Site-wide, only 30 per hour are mailed: the rest is stored without mail
  (marked in the submission), so a flood can't block the form. An expired session or too fast submission sends the
  visitor back with what they typed (kept 15 minutes).
- Behind a proxy that doesn't restore the visitor's IP: `define( 'GOEDE_HOSTING_PROXY_IP_HEADER', 'HTTP_CF_CONNECTING_IP' );`
  in wp-config.php (or filter `goede_hosting_contact_proxy_ip_header`). Only when every request passes that proxy.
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

## WhatsApp button (`whatsapp-button`)
Off until *Zwevende WhatsApp-knop tonen* is ticked in Bedrijfsgegevens and a WhatsApp number is set. Class
`.gh-whatsapp-button` (stylesheet handle `goede-hosting-whatsapp`); filters `goede_hosting_whatsapp_button_link`,
`goede_hosting_whatsapp_button_html`.

## Development
WordPress Coding Standards + PHP 8.5 compatibility: `phpcs` in this folder (`phpcs.xml.dist`), `phpcbf` fixes spacing.
Release: bump `Version` in `goede-hosting.php` and `GOEDE_HOSTING_VERSION`, zip the folder as `goede-hosting/…` into
`goede-hosting.zip`, and publish a GitHub Release `v<version>` with that asset.
