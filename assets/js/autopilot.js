/**
 * DadsFam Backups — Autopilot's screens.
 *
 * The question box, the thumbs under an answer, the "Look now" button and
 * the switches. Everything shown comes back from this site's own server as
 * plain text and is put on the page as text, never as markup.
 *
 * @since 2.1.0
 */
(function () {
	'use strict';

	var cfg = window.DadsFamBackupsAutopilot;
	if (!cfg) {
		return;
	}
	var words = cfg.i18n || {};

	function post(action, data) {
		var body = new window.FormData();
		body.append('action', 'dadsfam_backups_autopilot_' + action);
		body.append('nonce', cfg.nonce);
		Object.keys(data || {}).forEach(function (key) {
			body.append(key, data[key]);
		});
		return window.fetch(cfg.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error(json && json.data && json.data.message ? json.data.message : words.failed);
				}
				return json.data;
			});
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function say(text) {
		if (window.DFBUI && typeof window.DFBUI.toast === 'function') {
			window.DFBUI.toast(text, 'bad');
		}
	}

	/* ---- The question box ------------------------------------------------ */

	function showAnswer(box, reply, form) {
		var foot, yes, no, link, list;
		box.textContent = '';
		box.hidden = false;
		if (reply.title) {
			box.appendChild(el('strong', 'dfb-ap-answer-title', reply.title));
		}
		box.appendChild(el('p', 'dfb-ap-answer-text', reply.text));
		if (reply.link && reply.link[1]) {
			link = el('a', 'dfb-btn dfb-btn-ghost dfb-btn-small', reply.link[0]);
			link.href = reply.link[1];
			box.appendChild(link);
		}
		if (reply.choices && reply.choices.length) {
			list = el('div', 'dfb-ap-chips');
			reply.choices.forEach(function (choice) {
				var chip = el('button', 'dfb-ap-chip', choice[1]);
				chip.type = 'button';
				chip.addEventListener('click', function () {
					ask(form, reply.q, choice[0]);
				});
				list.appendChild(chip);
			});
			box.appendChild(list);
		}
		if (reply.subject && reply.q) {
			foot = el('div', 'dfb-ap-thumbs');
			foot.appendChild(el('span', '', words.helpful));
			yes = el('button', 'dfb-ap-thumb', words.yes);
			no = el('button', 'dfb-ap-thumb', words.no);
			yes.type = 'button';
			no.type = 'button';
			[[yes, 1, words.thanks], [no, 0, words.sorry]].forEach(function (set) {
				set[0].addEventListener('click', function () {
					post('teach', { q: reply.q, subject: reply.subject, good: set[1] ? '1' : '' }).then(function () {
						foot.textContent = set[2];
					}).catch(function (error) {
						foot.textContent = error.message;
					});
				});
			});
			foot.appendChild(yes);
			foot.appendChild(no);
			box.appendChild(foot);
		}
	}

	function ask(form, question, pick) {
		var box = form.querySelector('[data-dfb-answer]');
		var data = { q: question || '' };
		if (pick) {
			data.pick = pick;
		}
		box.hidden = false;
		box.textContent = words.thinking;
		form.classList.add('is-busy');
		post('ask', data).then(function (reply) {
			showAnswer(box, reply, form);
		}).catch(function (error) {
			box.textContent = error.message;
		}).then(function () {
			form.classList.remove('is-busy');
		});
	}

	document.querySelectorAll('[data-dfb-ask]').forEach(function (form) {
		var input = form.querySelector('.dfb-ap-q');
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (input.value.trim() !== '') {
				ask(form, input.value.trim(), '');
			}
		});
		form.querySelectorAll('[data-dfb-pick]').forEach(function (chip) {
			chip.addEventListener('click', function () {
				input.value = chip.textContent;
				ask(form, '', chip.getAttribute('data-dfb-pick'));
			});
		});
	});

	/* ---- Look now -------------------------------------------------------- */

	document.querySelectorAll('[data-dfb-ap-check]').forEach(function (button) {
		button.addEventListener('click', function () {
			var card = button.closest('.dfb-ap');
			var list = card.querySelector('[data-dfb-ap-results]');
			var when = card.querySelector('[data-dfb-ap-checked]');
			var label = button.textContent;
			var order = { needs_you: 0, fixed: 1, note: 2, ok: 3 };
			var tones = { ok: 'good', fixed: 'good', needs_you: 'warn', note: 'info' };
			button.disabled = true;
			button.textContent = words.checking;
			post('check', {}).then(function (data) {
				list.textContent = '';
				data.results.sort(function (a, b) {
					return (order[a.state] === undefined ? 4 : order[a.state]) - (order[b.state] === undefined ? 4 : order[b.state]);
				}).forEach(function (result) {
					var line = el('li', 'dfb-ap-line is-' + (tones[result.state] || 'info'));
					var text = el('span', 'dfb-ap-words');
					line.appendChild(el('span', 'dfb-ap-dot'));
					text.appendChild(el('strong', '', result.title));
					text.appendChild(el('span', '', result.text));
					line.appendChild(text);
					line.appendChild(el('span', 'dfb-ap-state', (words.states || {})[result.state] || ''));
					list.appendChild(line);
				});
				if (when) {
					when.textContent = data.checked;
				}
			}).catch(function (error) {
				say(error.message);
			}).then(function () {
				button.disabled = false;
				button.textContent = label;
			});
		});
	});

	/* ---- The switches ---------------------------------------------------- */

	document.querySelectorAll('[data-dfb-ap-switch]').forEach(function (input) {
		input.addEventListener('change', function () {
			var wanted = input.checked;
			input.disabled = true;
			post('switch', { key: input.getAttribute('data-dfb-ap-switch'), on: wanted ? '1' : '' }).then(function (data) {
				input.checked = !!data.on;
			}).catch(function (error) {
				input.checked = !wanted;
				say(error.message);
			}).then(function () {
				input.disabled = false;
			});
		});
	});

	/* ---- Forget ---------------------------------------------------------- */

	document.querySelectorAll('[data-dfb-ap-forget]').forEach(function (button) {
		button.addEventListener('click', function () {
			function go() {
				post('forget', {}).then(function () {
					window.location.reload();
				}).catch(function (error) {
					say(error.message);
				});
			}
			if (window.DFBUI && typeof window.DFBUI.confirm === 'function') {
				window.DFBUI.confirm(words.forget, go);
			} else if (window.confirm(words.forget)) { // eslint-disable-line no-alert
				go();
			}
		});
	});
}());
