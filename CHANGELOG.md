# Changelog

## 1.3.0 (not released yet)
- **SEO-wijzigingen importeren** (new tab in SEO-overzicht, administrators only): applies an SEO change file from the analysis tools. Supported: SEO title, meta description and noindex per page, alt texts in the media library, redirects, an exact text replacement in a page, a page's whole content, and new pages (draft by default); tasks done by hand are listed. Nothing is overwritten blindly: every change says which value it expects, and the preview shows per change whether it is ready, already done, changed since the analysis (applied only when ticked) or impossible. A text replacement must occur exactly once and may not change the page's blocks. Every import is logged with the previous values and can be undone per change; page content also keeps a WordPress revision. A file made for another address (a local copy, a test site) needs a confirmation.
- **Afbeeldingen** (new module, off by default; Goede Hosting > Afbeeldingen): every JPEG and PNG gets a lighter WebP copy of each of its sizes, next to the untouched original, and visitors get the copy (image addresses, srcset and images in content and templates point to the `.webp`; not in the admin, the editor or the `<head>`). New uploads get copies at once (can be switched off); a button makes copies of existing images in small batches and another removes them all. Copies are kept only when smaller; quality 80 by default. Switching the module off shows the originals again at once.
- After a review, before release: the importer refuses empty alt texts, unknown redirect codes (allowed: 301, 302, 307, 410 without target) and replacements that would make a block's attributes invalid JSON; finds images by their WebP or `-scaled` address; keeps a redirect's query and works on a site in a subfolder; compares values as the site stores them; logs each change as it is applied; undoes newest first with a fresh check per change, reports changes it could not undo and restores a redirect's note. A ticked *Gewijzigd* change is applied or undone without a separate force field; the buttons stay grey until something is ticked.
- Afbeeldingen, after the same review: new uploads are converted in a WP-Cron job shortly after the upload instead of during it; a replaced original gets a new copy; a conversion that stops PHP is marked failed instead of retried forever, with a retry button; a missing file is reported; copies are only served while they are on disk, and not in feeds or cron; srcset addresses with a comma (image services) are left intact; an upload can't take a copy's name; copies of a deleted image are removed also while the module is off; the status page uses one light query; batches pause a second and keep their error messages on screen.
- Second review, importer: a replacement that shortens text and a 410 for an address without a redirect are no longer wrongly *Al gedaan*; a change that became *Gewijzigd* after the preview is skipped instead of applied; warnings when another SEO plugin is active, someone has the page open in the editor or a redirect would hide a published page; rights checked per page and image (a page set to publish stays a draft for users who may not publish); noindex written as text is read as yes/no or refused; an id used twice blocks both changes; one run at a time; content checked after saving (put back when WordPress filtered it); one revision before and after a run instead of one per change; the log keeps a replacement's place instead of the whole page, is capped at 2 MB, matches changes by fingerprint too, and a change whose log can't be written is put back; the undo screen judges several changes on one page as undo does and shows why something wasn't undone; an expired preview (now 3 hours) says so.
- Second review, Afbeeldingen: one WP-Cron queue converting ~20 s per run instead of one job per upload; images with copies are always reconverted when they change (also with *Nieuwe uploads* off) and are marked outdated at that moment, so an outdated copy is never served and page views need no extra file checks; an image that keeps stopping PHP is given up after two tries; PNG copies are lossless; a copy whose record was lost is recognised; new button *Alles opnieuw maken* (after a quality change or a move without the `.webp` files; the page counts copies made with another quality); counts by SQL and records read in chunks; trashed images no longer count; `.jpe` uploads covered; changing an image while the module is off removes its copies; deleting the plugin removes all copies (`uninstall.php`).
- Integration tests in WordPress Playground (`tests/wp/run.php`): applying and undoing change files (all change types), image conversion, queue, serving, redo and uninstall.
- SEO fields set from a change file are marked *Uit SEO-wijzigingen* (source `wijzigingen`).
- The SEO-overzicht tabs are built from one list.

