/**
 * Goede Hosting: blocks "Gebouwd door Goede Hosting" and "Sociale media" in the editor (plain JS, no build step).
 * Both are rendered by the server (includes/footer-blocks.php), so the editor shows what the site shows.
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks || !wp.serverSideRender) {
		return;
	}
	var el = wp.element.createElement;
	var be = wp.blockEditor;
	var c = wp.components;
	var SSR = wp.serverSideRender;

	function edit(name) {
		return function (props) {
			return el('div', be.useBlockProps(),
				el(c.Disabled, null, el(SSR, { block: name, attributes: props.attributes })));
		};
	}

	['goede-hosting/credit', 'goede-hosting/sociale-media'].forEach(function (name) {
		wp.blocks.registerBlockType(name, {
			edit: edit(name),
			save: function () {
				return null;
			}
		});
	});
})(window.wp);
