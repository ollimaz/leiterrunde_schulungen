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

const buttons = (root, label) => nodes(root, n => n.tag === 'button' && textOf(n) === label);
const fieldByLabel = (root, label) => nodes(root, n => n.tag === 'label' && n.children?.[0] === label)[0];
const change = input => (input.listeners.change || []).forEach(fn => fn());

function setup({ types = [], records = [], persons = [], personStatus = null, matrix = [] } = {}) {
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
		menuButton: (label, items) => node('menu', {}, ...items.map(item => node('button', { onclick: item.onclick, danger: item.danger }, item.label))),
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
		if (path === '/training-types' && !options?.method) return types;
		if (path === '/training-records') return records;
		if (path === '/training/status') return matrix;
		if (path === '/persons/1/training-status') return personStatus;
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

const formConfig = (overrides = {}) => ({ fields: {
	file: 'required', title: 'optional', organisation: 'optional', hours: 'optional', notes: 'optional', ...overrides,
} });

test('navigation has no separate certificate area; types use the type-write capability', () => {
	const env = setup();
	const settings = env.app.nav.find(i => i.route === '#/einstellungen');
	assert.deepEqual(Array.from(settings.cap), ['training.types.write', 'settings.manage']);
	assert.equal(env.app.nav.some(i => i.route === '#/fz'), false);
	assert.equal(env.app.routes['#/fz'], undefined);
	assert.equal(env.app.nav.find(i => i.route === '#/mein').requiresPerson, true);
});

test('settings only offer the views the user may change', async () => {
	const env = setup({ types: [] });
	const tabs = () => nodes(env.view, n => n.tag === 'button' && ['Training types', 'Organisations', 'Rules'].includes(textOf(n))).map(textOf);
	await env.render('#/einstellungen', { caps: { 'training.types.write': true } });
	assert.deepEqual(tabs(), ['Training types', 'Organisations']);
	await env.render('#/einstellungen', { caps: { 'settings.manage': true } });
	assert.deepEqual(tabs(), ['Rules']);
	assert.ok(env.calls.some(c => c.path === '/settings'));
	const before = env.calls.length;
	await env.render('#/einstellungen/regeln', { caps: { 'training.types.write': true } });
	assert.equal(env.calls.length, before);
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

test('edit and reopen actions follow editor and approver ACLs independently', async () => {
	const types = [
		{ id: 1, active: true, name: 'Editable', can_edit: true, can_approve: false },
		{ id: 2, active: true, name: 'Approvable', can_edit: false, can_approve: true },
	];
	const records = [
		{ id: 1, person_id: 1, type_id: 1, status: 'approved', attended_date: '2026-12-01', created_by: 'other' },
		{ id: 2, person_id: 1, type_id: 2, status: 'approved', attended_date: '2026-12-01', created_by: 'other' },
	];
	const env = setup({ types, records, persons });
	await env.render('#/nachweise');
	const [editableCard, approvableCard] = env.listViews['nachweise-v2'].rendered;
	assert.equal(buttons(editableCard, 'Edit').length, 1);
	assert.equal(buttons(editableCard, 'Reopen').length, 0);
	assert.equal(buttons(approvableCard, 'Edit').length, 0);
	assert.equal(buttons(approvableCard, 'Reopen').length, 1);
	await buttons(approvableCard, 'Reopen')[0].click();
	assert.ok(env.calls.some(c => c.path === '/training-records/2/reopen' && c.options?.method === 'POST'));
});

test('migrated certificates are managed as normal training types and no FZ API is used', async () => {
	const types = [{ id: 5, active: true, name: 'Führungszeugnis', is_fz: true, approver_users: [], approver_groups: [], viewer_users: [], viewer_groups: [], editor_users: [], editor_groups: [] }];
	const env = setup({ types });
	await env.render('#/einstellungen', { caps: { 'training.types.write': true } });
	assert.match(textOf(env.view), /Führungszeugnis/);
	assert.equal(env.calls.some(c => c.path === '/fz' || c.path.startsWith('/fz/')), false);
});

test('type form round-trips access lists and form-field modes', async () => {
	const types = [{
		id: 1, active: true, name: 'Type', min_hours: '0.00', validity_months: 12, sort: 0,
		allow_own_submit: false,
		form_config: formConfig({ file: 'hidden', title: 'required', hours: 'hidden' }),
		viewer_users: ['viewer'], viewer_groups: ['viewers'],
		editor_users: ['editor'], editor_groups: ['editors'],
		approver_users: ['alice'], approver_groups: ['leiterrunde_schulung'],
	}];
	const env = setup({ types });
	await env.render('#/einstellungen', { caps: { 'training.types.write': true } });
	await buttons(env.view, 'Edit')[0].click();
	assert.match(textOf(env.view), /File upload/);
	assert.match(textOf(env.view), /Visible/);
	assert.match(textOf(env.view), /Required/);
	const nameInput = nodes(env.view, n => n.tag === 'input')[0];
	nameInput.value = 'Type updated';
	await buttons(env.view, 'Save')[0].click();
	const write = env.calls.find(c => c.path === '/training-types/1' && c.options?.method === 'PUT');
	assert.ok(write);
	assert.deepEqual([...write.options.json.viewer_users], ['viewer']);
	assert.deepEqual([...write.options.json.viewer_groups], ['viewers']);
	assert.deepEqual([...write.options.json.editor_users], ['editor']);
	assert.deepEqual([...write.options.json.editor_groups], ['editors']);
	assert.deepEqual([...write.options.json.approver_users], ['alice']);
	assert.deepEqual([...write.options.json.approver_groups], ['leiterrunde_schulung']);
	assert.equal(write.options.json.allow_own_submit, false);
	assert.deepEqual(JSON.parse(JSON.stringify(write.options.json.form_config)), formConfig({ file: 'hidden', title: 'required', hours: 'hidden' }));
});

test('record creation offers only editable types when submitting for others', async () => {
	const types = [
		{ id: 1, active: true, name: 'Editable', can_edit: true },
		{ id: 2, active: true, name: 'Readonly', can_edit: false },
	];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu');
	const select = nodes(env.view, n => n.tag === 'select')[0];
	assert.deepEqual(select.children.map(o => o.attrs.value), [1]);
});

test('own record creation hides types that disabled self-service submission', async () => {
	const types = [
		{ id: 1, active: true, name: 'Open', can_edit: false, allow_own_submit: true },
		{ id: 2, active: true, name: 'Editor only', can_edit: false, allow_own_submit: false },
	];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu', { person: { id: 1 } });
	const select = nodes(env.view, n => n.tag === 'select')[0];
	assert.deepEqual(select.children.map(o => o.attrs.value), [1]);
});

test('record creation follows the configured hours visibility', async () => {
	const types = [
		{ id: 1, active: true, name: 'Certificate', can_edit: false, allow_own_submit: true, min_hours: '0.00', form_config: formConfig({ hours: 'hidden', file: 'optional' }) },
		{ id: 3, active: true, name: 'Hours training', can_edit: false, allow_own_submit: true, min_hours: '0.00', form_config: formConfig({ hours: 'optional', file: 'optional' }) },
	];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu', { person: { id: 1 } });
	const select = nodes(env.view, n => n.tag === 'select')[0];
	select.value = 1;
	change(select);
	assert.equal(fieldByLabel(env.view, 'Units').style.display, 'none');
	assert.equal(fieldByLabel(env.view, 'Unit length').style.display, 'none');
	select.value = 3;
	change(select);
	assert.equal(fieldByLabel(env.view, 'Units').style.display, '');
	assert.equal(fieldByLabel(env.view, 'Unit length').style.display, '');
});

test('required files are advertised as approval requirements but may be uploaded later', async () => {
	const types = [{ id: 1, active: true, name: 'Type', can_edit: false, allow_own_submit: true, min_hours: '0.00', form_config: formConfig({ file: 'required', hours: 'hidden' }) }];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu', { person: { id: 1 } });
	const select = nodes(env.view, n => n.tag === 'select')[0];
	select.value = 1;
	change(select);
	assert.match(textOf(env.view), /Required before approval/);
	await buttons(env.view, 'Submit')[0].click();
	const write = env.calls.find(c => c.path === '/training-records' && c.options?.method === 'POST');
	assert.ok(write);
	assert.equal(write.options.body.get('file'), null);
});

test('own submission without required file posts zero hours for hidden hour fields', async () => {
	const types = [{ id: 1, active: true, name: 'Führungszeugnis', can_edit: false, allow_own_submit: true, min_hours: '0.00', form_config: formConfig({ file: 'optional', hours: 'hidden' }) }];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu', { person: { id: 1 } });
	const select = nodes(env.view, n => n.tag === 'select')[0];
	select.value = 1;
	change(select);
	assert.match(textOf(env.view), /Optional for this training type/);
	await buttons(env.view, 'Submit')[0].click();
	const write = env.calls.find(c => c.path === '/training-records' && c.options?.method === 'POST');
	assert.ok(write);
	assert.equal(write.options.body.get('hours'), '0');
	assert.equal(write.options.body.get('file'), null);
});

test('hidden configured fields are not rendered or submitted', async () => {
	const types = [{ id: 1, active: true, name: 'Type', can_edit: false, allow_own_submit: true, form_config: formConfig({ file: 'hidden', title: 'hidden', organisation: 'hidden', hours: 'hidden', notes: 'hidden' }) }];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu', { person: { id: 1 } });
	for (const label of ['Units', 'Title', 'Organisation', 'Notes', 'File (record)']) {
		assert.equal(fieldByLabel(env.view, label).style.display, 'none', label);
	}
	await buttons(env.view, 'Submit')[0].click();
	const write = env.calls.find(c => c.path === '/training-records' && c.options?.method === 'POST');
	assert.ok(write);
	assert.equal(write.options.body.get('title'), null);
	assert.equal(write.options.body.get('notes'), null);
	assert.equal(write.options.body.get('organisation_id'), null);
	assert.equal(write.options.body.get('file'), null);
});

test('required non-file fields are validated before submission', async () => {
	const types = [{ id: 1, active: true, name: 'Type', can_edit: false, allow_own_submit: true, form_config: formConfig({ file: 'hidden', title: 'required', hours: 'hidden', notes: 'required' }) }];
	const env = setup({ types, persons });
	await env.render('#/nachweis-neu', { person: { id: 1 } });
	await buttons(env.view, 'Submit')[0].click();
	assert.ok(env.messages.includes('Please fill required fields: Title, Notes'));
	assert.equal(env.calls.some(c => c.path === '/training-records' && c.options?.method === 'POST'), false);
});

test('hiding the file field does not remove edit or delete actions', async () => {
	const types = [{ id: 1, active: true, name: 'Type', can_edit: true, form_config: formConfig({ file: 'hidden' }) }];
	const records = [{ id: 1, person_id: 1, type_id: 1, status: 'pending', attended_date: '2026-12-01', created_by: 'other', hours: 0 }];
	const env = setup({ types, records, persons });
	await env.render('#/nachweise');
	const card = env.listViews['nachweise-v2'].rendered[0];
	assert.equal(buttons(card, 'Edit').length, 1);
	assert.equal(buttons(card, 'Delete').length, 1);
	assert.equal(buttons(card, 'Upload file').length, 0);
});

test('required submission files can be replaced or removed before approval', async () => {
	const types = [{ id: 1, active: true, name: 'Type', can_edit: false, allow_own_submit: true, min_hours: '0.00', form_config: formConfig({ file: 'required' }) }];
	const records = [{ id: 1, person_id: 1, type_id: 1, status: 'pending', attended_date: '2026-12-01', created_by: 'admin', file_id: 10, file_name: 'proof.pdf', hours: 0 }];
	const env = setup({ types, records, persons });
	await env.render('#/nachweise', { uid: 'admin', person: { id: 1 } });
	await buttons(env.listViews['nachweise-v2'].rendered[0], 'Edit')[0].click();
	assert.match(textOf(env.view), /Replace file/);
	assert.match(textOf(env.view), /Remove file/);
});

test('overview hides an optional migrated certificate and shows a required one', async () => {
	const row = fz => ({
		person: { id: 1, first_name: 'Ada', last_name: 'Example' },
		types: [], hours: [], overall: 'ok', fz,
	});
	let env = setup({ matrix: [row({ required: false, state: 'missing', name: 'Führungszeugnis' })] });
	await env.render('#/uebersicht', { caps: { 'training.check': true } });
	assert.doesNotMatch(textOf(env.view), /Führungszeugnis/);

	env = setup({ matrix: [row({ required: true, state: 'ok', expires: '2029-12-10', name: 'Führungszeugnis' })] });
	await env.render('#/uebersicht', { caps: { 'training.check': true } });
	assert.match(textOf(env.view), /Führungszeugnis/);
});

test('overview offers per-type urgency sorting including a required certificate', async () => {
	const row = (typeState, fzState) => ({
		person: { id: 1, first_name: 'Ada', last_name: 'Example' },
		types: [{ type_id: 11, name: 'Kinder schützen', state: typeState }],
		hours: [], overall: 'ok',
		fz: { required: true, state: fzState, name: 'Führungszeugnis' },
	});
	const env = setup({ matrix: [row('ok', 'missing')] });
	await env.render('#/uebersicht', { caps: { 'training.check': true } });
	const config = env.listViews['training-status'].config;
	const sorts = config.sorts;
	const typeSort = sorts.find(s => s.key === 'type-11');
	const fzSort = sorts.find(s => s.key === 'fz');
	const stateSort = sorts.find(s => s.key === 'state');
	const stateFilter = config.filters.find(f => f.key === 'state');
	assert.ok(typeSort);
	assert.ok(fzSort);
	assert.equal(stateFilter.display, 'chips');
	assert.deepEqual(Array.from(stateFilter.options.map(o => o.value)), ['', 'bad', 'warn', 'ok']);
	assert.equal(stateFilter.options[1].count([{ ...row('missing', 'ok'), overall: 'missing' }, row('ok', 'ok')]), 1);
	assert.equal(stateSort.group, 'Overall status');
	assert.equal(typeSort.group, 'Training types');
	assert.equal(config.resultCount(2, 5), '2 of 5 people');
	assert.equal(config.reset, 'Reset');
	assert.equal(config.sortLabel, 'Sort by');
	assert.match(typeSort.label, /Kinder schützen/);
	assert.match(typeSort.labelDesc, /Needs attention/);
	assert.match(typeSort.label, /Least urgent first/);
	assert.equal(typeSort.value(row('missing', 'ok')), 2);
	assert.equal(typeSort.value(row('ok', 'missing')), 0);
	assert.equal(fzSort.value(row('ok', 'missing')), 2);
});

test('optional certificate status is hidden; required certificate uses the migrated type name and record details', async () => {
	let env = setup({
		personStatus: { types: [], hours: [], fz: { required: false, state: 'missing', name: 'Führungszeugnis' }, overall: 'ok' },
	});
	await env.render('#/mein', { person: { id: 1 } });
	assert.doesNotMatch(textOf(env.view), /Führungszeugnis/);

	env = setup({
		personStatus: {
			types: [], hours: [], overall: 'ok',
			fz: { required: true, state: 'ok', expires: '2029-12-10', name: 'Führungszeugnis', records: [{ title: 'Führungszeugnis', attended_date: '2026-12-10', hours: 0, expires: '2029-12-10' }] },
		},
	});
	await env.render('#/mein', { person: { id: 1 } });
	assert.match(textOf(env.view), /Führungszeugnis/);
	assert.match(textOf(env.view), /2029-12-10/);
});
