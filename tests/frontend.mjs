/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../js/main.mjs', import.meta.url), 'utf8');

const flat = items => items.flat(Infinity).filter(x => x !== null && x !== undefined && x !== false);

class NodeStub {
	constructor(tag, attrs = {}, children = []) {
		this.tag = tag;
		this.attrs = attrs;
		this.children = flat(children);
		this.value = attrs.value ?? '';
		this.files = [];
		this.checked = !!attrs.checked;
		this.disabled = false;
		this.style = {};
		this.listeners = {};
	}
	append(...items) { this.children.push(...flat(items)); }
	addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
	remove() {}
	click() { return this.attrs.onclick?.(); }
	querySelector() { return null; }
	set textContent(value) { this.children = value === '' ? [] : [String(value)]; }
	get textContent() { return textOf(this); }
}

function node(tag, attrs = {}, ...children) {
	return new NodeStub(tag, attrs, children);
}

function nodes(root, predicate) {
	if (!root || typeof root !== 'object') return [];
	return [...(predicate(root) ? [root] : []), ...(root.children || []).flatMap(child => nodes(child, predicate))];
}

function textOf(root) {
	if (root === null || root === undefined || root === false) return '';
	if (typeof root === 'string' || typeof root === 'number') return String(root);
	if (Array.isArray(root)) return root.map(textOf).join(' ');
	return (root.children || []).map(textOf).join(' ');
}

const button = (root, label) => nodes(root, n => n.tag === 'button' && textOf(n) === label)[0];
const buttons = (root, label) => nodes(root, n => n.tag === 'button' && textOf(n) === label);

function setup({ types = [], records = [], persons = [], fz = [], fzConfig = null } = {}) {
	if (fzConfig === null) {
		fzConfig = { can_write: true, default_valid_months: 36, required: true, required_for_event: true, approver_users: [], approver_groups: [] };
	}
	let app;
	const messages = [];
	const listViews = {};
	const calls = [];
	const ui = {
		h: node,
		mountApp: config => { app = config; },
		l10n: () => ({
			t: (s, params = {}) => Object.entries(params).reduce((out, [k, v]) => out.replaceAll('{' + k + '}', v), s),
			n: (one, many, count) => (count === 1 ? one : many).replace('%n', count),
		}),
		put: (view, ...children) => { view.children = flat(children); },
		lrPageHeader: data => node('header', {}, data.title, ...(data.actions || [])),
		lrFigures: items => node('figures', {}, ...items.map(i => i.label)),
		field: (label, input, span = null, hint = null) => node('label', {}, label, input, hint),
		checkField: (label, input) => node('label', {}, label, input),
		formActions: (...items) => node('actions', {}, ...items),
		emptyState: text => node('p', {}, text),
		badge: state => node('badge', {}, state),
		formatDate: date => date,
		toast: message => messages.push(message),
		personPicker: () => node('picker'),
		personMultiSelect: () => node('multi-picker'),
		persistForm: () => ({ clear() {} }),
		combobox: () => node('combobox'),
		menuButton: (label, items) => node('menu', {}, ...items.map(item => item?.nodeType ? item : node('button', { onclick: item.onclick, danger: item.danger }, item.label))),
		itemCard: ({ title, trailing = null, meta = null, sub = null, actions = null }) => node('card', {}, title, trailing, meta, sub, ...(actions || [])),
		leadCell: (title, meta = null) => node('td', {}, title, meta),
		BADGE_LABELS: { ok: 'ok', warn: 'warn', fail: 'fail', missing: 'missing', pending: 'pending', approved: 'approved', rejected: 'rejected' },
		listView: config => {
			const instance = {
				config,
				el: node('list'),
				rows: [],
				rendered: [],
				setRows(rows) {
					this.rows = rows || [];
					this.rendered = this.rows.map(row => config.card ? config.card(row) : config.row(row));
					this.el.children = this.rendered;
				},
				apply() {},
			};
			listViews[config.scope] = instance;
			return instance;
		},
	};
	const context = vm.createContext({
		window: { LeiterrundeUI: ui },
		location: { hash: '' },
		OC: { generateUrl: path => path },
		FormData, Blob, console,
		confirm: () => true,
	});
	vm.runInContext(source, context);

	const api = async (path, options = null) => {
		calls.push({ path, options });
		if (path === '/training-types') return types;
		if (path === '/training-records') return records;
		if (path === '/fz') return fz;
		if (path === '/fz/config' && (!options || !options.method)) return fzConfig;
		if (path.startsWith('/organisations')) return [];
		if (options?.method === 'PUT' || options?.method === 'POST') return { id: 99, ...(options.json || {}) };
		return {};
	};
	const coreApi = async path => {
		calls.push({ path, core: true });
		if (path === '/persons/options') return persons;
		return [];
	};
	const view = node('root');
	return {
		app, view, calls, messages, listViews,
		render: (route, me = {}) => app.routes[route](view, {
			uid: 'admin', person: null, caps: {}, ...me,
		}, { api, coreApi }),
	};
}

