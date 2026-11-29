/**
 * Goede Hosting forms: the form builder in the block editor (plain JS, no build step).
 *
 *  - goede-hosting/veld       one field: preview in the canvas, settings in the sidebar
 *  - goede-hosting/stap       "Volgende stap": splits the form into steps
 *  - goede-hosting/formulier  places a form on a page
 *  - document panel "Formulier" (only for gh_formulier posts): button, confirmation, recipient
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks) {
		return;
	}
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var be = wp.blockEditor;
	var c = wp.components;
	var useSelect = wp.data.useSelect;
	var cfg = window.goedeHostingForms || { types: {}, operators: {}, extensions: [], reserved: [], maxUpload: 5, canMail: false, postType: 'gh_formulier', newUrl: '' };
	/** Names the server refuses (stored next to the submission's own data). */
	function isReserved(key) {
		key = String(key || '');
		return (cfg.reserved || []).indexOf(key) !== -1 || key.indexOf('gh_') === 0 || key.indexOf('webhook_') === 0;
	}
	/** A technical name made from a label: never a reserved one. */
	function safeKey(key) {
		return key && isReserved(key) ? key + '-veld' : key;
	}
	var CHOICES = ['select', 'radio', 'checkboxes'];

	function slug(text) {
		return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
			.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40);
	}

	function keyOf(attrs) {
		return slug(attrs.key) || slug(attrs.label) || 'veld';
	}

	function options(obj) {
		return Object.keys(obj).map(function (k) { return { value: k, label: obj[k] }; });
	}

	// ------------------------------------------------------------------ preview
	function preview(a) {
		var type = a.type || 'text';
		var label = a.label || '(zonder label)';
		var list = String(a.options || '').split(/\r?\n/).filter(function (o) { return o.trim() !== ''; });
		var control;
		if (type === 'hidden') {
			return el('div', { className: 'gh-builder-field' },
				el('span', { className: 'gh-builder-field__label' }, label),
				el('span', { className: 'gh-builder-field__meta' }, 'Verborgen veld' + (a.default ? ' · waarde: ' + a.default : '')));
		}
		if (type === 'radio' || type === 'checkboxes') {
			control = el('div', null, (list.length ? list : ['Optie 1', 'Optie 2']).map(function (o, i) {
				return el('div', { key: i }, (type === 'radio' ? '○ ' : '☐ ') + o);
			}));
		} else if (type === 'consent') {
			control = el('div', null, '☐ ' + (a.placeholder || label));
		} else if (type === 'textarea') {
			control = el('div', { className: 'gh-builder-field__control', style: { minHeight: '70px' } }, a.placeholder || '');
		} else if (type === 'file') {
			control = el('div', { className: 'gh-builder-field__control' }, 'Bestand kiezen… (' + (a.accept || 'pdf, jpg, png, docx') + ', max ' + (a.maxSize || 5) + ' MB)');
		} else if (type === 'select') {
			control = el('div', { className: 'gh-builder-field__control' }, (a.placeholder || 'Maak een keuze') + ' ▾');
		} else {
			control = el('div', { className: 'gh-builder-field__control' }, a.placeholder || '');
		}
		var meta = [cfg.types[type] || type, 'naam: ' + keyOf(a)];
		if (a.logic && a.logic.rules && a.logic.rules.length) {
			meta.push('met voorwaarden');
		}
		return el('div', { className: 'gh-builder-field' + (a.width === 'half' ? ' gh-builder-field--half' : '') },
			type !== 'consent' ? el('span', { className: 'gh-builder-field__label' }, label + (a.required ? ' *' : '')) : null,
			control,
			a.help ? el('span', { className: 'gh-builder-field__meta' }, a.help) : null,
			el('span', { className: 'gh-builder-field__meta' }, meta.join(' · ')));
	}

	// ------------------------------------------------------------------ conditions
	function LogicPanel(props) {
		var a = props.attributes;
		var set = props.setAttributes;
		var logic = a.logic && a.logic.rules ? a.logic : null;
		var self = keyOf(a);
		var others = useSelect(function (select) {
			return select('core/block-editor').getBlocks().filter(function (b) {
				return b.name === 'goede-hosting/veld' && b.clientId !== props.clientId;
			}).map(function (b) {
				return { value: keyOf(b.attributes), label: (b.attributes.label || keyOf(b.attributes)) };
			}).filter(function (o) { return o.value !== self; });
		}, [props.clientId, self]);

		function update(changes) {
			set({ logic: Object.assign({ action: 'show', match: 'all', rules: [] }, logic || {}, changes) });
		}
		function setRule(i, changes) {
			var rules = logic.rules.slice();
			rules[i] = Object.assign({}, rules[i], changes);
			update({ rules: rules });
		}

		var body = [
			el(c.ToggleControl, {
				key: 'on',
				label: 'Alleen tonen onder voorwaarden',
				checked: !!logic,
				disabled: !others.length,
				help: others.length ? null : 'Voeg eerst andere velden toe.',
				onChange: function (on) {
					set({ logic: on ? { action: 'show', match: 'all', rules: [{ field: others[0].value, op: 'is', value: '' }] } : {} });
				}
			})
		];
		if (logic) {
			body.push(el(c.SelectControl, {
				key: 'action', label: 'Dit veld', value: logic.action,
				options: [{ value: 'show', label: 'tonen als' }, { value: 'hide', label: 'verbergen als' }],
				onChange: function (v) { update({ action: v }); }
			}));
			body.push(el(c.SelectControl, {
				key: 'match', label: 'Van de regels hieronder', value: logic.match,
				options: [{ value: 'all', label: 'alle kloppen' }, { value: 'any', label: 'er minstens één klopt' }],
				onChange: function (v) { update({ match: v }); }
			}));
			logic.rules.forEach(function (rule, i) {
				var noValue = rule.op === 'empty' || rule.op === 'not_empty';
				body.push(el('div', { key: 'rule' + i, style: { borderTop: '1px solid #ddd', paddingTop: '8px', marginTop: '8px' } },
					el(c.SelectControl, { label: 'Veld', value: rule.field, options: others, onChange: function (v) { setRule(i, { field: v }); } }),
					el(c.SelectControl, { label: 'Voorwaarde', value: rule.op, options: options(cfg.operators), onChange: function (v) { setRule(i, { op: v }); } }),
					noValue ? null : el(c.TextControl, { label: 'Waarde', value: rule.value || '', onChange: function (v) { setRule(i, { value: v }); } }),
					el(c.Button, {
						variant: 'link', isDestructive: true,
						onClick: function () {
							var rules = logic.rules.filter(function (r, j) { return j !== i; });
							set({ logic: rules.length ? Object.assign({}, logic, { rules: rules }) : {} });
						}
					}, 'Regel verwijderen')));
			});
			body.push(el(c.Button, {
				key: 'add', variant: 'secondary', style: { marginTop: '10px' },
				onClick: function () { update({ rules: logic.rules.concat([{ field: others[0] ? others[0].value : '', op: 'is', value: '' }]) }); }
			}, 'Regel toevoegen'));
		}
		return el(c.PanelBody, { title: 'Voorwaarden', initialOpen: !!logic }, body);
	}

	// ------------------------------------------------------------------ field block
	wp.blocks.registerBlockType('goede-hosting/veld', {
		apiVersion: 3,
		title: 'Formulierveld',
		category: 'widgets',
		icon: 'feedback',
		edit: function (props) {
			var a = props.attributes;
			var set = props.setAttributes;
			var type = a.type || 'text';
			var blockProps = be.useBlockProps();
			var fields = [
				el(c.SelectControl, { key: 'type', label: 'Soort veld', value: type, options: options(cfg.types), onChange: function (v) { set({ type: v }); } }),
				el(c.TextControl, {
					key: 'label', label: 'Label', value: a.label,
					onChange: function (v) {
						var changes = { label: v };
						// The technical name follows the label until someone sets it by hand.
						if (!a.key || a.key === safeKey(slug(a.label))) {
							changes.key = safeKey(slug(v));
						}
						set(changes);
					}
				}),
				el(c.TextControl, {
					key: 'key', label: 'Technische naam', value: a.key,
					help: isReserved(a.key)
						? el('span', { style: { color: '#d63638' } }, 'Deze naam is gereserveerd: kies een andere, anders wordt het veld niet getoond.')
						: 'Gebruikt in voorwaarden en inzendingen. Kleine letters, cijfers en streepjes.',
					onChange: function (v) { set({ key: slug(v) }); }
				})
			];
			if (type !== 'hidden') {
				fields.push(el(c.ToggleControl, { key: 'req', label: 'Verplicht', checked: !!a.required, onChange: function (v) { set({ required: v }); } }));
			}
			if (CHOICES.indexOf(type) !== -1) {
				fields.push(el(c.TextareaControl, { key: 'opt', label: 'Opties (één per regel)', value: a.options, rows: 5, onChange: function (v) { set({ options: v }); } }));
			}
			if (['text', 'textarea', 'email', 'tel', 'url', 'number', 'select', 'consent'].indexOf(type) !== -1) {
				fields.push(el(c.TextControl, {
					key: 'ph', label: type === 'consent' ? 'Tekst naast het vinkje' : (type === 'select' ? 'Eerste regel van de lijst' : 'Voorbeeldtekst in het veld'),
					value: a.placeholder, onChange: function (v) { set({ placeholder: v }); }
				}));
			}
			if (type !== 'file' && type !== 'consent') {
				fields.push(el(c.TextControl, {
					key: 'def', label: type === 'hidden' ? 'Waarde' : 'Standaardwaarde', value: a.default,
					help: type === 'checkboxes' ? 'Opties gescheiden door komma\'s.' : null,
					onChange: function (v) { set({ default: v }); }
				}));
			}
			if (type === 'number' || type === 'date') {
				var hint = type === 'date' ? 'JJJJ-MM-DD' : null;
				fields.push(el(c.TextControl, { key: 'min', label: 'Minimum', value: a.min, help: hint, onChange: function (v) { set({ min: v }); } }));
				fields.push(el(c.TextControl, { key: 'max', label: 'Maximum', value: a.max, help: hint, onChange: function (v) { set({ max: v }); } }));
			}
			if (type === 'file') {
				fields.push(el(c.TextControl, {
					key: 'acc', label: 'Toegestane bestandstypes', value: a.accept, placeholder: 'pdf, jpg, png, docx',
					help: 'Kies uit: ' + cfg.extensions.join(', ') + '.',
					onChange: function (v) { set({ accept: v }); }
				}));
				fields.push(el(c.RangeControl, {
					key: 'size', label: 'Maximale grootte (MB)', value: a.maxSize, min: 1, max: Math.max(1, Math.floor(cfg.maxUpload)),
					help: 'De server staat maximaal ' + cfg.maxUpload + ' MB toe.',
					onChange: function (v) { set({ maxSize: v }); }
				}));
			}
			if (type !== 'hidden') {
				fields.push(el(c.TextareaControl, { key: 'help', label: 'Uitleg onder het veld', value: a.help, rows: 2, onChange: function (v) { set({ help: v }); } }));
				fields.push(el(c.SelectControl, {
					key: 'w', label: 'Breedte', value: a.width,
					options: [{ value: 'full', label: 'Volle breedte' }, { value: 'half', label: 'Halve breedte (naast elkaar)' }],
					onChange: function (v) { set({ width: v }); }
				}));
				fields.push(el(c.ToggleControl, {
					key: 'sum', label: 'Tonen in de titel van de inzending', checked: !!a.summary,
					onChange: function (v) { set({ summary: v }); }
				}));
			}
			return el(Fragment, null,
				el(be.InspectorControls, null,
					el(c.PanelBody, { title: 'Veld', initialOpen: true }, fields),
					el(LogicPanel, props)),
				el('div', blockProps, preview(a)));
		},
		save: function () { return null; }
	});

	// ------------------------------------------------------------------ step block
	wp.blocks.registerBlockType('goede-hosting/stap', {
		apiVersion: 3,
		title: 'Volgende stap',
		category: 'widgets',
		icon: 'controls-forward',
		edit: function (props) {
			var blockProps = be.useBlockProps();
			return el(Fragment, null,
				el(be.InspectorControls, null,
					el(c.PanelBody, { title: 'Stap' },
						el(c.TextControl, {
							label: 'Titel van de volgende stap', value: props.attributes.label,
							onChange: function (v) { props.setAttributes({ label: v }); }
						}))),
				el('div', blockProps, el('div', { className: 'gh-builder-step' }, 'Volgende stap' + (props.attributes.label ? ': ' + props.attributes.label : ''))));
		},
		save: function () { return null; }
	});

	// ------------------------------------------------------------------ embed block
	wp.blocks.registerBlockType('goede-hosting/formulier', {
		apiVersion: 3,
		title: 'Goede Hosting Formulier',
		category: 'widgets',
		icon: 'forms',
		edit: function (props) {
			var blockProps = be.useBlockProps();
			var forms = useSelect(function (select) {
				return select('core').getEntityRecords('postType', cfg.postType, { per_page: 100, status: 'publish', _fields: 'id,title' });
			}, []);
			var list = [{ value: 0, label: forms ? 'Kies een formulier' : 'Laden…' }].concat((forms || []).map(function (f) {
				return { value: f.id, label: (f.title && f.title.rendered) || ('#' + f.id) };
			}));
			return el(Fragment, null,
				el(be.InspectorControls, null,
					el(c.PanelBody, { title: 'Formulier' },
						el(c.SelectControl, {
							label: 'Formulier', value: props.attributes.formId, options: list,
							onChange: function (v) { props.setAttributes({ formId: parseInt(v, 10) || 0 }); }
						}),
						el(c.ExternalLink, { href: cfg.newUrl }, 'Nieuw formulier maken'))),
				el('div', blockProps, props.attributes.formId
					? el(wp.serverSideRender, { block: 'goede-hosting/formulier', attributes: props.attributes })
					: el(c.Placeholder, { icon: 'forms', label: 'Goede Hosting Formulier', instructions: 'Kies een formulier uit Goede Hosting > Formulieren.' },
						el(c.SelectControl, {
							value: props.attributes.formId, options: list,
							onChange: function (v) { props.setAttributes({ formId: parseInt(v, 10) || 0 }); }
						}))));
		},
		save: function () { return null; }
	});

	// ------------------------------------------------------------------ form settings panels
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);

	function useFormMeta() {
		var postType = useSelect(function (select) { return select('core/editor').getCurrentPostType(); }, []);
		var entity = wp.coreData.useEntityProp('postType', cfg.postType, 'meta');
		var meta = entity[0] || {};
		return {
			isForm: postType === cfg.postType,
			meta: meta,
			set: function (key, value) {
				var changes = {};
				changes[key] = value;
				entity[1](Object.assign({}, meta, changes));
			}
		};
	}

	function emailFields() {
		return wp.data.select('core/block-editor').getBlocks().filter(function (b) {
			return b.name === 'goede-hosting/veld' && b.attributes.type === 'email';
		}).map(function (b) { return { value: keyOf(b.attributes), label: b.attributes.label || keyOf(b.attributes) }; });
	}

	function SettingsPanel() {
		var f = useFormMeta();
		var pages = useSelect(function (select) {
			return select('core').getEntityRecords('postType', 'page', { per_page: 100, status: 'publish', _fields: 'id,title' });
		}, []);
		if (!f.isForm) {
			return null;
		}
		var m = f.meta;
		var pageOptions = [{ value: 0, label: 'Geen: melding bij het formulier' }].concat((pages || []).map(function (p) {
			return { value: p.id, label: (p.title && p.title.rendered) || ('#' + p.id) };
		}));
		return el(Panel, { name: 'goede-hosting-form', title: 'Formulier' },
			el(c.TextControl, { label: 'Tekst op de verzendknop', value: m.gh_form_button || '', placeholder: 'Versturen', onChange: function (v) { f.set('gh_form_button', v); } }),
			el(c.TextareaControl, { label: 'Bevestiging na het versturen', value: m.gh_form_success || '', placeholder: 'Bedankt! Je bericht is verstuurd.', onChange: function (v) { f.set('gh_form_success', v); } }),
			el(c.SelectControl, {
				label: 'Of: na het versturen naar deze pagina', value: m.gh_form_redirect_page || 0, options: pageOptions,
				onChange: function (v) { f.set('gh_form_redirect_page', parseInt(v, 10) || 0); }
			}),
			cfg.canMail ? el(c.TextControl, {
				label: 'Of: naar dit adres (extern)', type: 'url', value: m.gh_form_redirect_url || '', placeholder: 'https://',
				help: 'Gaat voor de pagina. Alleen beheerders kunnen dit instellen.',
				onChange: function (v) { f.set('gh_form_redirect_url', v); }
			}) : null,
			cfg.canMail ? el(c.TextControl, {
				label: 'Ontvanger standaardmail', type: 'email', value: m.gh_form_recipient || '',
				help: 'Leeg: het adres uit Inzendingen > Instellingen of de bedrijfsgegevens. Geldt als er hieronder geen meldingen zijn.',
				onChange: function (v) { f.set('gh_form_recipient', v); }
			}) : null);
	}

	function NotificationsPanel() {
		var f = useFormMeta();
		if (!f.isForm || !cfg.canMail) {
			return null;
		}
		var list = [];
		try { list = JSON.parse(f.meta.gh_form_notifications || '[]') || []; } catch (e) { list = []; }
		function save(next) { f.set('gh_form_notifications', JSON.stringify(next)); }
		function change(i, key, value) {
			var next = list.slice();
			next[i] = Object.assign({}, next[i]);
			next[i][key] = value;
			save(next);
		}
		var replyOptions = [{ value: '', label: 'Geen' }].concat(emailFields());
		var items = list.map(function (n, i) {
			return el('div', { key: i, style: { borderTop: '1px solid #ddd', paddingTop: '10px', marginTop: '10px' } },
				el('strong', null, 'Melding ' + (i + 1)),
				el(c.TextControl, { label: 'Naar', value: n.to || '', help: 'E-mailadressen met komma\'s. Een bevestiging aan de bezoeker kan niet: dan kan iedereen via het formulier mail naar elk adres laten sturen.', onChange: function (v) { change(i, 'to', v); } }),
				el(c.TextControl, { label: 'Onderwerp', value: n.subject || '', placeholder: '{formulier}: …', onChange: function (v) { change(i, 'subject', v); } }),
				el(c.TextareaControl, { label: 'Bericht', value: n.message || '', rows: 5, placeholder: '{alle_velden}', onChange: function (v) { change(i, 'message', v); } }),
				el(c.SelectControl, { label: 'Antwoorden naar', value: n.reply_to || '', options: replyOptions, onChange: function (v) { change(i, 'reply_to', v); } }),
				el(c.Button, { variant: 'link', isDestructive: true, onClick: function () { save(list.filter(function (x, j) { return j !== i; })); } }, 'Melding verwijderen'));
		});
		return el(Panel, { name: 'goede-hosting-form-notifications', title: 'Meldingen (e-mail)' },
			el('p', { className: 'description' }, list.length ? 'Deze e-mails gaan na elke inzending.' : 'Geen eigen meldingen: de standaardmail gaat naar de ontvanger.'),
			items,
			list.length < 5 ? el(c.Button, { variant: 'secondary', style: { marginTop: '10px' }, onClick: function () { save(list.concat([{ to: '', subject: '', message: '', reply_to: '' }])); } }, 'Melding toevoegen') : null,
			el('p', { className: 'description', style: { marginTop: '10px' } }, 'Variabelen: ' + cfg.tags.join(' ') + ' (bij {veld:…} de technische naam van het veld).'));
	}

	function WebhookPanel() {
		var f = useFormMeta();
		if (!f.isForm || !cfg.canMail) {
			return null;
		}
		return el(Panel, { name: 'goede-hosting-form-webhook', title: 'Webhook' },
			el(c.TextControl, {
				label: 'Adres (https)', type: 'url', value: f.meta.gh_form_webhook_url || '', placeholder: 'https://hooks.zapier.com/…',
				help: 'Na elke inzending gaan de antwoorden als JSON naar dit adres (Zapier, Make, n8n …). De sleutel om de handtekening te controleren staat onder het formulier, in het vak Webhook.',
				onChange: function (v) { f.set('gh_form_webhook_url', v); }
			}));
	}

	function TemplatePanel() {
		var f = useFormMeta();
		var state = wp.element.useState('');
		if (!f.isForm || !cfg.templates) {
			return null;
		}
		var choice = state[0];
		var options = [{ value: '', label: 'Kies een sjabloon' }].concat(Object.keys(cfg.templates).map(function (k) {
			return { value: k, label: cfg.templates[k].label };
		}));
		function apply() {
			var tpl = cfg.templates[choice];
			if (!tpl) {
				return;
			}
			var current = wp.data.select('core/block-editor').getBlocks();
			if (current.length && !window.confirm('De huidige velden worden vervangen door het sjabloon "' + tpl.label + '". Doorgaan?')) {
				return;
			}
			var blocks = tpl.blocks.map(function (b) { return wp.blocks.createBlock(b[0], b[1] || {}); });
			wp.data.dispatch('core/block-editor').resetBlocks(blocks);
			if (!wp.data.select('core/editor').getEditedPostAttribute('title')) {
				wp.data.dispatch('core/editor').editPost({ title: tpl.label });
			}
		}
		return el(Panel, { name: 'goede-hosting-form-template', title: 'Sjabloon' },
			el(c.SelectControl, { label: 'Begin met een sjabloon', value: choice, options: options, onChange: state[1] }),
			choice ? el('p', { className: 'description' }, cfg.templates[choice].description) : null,
			el(c.Button, { variant: 'secondary', disabled: !choice, onClick: apply }, 'Sjabloon gebruiken'));
	}

	if (Panel && wp.plugins) {
		wp.plugins.registerPlugin('goede-hosting-form-settings', {
			render: function () {
				return el(Fragment, null, el(TemplatePanel), el(SettingsPanel), el(NotificationsPanel), el(WebhookPanel));
			}
		});
	}
})(window.wp);
