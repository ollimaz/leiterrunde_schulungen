/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { mountApp, h, badge, toast, formatDate, put, lrPageHeader, field, checkField, formActions, emptyState, listView, persistForm, menuButton, BADGE_LABELS, itemCard, leadCell, combobox } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_schulungen');

const APP = 'leiterrunde_schulungen';

let TYPES = [];
async function loadTypes(api) { TYPES = await api('/training-types'); }
let ORGS = [];
async function loadOrgs(api) { ORGS = await api('/organisations'); }
const orgName = id => (ORGS.find(o => o.id === id) || {}).name || null;

const FORM_MODES = ['hidden', 'optional', 'required'];
const FORM_FIELD_KEYS = ['file', 'title', 'organisation', 'hours', 'notes'];

function formMode(type, key) {
	const mode = type?.form_config?.fields?.[key];
	if (FORM_MODES.includes(mode)) return mode;
	return key === 'file' ? 'required' : 'optional';
}

const formVisible = (type, key) => formMode(type, key) !== 'hidden';
const formRequired = (type, key) => formMode(type, key) === 'required';

function formFieldLabel(key) {
	return {
		file: _t('File upload'),
		title: _t('Title'),
		organisation: _t('Organisation'),
		hours: _t('Hours'),
		notes: _t('Notes'),
	}[key] || key;
}

/* Client-side copy of the server rule. Files are intentionally excluded: they may be supplied later, but block approval. */
function missingRequiredInputs(type, values) {
	return FORM_FIELD_KEYS.filter(key => key !== 'file' && formRequired(type, key)).filter(key => {
		const value = values[key];
		if (key === 'organisation') return value === null || value === undefined || value === '';
		if (key === 'hours') return !(+value > 0);
		return String(value ?? '').trim() === '';
	}).map(formFieldLabel);
}

/* Two checkboxes per built-in field map to one hidden/optional/required mode. */
function formFieldsInput(type) {
	const inputs = {};
	const rows = FORM_FIELD_KEYS.map(key => {
		const mode = formMode(type, key);
		const visible = h('input', { type: 'checkbox' });
		const required = h('input', { type: 'checkbox' });
		visible.checked = mode !== 'hidden';
		required.checked = mode === 'required';
		visible.addEventListener('change', () => { if (!visible.checked) required.checked = false; });
		required.addEventListener('change', () => { if (required.checked) visible.checked = true; });
		inputs[key] = { visible, required };
		return h('tr', {},
			h('td', {}, formFieldLabel(key)),
			h('td', {}, visible),
			h('td', {}, required));
	});
	const el = h('table', { class: 'lr-table' },
		h('thead', {}, h('tr', {}, h('th', {}, _t('Field')), h('th', {}, _t('Visible')), h('th', {}, _t('Required')))),
		h('tbody', {}, ...rows));
	return {
		el,
		get: () => ({ fields: Object.fromEntries(FORM_FIELD_KEYS.map(key => [
			key,
			inputs[key].required.checked ? 'required' : (inputs[key].visible.checked ? 'optional' : 'hidden'),
		])) }),
	};
}

/* Organisation picker: fuzzy suggestions from all existing organisations; "create new" is offered for unknown names. */
function orgInput(api, value = null) {
	let orgId = value ? value.id : null;
	let pending = null;
	const el = combobox({
		value,
		placeholder: _t('Search organisation …'),
		onChange: (it) => {
			if (it === null) { orgId = null; return; }
			if (it.id !== 'new') { orgId = it.id; return; }
			pending = api('/organisations', { method: 'POST', json: { name: it.label } }).then(org => {
				orgId = org.id;
				const chipText = el.querySelector('.lr-combo-chip span');
				if (chipText && chipText.textContent !== org.name) chipText.textContent = org.name;
			}).catch(e => {
				toast(e.message);
				orgId = null;
				el.querySelector('.lr-combo-chip')?.remove();
				const inp = el.querySelector('input');
				if (inp) { inp.style.display = ''; inp.value = ''; inp.focus(); }
			});
		},
		search: async (q, signal) => {
			const res = await api('/organisations?q=' + encodeURIComponent(q), { signal });
			const items = res.map(o => ({ id: o.id, label: o.name }));
			const name = q.replace(/\s+/g, ' ').trim();
			if (name && !res.some(o => o.name.toLowerCase() === name.toLowerCase())) {
				items.push({ id: 'new', label: name, sublabel: _t('Create new organisation') });
			}
			return items;
		},
	});
	return { el, get: () => orgId, ready: () => pending || Promise.resolve() };
}

/* Multi-select for users/groups. The server validates the ids again on save. */
function approverMultiInput(api, kind, initial = [], optionsPath = '/training-types/approver-options') {
	const selected = new Map((initial || []).map(id => [id, { id, label: id }]));
	const chips = h('div', { class: 'lr-actions', style: 'flex-wrap:wrap; margin-top:6px' });
	const renderChips = () => {
		chips.textContent = '';
		for (const it of selected.values()) {
			chips.append(h('span', { class: 'lr-combo-chip', style: 'position:static' },
				kind === 'users' ? h('img', { class: 'lr-combo-avatar', src: OC.generateUrl('/avatar/' + encodeURIComponent(it.id) + '/32') }) : null,
				h('span', {}, it.label),
				h('button', { type: 'button', class: 'lr-combo-x', 'aria-label': _t('Remove'), onclick: () => { selected.delete(it.id); renderChips(); } }, '×')));
		}
		chips.style.display = selected.size ? '' : 'none';
	};
	const picker = combobox({
		placeholder: kind === 'users' ? _t('Search users …') : _t('Search groups …'),
		keepOpen: true,
		isSelected: it => selected.has(it.id),
		onChange: it => { if (it && !selected.has(it.id)) { selected.set(it.id, it); renderChips(); } },
		search: async (q, signal) => {
			const res = await api(optionsPath + '?search=' + encodeURIComponent(q), { signal });
			return kind === 'users'
				? res.users.map(u => ({ id: u.id, label: u.label || u.id, avatarUid: u.id }))
				: res.groups.map(g => ({ id: g.id, label: g.label || g.id }));
		},
	});
	renderChips();
	return { el: h('div', {}, picker, chips), get: () => [...selected.keys()] };
}

