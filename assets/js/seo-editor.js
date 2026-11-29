/**
 * Goede Hosting SEO: editor panels (plain JS, no build step).
 *
 * Panel "SEO": Google preview (desktop / phone) with a length meter, keyphrases
 * (as tags, with a suggestion), SEO title, description, social preview, title,
 * description and image. "Geavanceerd" (page type, noindex, nofollow,
 * canonical) only for users with the advanced capability (default: admins).
 *
 * Panel "SEO-analyse" (its score in the title): scores, "Eerst doen" with fix
 * buttons, every check, extra keyphrases, "hoeft niet te scoren" for contact or
 * legal pages, and links (pages linking here, pages to link to, with "Invoegen").
 * The same summary shows in the pre-publish check.
 *
 * One runner renders the page on the server (unsaved content included), checks
 * it with seo-analysis.js and keeps the result in the store goede-hosting/seo.
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.plugins || !wp.data) {
		return;
	}
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useMemo = wp.element.useMemo;
	var c = wp.components;
	var useSelect = wp.data.useSelect;
	var cfg = window.goedeHostingSeo || {};
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	var PrePublish = (wp.editor && wp.editor.PluginPrePublishPanel) || (wp.editPost && wp.editPost.PluginPrePublishPanel);
	if (!Panel) {
		return;
	}
	var COLORS = { good: '#00a32a', ok: '#dba617', bad: '#d63638' };
	var STORE = 'goede-hosting/seo';
	var SEO_PANEL = 'goede-hosting-seo/goede-hosting-seo';
	var ANALYSIS_PANEL = 'goede-hosting-seo-analysis/goede-hosting-seo-analysis';

	// --- Shared state: the server answer and the analysis result. ---
	if (!wp.data.select(STORE)) {
		wp.data.register(wp.data.createReduxStore(STORE, {
			reducer: function (state, action) {
				state = state || { server: null, result: null, busy: false, linksOpen: false };
				return action.type === 'SET' ? Object.assign({}, state, action.values) : state;
			},
			actions: { set: function (values) { return { type: 'SET', values: values }; } },
			selectors: { get: function (state) { return state; } }
		}));
	}
	function setState(values) {
		wp.data.dispatch(STORE).set(values);
	}

	var canvas;
	function textWidth(text, font) {
		canvas = canvas || document.createElement('canvas');
		var ctx = canvas.getContext('2d');
		ctx.font = font;
		return ctx.measureText(text).width;
	}
	// Google cuts titles at about 580 pixels (Arial 20px). Limit and width table come
	// from PHP, so the editor and the overview measure titles the same way.
	var LIMITS = cfg.limits || { titlePx: 580 };
	var TITLE_MAX = LIMITS.titlePx;
	var TABLE = cfg.widthTable || null;
	function titleWidth(text) {
		if (!TABLE || !window.goedeHostingSeoAnalysis) {
			return textWidth(text, '20px Arial');
		}
		return window.goedeHostingSeoAnalysis.titleWidth(text, TABLE);
	}

	function fill(template, title, summary) {
		var out = String(template || '')
			.split('{titel}').join(title)
			.split('{samenvatting}').join(summary || '')
			.split('{sitenaam}').join(cfg.siteName || '')
			.split('{slogan}').join(cfg.tagline || '')
			.split('{scheiding}').join(cfg.sep || '·')
			.split('{jaar}').join(String(new Date().getFullYear()))
			.replace(/\{[a-z_]+\}/g, '')
			.replace(/\s+/g, ' ').trim();
		var sep = (cfg.sep || '·').replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		out = out.replace(new RegExp('(' + sep + '\\s*){2,}', 'g'), (cfg.sep || '·') + ' ')
			.replace(new RegExp('^\\s*' + sep + '\\s*|\\s*' + sep + '\\s*$', 'g'), '');
		return out.trim();
	}

	/** Everything the panels need, from the editor stores. */
	function useSeoData() {
		return useSelect(function (select) {
			var editor = select('core/editor');
			var thumb = editor.getEditedPostAttribute('featured_media');
			var meta = editor.getEditedPostAttribute('meta') || {};
			var media = function (id) { return id ? select('core').getMedia(id) : null; };
			var state = select(STORE).get();
			return {
				type: editor.getCurrentPostType(),
				id: editor.getCurrentPostId(),
				title: editor.getEditedPostAttribute('title') || '',
				slug: editor.getEditedPostAttribute('slug') || '',
				excerpt: editor.getEditedPostAttribute('excerpt') || '',
				link: editor.getPermalink(),
				meta: meta,
				savedAuto: editor.getCurrentPostAttribute('gh_seo_auto') || '',
				thumb: media(thumb),
				og: media(meta._gh_seo_og_image),
				server: state.server,
				result: state.result,
				busy: state.busy,
				linksOpen: state.linksOpen
			};
		}, []);
	}

	function active(data) {
		return data.type && (cfg.postTypes || []).indexOf(data.type) !== -1;
	}

	/** The title and description as search engines will get them. */
	function resolve(data) {
		var m = data.meta;
		var isFront = cfg.frontPageId && data.id === cfg.frontPageId;
		var autoTitle = fill(isFront ? cfg.homeTitle : cfg.singleTitle, data.title);
		// The automatic description of the content as it is now (not as last saved).
		var auto = (data.server && typeof data.server.auto === 'string') ? data.server.auto : data.savedAuto;
		return {
			isFront: isFront,
			autoTitle: autoTitle,
			auto: auto,
			title: m._gh_seo_title ? fill(m._gh_seo_title, data.title, auto) : autoTitle,
			description: (m._gh_seo_desc ? fill(m._gh_seo_desc, data.title, auto) : '') || (isFront && cfg.homeDesc) || auto,
			ownDescription: !!(m._gh_seo_desc || (isFront && cfg.homeDesc))
		};
	}

	function keyphrases(meta) {
		return String(meta._gh_seo_keyphrase || '').split('\n').map(function (s) { return s.trim(); }).filter(Boolean).slice(0, 5);
	}
	/** The automatic keyphrase: from the server (PHP decides), until then the same rule here. */
	function autoKeyphrase(data) {
		return (data.server && data.server.autoKeyphrase) || suggestKeyphrase(data.title);
	}
	/** Own keyphrases, else the automatic one. */
	function effectiveKeyphrases(data) {
		var own = keyphrases(data.meta);
		var auto = autoKeyphrase(data);
		return own.length ? own : (auto ? [auto] : []);
	}

	/** Contact, privacy, terms, thank-you pages: no keyphrase or length checks. */
	function isLight(data) {
		var own = data.meta._gh_seo_profile;
		if (own === 'light' || own === 'full') {
			return own === 'light';
		}
		var type = data.meta._gh_seo_schema || (data.server && data.server.autoType) || '';
		return (cfg.lightSlugs || []).indexOf(data.slug) !== -1 || (cfg.privacyId && data.id === cfg.privacyId) || type === 'ContactPage';
	}

	function setMeta(key, value) {
		var changes = {};
		changes[key] = value;
		wp.data.dispatch('core/editor').editPost({ meta: changes });
	}

	/** Where values came from (import, content package, copied automatic text). */
	function sources(meta) {
		try {
			var data = JSON.parse(meta._gh_seo_src || '{}');
			return data && typeof data === 'object' ? data : {};
		} catch (e) {
			return {};
		}
	}
	function setSource(meta, key, source) {
		var src = sources(meta);
		if (source) {
			src[key] = source;
		} else {
			delete src[key];
		}
		return Object.keys(src).length ? JSON.stringify(src) : '';
	}
	/** A value typed by the user: its own now (any import or copy marker goes). */
	function setOwn(meta, key, value) {
		var changes = { _gh_seo_src: setSource(meta, key, '') };
		changes[key] = value;
		wp.data.dispatch('core/editor').editPost({ meta: changes });
	}
	/** Short fingerprint of a text (to see when a copied automatic text is out of date). */
	function hash(text) {
		var h = 5381;
		for (var i = 0; i < text.length; i++) {
			h = ((h << 5) + h + text.charCodeAt(i)) >>> 0;
		}
		return ('0000000' + h.toString(16)).slice(-8);
	}
	/** Puts the automatic description in the field, remembering it was copied. */
	function copyAuto(meta, auto) {
		wp.data.dispatch('core/editor').editPost({ meta: { _gh_seo_desc: auto, _gh_seo_src: setSource(meta, '_gh_seo_desc', 'auto:' + hash(auto)) } });
	}

	/** Label with where a field's value comes from, and a way back to automatic. */
	function FieldBadge(props) {
		var meta = props.data.meta;
		var value = meta[props.field];
		var src = sources(meta)[props.field] || '';
		var r = props.r;
		var style = { display: 'inline-block', marginLeft: '6px', padding: '0 6px', borderRadius: '8px', fontSize: '11px', fontWeight: 400, textTransform: 'none', lineHeight: '18px' };
		var badge = function (text, bg, color) {
			return el('span', { style: Object.assign({}, style, { background: bg, color: color }) }, text);
		};
		var reset = el(c.Button, {
			variant: 'link', style: { fontSize: '11px', marginLeft: '6px', textTransform: 'none' },
			onClick: function (e) { e.preventDefault(); setOwn(meta, props.field, props.empty !== undefined ? props.empty : ''); }
		}, 'Terug naar automatisch');
		if (value === undefined || value === '' || value === 0 || value === false) {
			return badge('Automatisch', '#f0f0f1', '#50575e');
		}
		if (src.indexOf('auto:') === 0) {
			var stale = r && r.auto && src !== 'auto:' + hash(r.auto);
			return el('span', null, stale ? badge('Verouderd', '#fcf0e3', '#8a4b00') : badge('Automatische tekst', '#f0f0f1', '#50575e'),
				stale ? el(c.Button, { variant: 'link', style: { fontSize: '11px', marginLeft: '6px', textTransform: 'none' }, onClick: function (e) { e.preventDefault(); copyAuto(meta, r.auto); } }, 'Nieuwe automatische tekst') : null, reset);
		}
		if (src.indexOf('import:') === 0) {
			return el('span', null, badge('Geïmporteerd (' + (src === 'import:yoast' ? 'Yoast' : 'Rank Math') + ')', '#f1e9fb', '#6b3fa0'), reset);
		}
		if (src === 'pakket') {
			return el('span', null, badge('Uit inhoudspakket', '#f1e9fb', '#6b3fa0'), reset);
		}
		return el('span', null, badge('Zelf ingevuld', '#e5f0fa', '#135e96'), reset);
	}
	function label(text, field, data, r, empty) {
		return el('span', null, text, el(FieldBadge, { field: field, data: data, r: r, empty: empty }));
	}

	/** A keyphrase suggestion from the page title: lower case, at most four words. */
	function suggestKeyphrase(title) {
		var words = String(title || '').toLowerCase().replace(/[^\p{L}\p{N}\s-]/gu, ' ').split(/\s+/).filter(Boolean);
		var stop = ['de', 'het', 'een', 'en', 'van', 'voor', 'met', 'over', 'bij', 'je', 'jouw', 'uw', 'onze', 'ons'];
		while (words.length && stop.indexOf(words[0]) !== -1) { words.shift(); }
		while (words.length && stop.indexOf(words[words.length - 1]) !== -1) { words.pop(); }
		return words.slice(0, 4).join(' ');
	}

	// --- Fix buttons --------------------------------------------------------

	function allBlocks(blocks, out) {
		out = out || [];
		(blocks || wp.data.select('core/block-editor').getBlocks()).forEach(function (b) {
			out.push(b);
			allBlocks(b.innerBlocks, out);
		});
		return out;
	}
	function selectBlock(block) {
		if (!block) {
			return false;
		}
		wp.data.dispatch('core/block-editor').selectBlock(block.clientId);
		var ep = wp.data.dispatch('core/edit-post');
		if (ep && ep.openGeneralSidebar) {
			ep.openGeneralSidebar('edit-post/block');
		}
		return true;
	}
	function focusField(name) {
		var editor = wp.data.select('core/editor');
		var ep = wp.data.dispatch('core/edit-post');
		if (ep && ep.openGeneralSidebar) {
			ep.openGeneralSidebar('edit-post/document');
		}
		if (editor.isEditorPanelOpened && !editor.isEditorPanelOpened(SEO_PANEL)) {
			wp.data.dispatch('core/editor').toggleEditorPanelOpened(SEO_PANEL);
		}
		setTimeout(function () {
			var field = document.querySelector('.gh-seo-f-' + name + ' input, .gh-seo-f-' + name + ' textarea');
			if (field) {
				field.scrollIntoView({ block: 'center' });
				field.focus();
			}
		}, 250);
	}
	function blockText(block) {
		var a = block.attributes || {};
		var html = typeof a.content === 'string' ? a.content : (a.content && a.content.toString ? a.content.toString() : '');
		return html.replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim();
	}

	/** The fix of a check, if there is one: { label, run }. */
	function fixFor(item, data, r, result) {
		var phrases = keyphrases(data.meta);
		switch (item.id) {
			case 'kp':
				return { label: 'Zoekwoord kiezen', run: function () { focusField('keyphrase'); } };
			case 'kp-title':
				if (!phrases[0] || data.meta._gh_seo_title) {
					return { label: 'Titel aanpassen', run: function () { focusField('title'); } };
				}
				return {
					label: 'Titel voorstellen',
					run: function () {
						var p = phrases[0];
						setOwn(data.meta, '_gh_seo_title', p.charAt(0).toUpperCase() + p.slice(1) + ' {scheiding} {sitenaam}');
						focusField('title');
					}
				};
			case 'desc':
			case 'kp-desc':
				if (!r.ownDescription && r.auto) {
					return { label: 'Automatische tekst bewerken', run: function () { copyAuto(data.meta, r.auto); focusField('desc'); } };
				}
				return { label: 'Beschrijving schrijven', run: function () { focusField('desc'); } };
			case 'alt':
				return {
					label: 'Afbeelding aanwijzen',
					run: function () {
						var srcs = (result.targets && result.targets.noAlt) || [];
						// Blocks with an image and an empty alt field (core and theme blocks).
						var candidates = allBlocks().filter(function (b) {
							var a = b.attributes || {};
							var hasImage = a.url || a.src || a.imageUrl || a.mediaUrl || a.id || a.imageId || a.mediaId;
							var alt = a.alt !== undefined ? a.alt : (a.imageAlt !== undefined ? a.imageAlt : (a.mediaAlt !== undefined ? a.mediaAlt : null));
							return hasImage && alt !== null && !String(alt).trim();
						});
						// Prefer the block whose image is the one the analysis found.
						var found = candidates.filter(function (b) {
							var a = b.attributes || {};
							var file = String(a.url || a.src || a.imageUrl || a.mediaUrl || '').split('/').pop();
							return file && srcs.some(function (s) { return s && s.indexOf(file) !== -1; });
						})[0] || candidates[0];
						if (!selectBlock(found)) {
							wp.data.dispatch('core/notices').createNotice('info', 'Deze afbeelding zit in een blok zonder alt-veld; pas de alt-tekst aan in Media.', { type: 'snackbar' });
						}
					}
				};
			case 'paragraph':
				return {
					label: 'Alinea aanwijzen',
					run: function () {
						var start = (result.targets && result.targets.longParagraph) || '';
						selectBlock(allBlocks().filter(function (b) { return b.name === 'core/paragraph' && start && blockText(b).indexOf(start.slice(0, 40)) === 0; })[0]);
					}
				};
			case 'h1':
				return { label: 'Kop aanwijzen', run: function () { selectBlock(allBlocks().filter(function (b) { return b.name === 'core/heading' && (b.attributes || {}).level === 1; })[0]); } };
			case 'internal':
			case 'incoming':
				return item.id === 'internal' ? { label: 'Link voorstellen', run: function () { setState({ linksOpen: true }); } } : null;
			case 'title-length':
				return { label: 'Titel aanpassen', run: function () { focusField('title'); } };
			default:
				return null;
		}
	}

	/** Inserts "Lees ook: <link>" after the selected block (or at the end). */
	function insertLink(s) {
		var be = wp.data.select('core/block-editor');
		var selected = be.getSelectedBlockClientId();
		var root = selected ? be.getBlockRootClientId(selected) : undefined;
		var index = selected ? be.getBlockIndex(selected) + 1 : undefined;
		var safe = String(s.title).replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; });
		var block = wp.blocks.createBlock('core/paragraph', { content: 'Lees ook: <a href="' + encodeURI(s.path) + '">' + safe + '</a>' });
		wp.data.dispatch('core/block-editor').insertBlocks(block, index, root);
		wp.data.dispatch('core/notices').createNotice('success', 'Link naar "' + s.title + '" ingevoegd. Pas de zin gerust aan.', { type: 'snackbar' });
	}

	// --- Runner: render on the server, analyse, store. ----------------------

	function Runner() {
		var data = useSeoData();
		// Only the block list (a stable reference until a block changes): the page is
		// serialised once per check, not on every keystroke in every panel.
		var blocks = useSelect(function (select) { return select('core/editor').getEditorBlocks(); }, []);
		var on = active(data);
		var phrases = keyphrases(data.meta);
		var effective = effectiveKeyphrases(data);
		useEffect(function () {
			if (!on || !data.id) {
				return undefined;
			}
			var cancelled = false;
			var timer = setTimeout(function () {
				setState({ busy: true });
				wp.apiFetch({ path: '/goede-hosting/v1/seo/analyse', method: 'POST', data: { id: data.id, content: wp.data.select('core/editor').getEditedPostContent(), keyphrase: phrases[0] || '', excerpt: data.excerpt, title: data.title, slug: data.slug } })
					.then(function (res) { if (!cancelled) { setState({ server: res, busy: false }); } })
					.catch(function () { if (!cancelled) { setState({ server: { html: '', failed: true }, busy: false }); } });
			}, data.server ? 1500 : 300);
			return function () { cancelled = true; clearTimeout(timer); };
		}, [on, data.id, blocks, data.excerpt, phrases[0] || '', data.title, data.slug]);

		var r = resolve(data);
		var light = isLight(data);
		var result = useMemo(function () {
			if (!data.server || !window.goedeHostingSeoAnalysis) {
				return null;
			}
			return window.goedeHostingSeoAnalysis.analyze({
				html: data.server.html,
				title: r.title,
				titleRatio: titleWidth(r.title) / TITLE_MAX,
				limits: LIMITS,
				description: r.description,
				ownDescription: r.ownDescription,
				slug: data.slug,
				keyphrases: effective,
				autoKeyphrase: !phrases.length,
				used: data.server.used || [],
				incoming: data.server.incoming,
				broken: data.server.broken || [],
				menu: !!data.server.menu,
				templateH1: data.server.templateH1,
				light: light,
				host: (cfg.homeUrl || '').replace(/^https?:\/\//, '').split('/')[0].split(':')[0],
				isPost: data.type === 'post'
			});
		}, [data.server, r.title, r.description, r.ownDescription, data.slug, effective.join('\n'), light]);
		useEffect(function () {
			setState({ result: result });
		}, [result]);
		return null;
	}

	// --- Pieces ---------------------------------------------------------------

	function Meter(props) {
		var width = props.title ? titleWidth(props.text) : textWidth(props.text, props.font);
		var ratio = Math.min(1, width / props.max);
		var color = width === 0 ? '#c3c4c7' : (width > props.max ? COLORS.bad : (ratio < 0.5 ? COLORS.ok : COLORS.good));
		var note = width === 0 ? 'Leeg' : (width > props.max ? 'Te lang: Google kort het af' : (ratio < 0.5 ? 'Kort: er past nog meer' : 'Goede lengte'));
		return el('div', { style: { margin: '-4px 0 12px' } },
			el('div', { style: { height: '4px', borderRadius: '2px', background: '#f0f0f1', overflow: 'hidden' } },
				el('div', { style: { width: (ratio * 100) + '%', height: '100%', background: color } })),
			el('div', { style: { fontSize: '11px', color: '#757575', marginTop: '3px' } }, note + ' · ' + props.text.length + ' tekens'));
	}

	function GooglePreview(props) {
		var mobile = props.mobile;
		var max = mobile ? 360 : TITLE_MAX;
		var title = props.title;
		var shown = title;
		while (shown.length > 4 && titleWidth(shown + ' …') > max) {
			shown = shown.slice(0, -1);
		}
		if (shown !== title) {
			shown = shown.trim() + ' …';
		}
		var desc = props.description.length > 158 ? props.description.slice(0, 155).trim() + ' …' : props.description;
		var host = (props.url || '').replace(/^https?:\/\//, '').replace(/\/$/, '').split('/').join(' › ');
		return el('div', { style: { border: '1px solid #dcdcde', borderRadius: '8px', padding: '12px 14px', background: '#fff', maxWidth: mobile ? '360px' : '100%', fontFamily: 'Arial, sans-serif', marginBottom: '12px' } },
			el('div', { style: { fontSize: '12px', color: '#202124', marginBottom: '2px' } }, cfg.siteName || ''),
			el('div', { style: { fontSize: '12px', color: '#4d5156', marginBottom: '4px', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, host),
			el('div', { style: { fontSize: mobile ? '18px' : '20px', lineHeight: 1.3, color: '#1a0dab', marginBottom: '4px' } }, shown || '(geen titel)'),
			el('div', { style: { fontSize: '14px', lineHeight: 1.58, color: '#4d5156' } }, desc || 'Google kiest zelf een stukje tekst als er geen beschrijving is.'));
	}

	function SocialPreview(props) {
		return el('div', { style: { border: '1px solid #dcdcde', borderRadius: '8px', overflow: 'hidden', background: '#fff', marginBottom: '12px' } },
			props.image
				? el('div', { style: { aspectRatio: '1.91 / 1', background: '#f0f0f1 center / cover no-repeat url("' + props.image.replace(/"/g, '%22') + '")' } })
				: el('div', { style: { aspectRatio: '1.91 / 1', background: '#f0f0f1', display: 'grid', placeItems: 'center', color: '#757575', fontSize: '12px' } }, 'Geen afbeelding'),
			el('div', { style: { padding: '10px 12px', fontFamily: 'Arial, sans-serif' } },
				el('div', { style: { fontSize: '11px', color: '#65676b', textTransform: 'uppercase' } }, (cfg.homeUrl || '').replace(/^https?:\/\//, '').replace(/\/$/, '')),
				el('div', { style: { fontSize: '15px', fontWeight: 600, color: '#050505', margin: '3px 0' } }, props.title),
				el('div', { style: { fontSize: '13px', color: '#65676b' } }, props.description.length > 110 ? props.description.slice(0, 107) + '…' : props.description)));
	}

	function KeyphraseField(props) {
		var data = props.data;
		var phrases = keyphrases(data.meta);
		var suggestion = autoKeyphrase(data);
		var Tokens = c.FormTokenField;
		var save = function (tokens) {
			var list = tokens.map(function (t) { return String(typeof t === 'string' ? t : (t && t.value) || '').trim(); }).filter(Boolean);
			setOwn(data.meta, '_gh_seo_keyphrase', list.slice(0, 5).join('\n'));
		};
		return el('div', { className: 'gh-seo-f-keyphrase', style: { marginBottom: '16px' } },
			Tokens
				? el(Tokens, { label: label('Zoekwoorden', '_gh_seo_keyphrase', data, null), value: phrases, onChange: save, maxLength: 5, placeholder: phrases.length ? '' : (suggestion ? 'Automatisch: ' + suggestion : 'bijvoorbeeld: webhosting nijmegen'), __experimentalShowHowTo: false, __next40pxDefaultSize: true })
				: el(c.TextareaControl, { label: 'Zoekwoorden', value: data.meta._gh_seo_keyphrase || '', rows: 2, onChange: function (v) { setOwn(data.meta, '_gh_seo_keyphrase', v); } }),
			el('p', { style: { fontSize: '12px', color: '#757575', margin: '4px 0 0' } }, phrases.length
				? 'Het eerste zoekwoord is het belangrijkste; druk Enter na elk woord (hoogstens 5).'
				: 'Automatisch uit de titel: “' + suggestion + '”. Typ een eigen zoekwoord om het te vervangen (Enter na elk woord).'),
			!phrases.length && suggestion ? el(c.Button, { variant: 'secondary', size: 'small', style: { marginTop: '6px' }, onClick: function () { save([suggestion]); } }, 'Vastzetten als eigen zoekwoord') : null);
	}

	function SeoPanel() {
		var data = useSeoData();
		var mobileState = useState(false);
		if (!active(data)) {
			return null;
		}
		var m = data.meta;
		var r = resolve(data);
		var imageUrl = (data.og && data.og.source_url) || (data.thumb && data.thumb.source_url) || cfg.defaultImage || '';
		var MediaUpload = wp.blockEditor && wp.blockEditor.MediaUpload;
		var types = cfg.pageTypes || {};

		return el(Panel, { name: 'goede-hosting-seo', title: 'SEO', className: 'gh-seo-panel' },
			m._gh_seo_noindex ? el(c.Notice, { status: 'warning', isDismissible: false }, 'Deze pagina staat op "niet in zoekmachines" (noindex).') : null,
			el('div', { style: { display: 'flex', gap: '6px', marginBottom: '8px' } },
				el(c.Button, { variant: mobileState[0] ? 'secondary' : 'primary', size: 'small', onClick: function () { mobileState[1](false); } }, 'Computer'),
				el(c.Button, { variant: mobileState[0] ? 'primary' : 'secondary', size: 'small', onClick: function () { mobileState[1](true); } }, 'Telefoon')),
			el(GooglePreview, { title: r.title, description: r.description, url: data.link, mobile: mobileState[0] }),
			el(KeyphraseField, { data: data }),
			el(c.TextControl, { className: 'gh-seo-f-title', label: label('SEO-titel', '_gh_seo_title', data, r), value: m._gh_seo_title || '', placeholder: r.autoTitle, help: 'Leeg: automatisch. Variabelen zoals {titel} en {sitenaam} mogen.', onChange: function (v) { setOwn(m, '_gh_seo_title', v); } }),
			el(Meter, { text: r.title, title: true, max: TITLE_MAX }),
			el(c.TextareaControl, { className: 'gh-seo-f-desc', label: label('Metabeschrijving', '_gh_seo_desc', data, r), value: m._gh_seo_desc || '', placeholder: r.auto ? 'Automatisch: ' + r.auto : 'Wordt automatisch gemaakt uit de inhoud.', rows: 4, onChange: function (v) { setOwn(m, '_gh_seo_desc', v); } }),
			!m._gh_seo_desc && r.auto ? el(c.Button, { variant: 'link', style: { margin: '-6px 0 8px' }, onClick: function () { copyAuto(m, r.auto); focusField('desc'); } }, 'Automatische tekst overnemen en bewerken') : null,
			el(Meter, { text: r.description, font: '14px Arial', max: 990 }),
			el('h3', { style: { margin: '18px 0 8px', fontSize: '13px' } }, 'Delen op sociale media'),
			el(SocialPreview, { title: m._gh_seo_og_title ? fill(m._gh_seo_og_title, data.title) : r.title, description: m._gh_seo_og_desc || r.description, image: imageUrl }),
			el(c.TextControl, { label: label('Titel bij delen', '_gh_seo_og_title', data, r), value: m._gh_seo_og_title || '', placeholder: r.title, onChange: function (v) { setOwn(m, '_gh_seo_og_title', v); } }),
			el(c.TextareaControl, { label: label('Beschrijving bij delen', '_gh_seo_og_desc', data, r), value: m._gh_seo_og_desc || '', placeholder: r.description, rows: 3, onChange: function (v) { setOwn(m, '_gh_seo_og_desc', v); } }),
			MediaUpload ? el(MediaUpload, {
				allowedTypes: ['image'],
				value: m._gh_seo_og_image || 0,
				onSelect: function (media) { setOwn(m, '_gh_seo_og_image', media.id); },
				render: function (o) {
					return el('div', { style: { display: 'flex', gap: '8px', alignItems: 'center' } },
						el(c.Button, { variant: 'secondary', onClick: o.open }, m._gh_seo_og_image ? 'Andere afbeelding' : 'Afbeelding kiezen'),
						m._gh_seo_og_image ? el(c.Button, { variant: 'link', isDestructive: true, onClick: function () { setOwn(m, '_gh_seo_og_image', 0); } }, 'Weghalen') : null);
				}
			}) : null,
			el('p', { className: 'description', style: { marginTop: '8px' } }, 'Zonder eigen afbeelding: de uitgelichte afbeelding, de eerste afbeelding op de pagina of de standaardafbeelding.'),
			cfg.advanced ? el(c.PanelBody, { title: 'Geavanceerd', initialOpen: false, className: 'gh-seo-advanced' },
				el(c.SelectControl, {
					label: 'Soort pagina (voor zoekmachines)',
					value: m._gh_seo_schema || '',
					options: Object.keys(types).map(function (k) {
						var auto = (data.server && data.server.autoType) || 'WebPage';
						return { value: k, label: k === '' ? 'Automatisch (' + (types[auto] || types.WebPage || auto) + ')' : types[k] };
					}),
					help: 'Automatisch werkt meestal. Vragen in een Details-blok (eindigend op ?) worden vanzelf veelgestelde vragen voor zoekmachines.',
					onChange: function (v) { setMeta('_gh_seo_schema', v); }
				}),
				el(c.ToggleControl, { label: 'Niet in zoekmachines tonen (noindex)', checked: !!m._gh_seo_noindex, onChange: function (v) { setMeta('_gh_seo_noindex', v); } }),
				el(c.ToggleControl, { label: 'Links op deze pagina niet volgen (nofollow)', checked: !!m._gh_seo_nofollow, onChange: function (v) { setMeta('_gh_seo_nofollow', v); } }),
				el(c.TextControl, { label: 'Canonieke URL', type: 'url', value: m._gh_seo_canonical || '', placeholder: data.link || '', help: 'Alleen als deze inhoud elders het origineel heeft.', onChange: function (v) { setMeta('_gh_seo_canonical', v); } })) : null);
	}

	function Dot(props) {
		return el('span', { 'aria-hidden': true, style: { flex: '0 0 auto', width: '10px', height: '10px', borderRadius: '50%', background: COLORS[props.status], marginTop: '4px' } });
	}

	function CheckList(props) {
		var label = { good: 'Goed', ok: 'Kan beter', bad: 'Probleem' };
		return el('ul', { style: { margin: '0 0 12px', padding: 0, listStyle: 'none' } },
			props.items.map(function (item, i) {
				var fix = props.fixes && item.status !== 'good' ? fixFor(item, props.data, props.r, props.result) : null;
				return el('li', { key: item.id + i, style: { display: 'flex', gap: '8px', margin: '0 0 8px', fontSize: '12px', lineHeight: 1.45 } },
					el(Dot, { status: item.status }),
					el('span', null,
						el('span', { className: 'screen-reader-text' }, label[item.status] + ': '), item.text,
						fix ? el('span', { style: { display: 'block', marginTop: '3px' } }, el(c.Button, { variant: 'secondary', size: 'small', onClick: fix.run }, fix.label)) : null));
			}));
	}

	function Score(props) {
		var status = props.value >= 70 ? 'good' : (props.value >= 45 ? 'ok' : 'bad');
		var word = { good: 'Goed', ok: 'Kan beter', bad: 'Werk aan' }[status];
		return el('div', { style: { flex: 1, border: '1px solid #dcdcde', borderRadius: '6px', padding: '8px', textAlign: 'center' } },
			el('div', { style: { fontSize: '11px', color: '#757575' } }, props.label),
			el('div', { style: { fontSize: '20px', fontWeight: 600, color: COLORS[status] } }, props.value),
			el('div', { style: { fontSize: '11px' } }, word));
	}

	function Summary(props) {
		var result = props.data.result;
		return el('div', null,
			el('div', { style: { display: 'flex', gap: '8px', marginBottom: '12px' } },
				el(Score, { label: 'SEO', value: result.score.seo }),
				el(Score, { label: 'Leesbaarheid', value: result.score.read })),
			result.todo.length ? el('div', { style: { background: '#f6f7f7', borderRadius: '6px', padding: '10px 10px 2px', marginBottom: '12px' } },
				el('strong', { style: { display: 'block', marginBottom: '8px', fontSize: '12px' } }, 'Eerst doen'),
				el(CheckList, { items: result.todo, fixes: true, data: props.data, r: props.r, result: result })) : el('p', null, 'Alles in orde. Mooi werk.'));
	}

	function AnalysisPanel() {
		var data = useSeoData();
		var copied = useState('');
		if (!active(data)) {
			return null;
		}
		var result = data.result;
		var r = resolve(data);
		var light = isLight(data);
		var title = 'SEO-analyse' + (result ? ' · ' + result.score.seo : '');
		var body;
		if (!result) {
			body = el('p', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, el(c.Spinner), 'Pagina wordt gecontroleerd …');
		} else {
			var server = data.server || {};
			var suggestions = server.suggestions || [];
			var props = { fixes: true, data: data, r: r, result: result };
			body = el('div', null,
				server.failed ? el(c.Notice, { status: 'warning', isDismissible: false }, 'Controleren lukte niet; de uitslag kan onvolledig zijn.') : null,
				el(Summary, { data: data, r: r }),
				el(c.SelectControl, {
					label: 'Zoekwoorden en lengte beoordelen',
					value: data.meta._gh_seo_profile || '',
					options: [
						{ value: '', label: 'Automatisch (' + (isLight(Object.assign({}, data, { meta: Object.assign({}, data.meta, { _gh_seo_profile: '' }) })) ? 'hoeft niet te scoren' : 'volledig') + ')' },
						{ value: 'full', label: 'Altijd volledig' },
						{ value: 'light', label: 'Hoeft niet te scoren (contact, privacy, bedankt …)' }
					],
					onChange: function (v) { setMeta('_gh_seo_profile', v); }
				}),
				el(c.PanelBody, { title: 'SEO (' + result.seo.length + ')', initialOpen: false }, el(CheckList, Object.assign({ items: result.seo }, props))),
				result.extra.length ? el(c.PanelBody, { title: 'Extra zoekwoorden (' + result.extra.length + ')', initialOpen: false },
					result.extra.map(function (x) {
						return el('div', { key: x.phrase }, el('strong', { style: { fontSize: '12px' } }, x.phrase), el(CheckList, { items: x.checks }));
					})) : null,
				el(c.PanelBody, { title: 'Leesbaarheid (' + result.read.length + ')', initialOpen: false }, el(CheckList, Object.assign({ items: result.read }, props))),
				el(c.PanelBody, { title: 'Links', opened: !!data.linksOpen, onToggle: function () { setState({ linksOpen: !data.linksOpen }); } },
					el('p', { style: { fontSize: '12px' } }, server.menu
						? 'Het menu of de footer linkt hierheen.'
						: (server.incoming === null || server.incoming === undefined
							? 'Na publiceren zie je hier hoeveel pagina\'s hierheen linken.'
							: (server.incoming === 0 ? 'Nog geen enkele pagina linkt hierheen.' : server.incoming + (server.incoming === 1 ? ' pagina linkt' : ' pagina\'s linken') + ' hierheen.'))),
					suggestions.length ? el('div', null,
						el('p', { style: { fontSize: '12px', margin: '0 0 6px' } }, 'Pagina\'s om naar te linken (klik eerst op het blok waarachter de link moet):'),
						el('ul', { style: { margin: 0, padding: 0, listStyle: 'none' } }, suggestions.map(function (s) {
							return el('li', { key: s.url, style: { display: 'flex', justifyContent: 'space-between', gap: '6px', alignItems: 'center', marginBottom: '6px', fontSize: '12px' } },
								el('a', { href: s.url, target: '_blank', rel: 'noopener noreferrer' }, s.title),
								el('span', { style: { display: 'flex', gap: '4px' } },
									el(c.Button, { variant: 'secondary', size: 'small', onClick: function () { insertLink(s); } }, 'Invoegen'),
									el(c.Button, {
										variant: 'tertiary', size: 'small', label: 'Kopieer link',
										onClick: function () {
											if (navigator.clipboard) {
												navigator.clipboard.writeText(s.path).then(function () { copied[1](s.url); });
											}
										}
									}, copied[0] === s.url ? 'Gekopieerd' : 'Kopieer')));
						}))) : el('p', { style: { fontSize: '12px' } }, 'Geen pagina\'s gevonden om naar te linken.')),
				data.busy ? el('p', { style: { fontSize: '11px', color: '#757575' } }, 'Bijwerken …') : null);
		}
		return el(Panel, { name: 'goede-hosting-seo-analysis', title: title, className: 'gh-seo-analysis' }, body);
	}

	function PrePublishCheck() {
		var data = useSeoData();
		if (!active(data) || !PrePublish) {
			return null;
		}
		var result = data.result;
		var title = 'SEO' + (result ? ': ' + result.score.seo + ' · leesbaarheid ' + result.score.read : '');
		return el(PrePublish, { title: title, initialOpen: !!(result && result.todo.some(function (t) { return t.status === 'bad'; })), className: 'gh-seo-prepublish' },
			result ? el(Summary, { data: data, r: resolve(data) }) : el('p', null, el(c.Spinner), ' Pagina wordt gecontroleerd …'));
	}

	wp.plugins.registerPlugin('goede-hosting-seo', { render: SeoPanel });
	// Sub-module "seo-analysis": without it the SEO panel works on its own.
	if (cfg.analysis !== false) {
		wp.plugins.registerPlugin('goede-hosting-seo-runner', { render: Runner });
		wp.plugins.registerPlugin('goede-hosting-seo-analysis', { render: AnalysisPanel });
		wp.plugins.registerPlugin('goede-hosting-seo-prepublish', { render: PrePublishCheck });
	}
})(window.wp);