## 1.2.11 (2026-12-16)
- **Automatic description skips hidden text.** A paragraph marked `hidden` or `aria-hidden="true"` (such as a search block's "no results" text) is no longer used for a page's automatic meta description. Found on a site whose FAQ page description ended in "Geen vragen gevonden."; the automatic descriptions of all pages are worked out again after the update (`GOEDE_HOSTING_SEO_AUTO_VERSION` 4), on the first visit of each page, in the background.

## 1.2.10 (2026-12-11)
- **Old sitemap addresses redirect to the sitemap.** `/sitemap_index.xml` (the address of Yoast SEO and Rank Math, which Google knows after a site moves to this plugin) and `/sitemap.xml` now redirect with a 301 to WordPress' own `/wp-sitemap.xml`, instead of giving 404. Only when the address would otherwise give 404 and no other SEO plugin is active; a redirect set in Doorverwijzingen goes first. The redirect isn't written to the 404 log.

## 1.2.9 (2026-12-09)
- New block **Gebouwd door Goede Hosting** (`goede-hosting/credit`, shortcode `[goedehosting_credit]`): the link to goedehosting.nl, opening in a new tab. It is inserted locked against removal: it can be moved, deleting it needs a deliberate unlock first.
- New block **Sociale media** (`goede-hosting/sociale-media`, shortcode `[goedehosting_sociale_media]`): an icon link for each social profile in Bedrijfsgegevens (Instagram, YouTube, Facebook, LinkedIn, X, TikTok, Pinterest). Both blocks render on the server, so they look the same in the Site Editor; the theme styles them.

## 1.2.8 (2026-12-09)
- **Editors may change Bedrijfsgegevens and the SEO settings.** Everyone who can edit pages (`edit_pages`: Editors and Administrators) can now open and save Instellingen > Bedrijfsgegevens, Goede Hosting > SEO and Goede Hosting > SEO-overzicht (with the Yoast / Rank Math import tab). Saving through `options.php` works for them (`option_page_capability_*` filters). One capability per area, filterable per site: `goede_hosting_company_capability()` / filter `goede_hosting_company_capability` and `goede_hosting_seo_capability()` / filter `goede_hosting_seo_capability` (both default `edit_pages`; new file `includes/capabilities.php`). No role changes are stored.
- Still for administrators only on those screens: the Google and Bing verification codes (read-only for others and kept when they save), "Instellingen overzetten" (settings download / upload), and importing redirects and the noindex of categories and tags from Yoast or Rank Math. In the SEO-overzicht, noindex can only be changed with the advanced SEO capability (as in the editor panel), and a row is only saved when the user may edit that post; the import also skips posts and terms the user may not edit.
- On the SEO page, links to administrator screens (Doorverwijzingen, WordPress' own settings in the go-live checklist) are only shown to those who can open them.
- All other admin screens stay administrator-only (Modules, forms' recipients/notifications/webhooks, Inzendingen settings, Doorverwijzingen, Search Console, SEO-alarm, importer/exporter, updates).

## 1.2.7 (2026-12-01)
- Shorter explanation under "Inhoud exporteren" on the importer page.

## 1.2.6 (2026-12-01)
- **Inhoud exporteren** (Weergave > Goede Hosting Importeer Inhoud, administrators only): downloads the site's current content as a content package: the published pages (with SEO fields), the images on them, the company details, the SEO settings (without codes and keys) and the forms (without recipients, notifications or webhooks). Image URLs and IDs become media tokens, so the export can be imported again; per page it says whether it was changed by hand since the last import. Tested round trip: export, import on a new site, export again gives the same package.
- Imported images remember their file name in the package (`_goedehosting_import_file`), so the export uses the same names.
- The SEO settings for an export (settings file and content export) come from one function, `goede_hosting_seo_settings_export_data()`.

## 1.2.5 (2026-12-01)
- **Importer: administrators only** (`manage_options`). It sets the front page, the company details and the SEO settings, which need that right everywhere else.
- **Updater**: when another plugin already downloaded the update (a cache or "safe update" plugin), that file is checked against the signature too, instead of being installed unchecked.
- **Release zip**: only files that git tracks (`bin/build-zip.py`), so a stray local file is never shipped and signed; it refuses to build while the plugin has uncommitted changes (a new file would be missing).
- **Removed the front-end `core.css` / `core.js`** (scroll-reveal helpers `.gh-reveal`): no theme used them, and they loaded on every page.
- **SEO**: the automatic description is only worked out when something uses it (no own description, or `{samenvatting}`). On a visitor's request an outdated one is served as stored and refreshed by cron, so the page is no longer rendered a second time with database writes during that request.
- The parsers for opening hours and profile links (`goede_hosting_seo_parse_hours()`, `goede_hosting_seo_same_as()`) are always loaded (`includes/parsers.php`), also when the SEO schema module is off.
- Content packages: company details are cleaned exactly like on the settings screen (one function, `goede_hosting_company_sanitize_field()`).
- **Openingstijden and Profielen are stored in one place: Bedrijfsgegevens.** The SEO settings show them and save their form fields there, instead of keeping a copy that was synced both ways (the sync hooks, the fill check and the read fallbacks are gone). Values the SEO settings still hold move to Bedrijfsgegevens on the first request (a filled-in value there wins). With the company module off, the SEO module stores them itself, as before. The SEO settings export still includes them; an import without "overschrijven" keeps values that are filled in.
- SEO settings from a file or package with a wrong type in a group (for example `"indexnow": "x"`) no longer cause a fatal error; that group gets its default.

## 1.2.4 (2026-12-01)
- **Closed days in the opening hours**: a line like "wo gesloten" (also "dicht", "closed", "za-zo gesloten") is no longer reported as unreadable. It adds nothing to the structured data (days without hours count as closed); `goede_hosting_seo_parse_hours()` returns those days in a third parameter, so a theme can show them.

## 1.2.3 (2026-11-30)
- **Fix: Openingstijden and Profielen could be emptied** after updating to 1.2.2. Company details saved before 1.2.2 have no such fields; an import of a content package then stored them empty, and that emptied the SEO settings too. Now only a real change in one place is copied to the other: a field that was missing is not "emptied", and a form or update without the field keeps it. Each request fills an empty side from the other, so both always hold the same value.

## 1.2.2 (2026-11-30)
- **Sociale media en Openingstijden in Bedrijfsgegevens**: two new fields (`profiles`, `hours`), the same settings as Profielen and Openingstijden on the SEO page. Saving one in either place updates the other; an empty one shows the other's value, so what is already filled in on the SEO page shows up right away. Content packages may set `company.profiles` and `company.hours`; the importer now applies the SEO settings before the company details and keeps the lines of multi-line fields.
- Company fields can be of type `textarea` with an optional `max` length (filter `goede_hosting_company_fields`); those are left out of the block bindings.

## 1.2.1 (2026-11-29)
- **Content packages bring forms**: `"forms"` in `manifest.json` creates forms in Goede Hosting > Formulieren (fields, button text, confirmation; found by slug). A form changed by hand is left alone. Only structured fields, no HTML; recipient, notifications, webhook and external redirect never come from a package. The preview and the result list the forms.
- Importer result: "SEO-instellingen overgenomen" is shown again (it was in the wrong branch).

## 1.2.0 (2026-11-28)
- **Modules in the admin:** menu **Goede Hosting > Modules** to switch modules on and off (administrators), with descriptions, settings links and dependencies (switching a module on brings along what it needs; switching one off takes the modules that need it along). Code can still switch modules off for good (filter `goede_hosting_modules`). Other plugins add modules with `goede_hosting_register_module()` on `goede_hosting_register_modules`.
- **Form builder** (module `contact-form`, now "Formulieren"): any number of forms in **Goede Hosting > Formulieren**, built in the block editor with the block "Formulierveld" and placed with the block "Goede Hosting Formulier" or `[goedehosting_formulier id="…"]`.
  - Field types: text, textarea, e-mail, phone, URL, number, dropdown, radio buttons, checkboxes, date, file upload, consent, hidden field; required, placeholder, help text, options, default value, half width, min/max.
  - Conditional logic: show or hide fields based on other answers (also enforced on the server: hidden fields are not required and their answers are dropped).
  - Multi-step forms with the block "Volgende stap" (progress bar, per-step check).
  - Form settings: button text, confirmation, recipient (administrators only).
  - File uploads: per-field types within a safe list, real content check, stored only for valid submissions under random names in a protected folder, downloadable by administrators only, deleted with the submission.
  - Submissions per form: column and filter "Formulier" in Inzendingen, files linked in the submission.
  - **Notifications** (administrators): up to five e-mails per form with their own recipients, subject, message and Reply-To; variables `{veld:…}`, `{alle_velden}`, `{formulier}`, `{pagina}`, `{datum}`, `{inzending}`; recipients are fixed addresses (no confirmation to the visitor, which would let anyone mail any address through the form). Without notifications the standard mail goes out as before. Subjects never contain line breaks (no header injection).
  - **Confirmation**: a message, a page, or (administrators) an external URL.
  - **Templates**: start a form from "Contact", "Offerte aanvragen", "Terugbelverzoek" or "Afspraak maken" (filter `goede_hosting_form_templates`).
  - **Webhooks** (administrators): per form an https URL; after each submission the answers go there as JSON, signed with HMAC-SHA256 (`X-GoedeHosting-Signature`), sent in the background with `wp_safe_remote_post()`, one retry, result shown in the submission. The secret is only visible to administrators (box "Webhook"), never in the editor's REST data.
- **Entries**: read/unread (new ones bold with "Nieuw", "Markeer als ongelezen"), star, notes, views "Ongelezen" and "Met ster", search in the answers, CSV export of the current selection (Excel-friendly, formula injection blocked).
- **Spam** (Inzendingen > Instellingen): Cloudflare Turnstile or hCaptcha for all forms (checked on the server), Akismet when installed (opt-in), blocked words and e-mail domains (normal confirmation, nothing stored or sent, counted on the settings page).
- The theme's contact form works as before (same fields filter, template and submissions).
- **SEO module** (`seo`, new): works without configuration and stays silent when Yoast, Rank Math, AIOSEO, SEOPress, The SEO Framework or Slim SEO is active.
  - Titles and descriptions from templates with variables (`{titel}`, `{sitenaam}`, `{scheiding}`, `{slogan}`, `{samenvatting}`, `{zoekterm}`, `{pagina}`, `{jaar}`); an automatic description from the excerpt or the first paragraphs (ends at a full sentence where it can).
  - Editor panel "SEO": Google preview (desktop / phone) with length meters, social preview, SEO title, description, noindex, nofollow, canonical, social title, description and image.
  - SEO title, description and noindex for categories and tags.
  - noindex for author pages, date archives, page 2+ and per taxonomy; search and 404 always noindex; canonical for home, archives and terms.
  - Open Graph and X cards with an image chain (own, featured, default, first image on the page, logo).
  - WordPress' own XML sitemap tuned: no noindex content, no double front page, lastmod, author sitemap only when indexed.
  - Extra robots.txt lines, `/llms.txt`, Google and Bing verification (pasting the whole tag works).
  - Settings in Goede Hosting > SEO.
  - **Schema (JSON-LD)**: one linked graph per page: organisation (type, logo, profiles, opening hours, price range in the settings; address, phone, e-mail and KvK from Bedrijfsgegevens), website with search, page (automatic or chosen per page), breadcrumbs, article with author, FAQ from Details blocks with a question. A checklist on the settings page shows what is missing. Filter `goede_hosting_seo_schema_graph` for extra nodes.
  - **Breadcrumbs**: block "Kruimelpad" and `[goedehosting_kruimelpad]`.
  - **Redirects** (Goede Hosting > Doorverwijzingen): 301/302/307/410, exact or regular expression (length and backtrack limited, host-less targets stay on the site); automatic redirects when the address of a page, post or term changes (children too, chains shortened); a 404 list without IP addresses with one-click redirect and a suggested page; import and export as CSV, Apache and nginx.
  - **Content analysis** in the editor (panel "SEO-analyse"): SEO checks with up to five keyphrases and Dutch readability (sentence and paragraph length, subheadings, passive voice, transition words, Flesch-Douma), scores, the three things to do first, link suggestions and the number of pages linking here. The page is rendered on the server first, so theme blocks count.
  - **SEO-overzicht**: all pages in one table, title, description, keyphrase and noindex editable in bulk, problems per page (also pages no page links to, images without alt) with filters.
  - **Import from Yoast SEO and Rank Math**: page and term fields (variables converted), keyphrases, robots, social fields, redirects; only empty fields unless overwriting is chosen.
  - **IndexNow** (on by default; nothing is sent from test or local sites): new and changed pages are reported to Bing and the other IndexNow engines in the background.
  - **Faster to use**: fix buttons in "Eerst doen" (keyphrase, suggested title, take over the automatic description, point out the image without alt, the long paragraph or the extra H1); "Invoegen" for link suggestions; keyphrases as tags with a suggestion from the title; the score in the panel title and in the pre-publish check; contact, privacy and similar pages skip the keyphrase and length checks (also a toggle per page).
  - **Safer for clients**: page type, noindex, nofollow and canonical only for administrators (group "Geavanceerd", also enforced in the REST API); a notice when a page is on noindex.
  - **Go-live checklist** on the SEO settings page; **settings export/import** as JSON (optionally with redirects), SEO settings in content packages (`"seo"` in manifest.json) and the filter `goede_hosting_seo_defaults` for presets.
  - **Trash**: a published page that is thrown away redirects to its parent (or 410), with a notice; restoring it removes the redirect.
  - More accurate analysis: the automatic description of the unsaved content, the theme's own H1, links from the header, footer and menus count, exact link matching (a link to a child page is not a link to the parent), better passive voice detection, density per occurrence, the same limits in the editor and the overview.
  - 404 list without bot probes, visits with a referring site first, the oldest entry makes room when full. Archive page 2+ gets "Pagina 2" in the title. No more sitelinks search box in the schema (Google stopped using it).
  - **Security review round 2** (fresh review of plugin, theme and content):
    - Forms are no longer readable through the REST API without edit rights (the recipient and webhook URL were readable by anyone); the settings that decide where data goes are only in the REST data for administrators, and only in edit context.
    - The contact form never takes its recipient from the page content any more (an editor could send all messages to themselves). The "Ontvanger" setting of the contact block is gone; Inzendingen > Instellingen decides.
    - No confirmation mail to the visitor's address (`{veld:…}` as recipient): the form could be used to mail anyone from the client's domain.
    - Updates are only installed with a valid Ed25519 signature from the Goede Hosting key, and only from this repository's releases (see the README).
    - The importer's folder in the shared system temp dir has a name of its own per site and must be owned by the site's user with no rights for others (else the uploads fallback is used).
    - Imported SVGs: no animations (they can change attributes after the check), no links or images to other addresses, no CSS `url()` outside the SVG.
  - **Security review round 3**: the administrators' form settings are protected meta and forms have no "Custom fields" box (editors could read the webhook URL there); field names used by the submission itself (`gelezen`, `ster`, `notities`, `webhook` …) are refused, and the form editor steers around them; the SVG cleaner works from an allowlist (SVG elements in the SVG namespace only, so no HTML forms or meta refresh); the visitor IP behind Cloudflare is recognised automatically and a forwarding header only counts from Cloudflare, a private address or `GOEDE_HOSTING_TRUSTED_PROXIES`.
  - **Search Console** (sub-module `seo-search-console`): clicks, impressions, CTR, position and search queries from Google Search Console via a free service account; page Goede Hosting > Search Console with "Bijna op pagina 1", a column in the SEO-overzicht, an editor panel with "+ zoekwoord"; synced daily.
  - **Schema**: holiday and other special opening hours ("25-12 gesloten", "27-12 t/m 02-01 gesloten", "31-12 09:00-14:00"; without a year every year again; past dates drop out) as OpeningHoursSpecification with validFrom/validThrough, and `hasMap` with the link to the Google Bedrijfsprofiel (setting "Kaartlink", else a Google Maps link from the profiles or the footer). Both in the settings checklist.
  - **Review round** (security against the vulnerability history of Yoast, Rank Math, AIOSEO and SEOPress; performance; code quality; automation):
    - Security: no unserializing of other plugins' data (object injection through the Rank Math import), automatic and trash redirects never take over an address of another page or remove an administrator's redirect, imports never bring noindex/canonical from authors without the rights or a verification code, password-protected pages give nothing away (also in the theme's service schema and the social image), category noindex is admin-only, exports skip targets that could change a server configuration, the analysis route is rate limited.
    - Settings store only what differs from the defaults; labels "Automatisch / Zelf ingevuld / Geïmporteerd / Uit inhoudspakket / Verouderd" with "Terug naar automatisch" in the editor, the overview and the settings; source markers per field.
    - More automatic: organisation type, country, profiles from the footer, X account, keyphrase, page type, social image, alt texts from the media library, home description from the front page, IndexNow on by default.
    - New: SEO-alarm, broken internal links, duplicate titles and descriptions in the overview, SEO fields per page in content packages.
    - Fixes: the 404 list on sites in a subfolder, the link count after saving in the editor, anchor links counted as menu links, settings re-read after an import, one rendering for the automatic description, one set of limits for the editor and the overview (also the title width).
    - Faster: the editor serialises the page once per check (not on every keystroke in every panel), regex redirects in an autoloaded option, one query for addresses with a query string, no block parsing for the FAQ when there are no Details blocks.
    - Structure: sub-modules `seo-schema`, `seo-redirects`, `seo-analysis` and `seo-indexnow`; shared helpers in `includes/seo/lib/` and `links.php`; long functions split; modules load after the modules they need; tests in `tests/`.
  - Security: redirects never touch the REST API, sitemap, robots.txt or the IndexNow key; redirect loops are refused or skipped; a new page can use an address that had a redirect; imported Yoast/Rank Math patterns work; password-protected pages give nothing of their content away; IndexNow checks noindex when sending.
- Hidden fields always use the value set in the builder (a visitor can't change them).

## 1.1.1 (2026-11-28)
- Contact form:
  - The site-wide limit (30 per hour) no longer blocks the form: above it messages are stored but not mailed, and the visitor sees the normal confirmation. The limit per IP address (5 per hour) now counts every attempt.
  - An expired session or form (cached page, form older than 2 hours) or a too fast submission keeps what the visitor typed, instead of losing it.
  - The hashed IP address is no longer stored with a submission (it was only needed for the limit); the daily cleanup removes it once from existing ones.
  - Mail has a From header with the site name and an address on the site's own domain (filter `goede_hosting_contact_from_email`).
  - Behind a proxy that doesn't pass the real IP address: set `GOEDE_HOSTING_PROXY_IP_HEADER` (e.g. `HTTP_CF_CONNECTING_IP`) or the filter `goede_hosting_contact_proxy_ip_header`.
  - After a failed or successful submission the message gets keyboard/screen reader focus. Fields inside a group (first/last name) have visible labels instead of placeholder text. Link to the privacy statement under the form (`goede_hosting_contact_privacy_url`, default the WordPress privacy page).
- Importer: SVG files must be UTF-8 and are checked for a DOCTYPE after parsing too; attributes are checked by local name (any namespace prefix). The temp dir fallback in uploads is now `uploads/.ht-goedehosting-import` (denied by the usual nginx rules as well); old temp dirs in the uploads root are still cleaned up.

## 1.1.0 (2026-11-28)
- New modules, moved from the Goede Hosting theme and made generic (no client details or texts built in):
  - **company**: Instellingen > Bedrijfsgegevens, shortcodes, block bindings source `goedehosting/company`. All fields empty by default; extra fields via a filter.
  - **contact-form**: block "Goede Hosting Contactformulier", stored submissions (Inzendingen), Inzendingen > Instellingen (recipient, retention), privacy export/erase, daily cleanup. Fields, markup (template override) and CSS adjustable per theme.
  - **importer**: Weergave > Goede Hosting Importeer Inhoud (content packages), plus the reset of page templates a previous theme left behind.
  - **whatsapp-button**: floating WhatsApp button, switched on in Bedrijfsgegevens. Shows the official WhatsApp logo (inline SVG) on a green 50px circle, like the button on goedehosting.nl.
- Modules can be switched off with the filter `goede_hosting_modules`; a theme that still contains a feature itself keeps it (the module stays off, with a notice).
- Existing data keeps working: same option names, post type `gh_inzending`, meta keys and shortcodes as the theme used.
- Update check: cached for six hours (GitHub API rate limit), version header and constant now match.
- Code follows the WordPress Coding Standards.

## 1.0.5 (2026-11-06)
- Scroll reveal helpers (`.gh-reveal`) and automatic updates from GitHub Releases.