/* Date input with a "Today" shortcut button. */
function dateInput(attrs = {}) {
	const input = h('input', { type: 'date', ...attrs });
	const el = h('div', { style: 'display:flex; gap:6px; align-items:center' }, input,
		h('button', { type: 'button', class: 'lr-btn quiet', style: 'white-space:nowrap', onclick: () => {
			input.value = new Date().toISOString().slice(0, 10);
			input.dispatchEvent(new Event('input', { bubbles: true }));
			input.dispatchEvent(new Event('change', { bubbles: true }));
		} }, _t('Today')));
	return { el, input };
}

const NAV = [
	{ route: '#/uebersicht', label: _t('Overview'), cap: 'training.check', icon: 'dashboard' },
	{ route: '#/mein', label: _t('My training status'), cap: null, requiresPerson: true, icon: 'account' },
	{ route: '#/nachweise', label: _t('Training records'), cap: null, icon: 'clipboard' },
	{ route: '#/einstellungen', label: _t('Settings'), cap: ['training.types.write', 'settings.manage'], icon: 'list' },
];

function trainingDetails(status, isHours = false) {
	const records = status.records || [];
	return h('details', { class: 'lr-details' },
		h('summary', {}, isHours
			? _t('Counted training ({hours}/{required} h)', { hours: status.hours, required: status.required })
			: _t('Valid training records')),
		isHours ? h('p', {}, _t('Hours drop below {required} h on', { required: status.required }) + ': ' + (status.valid_until ? formatDate(status.valid_until) : '–')) : null,
		records.length ? h('table', { class: 'lr-table' },
			h('thead', {}, h('tr', {}, h('th', {}, _t('Title')), h('th', {}, _t('Date')), h('th', {}, _t('Hours')), h('th', {}, _t('Valid until')))),
			h('tbody', {}, ...records.map(r => h('tr', {},
				h('td', {}, r.title || '–'), h('td', {}, formatDate(r.attended_date)),
				h('td', {}, r.hours), h('td', {}, (isHours ? r.valid_until : r.expires) ? formatDate(isHours ? r.valid_until : r.expires) : _t('unlimited'))))))
			: h('p', { class: 'lr-muted' }, _t('No qualifying training records.')));
}

const checkStateLine = (label, st, info = null) => {
	const head = [
		h('span', {}, label, info ? h('span', { class: 'lr-small lr-muted' }, ' · ' + info) : null),
		h('span', { class: 'lr-checkline-r' }, badge(st.state),
			(st.expires || st.valid_until) ? h('span', { class: 'lr-small lr-muted' }, formatDate(st.expires || st.valid_until)) : null),
	];
	const recs = st.records || [];
	if (!recs.length) return h('div', { class: 'lr-checkline' }, ...head);
	return h('details', { class: 'lr-details lr-checkline' }, h('summary', {}, ...head),
		...recs.map(r => h('p', { class: 'lr-small lr-muted' },
			[r.title || '–', formatDate(r.attended_date), r.hours ? r.hours + ' h' : null,
				(r.expires || r.valid_until) ? _t('until {date}', { date: formatDate(r.expires || r.valid_until) }) : _t('unlimited')]
				.filter(Boolean).join(' · '))));
};

const quickUpload = (r, api, onDone) => {
	const input = h('input', { type: 'file', accept: '.pdf,.jpg,.jpeg,.png,.heic', style: 'display:none' });
	const label = r.file_id ? _t('Replace file') : _t('Upload file');
	const btn = h('button', { class: 'lr-btn secondary', onclick: () => input.click() }, label);
	input.addEventListener('change', async () => {
		if (!input.files[0]) return;
		if (input.files[0].size > 20 * 1024 * 1024) { toast(_t('File is larger than 20 MB')); input.value = ''; return; }
		btn.disabled = true;
		const fd = new FormData(); fd.append('file', input.files[0]);
		try { await api('/training-records/' + r.id + '/file', { method: 'POST', body: fd }); toast(_t('File uploaded'), false); onDone(); }
		catch (e) { toast(e.message); btn.disabled = false; }
	});
	return { input, btn, label };
};

