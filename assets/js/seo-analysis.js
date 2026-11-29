/**
 * Goede Hosting SEO: content analysis (plain JS, no build step, no network).
 *
 * window.goedeHostingSeoAnalysis.analyze(input) checks rendered page HTML for
 *  - SEO: keyphrase(s) in title, description, address, intro, subheadings,
 *    images and text (density), text length, internal and outgoing links,
 *    image alt texts, headings, pages linking here;
 *  - readability in Dutch: sentence and paragraph length, text per subheading,
 *    passive voice (worden/werd + voltooid deelwoord), transition words,
 *    repeated sentence starts and the Flesch-Douma reading ease.
 * Every check: { id, status: 'good' | 'ok' | 'bad', text, weight }.
 */
(function () {
	'use strict';

	var WORD = /[\p{L}\p{N}][\p{L}\p{N}'’-]*/gu;
	var STOP = ['de', 'het', 'een', 'en', 'van', 'in', 'op', 'voor', 'met', 'aan', 'te', 'bij', 'naar', 'om', 'of', 'je', 'uw', 'jouw', 'the', 'a', 'to', 'for'];
	var TRANSITIONS = ['allereerst', 'ten eerste', 'ten tweede', 'ten derde', 'in de eerste plaats', 'vervolgens', 'daarna', 'daarnaast', 'bovendien', 'ook', 'eveneens', 'verder', 'tevens', 'evenals', 'net als', 'echter', 'maar', 'toch', 'desondanks', 'daarentegen', 'enerzijds', 'anderzijds', 'aan de ene kant', 'aan de andere kant', 'in tegenstelling tot', 'omdat', 'doordat', 'want', 'dus', 'daarom', 'daardoor', 'hierdoor', 'zodat', 'opdat', 'als gevolg', 'kortom', 'samengevat', 'concluderend', 'tot slot', 'ten slotte', 'uiteindelijk', 'al met al', 'kort gezegd', 'bijvoorbeeld', 'zoals', 'namelijk', 'met andere woorden', 'oftewel', 'immers', 'tenminste', 'ondanks', 'hoewel', 'terwijl', 'zodra', 'nadat', 'voordat', 'eerst', 'overigens', 'trouwens', 'sterker nog', 'vooral', 'met name', 'in het bijzonder', 'tenzij', 'mits', 'indien', 'wanneer', 'dan ook', 'dat wil zeggen', 'ter illustratie', 'ter vergelijking', 'evengoed', 'niettemin', 'integendeel', 'kortweg'];
	var PASSIVE_AUX = /(^|[^\p{L}])(word|wordt|worden|werd|werden|geworden)(?=$|[^\p{L}])/u;
	var PASSIVE_ZIJN = /(^|[^\p{L}])(is|zijn|was|waren)(?=$|[^\p{L}])/u;
	// Participles that go with "zijn" in an active sentence ("is gegaan"), adjectives and ge-infinitives.
	var NOT_PASSIVE = ['gegaan', 'gekomen', 'gebleven', 'geweest', 'geworden', 'gebeurd', 'gelukt', 'gestopt', 'gestart', 'begonnen', 'vertrokken', 'verdwenen', 'gestorven', 'overleden', 'geboren', 'gevallen', 'gestegen', 'gedaald', 'gegroeid', 'verhuisd', 'veranderd', 'opgegroeid', 'teruggekomen', 'aangekomen', 'ontstaan', 'verschenen', 'gezond', 'geschikt', 'gewend', 'gerust', 'gewoon', 'gelijk', 'gesloten', 'geopend', 'bekend', 'beroemd', 'tevreden', 'gebruiken', 'geven', 'gebeuren', 'genieten', 'geloven', 'gelden', 'getuigen', 'geraken', 'gedogen', 'genezen', 'beginnen', 'besteden', 'betalen', 'bestellen', 'bekijken', 'bezoeken', 'vertellen', 'verkopen', 'versturen', 'veranderen', 'ontvangen', 'herstellen',
		// Adjectives that look like a participle (-end, -ende): "wordt vervelend".
		'vervelend', 'vervelende', 'spannend', 'spannende', 'opvallend', 'opvallende', 'dringend', 'dringende', 'uitstekend', 'uitstekende', 'ontspannend', 'verrassend', 'verrassende', 'overtuigend', 'overtuigende', 'indrukwekkend', 'teleurstellend', 'verbazend', 'verbluffend', 'bevredigend', 'doorslaggevend', 'voldoende', 'beslissend', 'onvoldoende'];
	var PARTICIPLE_G = /(^|[^\p{L}])(\p{L}{0,6}ge\p{L}{2,}(d|t|en)|(be|ver|ont|her|er|onder|over|door|achter|mis|vol)\p{L}{2,}(d|t))(?=$|[^\p{L}])/gu;
	// Voltooid deelwoord: (op/aan…)ge…d/t/en, or an inseparable prefix (be-, ver-, onder- …) + …d/t.
	var ABBR = /\b(bijv|bv|o\.a|d\.w\.z|m\.b\.t|i\.p\.v|t\.o\.v|enz|etc|nr|ca|incl|excl|evt|zgn|mr|dr|ir|ing|drs|prof|st|blz|vs)\./gi;

	function norm(s) {
		return String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[’‘]/g, "'");
	}
	function words(s) {
		return String(s || '').match(WORD) || [];
	}
	function esc(s) {
		return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
	}
	function syllables(word) {
		var groups = norm(word).match(/[aeiouy]+/g);
		return Math.max(1, groups ? groups.length : 1);
	}
	function sentences(text) {
		var t = String(text || '').replace(ABBR, function (m) { return m.replace(/\./g, ''); }).trim();
		if (!t) {
			return [];
		}
		return t.split(/(?<=[.!?…])\s+(?=["“‘(]?[\p{Lu}\p{N}])/u).map(function (s) { return s.trim(); }).filter(function (s) { return words(s).length > 0; });
	}

	/** Regexes for the content words of a keyphrase (with Dutch endings). */
	function phraseMatchers(phrase) {
		var all = words(norm(phrase));
		var content = all.filter(function (w) { return STOP.indexOf(w) === -1; });
		if (!content.length) {
			content = all;
		}
		return content.map(function (w) {
			var stem = w.length > 4 ? w.replace(/(en|s|e)$/, '') : w;
			return new RegExp('(^|[^\\p{L}\\p{N}])' + esc(stem) + "[\\p{L}']{0,4}(?=$|[^\\p{L}\\p{N}])", 'u');
		});
	}
	function hasAll(text, matchers) {
		var t = norm(text);
		return matchers.length > 0 && matchers.every(function (re) { return re.test(t); });
	}

	/** Pulls text blocks, headings, links and images out of rendered HTML. */
	function parse(html) {
		var doc = new DOMParser().parseFromString('<div id="gh-root">' + (html || '') + '</div>', 'text/html');
		var root = doc.getElementById('gh-root');
		root.querySelectorAll('nav, form, script, style, noscript, template, [aria-hidden="true"], .screen-reader-text, .sr-only').forEach(function (n) { n.remove(); });
		var selector = 'h1,h2,h3,h4,h5,h6,p,li,blockquote,td,th,dd,dt,figcaption';
		var flow = [];
		root.querySelectorAll(selector).forEach(function (n) {
			if (n.querySelector(selector)) {
				return; // Only the innermost text blocks, so nothing counts twice.
			}
			var text = n.textContent.replace(/\s+/g, ' ').trim();
			if (!text) {
				return;
			}
			var level = /^H[1-6]$/.test(n.tagName) ? parseInt(n.tagName.slice(1), 10) : 0;
			flow.push({ heading: level, paragraph: n.tagName === 'P', text: text });
		});
		var links = [];
		root.querySelectorAll('a[href]').forEach(function (a) {
			links.push(a.getAttribute('href'));
		});
		var images = [];
		root.querySelectorAll('img').forEach(function (img) {
			if (img.getAttribute('role') === 'presentation') {
				return;
			}
			images.push({ alt: img.hasAttribute('alt') ? img.getAttribute('alt').trim() : null, src: img.getAttribute('src') || '' });
		});
		return { flow: flow, links: links, images: images };
	}

	function check(list, id, status, text, weight) {
		list.push({ id: id, status: status, text: text, weight: weight || 1 });
	}

	/** Whether a sentence is passive: a form of worden (or zijn) with a voltooid deelwoord. */
	function isPassive(sentence) {
		var t = norm(sentence);
		var withWorden = PASSIVE_AUX.test(t);
		if (!withWorden && !PASSIVE_ZIJN.test(t)) {
			return false;
		}
		var found = (t.match(PARTICIPLE_G) || []).map(function (w) { return w.replace(/[^\p{L}]/gu, ''); }).filter(function (w) {
			return NOT_PASSIVE.indexOf(w) === -1;
		});
		if (!found.length) {
			return false;
		}
		// With "zijn" only a participle ending in -d/-t counts ("is gemaakt"; "is gegeven" is too ambiguous).
		return withWorden || found.some(function (w) { return /(d|t)$/.test(w); });
	}

	/** How often the keyphrase occurs: per sentence with all its words, the fewest times one of them appears. */
	function occurrences(sentence, matchers) {
		var t = norm(sentence);
		var min = Infinity;
		matchers.forEach(function (re) {
			var g = new RegExp(re.source, 'gu');
			min = Math.min(min, (t.match(g) || []).length);
		});
		return min === Infinity ? 0 : min;
	}

	function keyphraseChecks(list, phrase, data, main) {
		var m = phraseMatchers(phrase);
		var prefix = main ? '' : '“' + phrase + '”: ';
		var count = 0;
		data.sentences.forEach(function (s) {
			if (hasAll(s, m)) {
				count += Math.max(1, occurrences(s, m));
			}
		});
		var density = data.wordCount ? count / data.wordCount * 100 : 0;

		if (hasAll(data.title, m)) {
			var first = norm(data.title).search(m[0]);
			check(list, 'kp-title', first > -1 && first < norm(data.title).length / 3 ? 'good' : 'ok',
				prefix + (first > -1 && first < norm(data.title).length / 3 ? 'Het zoekwoord staat vooraan in de SEO-titel.' : 'Het zoekwoord staat in de SEO-titel; vooraan werkt nog beter.'), main ? 8 : 3);
		} else {
			check(list, 'kp-title', 'bad', prefix + 'Zet het zoekwoord in de SEO-titel.', main ? 8 : 3);
		}
		check(list, 'kp-desc', hasAll(data.description, m) ? 'good' : 'bad',
			prefix + (hasAll(data.description, m) ? 'Het zoekwoord staat in de metabeschrijving.' : 'Gebruik het zoekwoord in de metabeschrijving.'), main ? 6 : 2);
		var intro = data.flow.filter(function (b) { return !b.heading; }).slice(0, 2).map(function (b) { return b.text; }).join(' ');
		check(list, 'kp-intro', hasAll(intro, m) ? 'good' : 'bad',
			prefix + (hasAll(intro, m) ? 'Het zoekwoord staat in de eerste alinea.' : 'Noem het zoekwoord in de eerste alinea.'), main ? 6 : 2);
		var subs = data.flow.filter(function (b) { return b.heading >= 2 && b.heading <= 3; });
		if (subs.length) {
			var hits = subs.filter(function (b) { return hasAll(b.text, m); }).length;
			check(list, 'kp-sub', hits ? 'good' : 'bad',
				prefix + (hits ? 'Het zoekwoord staat in ' + hits + ' van de ' + subs.length + ' tussenkoppen.' : 'Zet het zoekwoord in minstens één tussenkop.'), main ? 4 : 1);
		}
		if (data.wordCount >= 100) {
			if (count === 0) {
				check(list, 'kp-density', 'bad', prefix + 'Het zoekwoord komt niet in de tekst voor.', main ? 6 : 2);
			} else if (density > 3) {
				check(list, 'kp-density', 'bad', prefix + 'Het zoekwoord staat er ' + count + '× in (' + density.toFixed(1) + '%). Dat is te vaak: het leest als volstoppen.', main ? 6 : 2);
			} else if (density < 0.5) {
				check(list, 'kp-density', 'ok', prefix + 'Het zoekwoord staat er ' + count + '× in (' + density.toFixed(1) + '%). Iets vaker mag.', main ? 6 : 2);
			} else {
				check(list, 'kp-density', 'good', prefix + 'Het zoekwoord staat er ' + count + '× in (' + density.toFixed(1) + '%). Goed.', main ? 6 : 2);
			}
		}
		if (main) {
			check(list, 'kp-slug', hasAll(String(data.slug || '').replace(/-/g, ' '), m) ? 'good' : 'ok',
				hasAll(String(data.slug || '').replace(/-/g, ' '), m) ? 'Het zoekwoord staat in het adres.' : 'Het zoekwoord staat niet in het adres (de slug).', 4);
			if (data.images.length) {
				var alt = data.images.some(function (i) { return i.alt && hasAll(i.alt, m); });
				check(list, 'kp-img', alt ? 'good' : 'ok', alt ? 'Een afbeelding heeft het zoekwoord in de alt-tekst.' : 'Geef een afbeelding het zoekwoord in de alt-tekst.', 2);
			}
			if (m.length > 4) {
				check(list, 'kp-length', 'ok', 'Het zoekwoord is lang (' + m.length + ' woorden). Mensen zoeken meestal korter.', 2);
			}
		}
	}

	function analyze(input) {
		var parsed = parse(input.html);
		var text = parsed.flow.filter(function (b) { return !b.heading; });
		var allSentences = [];
		text.forEach(function (b) { allSentences = allSentences.concat(sentences(b.text)); });
		var wordList = [];
		text.forEach(function (b) { wordList = wordList.concat(words(b.text)); });
		var data = {
			flow: parsed.flow,
			images: parsed.images,
			sentences: allSentences,
			wordCount: wordList.length,
			title: input.title || '',
			description: input.description || '',
			slug: input.slug || ''
		};
		var seo = [];
		var read = [];
		var extra = [];
		var phrases = (input.keyphrases || []).map(function (p) { return String(p).trim(); }).filter(Boolean);

		// --- SEO ---
		var light = !!input.light;
		if (light) {
			check(seo, 'light', 'good', 'Deze pagina hoeft niet op zoekwoorden te scoren (contact, privacy, voorwaarden …). Alleen de basis wordt gecontroleerd.', 1);
		} else if (!phrases.length) {
			check(seo, 'kp', 'bad', 'Kies een zoekwoord: waarop moet deze pagina gevonden worden?', 10);
		} else {
			if (input.autoKeyphrase) {
				check(seo, 'kp', 'ok', 'Automatisch zoekwoord uit de titel: “' + phrases[0] + '”. Kies zelf een zoekwoord als de pagina op iets anders gevonden moet worden.', 3);
			}
			keyphraseChecks(seo, phrases[0], data, true);
			if (input.used && input.used.length) {
				check(seo, 'kp-used', 'bad', 'Dit zoekwoord gebruik je ook op: ' + input.used.map(function (u) { return u.title; }).join(', ') + '. Dan concurreren de pagina\'s met elkaar.', 5);
			}
			phrases.slice(1).forEach(function (p) {
				var list = [];
				keyphraseChecks(list, p, data, false);
				extra.push({ phrase: p, checks: list });
			});
		}
		// Limits come from PHP (goede_hosting_seo_limits), the same as the overview uses.
		var L = input.limits || { descMin: 110, descMax: 158, wordsPage: 250, wordsPost: 300 };
		var min = input.isPost ? L.wordsPost : L.wordsPage;
		if (!light) check(seo, 'length', data.wordCount >= min ? 'good' : (data.wordCount >= min / 2 ? 'ok' : 'bad'),
			data.wordCount + ' woorden. ' + (data.wordCount >= min ? 'Genoeg tekst.' : 'Meer tekst (minstens ' + min + ' woorden) geeft zoekmachines meer houvast.'), 7);
		if (!data.description) {
			check(seo, 'desc', 'bad', 'Er is geen metabeschrijving (ook geen automatische): schrijf er een.', 8);
		} else if (!input.ownDescription) {
			check(seo, 'desc', 'ok', 'De metabeschrijving wordt automatisch gemaakt. Zelf schrijven, met het zoekwoord en een reden om te klikken, werkt beter.', 4);
		} else {
			var dl = data.description.length;
			var fits = dl >= L.descMin && dl <= L.descMax;
			check(seo, 'desc', fits ? 'good' : 'ok', fits ? 'De metabeschrijving heeft een goede lengte.' : (dl < L.descMin ? 'De metabeschrijving is kort (' + dl + ' tekens); ' + L.descMin + '–' + L.descMax + ' is ideaal.' : 'De metabeschrijving is lang (' + dl + ' tekens); Google kort hem af na ongeveer ' + L.descMax + '.'), 4);
		}
		if (input.titleRatio !== undefined) {
			check(seo, 'title-length', input.titleRatio > 1 ? 'bad' : (input.titleRatio < 0.45 ? 'ok' : 'good'),
				input.titleRatio > 1 ? 'De SEO-titel is te lang: Google kort hem af.' : (input.titleRatio < 0.45 ? 'De SEO-titel is kort; er past meer in.' : 'De SEO-titel heeft een goede lengte.'), 5);
		}
		var host = (input.host || '').toLowerCase();
		var internal = 0;
		var outbound = 0;
		parsed.links.forEach(function (href) {
			if (!href || href.charAt(0) === '#' || /^(mailto|tel|javascript):/i.test(href)) {
				return;
			}
			var m = /^(?:https?:)?\/\/([^/:?#]+)/i.exec(href);
			if (!m || m[1].toLowerCase().replace(/^www\./, '') === host.replace(/^www\./, '')) {
				internal++;
			} else {
				outbound++;
			}
		});
		if (!light) check(seo, 'internal', internal ? 'good' : 'bad', internal ? internal + (internal === 1 ? ' link' : ' links') + ' naar andere pagina\'s van de site.' : 'Link naar minstens één andere pagina van de site.', 6);
		if (!light) check(seo, 'outbound', outbound ? 'good' : 'ok', outbound ? outbound + (outbound === 1 ? ' link' : ' links') + ' naar andere sites.' : 'Geen links naar andere sites. Een link naar een goede bron kan helpen.', 1);
		// Links that lead nowhere useful (the server checks them against redirects, the trash and the 404 list).
		var kinds = { redirect: 'wordt doorgestuurd naar ', gone: 'is verwijderd', trash: 'staat in de prullenbak', unpublished: 'is niet gepubliceerd', missing: 'geeft "niet gevonden"' };
		(input.broken || []).slice(0, 5).forEach(function (b, i) {
			check(seo, 'broken', 'bad', 'Link naar ' + b.url + ' ' + (kinds[b.kind] || '') + (b.kind === 'redirect' ? b.target.replace(/^https?:\/\/[^/]+/, '') + ': link liever direct.' : ': pas de link aan.'), i ? 2 : 6);
		});
		if (light) {
			// Contact and legal pages are found through the menu and footer.
		} else if (input.menu) {
			check(seo, 'incoming', 'good', 'Het menu of de footer linkt hierheen' + (input.incoming ? ', en ' + input.incoming + (input.incoming === 1 ? ' pagina.' : ' pagina\'s.') : '.'), 5);
		} else if (input.incoming === 0) {
			check(seo, 'incoming', 'bad', 'Geen enkele pagina linkt hierheen. Zet een link op een andere pagina, anders vinden bezoekers en Google hem lastig.', 5);
		} else if (input.incoming > 0) {
			check(seo, 'incoming', 'good', input.incoming + (input.incoming === 1 ? ' pagina linkt' : ' pagina\'s linken') + ' hierheen.', 5);
		}
		var noAlt = parsed.images.filter(function (i) { return i.alt === null || i.alt === ''; }).length;
		if (parsed.images.length) {
			check(seo, 'alt', noAlt ? 'bad' : 'good', noAlt ? (noAlt === 1 ? '1 afbeelding heeft' : noAlt + ' afbeeldingen hebben') + ' geen alt-tekst. Beschrijf wat erop staat.' : 'Alle afbeeldingen hebben een alt-tekst.', 5);
		}
		var h1 = parsed.flow.filter(function (b) { return b.heading === 1; }).length + (input.templateH1 ? 1 : 0);
		if (h1 > 1) {
			check(seo, 'h1', 'bad', 'Er staan ' + h1 + ' hoofdkoppen (H1) op de pagina' + (input.templateH1 ? ' (het thema zet de titel al als H1)' : '') + '. Eén is genoeg: maak de andere een H2.', 3);
		} else if (h1 === 0 && input.templateH1 === false) {
			check(seo, 'h1', 'ok', 'De pagina heeft geen hoofdkop (H1). Begin met een kop van niveau 1.', 3);
		}
		var last = 0;
		var skipped = false;
		parsed.flow.forEach(function (b) {
			if (b.heading) {
				if (last && b.heading > last + 1) {
					skipped = true;
				}
				last = b.heading;
			}
		});
		if (skipped) {
			check(seo, 'heading-order', 'ok', 'Een kop slaat een niveau over (bijvoorbeeld H2 naar H4). Voor schermlezers is een vaste volgorde beter.', 2);
		}

		// --- Readability ---
		if (data.wordCount < 50) {
			check(read, 'few', 'ok', 'Te weinig tekst om de leesbaarheid te beoordelen.', 1);
		} else {
			var long = allSentences.filter(function (s) { return words(s).length > 20; }).length;
			var pct = allSentences.length ? long / allSentences.length * 100 : 0;
			check(read, 'sentence', pct <= 25 ? 'good' : (pct <= 30 ? 'ok' : 'bad'),
				Math.round(pct) + '% van de zinnen is langer dan 20 woorden. ' + (pct <= 25 ? 'Prima.' : 'Maak er wat korter (liefst hoogstens een kwart).'), 5);
			var paras = text.filter(function (b) { return b.paragraph; });
			var longParas = paras.filter(function (b) { return words(b.text).length > 150; }).length;
			var midParas = paras.filter(function (b) { var n = words(b.text).length; return n > 120 && n <= 150; }).length;
			check(read, 'paragraph', longParas ? 'bad' : (midParas ? 'ok' : 'good'),
				longParas ? longParas + ' alinea\'s zijn langer dan 150 woorden. Knip ze op.' : (midParas ? 'Een paar alinea\'s zijn aan de lange kant.' : 'De alinea\'s zijn niet te lang.'), 4);
			var section = 0;
			var maxSection = 0;
			var hasSub = false;
			parsed.flow.forEach(function (b) {
				if (b.heading) {
					hasSub = hasSub || b.heading >= 2;
					section = 0;
				} else {
					section += words(b.text).length;
					maxSection = Math.max(maxSection, section);
				}
			});
			if (data.wordCount > 300 || hasSub) {
				check(read, 'subheadings', maxSection > 300 ? 'bad' : (maxSection > 250 ? 'ok' : 'good'),
					maxSection > 300 ? 'Er staat een stuk van ' + maxSection + ' woorden zonder tussenkop. Zet er een kop tussen (elke 300 woorden).' : 'De tekst is goed verdeeld met tussenkoppen.', 5);
			}
			if (allSentences.length >= 5) {
				var passive = allSentences.filter(isPassive).length;
				var pp = passive / allSentences.length * 100;
				check(read, 'passive', pp <= 10 ? 'good' : (pp <= 15 ? 'ok' : 'bad'),
					Math.round(pp) + '% van de zinnen is lijdend (“wordt gemaakt”). ' + (pp <= 10 ? 'Prima.' : 'Schrijf actiever: “we maken” in plaats van “wordt gemaakt”.'), 3);
				var trans = allSentences.filter(function (s) {
					var t = ' ' + norm(s).replace(/[^\p{L}\p{N}' ]+/gu, ' ') + ' ';
					return TRANSITIONS.some(function (w) { return t.indexOf(' ' + w + ' ') !== -1; });
				}).length;
				var tp = trans / allSentences.length * 100;
				check(read, 'transitions', tp >= 30 ? 'good' : (tp >= 20 ? 'ok' : 'bad'),
					Math.round(tp) + '% van de zinnen heeft een signaalwoord (daarom, bovendien, kortom …). ' + (tp >= 30 ? 'Goed.' : 'Meer signaalwoorden maken de tekst makkelijker te volgen.'), 3);
				var run = 1;
				var worst = 1;
				var starts = allSentences.map(function (s) { return (words(norm(s))[0] || ''); });
				for (var i = 1; i < starts.length; i++) {
					run = starts[i] && starts[i] === starts[i - 1] ? run + 1 : 1;
					worst = Math.max(worst, run);
				}
				check(read, 'starts', worst >= 3 ? 'bad' : 'good', worst >= 3 ? worst + ' zinnen achter elkaar beginnen met hetzelfde woord. Wissel af.' : 'Zinnen beginnen afwisselend.', 2);
			}
			var syl = 0;
			wordList.forEach(function (w) { syl += syllables(w); });
			var wps = allSentences.length ? wordList.length / allSentences.length : wordList.length;
			var flesch = Math.round(206.84 - 77 * (syl / Math.max(1, wordList.length)) - 0.93 * wps);
			check(read, 'flesch', flesch >= 55 ? 'good' : (flesch >= 40 ? 'ok' : 'bad'),
				'Leesgemak (Flesch-Douma): ' + flesch + '. ' + (flesch >= 55 ? 'Makkelijk te lezen.' : (flesch >= 40 ? 'Redelijk; kortere zinnen en woorden maken het makkelijker.' : 'Moeilijk: gebruik kortere zinnen en gewonere woorden.')), 6);
		}

		function score(list) {
			if (!list.length) {
				return 0;
			}
			var got = 0;
			var max = 0;
			list.forEach(function (c) {
				max += c.weight * 2;
				got += c.weight * (c.status === 'good' ? 2 : (c.status === 'ok' ? 1 : 0));
			});
			return Math.round(got / max * 100);
		}
		var todo = seo.concat(read).filter(function (c) { return c.status !== 'good'; }).sort(function (a, b) {
			var sa = (a.status === 'bad' ? 100 : 0) + a.weight;
			var sb = (b.status === 'bad' ? 100 : 0) + b.weight;
			return sb - sa;
		}).slice(0, 3);
		var longPara = text.filter(function (b) { return b.paragraph && words(b.text).length > 150; })[0];
		return {
			seo: seo, read: read, extra: extra, todo: todo, score: { seo: score(seo), read: score(read) }, words: data.wordCount,
			targets: {
				noAlt: parsed.images.filter(function (i) { return i.alt === null || i.alt === ''; }).map(function (i) { return i.src; }),
				longParagraph: longPara ? longPara.text.slice(0, 60) : ''
			}
		};
	}

	/**
	 * Width of a title in Google's results (Arial 20px) with the table from PHP
	 * (goede_hosting_seo_width_table), so the editor and the overview agree.
	 */
	function titleWidth(text, table) {
		var w = 0;
		Array.from(String(text || '')).forEach(function (ch) {
			var found = null;
			table.groups.some(function (g) {
				if (g[1].indexOf(ch) !== -1) {
					found = g[0];
					return true;
				}
				return false;
			});
			w += found !== null ? found : (/\p{Lu}/u.test(ch) ? table.upper : table.other);
		});
		return w;
	}

	window.goedeHostingSeoAnalysis = { analyze: analyze, sentences: sentences, syllables: syllables, isPassive: isPassive, titleWidth: titleWidth };
})();
