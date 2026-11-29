/**
 * Tests for assets/js/seo-analysis.js (no browser, no build step):
 *
 *     node --test tests/js/
 *
 * The title widths come from tests/fixtures/title-width.json, made by the PHP
 * implementation, so the editor and the overview measure titles the same way.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const root = fileURLToPath(new URL('../../', import.meta.url));
const context = { window: {} };
vm.createContext(context);
vm.runInContext(readFileSync(root + 'assets/js/seo-analysis.js', 'utf8'), context);
const A = context.window.goedeHostingSeoAnalysis;

test('sentences: abbreviations and amounts do not split', () => {
	assert.equal(A.sentences('Dit kost ca. €10. Dat is bijv. goedkoop! Echt?').length, 3);
});

test('syllables: Dutch vowel groups', () => {
	assert.equal(A.syllables('webhosting'), 3);
	assert.equal(A.syllables('ij'), 1);
	assert.equal(A.syllables('zee'), 1);
});

test('passive voice: worden and zijn with a participle', () => {
	assert.equal(A.isPassive('De website wordt door ons gemaakt.'), true);
	assert.equal(A.isPassive('Het contract werd gisteren ondertekend.'), true);
	assert.equal(A.isPassive('De site is opnieuw gebouwd.'), true);
});

test('passive voice: no false alarms', () => {
	assert.equal(A.isPassive('Dat wordt gezond.'), false);
	assert.equal(A.isPassive('Het wordt vervelend.'), false);
	assert.equal(A.isPassive('Hij is naar huis gegaan.'), false);
	assert.equal(A.isPassive('We maken je website.'), false);
});

test('title width: the same as PHP', () => {
	const fixture = JSON.parse(readFileSync(root + 'tests/fixtures/title-width.json', 'utf8'));
	for (const c of fixture.cases) {
		assert.equal(Math.round(A.titleWidth(c.text, fixture.table) * 10) / 10, c.width, c.text);
	}
});