async function viewUebersicht(v, ME, ctx) {
	if (!ME.caps['training.check']) return viewMein(v, ME, ctx);
	const { api } = ctx;
	const matrix = await api('/training/status');
	const typeNames = matrix.length ? matrix[0].types.map(t => t.name) : [];
	const severity = { ok: 0, warn: 1, fail: 2, missing: 2 };
	const bad = r => (severity[r.overall] ?? 2) >= 2;
	const attentionSort = (key, name, state) => ({
		key,
		group: _t('Training types'),
		label: name + ' · ' + _t('Least urgent first'),
		value: r => severity[state(r)] ?? 2,
		dirs: [-1, 1],
		labelDesc: name + ' · ' + _t('Needs attention'),
	});
	const typeSorts = (matrix[0]?.types || []).map((t, i) => attentionSort('type-' + (t.type_id ?? i), t.name, r => r.types[i]?.state));
	if (matrix[0]?.fz?.required) {
		typeSorts.push(attentionSort('fz', matrix[0].fz.name || _t('Certificate of conduct'), r => r.fz?.state));
	}

	const lv = listView({
		scope: 'training-status',
		search: { placeholder: _t('Search people …'), text: r => r.person.last_name + ' ' + r.person.first_name },
		filters: [
			{ key: 'state', label: _t('Status'), display: 'chips', options: [
				{ value: '', label: _t('All'), count: rows => rows.length },
				{ value: 'bad', label: _t('Needs attention'), count: rows => rows.filter(bad).length },
				{ value: 'warn', label: _t('Expiring'), count: rows => rows.filter(r => r.overall === 'warn').length },
				{ value: 'ok', label: _t('Cleared'), count: rows => rows.filter(r => r.overall === 'ok').length },
			], apply: (r, val) => val === 'bad' ? bad(r) : r.overall === val },
		],
		sorts: [
			{ key: 'state', group: _t('Overall status'), label: _t('Least urgent first'), value: r => severity[r.overall] ?? 2, dirs: [-1, 1], labelDesc: _t('Needs attention') },
			...typeSorts,
			{ key: 'name', group: _t('Person'), label: _t('Name'), value: r => r.person.last_name + ' ' + r.person.first_name },
		],
		resultCount: (visible, total) => _t('{visible} of {total} people', { visible, total }),
		reset: _t('Reset'),
		sortLabel: _t('Sort by'),
		card: (r) => itemCard({
			title: r.person.last_name + ', ' + r.person.first_name,
			href: OC.generateUrl('/apps/leiterrunde/') + '#/adressen/' + r.person.id,
			trailing: badge(r.overall),
			meta: _t('{ok} of {n} checks valid', {
				ok: [...r.types, ...(r.hours || []), ...(r.fz?.required === false ? [] : [r.fz])].filter(c => c && c.state === 'ok').length,
				n: r.types.length + (r.hours || []).length + (r.fz && r.fz.required !== false ? 1 : 0),
			}),
			sub: h('div', { class: 'lr-checklist' },
				...r.types.map((t, i) => checkStateLine(typeNames[i], t)),
				...(r.hours || []).map(hs => checkStateLine(_t('Hours: {name}', { name: hs.name }), hs,
					hs.hours !== undefined ? hs.hours + '/' + hs.required + ' h' : null)),
				...(r.fz?.required ? [checkStateLine(r.fz.name || _t('CoC'), r.fz)] : [])),
		}),
		empty: _t('No people found.'),
	});
	lv.setRows(matrix);

	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Training status') }), lv.el);
}

async function viewNachweise(v, ME, { api, coreApi }) {
	await loadTypes(api);
	await loadOrgs(api);
	const records = await api('/training-records');
	const persons = await coreApi('/persons/options').catch(() => []);
	const name = id => { const p = persons.find(x => x.id === id); return p ? p.last_name + ', ' + p.first_name : '#' + id; };
	const typeOf = r => TYPES.find(t => t.id === r.type_id) || {};
	const canApprove = r => !!typeOf(r).can_approve;
	const isOwn = r => ME.person && r.person_id === ME.person.id && r.created_by === ME.uid;
	const canMutate = r => !!typeOf(r).can_edit || (r.status === 'pending' && isOwn(r));
	const lv = listView({
		scope: 'nachweise-v2',
		search: { placeholder: _t('Search records …'), text: r => [name(r.person_id), r.title, (TYPES.find(t => t.id === r.type_id) || {}).name].filter(Boolean).join(' ') },
		filters: [
			{ key: 'status', label: _t('Status'), options: [{ value: '', label: _t('All') }, ...['pending', 'approved', 'rejected'].map(s => ({ value: s, label: BADGE_LABELS[s] || s }))],
				apply: (r, val) => r.status === val },
		],
		sorts: [
			{ key: 'review', label: _t('Review order'), value: r => (r.status === 'pending' ? '0' : '1') + '|' + String(99999999 - parseInt((r.attended_date || '00000000').replaceAll('-', ''), 10)).padStart(8, '0') + '|' + name(r.person_id) },
			{ key: 'date', label: _t('Date'), value: r => r.attended_date || '', dirs: [-1, 1], labelDesc: _t('Oldest first') },
			{ key: 'person', label: _t('Person'), value: r => name(r.person_id) },
		],
		card: (r) => {
			const mutable = canMutate(r);
			const up = mutable && formVisible(typeOf(r), 'file') ? quickUpload(r, api, () => viewNachweise(v, ME, { api, coreApi })) : null;
			const menuItems = [
				up && canApprove(r) ? { label: up.label, onclick: () => up.input.click() } : null,
				canApprove(r) && (r.status === 'approved' || r.status === 'rejected') ? { label: _t('Reopen'), onclick: async () => {
					try { await api('/training-records/' + r.id + '/reopen', { method: 'POST', json: {} }); toast(_t('Record reopened'), false); viewNachweise(v, ME, { api, coreApi }); }
					catch (e) { toast(e.message); }
				} } : null,
				mutable ? { label: _t('Edit'), onclick: () => recordForm(v, ME, { api, coreApi }, r) } : null,
				mutable ? { label: _t('Delete'), danger: true, onclick: async () => {
					if (!confirm(_t('Delete this record?'))) return;
					try { await api('/training-records/' + r.id, { method: 'DELETE' }); toast(_t('Deleted'), false); viewNachweise(v, ME, { api, coreApi }); }
					catch (e) { toast(e.message); }
				} } : null,
			].filter(Boolean);
			const actions = [
				up ? up.input : null,
				r.file_id ? h('a', { class: 'lr-btn quiet', href: OC.generateUrl('/apps/' + APP + '/api/training-records/' + r.id + '/file'), target: '_blank' }, r.file_name || _t('File')) : null,
				canApprove(r) && r.status === 'pending' ? h('button', { class: 'lr-btn secondary', onclick: async () => { try { await api('/training-records/' + r.id + '/approve', { method: 'POST', json: {} }); toast(_t('Approved'), false); viewNachweise(v, ME, { api, coreApi }); } catch (e) { toast(e.message); } } }, _t('Approve')) : null,
				canApprove(r) && r.status === 'pending' ? h('button', { class: 'lr-btn secondary', onclick: async () => { try { await api('/training-records/' + r.id + '/reject', { method: 'POST', json: {} }); toast(_t('Rejected'), false); viewNachweise(v, ME, { api, coreApi }); } catch (e) { toast(e.message); } } }, _t('Reject')) : null,
				up && !canApprove(r) ? up.btn : null,
				menuItems.length ? menuButton(_t('Actions'), menuItems) : null,
			].filter(Boolean);
			return itemCard({
				title: name(r.person_id),
				href: OC.generateUrl('/apps/leiterrunde/') + '#/adressen/' + r.person_id,
				trailing: badge(r.status),
				meta: [(TYPES.find(t => t.id === r.type_id) || {}).name || r.type_id, r.title,
					orgName(r.organisation_id),
					formatDate(r.attended_date), r.hours ? r.hours + ' h' : null].filter(Boolean),
				sub: r.notes ? h('div', { class: 'lr-small lr-muted' }, r.notes) : null,
				actions: actions.length ? actions : null,
			});
		},
		empty: _t('No training records.'),
	});
	lv.setRows(records);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Training records'),
			actions: [h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/nachweis-neu' }, _t('Submit record'))] }),
		lv.el);
}