const persons = [
	{ id: 1, first_name: 'Zoe', last_name: 'Alpha' },
	{ id: 2, first_name: 'Aaron', last_name: 'Zulu' },
];

test('navigation separates certificates and types while type configuration is available to either admin capability', () => {
	const env = setup();
	const typesItem = env.app.nav.find(i => i.route === '#/schulungsarten');
	const fzItem = env.app.nav.find(i => i.route === '#/fz');
	assert.equal(typesItem.label, 'Training types');
	assert.deepEqual([...typesItem.cap], ['training.types.write', 'fz.write']);
	assert.equal(fzItem.label, 'Certificates of conduct');
	assert.equal(fzItem.cap, 'fz.read');
});

test('review ordering is pending first, newest training date first, then surname', async () => {
	const types = [{ id: 1, active: true, name: 'Type', can_approve: true }];
	const records = [
		{ id: 1, person_id: 1, type_id: 1, status: 'approved', attended_date: '2026-12-31', created_by: 'other' },
		{ id: 2, person_id: 1, type_id: 1, status: 'pending', attended_date: '2026-11-01', created_by: 'other' },
		{ id: 3, person_id: 2, type_id: 1, status: 'pending', attended_date: '2026-12-01', created_by: 'other' },
		{ id: 4, person_id: 1, type_id: 1, status: 'pending', attended_date: '2026-12-01', created_by: 'other' },
	];
	const env = setup({ types, records, persons });
	await env.render('#/nachweise');
	const sort = env.listViews['nachweise-v2'].config.sorts[0];
	assert.equal(sort.key, 'review');
	const ordered = [...records].sort((a, b) => String(sort.value(a)).localeCompare(String(sort.value(b)), 'en', { numeric: true }));
	assert.deepEqual(ordered.map(r => r.id), [4, 3, 2, 1]);
	assert.match(textOf(env.listViews['nachweise-v2'].rendered[0]), /Alpha, Zoe/);
});

test('approval actions are only rendered for types the server marks as approvable', async () => {
	const types = [
		{ id: 1, active: true, name: 'Open type', can_approve: true },
		{ id: 2, active: true, name: 'Restricted type', can_approve: false },
	];
	const records = [
		{ id: 1, person_id: 1, type_id: 1, status: 'pending', attended_date: '2026-12-01', created_by: 'other' },
		{ id: 2, person_id: 1, type_id: 2, status: 'pending', attended_date: '2026-12-01', created_by: 'other' },
	];
	const env = setup({ types, records, persons });
	await env.render('#/nachweise');
	const [openCard, restrictedCard] = env.listViews['nachweise-v2'].rendered;
	assert.match(textOf(openCard), /Approve/);
	assert.match(textOf(openCard), /Reject/);
	assert.doesNotMatch(textOf(restrictedCard), /Approve/);
	assert.doesNotMatch(textOf(restrictedCard), /Reject/);
	assert.equal(buttons(restrictedCard, 'Actions').length, 0);
});

