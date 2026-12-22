/* global wpce */
(function () {
	'use strict';
	const root = document.querySelector('.wpce');
	if (!root) return;
	const MIN_CHUNK = 256 * 1024;
	const box = root.querySelector('.wpce-progress');
	const bar = box.querySelector('progress');
	const text = root.querySelector('#wpce-text');
	const status = root.querySelector('#wpce-status');
	const result = root.querySelector('.wpce-result');
	let working = false;
	let announced = '';

	window.addEventListener('beforeunload', (e) => { if (working) e.preventDefault(); });

	const wait = (ms) => new Promise((r) => setTimeout(r, ms));

	async function call(action, data = new FormData()) {
		data.set('action', 'wpce_' + action);
		data.set('_ajax_nonce', wpce.nonce);
		let res;
		let body;
		try {
			res = await fetch(wpce.ajax, { method: 'POST', body: data, credentials: 'same-origin' });
			body = await res.text();
		} catch (e) {
			const err = new Error('The connection was lost.');
			err.retry = true;
			throw err;
		}
		let json = null;
		try { json = JSON.parse(body); } catch (e) { /* Handled below. */ }
		if (json && json.success) return json.data;
		if (json && typeof json.data === 'string') throw new Error(json.data);
		const err = new Error(
			res.status === 413 ? 'The server refuses uploads of this size.'
				: res.status === 403 || json === -1 || json === 0 ? 'Request refused. You may have been logged out: reload the page and try again.'
					: 'The server did not answer properly (HTTP ' + res.status + ').'
		);
		err.status = res.status;
		// A crash or gateway timeout can be retried. A refusal cannot.
		err.retry = json === null && (res.status < 400 || res.status >= 500 || res.status === 408 || res.status === 429);
		throw err;
	}

	async function persist(action, make, tries = 5) {
		for (let n = 1; ; n++) {
			try {
				return await call(action, make());
			} catch (e) {
				if (!e.retry || n > tries) throw e;
				say('Connection problem, retrying…');
				await wait(2000 * n);
			}
		}
	}

	function form(values) {
		const data = new FormData();
		Object.keys(values).forEach((k) => data.set(k, values[k]));
		return data;
	}

	// The visible text changes constantly. Screen readers only hear new phases and every 25%.
	function say(message, percent = bar.value) {
		text.textContent = message;
		const milestone = message.replace(/[\d.,]+/g, '#') + Math.floor(percent / 25);
		if (milestone !== announced) {
			announced = milestone;
			status.textContent = message;
		}
	}

	function show(percent, message) {
		const opening = box.hidden;
		box.hidden = false;
		bar.value = percent;
		say(message, percent);
		if (opening) box.focus();
	}

	/** @param {?{label: string, run: Function}} next What the user can do about it. */
	function fail(e, next) {
		working = false;
		box.hidden = true;
		result.innerHTML = '<div class="notice notice-error inline"><p tabindex="-1"></p></div>';
		const p = result.querySelector('p');
		p.textContent = e.message;
		if (next) {
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'button button-primary';
			button.textContent = next.label;
			button.addEventListener('click', () => { result.textContent = ''; next.run(); });
			result.append(button);
		} else {
			root.querySelectorAll('form').forEach((f) => { f.hidden = false; });
		}
		p.focus();
	}

	function finished(r) {
		working = false;
		box.hidden = true;
		result.innerHTML = r.report; // Escaped by the server.
		result.querySelector('h2').focus();
	}

	async function run(job) {
		working = true;
		show(0, 'Starting…');
		try {
			for (;;) {
				const r = await persist('step', () => form({ job }));
				if (r.busy) {
					show(r.percent, r.text + ' (waiting for the previous step)');
					await wait(2000);
					continue;
				}
				if (r.done) return finished(r);
				show(r.percent, r.text);
			}
		} catch (e) {
			// The job keeps its place, so it can carry on from here.
			return fail(e, { label: 'Continue', run: () => run(job) });
		}
	}

	root.querySelectorAll('.wpce-form').forEach((f) => {
		f.addEventListener('submit', async (e) => {
			e.preventDefault();
			result.textContent = '';
			const data = new FormData(f);
			if (!data.getAll('post_types[]').length) return fail(new Error('Choose at least one post type.'));
			f.hidden = true;
			working = true;
			show(0, 'Starting…');
			let job;
			try {
				job = (await call(f.dataset.action, data)).job;
			} catch (err) {
				return fail(err);
			}
			const tab = f.dataset.action === 'import_start' ? 'import' : 'export';
			history.replaceState(null, '', wpce.page + '&tab=' + tab + '&job=' + job);
			return run(job);
		});
	});

	const upload = root.querySelector('.wpce-upload');
	if (upload) {
		// wp_localize_script() turns numbers into strings.
		let size = Number(wpce.chunk);

		const send = async (file, job, at) => {
			working = true;
			try {
				while (at < file.size) {
					const end = Math.min(at + size, file.size);
					const last = end === file.size;
					show((at / file.size) * 100, last ? 'Sending the last part and checking the file…' : 'Uploading: ' + Math.round((at / file.size) * 100) + '%');
					const from = at;
					const make = () => {
						const data = form({ job, offset: from, name: file.name, last: last ? '1' : '' });
						data.set('chunk', file.slice(from, end), 'chunk');
						return data;
					};
					try {
						job = (await persist('upload', make, 2)).job;
						at = end;
					} catch (err) {
						// Web servers have limits PHP cannot see. Try smaller pieces before giving up.
						if (!(err.status === 413 || err.retry) || size <= MIN_CHUNK) throw err;
						size = Math.max(MIN_CHUNK, Math.floor(size / 2));
					}
				}
				working = false;
				location.href = wpce.page + '&tab=import&job=' + job;
			} catch (err) {
				if (job && err.retry) {
					fail(err, { label: 'Continue upload', run: () => send(file, job, at) });
				} else {
					fail(err);
				}
			}
		};

		upload.addEventListener('submit', (e) => {
			e.preventDefault();
			const file = upload.querySelector('input[type=file]').files[0];
			if (!file) return;
			if (!file.size) {
				fail(new Error('This file is empty.'));
				return;
			}
			upload.hidden = true;
			result.textContent = '';
			send(file, '', 0);
		});
	}

	const all = root.querySelector('.wpce-all');
	if (all) {
		const boxes = [...root.querySelectorAll('.wpce-types input')];
		// Types that may hold private records have to be ticked one by one.
		const usual = boxes.filter((b) => !('sensitive' in b.dataset));
		if (usual.length < boxes.length) root.querySelector('.wpce-all-note').textContent = ' (except types that may hold private records)';
		const sync = () => {
			all.checked = usual.length > 0 && usual.every((b) => b.checked);
			all.indeterminate = !all.checked && boxes.some((b) => b.checked);
		};
		all.addEventListener('change', () => {
			usual.forEach((b) => { b.checked = all.checked; });
			if (!all.checked) boxes.forEach((b) => { b.checked = false; });
		});
		boxes.forEach((b) => b.addEventListener('change', sync));
		sync();
	}

	root.querySelectorAll('[data-delete]').forEach((b) => {
		b.addEventListener('click', async () => {
			if (!window.confirm('Delete ' + b.dataset.name + '?')) return;
			const li = b.closest('li');
			b.disabled = true;
			try {
				await call('delete', form({ job: b.dataset.delete }));
				const next = li.nextElementSibling || li.previousElementSibling;
				li.remove();
				status.textContent = 'Deleted ' + b.dataset.name;
				(next ? next.querySelector('a') : root.querySelector('#wpce-recent')).focus();
			} catch (err) {
				b.disabled = false;
				let note = li.querySelector('.wpce-error');
				if (!note) {
					note = document.createElement('span');
					note.className = 'wpce-error';
					note.setAttribute('role', 'alert');
					li.append(' ', note);
				}
				note.textContent = err.message;
			}
		});
	});

	const resume = root.querySelector('[data-resume]');
	if (resume) run(resume.dataset.resume);
})();