function recordForm(v, ME, { api, coreApi }, r) {
	const typeSel = h('select', {}, ...TYPES.map(t => h('option', { value: t.id, selected: t.id === r.type_id }, t.name)));
	const selectedType = () => TYPES.find(t => String(t.id) === String(typeSel.value));
	const date = dateInput({ value: r.attended_date });
	const hours = h('input', { type: 'number', step: '0.5', min: 0, value: r.hours });
	const hoursField = field(_t('Hours'), hours, 2);
	const canEditType = !!(TYPES.find(t => t.id === r.type_id) || {}).can_edit;
	const validityOverride = h('input', { type: 'number', min: 1, max: 1200, value: r.validity_months || '', placeholder: _t('Type default') });
	const titleI = h('input', { value: r.title || '' });
	const titleField = field(_t('Title'), titleI, 6);
	const notes = h('input', { value: r.notes || '' });
	const notesField = field(_t('Notes'), notes, 12);
	const org = orgInput(api, r.organisation_id ? { id: r.organisation_id, label: orgName(r.organisation_id) || '#' + r.organisation_id } : null);
	const orgField = field(_t('Organisation'), org.el, 6);
	if (r.session_id) {
		for (const input of [typeSel, date.input, hours, titleI]) input.disabled = true;
	}
	const fileRow = h('div', { class: 'lr-actions' },
		r.file_id ? h('a', { href: OC.generateUrl('/apps/' + APP + '/api/training-records/' + r.id + '/file'), target: '_blank' }, r.file_name || _t('File')) : h('span', { class: 'lr-muted' }, _t('No file')));
	const fileInput = h('input', { type: 'file', style: 'display:none' });
	const uploadBtn = h('button', { class: 'lr-btn secondary', onclick: () => fileInput.click() }, r.file_id ? _t('Replace file') : _t('Upload file'));
	fileInput.addEventListener('change', async () => {
		if (!fileInput.files[0]) return;
		const fd = new FormData();
		fd.append('file', fileInput.files[0]);
		try { const u = await api('/training-records/' + r.id + '/file', { method: 'POST', body: fd }); toast(_t('File uploaded'), false); recordForm(v, ME, { api, coreApi }, u); }
		catch (e) { toast(e.message); }
	});
	fileRow.append(fileInput, uploadBtn);
	if (r.file_id) fileRow.append(h('button', { class: 'lr-btn quiet', onclick: async () => {
		if (!confirm(_t('Remove the file from this record?'))) return;
		try { const u = await api('/training-records/' + r.id + '/file', { method: 'DELETE' }); toast(_t('File removed'), false); recordForm(v, ME, { api, coreApi }, u); }
		catch (e) { toast(e.message); }
	} }, _t('Remove file')));
	const fileHint = h('span', {});
	const fileField = field(_t('File (record)'), fileRow, 12, fileHint);
	const updateTypeFields = () => {
		const type = selectedType();
		hoursField.style.display = formVisible(type, 'hours') ? '' : 'none';
		titleField.style.display = formVisible(type, 'title') ? '' : 'none';
		orgField.style.display = formVisible(type, 'organisation') ? '' : 'none';
		notesField.style.display = formVisible(type, 'notes') ? '' : 'none';
		fileField.style.display = formVisible(type, 'file') ? '' : 'none';
		fileHint.textContent = formRequired(type, 'file') ? _t('Required before approval.') : _t('Optional for this training type.');
	};
	typeSel.addEventListener('change', updateTypeFields);
	updateTypeFields();
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Edit record') }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Training type'), typeSel, 4), field(_t('Date'), date.el, 3),
			hoursField, canEditType ? field(_t('Validity override'), validityOverride, 3, _t('Months; empty uses the type default')) : null,
			titleField, orgField, notesField, fileField,
			formActions(
				h('button', { class: 'lr-btn', onclick: async () => {
					try {
						await org.ready();
						const type = selectedType();
						const hoursValue = +hours.value || 0;
						const missing = missingRequiredInputs(type, { title: titleI.value, organisation: org.get(), hours: hoursValue, notes: notes.value });
						if (missing.length) { toast(_t('Please fill required fields: {fields}', { fields: missing.join(', ') })); return; }
						await api('/training-records/' + r.id, { method: 'PUT', json: {
							type_id: +typeSel.value,
							attended_date: date.input.value,
							...(formVisible(type, 'hours') ? { hours: hoursValue } : {}),
							...(canEditType ? { validity_months: validityOverride.value === '' ? null : +validityOverride.value } : {}),
							...(formVisible(type, 'title') ? { title: titleI.value || null } : {}),
							...(formVisible(type, 'notes') ? { notes: notes.value || null } : {}),
							...(formVisible(type, 'organisation') ? { organisation_id: org.get() } : {}),
						} });
						toast(_t('Saved'), false); viewNachweise(v, ME, { api, coreApi });
					} catch (e) { toast(e.message); }
				} }, _t('Save')),
				h('button', { class: 'lr-btn secondary', onclick: () => viewNachweise(v, ME, { api, coreApi }) }, _t('Cancel')))));
}

