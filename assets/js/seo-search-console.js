/**
 * Editor panel "Google Search Console": clicks, impressions and position of this
 * page over the last 28 days, and the search queries it is found on, with a button
 * to add a query as a keyphrase (panel SEO).
 *
 * Data: GET /goede-hosting/v1/seo/search-console/<id> (needs edit rights on the post).
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.plugins || !wp.element || !wp.data) {
		return;
	}
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var c = wp.components;
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	var cfg = window.goedeHostingGsc || {};
	if (!Panel) {
		return;
	}

	function nr(n, decimals) {
		return Number(n || 0).toLocaleString('nl-NL', { minimumFractionDigits: decimals || 0, maximumFractionDigits: decimals || 0 });
	}

	function GscPanel() {
		var id = wp.data.useSelect(function (s) { return s('core/editor').getCurrentPostId(); }, []);
		var status = wp.data.useSelect(function (s) { return s('core/editor').getEditedPostAttribute('status'); }, []);
		var meta = wp.data.useSelect(function (s) { return s('core/editor').getEditedPostAttribute('meta') || {}; }, []);
		var state = useState(null);
		var data = state[0];
		var setData = state[1];

		useEffect(function () {
			if (!id || 'publish' !== status) {
				return;
			}
			wp.apiFetch({ path: '/goede-hosting/v1/seo/search-console/' + id }).then(setData, function () { setData({ connected: false }); });
		}, [id, status]);

		if (!data || !data.connected) {
			return null;
		}
		var own = String(meta._gh_seo_keyphrase || '').split('\n').map(function (s) { return s.trim().toLowerCase(); }).filter(Boolean);
		function addKeyphrase(q) {
			var list = String(meta._gh_seo_keyphrase || '').split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
			list.push(q);
			// Chosen by the user: their own value now (any import / package marker goes).
			var src = {};
			try { src = JSON.parse(meta._gh_seo_src || '{}') || {}; } catch (e) { src = {}; }
			delete src._gh_seo_keyphrase;
			wp.data.dispatch('core/editor').editPost({ meta: { _gh_seo_keyphrase: list.slice(0, 5).join('\n'), _gh_seo_src: Object.keys(src).length ? JSON.stringify(src) : '' } });
		}
		var s = data.stats;
		return el(Panel, { name: 'goede-hosting-search-console', title: 'Google Search Console', className: 'gh-seo-gsc' },
			s ? el('p', null,
				el('strong', null, nr(s[0])), ' klikken · ',
				el('strong', null, nr(s[1])), ' vertoningen · positie ',
				el('strong', null, nr(s[3], 1)),
				el('br'), el('span', { className: 'description' }, 'Laatste 28 dagen met gegevens.'))
				: el('p', { className: 'description' }, 'Deze pagina kwam de laatste 28 dagen niet voor in Google.'),
			data.queries && data.queries.length ? el('div', null,
				el('p', { style: { marginBottom: '4px' } }, el('strong', null, 'Gevonden op')),
				el('ul', { style: { margin: 0 } }, data.queries.map(function (q) {
					var has = own.indexOf(String(q[0]).toLowerCase()) !== -1;
					return el('li', { key: q[0], style: { display: 'flex', gap: '6px', alignItems: 'baseline', justifyContent: 'space-between' } },
						el('span', null, q[0], el('span', { className: 'description' }, ' · ' + nr(q[2]) + '× · pos. ' + nr(q[4], 1))),
						has || own.length >= 5 ? null : el(c.Button, { variant: 'link', onClick: function () { addKeyphrase(q[0]); }, label: 'Als zoekwoord gebruiken: ' + q[0] }, '+ zoekwoord'));
				}))) : null,
			cfg.pageUrl ? el('p', null, el('a', { href: cfg.pageUrl }, 'Alles in Search Console')) : null);
	}

	wp.plugins.registerPlugin('goede-hosting-search-console', { render: GscPanel });
})(window.wp);