test('approved records can be reopened only when type approval is available', async () => {
	const types = [
		{ id: 1, active: true, name: 'Open type', can_approve: true },
		{ id: 2, active: true, name: 'Restricted type', can_approve: false },
	];
	const records = [
		{ id: 1, person_id: 1, type_id: 1, status: 'approved', attended_date: '2026-12-01', created_by: 'other' },
		{ id: 2, person_id: 1, type_id: 2, status: 'approved', attended_date: '2026-12-01', created_by: 'other' },
	];
	const env = setup({ types, records, persons });
	await env.render('#/nachweise');
	const [openCard, restrictedCard] = env.listViews['nachweise-v2'].rendered;
	assert.equal(buttons(openCard, 'Reopen').length, 1);
	assert.equal(buttons(restrictedCard, 'Reopen').length, 0);
	await buttons(openCard, 'Reopen')[0].click();
	assert.ok(env.calls.some(c => c.path === '/training-records/1/reopen' && c.options?.method === 'POST'));
});

test('types page keeps certificate records separate but loads FZ configuration for certificate writers', async () => {
	const types = [{ id: 1, active: true, name: 'Type', approver_users: [], approver_groups: [] }];
	let env = setup({ types });
	await env.render('#/schulungsarten', { caps: { 'training.types.write': true } });
	assert.equal(env.calls.some(c => c.path === '/fz'), false);
	assert.equal(env.calls.some(c => c.path === '/fz/config'), false);
	assert.doesNotMatch(textOf(env.view), /Certificate of conduct configuration/);

	env = setup({ types });
	await env.render('#/schulungsarten', { caps: { 'fz.write': true } });
	assert.equal(env.calls.some(c => c.path === '/fz'), false);
	assert.equal(env.calls.some(c => c.path === '/fz/config'), true);
	assert.match(textOf(env.view), /Certificate of conduct configuration/);
	assert.ok(buttons(env.view, 'Save').length);
});

test('FZ configuration form submits approvers, default validity, and requiredness', async () => {
	const types = [{ id: 1, active: true, name: 'Type', approver_users: [], approver_groups: [] }];
	const env = setup({
		types,
		fzConfig: { can_write: true, default_valid_months: 60, required: true, required_for_event: false, approver_users: ['alice'], approver_groups: ['fz-admins'] },
	});
	await env.render('#/schulungsarten', { caps: { 'fz.write': true } });
	const selects = nodes(env.view, n => n.tag === 'select');
	selects[0].value = '60';
	const boxes = nodes(env.view, n => n.tag === 'input' && n.attrs.type === 'checkbox');
	boxes[0].checked = false;
	boxes[1].checked = true;
	await buttons(env.view, 'Save')[0].click();
	const write = env.calls.find(c => c.path === '/fz/config' && c.options?.method === 'PUT');
	assert.ok(write);
	assert.equal(JSON.stringify(write.options.json), JSON.stringify({
		approver_users: ['alice'],
		approver_groups: ['fz-admins'],
		default_valid_months: 60,
		required: false,
		required_for_event: true,
	}));
});

test('certificates page uses effective write permission from the server configuration', async () => {
	let env = setup({ fzConfig: { can_write: false, default_valid_months: 36, required: true, required_for_event: true, approver_users: [], approver_groups: [] } });
	await env.render('#/fz', { caps: { 'fz.read': true, 'fz.write': true } });
	assert.equal(buttons(env.view, 'Add').length, 0);

	env = setup({ fzConfig: { can_write: true, default_valid_months: 60, required: true, required_for_event: true, approver_users: [], approver_groups: [] } });
	await env.render('#/fz', { caps: { 'fz.read': true, 'fz.write': true } });
	assert.equal(buttons(env.view, 'Add').length, 1);
});

test('type form round-trips approver users and groups', async () => {
	const types = [{ id: 1, active: true, name: 'Type', min_hours: '0.00', validity_months: 12, sort: 0, approver_users: ['alice'], approver_groups: ['leiterrunde_schulung'] }];
	const env = setup({ types });
	await env.render('#/schulungsarten', { caps: { 'training.types.write': true } });
	await buttons(env.view, 'Edit')[0].click();
	const nameInput = nodes(env.view, n => n.tag === 'input')[0];
	nameInput.value = 'Type updated';
	await buttons(env.view, 'Save')[0].click();
	const write = env.calls.find(c => c.path === '/training-types/1' && c.options?.method === 'PUT');
	assert.ok(write);
	assert.deepEqual([...write.options.json.approver_users], ['alice']);
	assert.deepEqual([...write.options.json.approver_groups], ['leiterrunde_schulung']);
});