/** Views of the settings, each with its own right. */
function settingsTabs(ME, current) {
	return h('div', { class: 'lr-tabs' }, ...[
		['#/einstellungen', _t('Training types'), 'training.types.write'],
		['#/einstellungen/organisationen', _t('Organisations'), 'training.types.write'],
		['#/einstellungen/regeln', _t('Rules'), 'settings.manage'],
	].filter(([, , cap]) => ME.caps[cap]).map(([hash, label]) => h('button', {
		type: 'button', class: hash === current ? 'active' : '', 'aria-current': hash === current ? 'page' : 'false',
		onclick: () => { location.hash = hash; },
	}, label)));
}

async function viewEinstellungen(v, ME, ctx) {
	return ME.caps['training.types.write'] ? viewTypen(v, ME, ctx) : viewRegeln(v, ME, ctx);
}

async function viewRegeln(v, ME, { api }) {
	if (!ME.caps['settings.manage']) { location.hash = '#/uebersicht'; return; }
	const s = await api('/settings');
	const days = h('input', { type: 'number', min: 0, value: s.warn_days ?? '' }), months = h('input', { type: 'number', min: 0, value: s.hours_window_months ?? '' });
	const saved = (s.scope_statuses || '').split(',').map(x => x.trim()).filter(Boolean);
	const boxes = ['aktiv', 'nwl', 'inaktiv', 'ehemalig', ...saved.filter(k => !['aktiv', 'nwl', 'inaktiv', 'ehemalig'].includes(k))].map(key => {
		const box = h('input', { type: 'checkbox' });
		box.checked = saved.includes(key);
		return [key, box];
	});
	const save = async () => {
		try {
			await api('/settings', { method: 'PUT', json: { warn_days: days.value, hours_window_months: months.value,
				scope_statuses: boxes.filter(([, box]) => box.checked).map(([key]) => key).join(',') } });
			toast(_t('Saved'), false);
		} catch (e) { toast(e.message); }
	};
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Settings') }),
		settingsTabs(ME, '#/einstellungen/regeln'),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Warning period (days)'), days, 4), field(_t('Hours account period (months)'), months, 4),
			h('div', { class: 'lr-f col-12' }, h('span', { class: 'lr-flabel' }, _t('Checked person statuses')),
				...boxes.map(([key, box]) => checkField(BADGE_LABELS[key] || key, box))),
			formActions(h('button', { class: 'lr-btn', onclick: save }, _t('Save')))));
}

