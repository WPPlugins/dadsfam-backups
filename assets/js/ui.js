/**
 * DadsFam Backups — interface layer (2.0.0).
 *
 * The parts every screen shares: messages and questions that belong to the
 * page instead of the browser, the views inside a section, the one Save bar,
 * and the live picture of where things stand. The page scripts build on it
 * through window.DFBUI.
 */
(function ($) {
	'use strict';

	var CFG = window.DadsFamBackupsUI || {};
	var T = CFG.i18n || {};
	var $wrap = $();

	/* ---------------------------------------------------------------- */
	/* Messages                                                         */
	/* ---------------------------------------------------------------- */

	/**
	 * A short message in the corner that goes away by itself.
	 *
	 * @param {string} msg  What to say.
	 * @param {string} kind ok | bad | info.
	 * @param {number} ms   How long to show it.
	 */
	function toast(msg, kind, ms) {
		var $box = $('#dfb-toasts');
		if (!$box.length || !msg) {
			return;
		}
		kind = kind || 'ok';
		var icon = kind === 'bad' ? 'dashicons-warning' : (kind === 'info' ? 'dashicons-info' : 'dashicons-yes-alt');
		var $t = $('<div class="dfb-toast" role="status"></div>').addClass('is-' + kind);
		$t.append($('<span class="dashicons" aria-hidden="true"></span>').addClass(icon));
		$t.append($('<span></span>').text(String(msg)));
		$box.append($t);
		window.setTimeout(function () {
			$t.addClass('is-out');
			window.setTimeout(function () { $t.remove(); }, 300);
		}, ms || (kind === 'bad' ? 7000 : 4200));
	}

	/**
	 * A question (or a note) in the middle of the page.
	 *
	 * @param {Object}   o    text, title, yes, no, danger, single.
	 * @param {Function} done Called with true (yes) or false (no).
	 */
	function ask(o, done) {
		var before = document.activeElement;
		var $box = $('<div class="dfb-ask" role="alertdialog" aria-modal="true"></div>');
		var $in = $('<div class="dfb-ask-box"></div>');
		var $yes = $('<button type="button" class="dfb-btn"></button>')
			.addClass(o.danger ? 'dfb-btn-danger' : 'dfb-btn-primary')
			.text(o.yes || (o.single ? T.ok : T.yes) || 'OK');
		var $no = $('<button type="button" class="dfb-btn dfb-btn-ghost"></button>').text(o.no || T.cancel || 'Cancel');
		var $actions = $('<div class="dfb-ask-actions"></div>');
		var closed = false;

		if (o.danger) {
			$box.addClass('is-danger');
		}
		$in.append(
			$('<span class="dfb-ask-icon" aria-hidden="true"></span>').append(
				$('<span class="dashicons"></span>').addClass(o.danger ? 'dashicons-warning' : (o.single ? 'dashicons-info' : 'dashicons-editor-help'))
			)
		);
		$in.append($('<h2 class="dfb-ask-title" id="dfb-ask-title"></h2>').text(o.title || (o.single ? T.note : T.sure) || ''));
		$in.append($('<p class="dfb-ask-text" id="dfb-ask-text"></p>').text(String(o.text || '')));
		if (!o.single) {
			$actions.append($no);
		}
		$actions.append($yes);
		$in.append($actions);
		$box.attr({ 'aria-labelledby': 'dfb-ask-title', 'aria-describedby': 'dfb-ask-text' }).append($in);

		function close(answer) {
			if (closed) {
				return;
			}
			closed = true;
			$(document).off('keydown.dfbAsk');
			$box.remove();
			if (before && before.focus) {
				try { before.focus(); } catch (e) { /* The element may have gone. */ }
			}
			if (typeof done === 'function') {
				done(!!answer);
			}
		}

		$yes.on('click', function () { close(true); });
		$no.on('click', function () { close(false); });
		$box.on('mousedown', function (e) {
			if (e.target === $box[0]) {
				close(!!o.single);
			}
		});
		$(document).on('keydown.dfbAsk', function (e) {
			if (e.key === 'Escape') {
				e.preventDefault();
				close(!!o.single);
			} else if (e.key === 'Tab') {
				// Keep the keyboard inside the question.
				var $f = $actions.find('button');
				var first = $f[0], last = $f[$f.length - 1];
				if (e.shiftKey && document.activeElement === first) {
					e.preventDefault();
					last.focus();
				} else if (!e.shiftKey && document.activeElement === last) {
					e.preventDefault();
					first.focus();
				}
			}
		});

		($wrap.length ? $wrap : $('body')).append($box);
		$yes.trigger('focus');
	}

	function note(msg, opts) {
		opts = opts || {};
		ask({ text: msg, title: opts.title, single: true, yes: opts.ok }, opts.done);
	}

	function confirmThen(msg, yes, opts) {
		opts = opts || {};
		ask({ text: msg, title: opts.title, yes: opts.yes, no: opts.no, danger: !!opts.danger }, function (ok) {
			if (ok) {
				if (typeof yes === 'function') { yes(); }
			} else if (typeof opts.onNo === 'function') {
				opts.onNo();
			}
		});
	}

	/* ---------------------------------------------------------------- */
	/* Views inside a section                                           */
	/* ---------------------------------------------------------------- */

	function showView(slug, push) {
		var $tabs = $wrap.find('.dfb-view-tab');
		if (!$tabs.filter('[data-dfb-view="' + slug + '"]').length) {
			return;
		}
		$tabs.each(function () {
			var on = $(this).data('dfb-view') === slug;
			$(this).toggleClass('is-active', on).attr('aria-selected', on ? 'true' : 'false');
		});
		$wrap.find('.dfb-view').each(function () {
			$(this).prop('hidden', $(this).data('dfb-view') !== slug);
		});
		if (push && window.history && window.history.replaceState) {
			var href = $tabs.filter('[data-dfb-view="' + slug + '"]').attr('href');
			if (href) {
				window.history.replaceState(null, '', href);
			}
		}
	}

	/* ---------------------------------------------------------------- */
	/* The one Save bar                                                 */
	/* ---------------------------------------------------------------- */

	var dirty = false;
	var saving = null;

	function setDirty(on) {
		dirty = !!on;
		$('#dfb-savebar').prop('hidden', !dirty);
		$wrap.toggleClass('dfb-has-savebar', dirty);
		if (dirty) {
			$('#dfb-savebar-text').text(T.unsaved || '');
			$('#dfb-savebar-save').prop('disabled', false);
			window.onbeforeunload = function () { return T.leave || true; };
		} else {
			window.onbeforeunload = null;
		}
	}

	function actionOf(settings) {
		var d = settings && settings.data;
		if (typeof d !== 'string') {
			return '';
		}
		var m = d.match(/(?:^|&)action=([^&]+)/);
		return m ? decodeURIComponent(m[1]) : '';
	}

	function saveAll() {
		if (saving) {
			return;
		}
		var jobs = [];
		var $free = $wrap.find('.dfb-proxy .dfb-save-settings').first();
		var $off = $wrap.find('#dfb-offsite-save');
		if ($free.length) {
			jobs.push({ $btn: $free, action: 'dadsfam_backups_save_settings' });
		}
		if ($off.length && $off.closest('.dfb-proxy').length) {
			jobs.push({ $btn: $off, action: 'dadsfam_backups_offsite_save' });
		}
		// An add-on's own save, when it has handed its button over to this bar.
		$wrap.find('.dfb-proxy [data-dfb-save-action]').each(function () {
			jobs.push({ $btn: $(this), action: String($(this).data('dfb-save-action')) });
		});
		if (!jobs.length) {
			setDirty(false);
			return;
		}

		saving = { left: {}, failed: '', count: jobs.length };
		jobs.forEach(function (j) { saving.left[j.action] = true; });
		$('#dfb-savebar-save').prop('disabled', true);
		$('#dfb-savebar-text').text(T.saving || '');
		jobs.forEach(function (j) { j.$btn.prop('disabled', false).trigger('click'); });

		// Never leave the bar stuck if a save goes missing.
		window.setTimeout(function () {
			if (saving) {
				finishSave(T.saveFail || '');
			}
		}, 30000);
	}

	function finishSave(failed) {
		saving = null;
		if (failed) {
			$('#dfb-savebar-text').text(T.unsaved || '');
			$('#dfb-savebar-save').prop('disabled', false);
			toast(failed, 'bad');
			return;
		}
		setDirty(false);
		toast(T.saved || '', 'ok');
		refresh();
	}

	$(document).ajaxComplete(function (e, xhr, settings) {
		if (!saving) {
			return;
		}
		var action = actionOf(settings);
		if (!action || !saving.left[action]) {
			return;
		}
		delete saving.left[action];
		var res = xhr && xhr.responseJSON;
		if (!res || !res.success) {
			saving.failed = (res && res.data && res.data.message) ? res.data.message : (T.saveFail || '');
		}
		if (!Object.keys(saving.left).length) {
			finishSave(saving.failed);
		}
	});

	/* ---------------------------------------------------------------- */
	/* The live picture                                                 */
	/* ---------------------------------------------------------------- */

	var pollTimer = null;
	var misses = 0; // Status requests in a row that got no proper answer.
	var lock = false; // The page is running its own backup and paints the status panel itself.
	var paused = false; // A restore is replacing the site: its logins go with it, so nothing may ask until it is over.
	var own = null; // The figure on this page's own progress bar while it is showing one: { kind: 'backup' | 'send', pct: n }.

	function paintPill(state, text) {
		var $pill = $('#dfb-pill');
		if ($pill.length) {
			$pill.removeClass('is-safe is-busy is-warn is-risk').addClass('is-' + state);
			$('#dfb-pill-text').text(text);
		}
	}

	function ownText() {
		return ('send' === own.kind ? (T.pillSend || '') : (T.pillBusy || '')) + ' ' + own.pct + '%';
	}

	// The pill in the header and the progress bar on the page are one figure
	// shown in two places. A page that is showing a bar hands its figure over
	// the moment the bar moves, so the two can never disagree. A backup comes
	// before an upload when both are on show.
	function pillShow(kind, pct) {
		if (own && 'backup' === own.kind && 'send' === kind) {
			return;
		}
		own = { kind: kind, pct: Math.max(0, Math.min(100, parseInt(pct, 10) || 0)) };
		paintPill('busy', ownText());
	}

	// The page's bar is finished with: the pill goes back to the site's own
	// answer, asked for straight away rather than at the next round.
	function pillFree(kind) {
		if (own && (!kind || kind === own.kind)) {
			own = null;
			refresh();
		}
	}

	function paintPlace($p, state, line, pct) {
		if (!$p.length) {
			return;
		}
		var cls = ($p.attr('class') || '').split(/\s+/).filter(function (c) { return c.indexOf('is-') !== 0; });
		cls.push('is-' + state);
		$p.attr('class', cls.join(' '));
		$p.find('[data-dfb-line]').text(line || '');
		$p.find('[data-dfb-bar]').css('width', (pct || 0) + '%');
	}

	function paint(d) {
		if (!d) {
			return;
		}
		var loc = d.locations || {};
		var off = loc.offsite || {};
		var hero = d.hero || {};

		// A page showing a backup of its own hears the newest figure here as
		// well, so its bar and the pill below move as one.
		if (d.backup && d.backup.running) {
			$(document).trigger('dfb:backup-progress', [d.backup]);
		}

		// The pill in the header: the one-word answer, on every screen.
		if (own) {
			paintPill('busy', ownText());
		} else {
			var state = hero.state || 'safe';
			var text = hero.badge || '';
			if (d.backup && d.backup.running) {
				state = 'busy';
				text = (T.pillBusy || '') + ' ' + (d.backup.progress || 0) + '%';
			} else if (off.progress) {
				state = 'busy';
				text = (T.pillSend || '') + ' ' + (off.progress.pct || 0) + '%';
			}
			paintPill(state, text);
		}

		// Where your backups are.
		if (loc.local) {
			paintPlace($wrap.find('[data-dfb-place="local"]'), loc.local.count > 0 ? 'ok' : 'empty', loc.local.line, 0);
		}
		(off.destinations || []).forEach(function (dest) {
			paintPlace($wrap.find('[data-dfb-place="' + dest.key + '"]'), dest.state, dest.line, dest.pct);
		});
		$('#dfb-places-pending').text(off.pending_line || '');
		$('#dfb-places-checked').text(off.checked || '');
		$('#dfb-dash-offsite').attr('data-dfb-cold', off.cold ? '1' : '0');

		// The figures.
		$.each(d.stats || {}, function (key, row) {
			var $s = $wrap.find('.dfb-stat[data-dfb-stat="' + key + '"]');
			if ($s.length) {
				$s.find('.dfb-stat-value').text(row.value);
				$s.find('.dfb-stat-sub').text(row.sub || '');
			}
		});

		// The status panel — unless this page started the backup and is
		// already showing it.
		var $hero = $('#dfb-hero');
		if ($hero.length && !lock && hero.headline) {
			$hero.removeClass('is-safe is-busy is-warn is-risk').addClass('is-' + (hero.state || 'safe'));
			$hero.find('.dfb-hero-badge').text(hero.badge || '');
			$hero.find('.dfb-hero-headline').text(hero.headline);
			$hero.find('.dfb-hero-detail').text(hero.detail || '');
			$hero.find('.dfb-hero-icon .dashicons').attr('class', 'dashicons ' + (hero.icon || 'dashicons-shield-alt'));
			var $facts = $('#dfb-hero-facts').empty();
			(hero.facts || []).forEach(function (f) { $facts.append($('<li></li>').text(f)); });
			$facts.prop('hidden', !(hero.facts && hero.facts.length));
		}
	}

	function refresh() {
		if (!CFG.ajaxurl || !$wrap.length || paused) {
			return;
		}
		if (pollTimer) {
			window.clearTimeout(pollTimer);
			pollTimer = null;
		}
		$.post(CFG.ajaxurl, { action: 'dadsfam_backups_status', nonce: CFG.nonce })
			.done(function (res) {
				if (res && res.success) {
					misses = 0;
					paint(res.data);
					schedule(res.data && res.data.busy ? 4000 : 30000);
				} else {
					missed();
				}
			})
			.fail(missed);
	}

	// The site did not answer (signed out, a page left open for days, the
	// server restarting). Ask less and less often, then stop: a forgotten tab
	// must never keep knocking on the server. Reloading the page starts afresh.
	function missed() {
		misses++;
		if (misses <= 6) {
			schedule(Math.min(300000, 60000 * misses));
		}
	}

	function schedule(ms) {
		if (pollTimer) {
			window.clearTimeout(pollTimer);
			pollTimer = null;
		}
		if (paused) {
			return;
		}
		pollTimer = window.setTimeout(function () {
			pollTimer = null;
			if (document.hidden) {
				schedule(ms); // Nobody is looking: ask again later.
				return;
			}
			refresh();
		}, ms);
	}

	/* ---------------------------------------------------------------- */
	/* Wiring                                                           */
	/* ---------------------------------------------------------------- */

	$(function () {
		$wrap = $('.dfb-v2');
		if (!$wrap.length) {
			return;
		}

		$wrap.on('click', '.dfb-view-tab', function (e) {
			if (e.metaKey || e.ctrlKey || e.shiftKey) {
				return;
			}
			e.preventDefault();
			showView(String($(this).data('dfb-view')), true);
		});

		// Changing a setting anywhere brings up the one Save bar.
		$wrap.on('change input', '[data-dfb-settings] input, [data-dfb-settings] select, [data-dfb-settings] textarea', function () {
			if ($(this).is('[data-dfb-nosave], [type="file"], [type="search"]')) {
				return;
			}
			if (!saving) {
				setDirty(true);
			}
		});
		$('#dfb-savebar-save').on('click', saveAll);
		$('#dfb-savebar-undo').on('click', function () {
			window.onbeforeunload = null;
			window.location.reload();
		});

		// Speed & server: the three choices write one hidden setting.
		$wrap.on('change', 'input[name="dfb-perf-mode-choice"]', function () {
			var v = String($(this).val());
			$('#dfb-perf-mode').val(v).trigger('change');
			$('#dfb-custom-perf').prop('hidden', v !== 'custom');
		});

		// The dark / light switch. The choice is kept for this person.
		$wrap.on('click', '#dfb-theme-toggle', function () {
			var theme = 'daylight' === $wrap.attr('data-dfb-theme') ? 'midnight' : 'daylight';
			$wrap.attr('data-dfb-theme', theme);
			$(document.body).removeClass('dfb-theme-midnight dfb-theme-daylight').addClass('dfb-theme-' + theme);
			$(this).attr('aria-pressed', 'daylight' === theme ? 'true' : 'false');
			$.post(CFG.ajaxurl, { action: 'dadsfam_backups_theme', nonce: CFG.nonce, theme: theme });
		});
		watchBars();
		dockMenu();

		// The words beside a switch work the switch too: a bigger target for a thumb.
		$wrap.on('click', '.dfb-field-toggle > span, .dfbp-field-toggle > span', function () {
			var $box = $(this).siblings('.dfb-switch, .dfbp-switch').find('input[type="checkbox"]').first();
			if ($box.length && !$box.prop('disabled')) {
				$box.trigger('click');
			}
		});

		// "Got it" on the What's New panel.
		$wrap.on('click', '#dfb-news-dismiss', function () {
			$('#dfb-news').slideUp(180);
			$.post(CFG.ajaxurl, { action: 'dadsfam_backups_dismiss_news', nonce: CFG.nonce });
		});

		// A link straight to something on the page opens what it is folded inside.
		if (window.location.hash) {
			var $target = $(document.getElementById(window.location.hash.slice(1)));
			if ($target.length) {
				$target.closest('details').prop('open', true);
				if ($target.is('details')) {
					$target.prop('open', true);
				}
			}
		}

		schedule(5000);
		restWhenIdle();
		fetchTabsAhead();
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden && !pollTimer) {
				refresh();
			}
		});
	});

	/**
	 * Tabs that open at once (2.1.0). Each tab is its own page, so a click used
	 * to wait for the server every time. Resting the mouse on a tab now asks
	 * the browser to fetch that page ahead of the click, and the click then
	 * shows it straight away. Only the plugin's own six tabs, only on hover or
	 * press, and only in browsers that can do it (the others ignore the rule
	 * and behave as before). Drawing a tab changes nothing on the site, so
	 * fetching one early is harmless.
	 */
	function fetchTabsAhead() {
		var rules;
		if (!document.querySelector('#dfb-app .dfb-nav a[href]')) {
			return;
		}
		if (!window.HTMLScriptElement || !HTMLScriptElement.supports || !HTMLScriptElement.supports('speculationrules')) {
			return;
		}
		rules = document.createElement('script');
		rules.type = 'speculationrules';
		rules.textContent = JSON.stringify({
			prefetch: [{
				source: 'document',
				where: { selector_matches: '#dfb-app .dfb-nav a' },
				eagerness: 'moderate'
			}]
		});
		document.head.appendChild(rules);
	}

	/**
	 * Decoration should cost nothing when nobody is looking (2.1.0). The glow,
	 * the orbit and the pulsing dots stop when the page has been left alone for
	 * a minute and a half, and when the hero has scrolled out of sight; they
	 * start again the moment the mouse, the keyboard or the scroll wheel moves.
	 * Anything that reports work in progress is never stopped (see aurora.css).
	 */
	function restWhenIdle() {
		var app = document.getElementById('dfb-app');
		var hero = app ? app.querySelector('.dfb-hero') : null;
		var timer = null;
		var REST_AFTER = 90000;
		if (!app) {
			return;
		}
		function wake() {
			if (app.classList.contains('dfb-rest')) {
				app.classList.remove('dfb-rest');
			}
			window.clearTimeout(timer);
			timer = window.setTimeout(function () {
				app.classList.add('dfb-rest');
			}, REST_AFTER);
		}
		['pointermove', 'pointerdown', 'keydown', 'wheel', 'touchstart', 'focusin'].forEach(function (name) {
			window.addEventListener(name, wake, { passive: true });
		});
		wake();
		if (hero && 'IntersectionObserver' in window) {
			new window.IntersectionObserver(function (entries) {
				hero.classList.toggle('dfb-away', !entries[0].isIntersecting);
			}).observe(hero);
		}
	}

	/**
	 * Every progress bar on these screens moves by having its width set. Copy
	 * that figure onto the track it sits in, so the percentage can be shown
	 * beside the bar without each screen having to say it again.
	 */
	function watchBars() {
		if (!window.MutationObserver || !$wrap.length) {
			return;
		}
		var SEL = '.dfb-bar, [data-dfb-bar], .dfbp-progress > span, .dfb-place-bar > i';
		function mark(el) {
			var track = el.parentNode;
			var w = parseFloat(el.style.width);
			if (!track || !track.setAttribute || isNaN(w)) {
				return;
			}
			w = Math.max(0, Math.min(100, Math.round(w)));
			if (track.getAttribute('data-pct') !== w + '%') {
				track.setAttribute('data-pct', w + '%');
			}
		}
		new window.MutationObserver(function (list) {
			for (var i = 0; i < list.length; i++) {
				var el = list[i].target;
				if (el && 1 === el.nodeType && $(el).is(SEL)) {
					mark(el);
				}
			}
		}).observe($wrap[0], { attributes: true, attributeFilter: ['style'], subtree: true });
		$wrap.find(SEL).each(function () { mark(this); });
	}

	/**
	 * The menu floats a little below the toolbar. Once the page has been
	 * scrolled far enough for content to show in the gap above it, it docks
	 * against the toolbar instead, so nothing is left peeping through.
	 */
	function dockMenu() {
		var nav = $wrap.find('.dfb-nav')[0];
		var head = $wrap.find('.dfb-header')[0];
		if (!nav || !head || !window.requestAnimationFrame || !window.addEventListener) {
			return;
		}
		var queued = false;
		function check() {
			queued = false;
			var bar = document.getElementById('wpadminbar');
			var top = bar && 'fixed' === window.getComputedStyle(bar).position ? bar.offsetHeight : 0;
			// The menu rests straight after the brand row; it starts to stick
			// when that place would be less than its usual gap from the toolbar.
			var docked = head.getBoundingClientRect().bottom < top + 12;
			if (docked !== $(nav).hasClass('is-docked')) {
				$(nav).toggleClass('is-docked', docked);
			}
		}
		function soon() {
			if (!queued) {
				queued = true;
				window.requestAnimationFrame(check);
			}
		}
		window.addEventListener('scroll', soon, { passive: true });
		window.addEventListener('resize', soon, { passive: true });
		check();
	}

	window.DFBUI = {
		toast: toast,
		alert: note,
		confirm: confirmThen,
		refresh: refresh,
		setDirty: setDirty,
		lock: function (on) {
			lock = !!on;
			if (!lock) {
				pillFree();
			}
		},
		pillShow: pillShow,
		pillFree: pillFree,
		pause: function (on) {
			paused = !!on;
			if (paused && pollTimer) {
				window.clearTimeout(pollTimer);
				pollTimer = null;
			}
		}
	};
})(jQuery);
