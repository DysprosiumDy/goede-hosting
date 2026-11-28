/**
 * Goede Hosting SEO: panel "SEO" in the editor (plain JS, no build step).
 * Google preview (desktop / phone) with a length meter, social preview, and
 * the fields: SEO title, description, noindex, nofollow, canonical, social title,
 * description and image. Empty fields show what is used automatically.
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.plugins) {
		return;
	}
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var c = wp.components;
	var useSelect = wp.data.useSelect;
	var cfg = window.goedeHostingSeo || {};
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!Panel) {
		return;
	}

	var canvas;
	function textWidth(text, font) {
		canvas = canvas || document.createElement('canvas');
		var ctx = canvas.getContext('2d');
		ctx.font = font;
		return ctx.measureText(text).width;
	}

	function fill(template, title) {
		var out = String(template || '')
			.split('{titel}').join(title)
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

	function Meter(props) {
		var width = textWidth(props.text, props.font);
		var ratio = Math.min(1, width / props.max);
		var color = width === 0 ? '#c3c4c7' : (width > props.max ? '#d63638' : (ratio < 0.5 ? '#dba617' : '#00a32a'));
		var note = width === 0 ? 'Leeg' : (width > props.max ? 'Te lang: Google kort het af' : (ratio < 0.5 ? 'Kort: er past nog meer' : 'Goede lengte'));
		return el('div', { style: { margin: '-4px 0 12px' } },
			el('div', { style: { height: '4px', borderRadius: '2px', background: '#f0f0f1', overflow: 'hidden' } },
				el('div', { style: { width: (ratio * 100) + '%', height: '100%', background: color } })),
			el('div', { style: { fontSize: '11px', color: '#757575', marginTop: '3px' } }, note + ' · ' + props.text.length + ' tekens'));
	}

	function GooglePreview(props) {
		var mobile = props.mobile;
		var max = mobile ? 360 : 600;
		var title = props.title;
		var shown = title;
		while (shown.length > 4 && textWidth(shown + ' …', '20px Arial') > max) {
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

	function SeoPanel() {
		var data = useSelect(function (select) {
			var editor = select('core/editor');
			var type = editor.getCurrentPostType();
			var thumb = editor.getEditedPostAttribute('featured_media');
			var ogId = (editor.getEditedPostAttribute('meta') || {})._gh_seo_og_image;
			var media = function (id) { return id ? select('core').getMedia(id) : null; };
			return {
				type: type,
				id: editor.getCurrentPostId(),
				title: editor.getEditedPostAttribute('title') || '',
				link: editor.getPermalink(),
				meta: editor.getEditedPostAttribute('meta') || {},
				auto: editor.getCurrentPostAttribute('gh_seo_auto') || '',
				thumb: media(thumb),
				og: media(ogId)
			};
		}, []);
		var mobileState = useState(false);
		if (!data.type || (cfg.postTypes || []).indexOf(data.type) === -1) {
			return null;
		}
		var m = data.meta;
		function set(key, value) {
			var changes = {};
			changes[key] = value;
			wp.data.dispatch('core/editor').editPost({ meta: changes });
		}
		var isFront = cfg.frontPageId && data.id === cfg.frontPageId;
		var autoTitle = fill(isFront ? cfg.homeTitle : cfg.singleTitle, data.title);
		var title = m._gh_seo_title ? fill(m._gh_seo_title, data.title) : autoTitle;
		var description = m._gh_seo_desc || (isFront && cfg.homeDesc) || data.auto;
		var imageUrl = (data.og && data.og.source_url) || (data.thumb && data.thumb.source_url) || cfg.defaultImage || '';
		var MediaUpload = wp.blockEditor && wp.blockEditor.MediaUpload;

		return el(Panel, { name: 'goede-hosting-seo', title: 'SEO', className: 'gh-seo-panel' },
			el('div', { style: { display: 'flex', gap: '6px', marginBottom: '8px' } },
				el(c.Button, { variant: mobileState[0] ? 'secondary' : 'primary', size: 'small', onClick: function () { mobileState[1](false); } }, 'Computer'),
				el(c.Button, { variant: mobileState[0] ? 'primary' : 'secondary', size: 'small', onClick: function () { mobileState[1](true); } }, 'Telefoon')),
			el(GooglePreview, { title: title, description: description, url: data.link, mobile: mobileState[0] }),
			el(c.TextControl, { label: 'SEO-titel', value: m._gh_seo_title || '', placeholder: autoTitle, help: 'Leeg: automatisch. Variabelen zoals {titel} en {sitenaam} mogen.', onChange: function (v) { set('_gh_seo_title', v); } }),
			el(Meter, { text: title, font: '20px Arial', max: 580 }),
			el(c.TextareaControl, { label: 'Metabeschrijving', value: m._gh_seo_desc || '', placeholder: data.auto ? 'Automatisch: ' + data.auto : 'Wordt automatisch gemaakt uit de inhoud na opslaan.', rows: 4, onChange: function (v) { set('_gh_seo_desc', v); } }),
			el(Meter, { text: description, font: '14px Arial', max: 990 }),
			el(c.ToggleControl, { label: 'Niet in zoekmachines tonen (noindex)', checked: !!m._gh_seo_noindex, onChange: function (v) { set('_gh_seo_noindex', v); } }),
			el(c.ToggleControl, { label: 'Links op deze pagina niet volgen (nofollow)', checked: !!m._gh_seo_nofollow, onChange: function (v) { set('_gh_seo_nofollow', v); } }),
			el(c.TextControl, { label: 'Canonieke URL', type: 'url', value: m._gh_seo_canonical || '', placeholder: data.link || '', help: 'Alleen als deze inhoud elders het origineel heeft.', onChange: function (v) { set('_gh_seo_canonical', v); } }),
			el('h3', { style: { margin: '18px 0 8px', fontSize: '13px' } }, 'Delen op sociale media'),
			el(SocialPreview, { title: m._gh_seo_og_title ? fill(m._gh_seo_og_title, data.title) : title, description: m._gh_seo_og_desc || description, image: imageUrl }),
			el(c.TextControl, { label: 'Titel bij delen', value: m._gh_seo_og_title || '', placeholder: title, onChange: function (v) { set('_gh_seo_og_title', v); } }),
			el(c.TextareaControl, { label: 'Beschrijving bij delen', value: m._gh_seo_og_desc || '', placeholder: description, rows: 3, onChange: function (v) { set('_gh_seo_og_desc', v); } }),
			MediaUpload ? el(MediaUpload, {
				allowedTypes: ['image'],
				value: m._gh_seo_og_image || 0,
				onSelect: function (media) { set('_gh_seo_og_image', media.id); },
				render: function (o) {
					return el('div', { style: { display: 'flex', gap: '8px', alignItems: 'center' } },
						el(c.Button, { variant: 'secondary', onClick: o.open }, m._gh_seo_og_image ? 'Andere afbeelding' : 'Afbeelding kiezen'),
						m._gh_seo_og_image ? el(c.Button, { variant: 'link', isDestructive: true, onClick: function () { set('_gh_seo_og_image', 0); } }, 'Weghalen') : null);
				}
			}) : null,
			el('p', { className: 'description', style: { marginTop: '8px' } }, 'Zonder eigen afbeelding: de uitgelichte afbeelding, de eerste afbeelding op de pagina of de standaardafbeelding.'));
	}

	wp.plugins.registerPlugin('goede-hosting-seo', { render: SeoPanel });
})(window.wp);