async function viewTypen(v, ME, ctx) {
	const { api, coreApi } = ctx;
	await loadTypes(api);
	const canWrite = ME.caps['training.types.write'];
	const typeForm = (t) => {
		const name = h('input', { value: t ? t.name : '' });
		const validity = h('input', { type: 'number', min: 0, value: t ? t.validity_months : 0 });
		const minHours = h('input', { type: 'number', min: 0, step: '0.5', value: t ? +t.min_hours || 0 : 0 });
		const parent = h('select', {}, h('option', { value: '' }, _t('none')),
			...TYPES.filter(x => !t || x.id !== t.id).map(x => h('option', { value: x.id, selected: t && t.parent_id === x.id }, x.name)));
		const mkCheck = (x) => { const c = h('input', { type: 'checkbox' }); c.checked = !!x; return c; };
		const rq = mkCheck(t ? t.required : false),
			re = mkCheck(t ? t.required_for_event : false), ac = mkCheck(t ? t.active : true),
			allowOwn = mkCheck(t ? t.allow_own_submit !== false : true);
		const sort = h('input', { type: 'number', value: t ? t.sort : 0 });
		const viewerUsers = approverMultiInput(api, 'users', t ? t.viewer_users : []);
		const viewerGroups = approverMultiInput(api, 'groups', t ? t.viewer_groups : []);
		const editorUsers = approverMultiInput(api, 'users', t ? t.editor_users : []);
		const editorGroups = approverMultiInput(api, 'groups', t ? t.editor_groups : []);
		const approverUsers = approverMultiInput(api, 'users', t ? t.approver_users : []);
		const approverGroups = approverMultiInput(api, 'groups', t ? t.approver_groups : []);
		const formFields = formFieldsInput(t);
		v.textContent = '';
		const save = h('button', { class: 'lr-btn', onclick: async () => {
			if (!name.value.trim()) { toast(_t('Please enter a name')); return; }
			const body = { name: name.value, validity_months: +validity.value, sort: +sort.value,
				min_hours: +minHours.value || 0, parent_id: parent.value === '' ? null : +parent.value,
				required: rq.checked, required_for_event: re.checked, active: ac.checked,
				allow_own_submit: allowOwn.checked, form_config: formFields.get(),
				viewer_users: viewerUsers.get(), viewer_groups: viewerGroups.get(),
				editor_users: editorUsers.get(), editor_groups: editorGroups.get(),
				approver_users: approverUsers.get(), approver_groups: approverGroups.get() };
			try {
				if (t) await api('/training-types/' + t.id, { method: 'PUT', json: body });
				else await api('/training-types', { method: 'POST', json: body });
				toast(_t('Saved'), false); viewTypen(v, ME, ctx);
			} catch (e) { toast(e.message); }
		} }, _t('Save'));
		const cancel = h('button', { class: 'lr-btn secondary', onclick: () => viewTypen(v, ME, ctx) }, _t('Cancel'));
		put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: t ? _t('Edit type') : _t('New training type') }),
			h('div', { class: 'lr-form lr-formgrid' },
				field(_t('Name'), name, 6),
				field(_t('Validity'), validity, 3, _t('Months, 0 = unlimited')),
				field(_t('Sort order'), sort, 3),
				field(_t('Minimum hours'), minHours, 3, _t('Required counted hours per account period, 0 = none')),
				field(_t('Counts also as'), parent, 3, _t('Records also count for the selected type')),
				field(_t('Viewer users'), viewerUsers.el, 6, _t('Only listed users and groups can view other people’s records of this type. Editors and approvers can view them as part of their work.')),
				field(_t('Viewer groups'), viewerGroups.el, 6),
				field(_t('Editor users'), editorUsers.el, 6, _t('Only listed users and groups can create, edit, or delete other people’s records of this type.')),
				field(_t('Editor groups'), editorGroups.el, 6),
				field(_t('Approver users'), approverUsers.el, 6, _t('Only listed users and groups can approve, reject, or reopen records of this type.')),
				field(_t('Approver groups'), approverGroups.el, 6),
				h('div', { class: 'lr-f col-12' },
					checkField(_t('Required for everyone'), rq),
					checkField(_t('Required for events'), re), checkField(_t('Active'), ac)),
				h('div', { class: 'lr-f col-12' },
					checkField(_t('Users may submit this type themselves'), allowOwn)),
				field(_t('Form fields'), formFields.el, 12, _t('Required non-file fields are enforced when records are created or saved. Required files may be uploaded later and are enforced before approval.')),
				formActions(save, cancel)));
	};
	const lv = listView({
		scope: 'schulungsarten',
		search: { placeholder: _t('Search types …'), text: t => t.name },
		sorts: [
			{ key: 'sort', label: _t('Sort order'), value: t => +t.sort },
			{ key: 'name', label: _t('Name'), value: t => t.name || '' },
		],
		headers: [_t('Name'), _t('Validity'), _t('Status'), ''],
		row: (t) => h('tr', {},
			leadCell(t.name, [
				+t.min_hours > 0 ? _t('min. {h} h', { h: +t.min_hours }) : null,
				t.parent_id ? _t('counts as {name}', { name: (TYPES.find(x => x.id === t.parent_id) || {}).name || '#' + t.parent_id }) : null,
				t.required ? _t('Required') : null,
				t.required_for_event ? _t('Event-required') : null,
				(t.approver_users?.length || t.approver_groups?.length || t.viewer_users?.length || t.viewer_groups?.length || t.editor_users?.length || t.editor_groups?.length) ? _t('Custom access') : null,
			].filter(Boolean).join(' · ')),
			h('td', {}, t.validity_months === 0 ? _t('unlimited') : _n('%n month', '%n months', t.validity_months)),
			h('td', {}, badge(t.active ? 'aktiv' : 'inaktiv')),
			h('td', { class: 'lr-actions' }, canWrite ? menuButton(_t('Actions'), [
				{ label: _t('Edit'), onclick: () => typeForm(t) },
				{ label: _t('Delete'), danger: true, onclick: async () => {
					if (!confirm(_t('Delete type "{name}"?', { name: t.name }))) return;
					try { await api('/training-types/' + t.id, { method: 'DELETE' }); toast(_t('Deleted'), false); viewTypen(v, ME, ctx); }
					catch (e) { toast(e.message); }
				} },
			]) : null)),
	});
	lv.setRows(TYPES);
	const refresh = () => viewTypen(v, ME, ctx);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Settings'),
			actions: canWrite ? [h('button', { class: 'lr-btn secondary', onclick: () => typeForm(null) }, _t('New type'))] : [] }),
		settingsTabs(ME, '#/einstellungen'),
		lv.el);
}

