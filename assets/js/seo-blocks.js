/**
 * Goede Hosting SEO: block "Kruimelpad" in the editor (plain JS, no build step).
 * The real trail depends on the page being viewed, so the editor shows an example
 * with the title of the page being edited.
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks) {
		return;
	}
	var el = wp.element.createElement;
	var be = wp.blockEditor;
	var c = wp.components;

	wp.blocks.registerBlockType('goede-hosting/kruimelpad', {
		edit: function (props) {
			var a = props.attributes;
			var title = wp.data.useSelect(function (select) {
				var editor = select('core/editor');
				return (editor && editor.getEditedPostAttribute && editor.getEditedPostAttribute('title')) || 'Deze pagina';
			}, []);
			var items = [];
			if (a.showHome) {
				items.push(el('li', { key: 'h' }, el('a', { href: '#', onClick: function (e) { e.preventDefault(); } }, 'Home')));
			}
			items.push(el('li', { key: 'p' }, el('a', { href: '#', onClick: function (e) { e.preventDefault(); } }, 'Bovenliggende pagina')));
			if (a.showCurrent) {
				items.push(el('li', { key: 'c' }, el('span', { 'aria-current': 'page' }, title)));
			}
			return el('nav', be.useBlockProps({ className: 'gh-crumbs', 'aria-label': 'Kruimelpad' }),
				el(be.InspectorControls, null,
					el(c.PanelBody, { title: 'Kruimelpad' },
						el(c.ToggleControl, { label: 'Home tonen', checked: !!a.showHome, onChange: function (v) { props.setAttributes({ showHome: v }); } }),
						el(c.ToggleControl, { label: 'Huidige pagina tonen', checked: !!a.showCurrent, onChange: function (v) { props.setAttributes({ showCurrent: v }); } }),
						el('p', { className: 'description' }, 'Voorbeeld: op de site staat het echte pad van elke pagina. Op de homepage verschijnt niets.'))),
				el('ol', null, items));
		},
		save: function () {
			return null;
		}
	});
})(window.wp);