async function viewOrganisationen(v, ME, { api }) {
	const rows = await api('/organisations?usage=1');
	const canWrite = ME.caps['training.types.write'];
	const lv = listView({
		scope: 'organisationen',
		search: { placeholder: _t('Search organisations …'), text: o => o.name },
		sorts: [
			{ key: 'name', label: _t('Name'), value: o => o.name || '' },
			{ key: 'usage', label: _t('Usage'), value: o => o.usage ?? 0, dirs: [-1, 1], labelDesc: _t('Least used first') },
		],
		headers: [_t('Name'), _t('Usage'), canWrite ? '' : null].filter(Boolean),
		row: (o) => h('tr', {},
			leadCell(o.name),
			h('td', {}, _n('%n entry', '%n entries', o.usage ?? 0)),
			canWrite ? h('td', { class: 'lr-actions' }, menuButton(_t('Actions'), [
				{ label: _t('Rename'), onclick: () => orgForm(v, ME, { api }, o) },
				{ label: _t('Delete'), danger: true, onclick: async () => {
					if (!confirm(_t('Delete organisation "{name}"? Records keep their data.', { name: o.name }))) return;
					try { await api('/organisations/' + o.id, { method: 'DELETE' }); toast(_t('Deleted'), false); viewOrganisationen(v, ME, { api }); }
					catch (e) { toast(e.message); }
				} },
			])) : null),
		empty: _t('No organisations yet.'),
	});
	lv.setRows(rows);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Settings'),
			actions: canWrite ? [h('button', { class: 'lr-btn secondary', onclick: () => orgForm(v, ME, { api }, null) }, _t('New organisation'))] : [] }),
		settingsTabs(ME, '#/einstellungen/organisationen'),
		lv.el);
}

function orgForm(v, ME, { api }, o) {
	const name = h('input', { value: o ? o.name : '' });
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: o ? _t('Rename organisation') : _t('New organisation') }),
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Name'), name, 6),
			formActions(
				h('button', { class: 'lr-btn', onclick: async () => {
					if (!name.value.trim()) { toast(_t('Please enter a name')); return; }
					try {
						if (o) await api('/organisations/' + o.id, { method: 'PUT', json: { name: name.value } });
						else await api('/organisations', { method: 'POST', json: { name: name.value } });
						toast(_t('Saved'), false); viewOrganisationen(v, ME, { api });
					} catch (e) { toast(e.message); }
				} }, _t('Save')),
				h('button', { class: 'lr-btn secondary', onclick: () => viewOrganisationen(v, ME, { api }) }, _t('Cancel')))));
}

async function viewMein(v, ME, { api }) {
	if (!ME.person) {
		put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('My training status') }), h('p', {}, _t('Your account is not linked to a person.')));
		return;
	}
	const p = ME.person;
	const st = await api('/persons/' + p.id + '/training-status');
	const checkCard = (title, state, expires, details) => h('div', { class: 'lr-docreq' },
		h('div', { class: 'lr-docreq-head' },
			h('span', { class: 'lr-docreq-title' }, title),
			badge(state)),
		expires ? h('div', { class: 'lr-small lr-muted lr-docreq-meta' }, _t('Valid until') + ': ' + formatDate(expires)) : null,
		details);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('My training status'),
		actions: [h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/nachweis-neu' }, _t('Submit record'))] }),
		...st.types.map(t => checkCard(t.name, t.state, t.expires, trainingDetails(t))),
		...(st.hours || []).map(hs => checkCard(_t('Training hours: {name}', { name: hs.name }), hs.state, hs.valid_until, trainingDetails(hs, true))),
		...(st.fz?.required ? [checkCard(st.fz.name || _t('Certificate of conduct'), st.fz.state, st.fz.expires, trainingDetails(st.fz))] : []));
}

async function viewNachweisNeu(v, ME, { api, coreApi }) {
	await loadTypes(api);
	const canOther = TYPES.some(t => t.can_edit);
	if (!ME.person && !canOther) { location.hash = '#/mein'; return; }
	const persons = canOther ? await coreApi('/persons/options').catch(() => []) : [];
	const selected = new Map();
	const selWrap = h('div', { class: 'col-12', style: 'display:none' });
	const renderSel = () => {
		selWrap.textContent = '';
		selWrap.style.display = selected.size ? '' : 'none';
		for (const p of selected.values()) {
			selWrap.append(h('div', { class: 'lr-item' },
				h('div', { style: 'flex:1' }, h('strong', {}, p.last_name + ', ' + p.first_name)),
				h('button', { class: 'lr-btn quiet', onclick: () => { selected.delete(p.id); renderSel(); } }, _t('Remove'))));
		}
	};
	const personUI = canOther ? [
		field(_t('Person'), window.LeiterrundeUI.personMultiSelect({
			persons,
			isSelected: it => selected.has(it.id),
			onAdd: p => { if (p && !selected.has(p.id)) { selected.set(p.id, p); renderSel(); } },
		}), 12),
		selWrap,
	] : [];
	const availableTypes = canOther ? TYPES.filter(t => t.can_edit) : TYPES.filter(t => t.allow_own_submit !== false);
	const typeSel = h('select', {}, ...availableTypes.map(t => h('option', { value: t.id }, t.name)));
	if (typeSel.value === '' && availableTypes.length) typeSel.value = availableTypes[0].id;
	const selectedType = () => availableTypes.find(t => String(t.id) === String(typeSel.value));
	const date = dateInput();
	const units = h('input', { type: 'number', step: '0.5', min: 0, value: 0 });
	const unitMin = h('select', {}, ...[60, 45, 30].map(m => h('option', { value: m }, _t('à {min} min', { min: m }))));
	const unitsHint = h('span', {});
	const updateHint = () => { unitsHint.textContent = '= ' + ((+units.value || 0) * (+unitMin.value) / 60).toFixed(2).replace(/\.?0+$/, '') + ' h'; };
	units.addEventListener('input', updateHint);
	units.addEventListener('change', updateHint);
	unitMin.addEventListener('change', updateHint);
	updateHint();
	const titleI = h('input', {});
	const notesI = h('input', {});
	const validityOverride = h('input', { type: 'number', min: 1, max: 1200, placeholder: _t('Type default') });
	const validityField = field(_t('Validity override'), validityOverride, 3, _t('Months; only editors may change the type default'));
	const unitsField = field(_t('Units'), units, 2, unitsHint);
	const unitMinField = field(_t('Unit length'), unitMin, 2);
	const titleField = field(_t('Title'), titleI, 6);
	const org = orgInput(api);
	const orgField = field(_t('Organisation'), org.el, 6);
	const notesField = field(_t('Notes'), notesI, 12);
	const file = h('input', { type: 'file', accept: '.pdf,.jpg,.jpeg,.png,.heic' });
	const fileHint = h('span', {});
	const fileField = field(_t('File (record)'), file, 6, fileHint);
	const updateTypeFields = () => {
		const type = selectedType();
		validityField.style.display = type?.can_edit ? '' : 'none';
		const showHours = formVisible(type, 'hours');
		unitsField.style.display = showHours ? '' : 'none';
		unitMinField.style.display = showHours ? '' : 'none';
		titleField.style.display = formVisible(type, 'title') ? '' : 'none';
		orgField.style.display = formVisible(type, 'organisation') ? '' : 'none';
		notesField.style.display = formVisible(type, 'notes') ? '' : 'none';
		fileField.style.display = formVisible(type, 'file') ? '' : 'none';
		const requirement = formRequired(type, 'file') ? _t('Required before approval.') : _t('Optional for this training type.');
		fileHint.textContent = canOther ? requirement + ' ' + _t('The file is attached to every selected person.') : requirement;
	};
	typeSel.addEventListener('change', updateTypeFields);
	updateTypeFields();
	const submit = h('button', { class: 'lr-btn', onclick: async () => {
		const ids = canOther ? [...selected.keys()] : (ME.person ? [ME.person.id] : []);
		if (!ids.length) { toast(_t('Please select a person')); return; }
		if (file.files[0]?.size > 20 * 1024 * 1024) { toast(_t('File is larger than 20 MB')); return; }
		const type = selectedType();
		await org.ready();
		const hoursValue = (+units.value || 0) * (+unitMin.value) / 60;
		const missing = missingRequiredInputs(type, { title: titleI.value, organisation: org.get(), hours: hoursValue, notes: notesI.value });
		if (missing.length) { toast(_t('Please fill required fields: {fields}', { fields: missing.join(', ') })); return; }
		submit.disabled = true;
		for (const pid of ids) {
			const fd = new FormData();
			fd.append('person_id', pid); fd.append('type_id', typeSel.value);
			fd.append('attended_date', date.input.value);
			fd.append('hours', formVisible(type, 'hours') ? hoursValue : 0);
			if (validityField.style.display !== 'none' && validityOverride.value !== '') fd.append('validity_months', +validityOverride.value);
			if (formVisible(type, 'title')) fd.append('title', titleI.value);
			if (formVisible(type, 'notes')) fd.append('notes', notesI.value);
			if (formVisible(type, 'organisation') && org.get() !== null) fd.append('organisation_id', org.get());
			if (formVisible(type, 'file') && file.files[0]) fd.append('file', file.files[0]);
			try { await api('/training-records', { method: 'POST', body: fd }); }
			catch (e) { toast(e.message); submit.disabled = false; return; }
		}
		draft.clear();
		toast(_n('Record submitted', '%n records submitted', ids.length), false);
		location.hash = (ids.length === 1 && ME.person && ids[0] === ME.person.id) ? '#/mein' : '#/nachweise';
	} }, _t('Submit'));
	const form = h('div', { class: 'lr-form lr-formgrid' },
		...personUI,
		field(_t('Training type'), typeSel, 4), field(_t('Date'), date.el, 4),
		unitsField, unitMinField, validityField, titleField, orgField, notesField,
		fileField,
		formActions(submit,
			h('button', { class: 'lr-btn secondary', onclick: () => location.hash = canOther ? '#/nachweise' : '#/mein' }, _t('Cancel'))));
	const draft = canOther ? { clear() {} } : persistForm(form, APP + '.record-new');
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Training'), title: _t('Submit record') }), form);
}

mountApp({
	appId: APP,
	title: _t('Training'),
	nav: NAV,
	routes: {
		'#/uebersicht': viewUebersicht,
		'#/nachweise': viewNachweise,
		'#/nachweis-neu': viewNachweisNeu,
		'#/gruppen': async () => { location.hash = '#/nachweise'; },
		'#/einstellungen': viewEinstellungen,
		'#/einstellungen/organisationen': viewOrganisationen,
		'#/einstellungen/regeln': viewRegeln,
		'#/schulungsarten': async () => { location.replace('#/einstellungen'); }, // old address
		'#/organisationen': async () => { location.replace('#/einstellungen/organisationen'); }, // old address
		'#/mein': viewMein,
	},
	defaultRoute: '#/uebersicht',
});
