/**
 * DadsFam Backups — admin behaviour.
 * Drives the resumable backup/restore engines from the browser via AJAX ticks.
 */
(function ($) {
	'use strict';

	var CFG = window.DadsFamBackups || {};
	var i18n = CFG.i18n || {};

	// Questions and messages belong to the page (2.0.0), with the browser's
	// own as the fallback if the interface layer is not there.
	function sure(msg, yes, opts) {
		if (window.DFBUI && window.DFBUI.confirm) {
			window.DFBUI.confirm(msg, yes, opts);
		} else if (window.confirm(msg)) {
			yes();
		}
	}
	function say(msg, opts) {
		if (window.DFBUI && window.DFBUI.alert) {
			window.DFBUI.alert(msg, opts);
		} else {
			window.alert(msg);
		}
	}
	var POLL_MS = 1200;

	// A translated sentence with its blanks filled in.
	function tr(key, fallback, vars) {
		var out = String(i18n[key] || fallback || '');
		if (vars) {
			Object.keys(vars).forEach(function (k) {
				out = out.split('{' + k + '}').join(String(vars[k]));
			});
		}
		return out;
	}
	var backupTimer = null;
	var restoreTimer = null;
	var restoreFailStreak = 0;
	// 1.15.7: the key that carries a restore through the moment it signs the
	// person out. Kept in this browser so a reloaded page can pick it up.
	var restoreKey = '';
	var KEY_STORE = 'dfbRestoreKey';

	function rememberKey(k) {
		restoreKey = k || '';
		try { window.localStorage.setItem(KEY_STORE, restoreKey); } catch (e) { /* storage off: the key still lives in this page */ }
	}

	function recallKey() {
		try { return window.localStorage.getItem(KEY_STORE) || ''; } catch (e) { return ''; }
	}

	function forgetKey() {
		restoreKey = '';
		try { window.localStorage.removeItem(KEY_STORE); } catch (e) { /* nothing to do */ }
	}
	var backupFailStreak = 0;

	/* ---------------------------------------------------------------- */
	/* Helpers                                                          */
	/* ---------------------------------------------------------------- */

	function post(action, data) {
		data = data || {};
		data.action = action;
		data.nonce = CFG.nonce;
		// Fall back to WordPress' own admin-ajax global if our localised
		// config ever fails to load.
		return $.post(CFG.ajaxurl || window.ajaxurl, data);
	}

	function verifyBackup($btn) {
		var id = $btn.data('id');
		if (!id) { return; }
		var old = $btn.html();
		$btn.prop('disabled', true).text(i18n.verifying || 'Verifying…');
		post('dadsfam_backups_verify', { id: id })
			.done(function (res) {
				if (res && res.success && res.data && res.data.checks) {
					var lines = res.data.checks.map(function (c) {
						return (c.pass ? '\u2713 ' : '\u2717 ') + c.label + (c.note ? ' — ' + c.note : '');
					});
					say((res.data.ok ? (i18n.verifyOk || 'Backup verified — everything checks out.') : (i18n.verifyBad || 'Backup FAILED verification!')) + '\n\n' + lines.join('\n'));
				} else {
					say(res && res.data && res.data.message ? res.data.message : i18n.genericError);
				}
			})
			.fail(function () { say(i18n.genericError); })
			.always(function () { $btn.prop('disabled', false).html(old); });
	}

	function testEmail($btn) {
		var old = $btn.html();
		$btn.prop('disabled', true).text(i18n.sending || 'Sending…');
		post('dadsfam_backups_test_email', {})
			.done(function (res) {
				say(res && res.data && res.data.message ? res.data.message : i18n.genericError);
			})
			.fail(function () { say(i18n.genericError); })
			.always(function () { $btn.prop('disabled', false).html(old); });
	}

	function setBar($bar, pct) {
		pct = Math.max(0, Math.min(100, parseInt(pct, 10) || 0));
		$bar.css('width', pct + '%');
	}

	// The backup's bar and the pill in the header show one figure: they move together.
	function backupShow(pct) {
		setBar($('#dfb-bar'), pct);
		if (window.DFBUI && window.DFBUI.pillShow) {
			window.DFBUI.pillShow('backup', pct);
		}
	}

	function showResult($box, message, ok) {
		$box.removeClass('dfb-hidden is-success is-error')
			.addClass(ok ? 'is-success' : 'is-error')
			.text(message);
	}

	var reloadScheduled = false;

	function reloadSoon(delay) {
		if (reloadScheduled) {
			return;
		}
		reloadScheduled = true;
		setTimeout(function () {
			window.location.reload();
		}, delay || 1400);
	}

	/* ---------------------------------------------------------------- */
	/* Backup                                                           */
	/* ---------------------------------------------------------------- */

	function gatherComponents() {
		var comps = {};
		$('#dfb-backup-form input[data-comp]').each(function () {
			comps[$(this).data('comp')] = this.checked ? 1 : 0;
		});
		return comps;
	}

	function anyChecked(comps) {
		return Object.keys(comps).some(function (k) {
			return comps[k];
		});
	}

	function startBackup() {
		var comps = gatherComponents();
		if (!anyChecked(comps)) {
			say(i18n.pickOne);
			return;
		}

		$('#dfb-backup-form').addClass('dfb-hidden');
		$('#dfb-result').addClass('dfb-hidden');
		$('#dfb-progress').removeClass('dfb-hidden');
		backupPct = 2;
		backupShow(2);
		$('#dfb-status').text(i18n.starting);
		heroBusy(true);

		post('dadsfam_backups_start_backup', { components: comps })
			.done(function (res) {
				if (res && res.success) {
					pollBackup();
				} else {
					failBackup(res && res.data ? res.data.message : i18n.genericError);
				}
			})
			.fail(function () {
				failBackup(i18n.genericError);
			});
	}

	// How far the bar has got in the backup this page is showing.
	var backupPct = 0;

	// One step of a big backup can run for many seconds, and this page hears
	// nothing from that step until it ends. The live activity feed does know
	// where the server has got to, so between steps the bar and the line above
	// it follow that — forwards only, and only while a backup is on show.
	function backupBar(b) {
		var $p = $('#dfb-progress');
		if (!b || !$p.length || $p.hasClass('dfb-hidden') || !$('#dfb-result').hasClass('dfb-hidden')) {
			return;
		}
		var pct = parseInt(b.progress, 10) || 0;
		if (pct < backupPct) {
			return;
		}
		backupPct = pct;
		backupShow(pct);
		if (b.message) {
			$('#dfb-status').text(b.message);
		}
	}

	function pollBackup() {
		post('dadsfam_backups_tick')
			.done(function (res) {
				backupFailStreak = 0;
				if (!res || !res.success) {
					failBackup(res && res.data ? res.data.message : i18n.genericError);
					return;
				}
				var s = res.data || {};
				backupPct = parseInt(s.progress, 10) || 0;
				backupShow(s.progress);
				if (s.message) {
					$('#dfb-status').text(s.message);
				}

				if (s.done) {
					if (s.error) {
						failBackup(s.message || i18n.genericError);
					} else {
						setBar($('#dfb-bar'), 100);
						// The backup is made: the pill goes back to the site's own
						// answer (sending off-site, or protected).
						if (window.DFBUI && window.DFBUI.pillFree) {
							window.DFBUI.pillFree('backup');
						}
						$('#dfb-status').text(i18n.done);
						showResult($('#dfb-result'), s.message || i18n.done, true);
						// If the backup is being sent off-site the work is not
						// over yet — watchFinish() refreshes once it truly is.
						if (!$('#dfb-console-win').length) {
							reloadSoon();
						}
					}
					return;
				}
				backupTimer = setTimeout(pollBackup, s.busy ? 1500 : 250);
			})
			.fail(function () {
				// Network hiccup — keep trying a moment later rather than failing hard,
				// but don't spin forever if the server keeps dying on a limit.
				backupFailStreak++;
				if (backupFailStreak >= 12) {
					failBackup(tr('stalledBackup', 'Backup stalled — the server may be hitting a memory or time limit. Open Help & tools → Activity to see why, or choose Gentle under Settings → Speed & server, then try again.'));
					return;
				}
				backupTimer = setTimeout(pollBackup, POLL_MS * 2);
			});
	}

	function failBackup(message) {
		clearTimeout(backupTimer);
		$('#dfb-progress').addClass('dfb-hidden');
		$('#dfb-backup-form').removeClass('dfb-hidden');
		heroBusy(false);
		heroRestore();
		showResult($('#dfb-result'), message || i18n.genericError, false);
	}

	// Put the big status-panel button in or out of its running state. The full
	// panel (colour, headline, ring) refreshes itself on the reload that
	// follows a finished backup — this only keeps the button honest meanwhile.
	/* -----------------------------------------------------------------
	   Live activity console
	   The window under the progress bar that shows what the server is
	   really doing. It builds itself once, polls while there is work on,
	   and idles quietly the rest of the time.
	   ----------------------------------------------------------------- */

	var consoleTimer = null;
	var CONSOLE_MS = 1500;

	function consoleEl() {
		var $w = $('#dfb-console-win');
		if ($w.length === 0) {
			var $anchor = $('#dfb-progress');
			if ($anchor.length === 0) {
				return $();
			}
			$w = $(
				'<div id="dfb-console-win" class="dfb-console-win" style="display:none">' +
					'<div class="dfb-console-bar">' +
						'<span class="dfb-console-dots" aria-hidden="true"><i></i><i></i><i></i></span>' +
						'<span class="dfb-console-title">' + (i18n.consoleTitle || 'Live activity') + '</span>' +
						'<span class="dfb-console-lamp" aria-hidden="true"></span>' +
					'</div>' +
					'<pre id="dfb-console" class="dfb-console" role="log" aria-live="polite" aria-label="' +
						(i18n.consoleTitle || 'Live activity') + '"></pre>' +
				'</div>'
			);
			$anchor.after($w);
		}
		return $w;
	}

	function consoleTick() {
		post('dadsfam_backups_console_tail').done(function (res) {
			if (!res || !res.success) {
				return;
			}
			var d = res.data || {};
			var $w = consoleEl();
			if ($w.length === 0) {
				return;
			}
			uploadBar(d.upload);
			backupBar(d.backup);
			watchFinish(!!d.active);
			var $c = $w.find('pre');
			if (d.active) { everActive = true; }
			if (d.lines && d.lines.length && (d.active || everActive)) {
				var txt = d.lines.join('\n');
				if ($c.text() !== txt) {
					$c.text(txt);
					$c.scrollTop($c.prop('scrollHeight'));
				}
				$w.show();
				$w.toggleClass('is-live', !!d.active);
			} else {
				$w.hide();
			}
		});
	}

	function consoleStart() {
		if ($('#dfb-progress').length === 0) {
			return;
		}
		consoleTick();
		consoleTimer = setInterval(consoleTick, CONSOLE_MS);
	}

	var sawWork = false;
	var everActive = false;

	// Everything the plugin does runs in the background and ends without the
	// page knowing: a backup finishes, hands over to an off-site upload, and
	// that finishes later still. Watch for the moment nothing is running any
	// more and refresh once, so the figures and the status panel catch up on
	// their own instead of waiting for somebody to press F5.
	function watchFinish(active) {
		if (active) {
			sawWork = true;
			return;
		}
		if (!sawWork) {
			return;
		}
		sawWork = false;
		if (consoleTimer) {
			clearInterval(consoleTimer);
			consoleTimer = null;
		}
		reloadSoon(900);
	}

	// The off-site upload bar on the dashboard panel. The console says what is
	// happening in words; this is the same thing as a bar, which is what people
	// actually watch.
	function uploadBar(up) {
		var $wrap = $('#dfb-offsite-live');
		if ($wrap.length === 0) {
			return;
		}
		if (!up) {
			$wrap.addClass('dfb-hidden');
			if (window.DFBUI && window.DFBUI.pillFree) {
				window.DFBUI.pillFree('send');
			}
			return;
		}
		$wrap.removeClass('dfb-hidden');
		$('#dfb-offsite-live-bar').css('width', (up.percent || 0) + '%');
		if (window.DFBUI && window.DFBUI.pillShow) {
			window.DFBUI.pillShow('send', up.percent);
		}
		$('#dfb-offsite-live-text').text(up.text || '');
		$('#dfb-offsite-live-pct').text(up.label || '');
		$('#dfb-offsite-empty').addClass('dfb-hidden');
	}

	// Straight after a successful upload the remote listing cache is cleared on
	// purpose, so the panel opens not knowing what is up there. Fetch it once so
	// the figures fill themselves in instead of sitting on "checking".
	function warmOffsite() {
		var $panel = $('#dfb-dash-offsite');
		if ($panel.length === 0 || $panel.data('dfb-cold') !== 1) {
			return;
		}
		// Belt and braces: if the listing cannot be cached for any reason, this
		// must not turn into a reload loop.
		var key = 'dfbOffsiteWarm';
		try {
			var last = parseInt(window.sessionStorage.getItem(key), 10) || 0;
			if (Date.now() - last < 60000) {
				return;
			}
			window.sessionStorage.setItem(key, String(Date.now()));
		} catch (e) {
			return;
		}

		$.post(CFG.ajaxurl, {
			action: 'dadsfam_backups_offsite_list',
			nonce: CFG.nonce,
			refresh: 1
		}).done(function (res) {
			if (!res || !res.success) {
				return;
			}
			// The listing is known now. Paint it in where the page stands;
			// only fall back to reloading if the live picture is not there.
			if (window.DFBUI && typeof window.DFBUI.refresh === 'function') {
				window.DFBUI.refresh();
			} else {
				reloadSoon(300);
			}
		});
	}

	// Flip the whole status panel, not just the button. Without this the panel
	// still reads "protected" while a backup is plainly running, and the only
	// way to see the change was to reload the page by hand.
	function heroBusy(busy) {
		if (window.DFBUI && window.DFBUI.lock) { window.DFBUI.lock(!!busy); }
		var $b = $('#dfb-hero-start');
		if ($b.length) {
			$b.prop('disabled', busy);
			$b.find('span').last().text(busy ? (i18n.heroRunning || i18n.starting) : (i18n.heroStart || 'Back Up Now'));
		}

		var $hero = $('.dfb-hero');
		if ($hero.length === 0 || !busy) {
			return;
		}
		if (!$hero.data('dfb-was')) {
			$hero.data('dfb-was', {
				cls: $hero.attr('class'),
				badge: $hero.find('.dfb-hero-badge').text(),
				head: $hero.find('.dfb-hero-headline').text(),
				detail: $hero.find('.dfb-hero-detail').text()
			});
		}
		$hero.removeClass('is-safe is-warn is-risk').addClass('is-busy');
		$hero.find('.dfb-hero-badge').text(i18n.heroBusyBadge || 'Working');
		$hero.find('.dfb-hero-headline').text(i18n.heroBusyHead || 'Backing up your site now');
		$hero.find('.dfb-hero-detail').text(i18n.heroBusyDetail || '');
		$hero.find('.dfb-hero-icon').html('<span class="dashicons dashicons-update"></span>');

		// The guided panel is about getting set up, not about this run.
		$('.dfb-setup').addClass('dfb-hidden');

		if ($hero[0] && $hero[0].scrollIntoView) {
			$hero[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
		}
	}

	function heroRestore() {
		var $hero = $('.dfb-hero');
		var was = $hero.data('dfb-was');
		if (!was) {
			return;
		}
		$hero.attr('class', was.cls);
		$hero.find('.dfb-hero-badge').text(was.badge);
		$hero.find('.dfb-hero-headline').text(was.head);
		$hero.find('.dfb-hero-detail').text(was.detail);
		$('.dfb-setup').removeClass('dfb-hidden');
		$hero.removeData('dfb-was');
	}

	function cancelBackup() {
		sure(i18n.confirmCancel, function () {
		clearTimeout(backupTimer);
		post('dadsfam_backups_cancel_backup').always(function () {
			reloadSoon(400);
		});
		}.bind(this), { danger: true, yes: i18n.yesStop, no: i18n.keepGoing, title: i18n.titleStop });
	}

	/* ---------------------------------------------------------------- */
	/* Restore                                                          */
	/* ---------------------------------------------------------------- */

	function openRestoreModal(id, foreign, origin, components) {
		$('#dfb-restore-id').val(id);
		$('#dfb-restore-config').prop('checked', false);

		// components: array or comma-string of parts in this backup. Empty = show all.
		var present = [];
		if (Array.isArray(components)) { present = components; }
		else if (typeof components === 'string' && components.length) { present = components.split(','); }

		$('#dfb-restore-modal .dfb-restore-parts [data-comp]').each(function () {
			var comp = String($(this).data('comp'));
			var show = !present.length || present.indexOf(comp) !== -1;
			$(this).toggle(show);
			$(this).find('.dfb-rc').prop('checked', show).prop('disabled', !show);
		});

		var $modal = $('#dfb-restore-modal');
		var $banner = $('#dfb-clone-banner');
		if (foreign && origin) {
			var msg = (i18n.cloneBanner || '')
				.replace('{from}', origin)
				.replace('{to}', CFG.thisSite || window.location.origin);
			$banner.empty()
				.append($('<span class="dashicons dashicons-migrate"></span>'))
				.append(document.createTextNode(' ' + msg))
				.removeClass('dfb-hidden');
			$('#dfb-restore-title').text(i18n.cloneTitle || 'Clone onto this site');
			$('#dfb-restore-go').text(i18n.cloneGo || 'Clone onto this site');
			$modal.addClass('dfb-is-clone');
		} else {
			$banner.addClass('dfb-hidden').empty();
			$('#dfb-restore-title').text(i18n.restoreTitle || 'Restore backup');
			$('#dfb-restore-go').text(i18n.restoreGo || 'Restore now');
			$modal.removeClass('dfb-is-clone');
		}
		$modal.removeClass('dfb-hidden');
	}

	function closeRestoreModal() {
		$('#dfb-restore-modal').addClass('dfb-hidden');
	}

	function startRestore() {
		var id = $('#dfb-restore-id').val();
		var parts = {};
		var any = false;
		$('#dfb-restore-modal .dfb-restore-parts .dfb-rc').each(function () {
			var v = $(this).val();
			var on = $(this).is(':checked') && !$(this).is(':disabled');
			parts[v] = on ? 1 : 0;
			if (on) { any = true; }
		});
		var cfg = $('#dfb-restore-config').is(':checked');
		var rewrite = $('#dfb-restore-rewrite').is(':checked');

		if (!any) {
			say(i18n.restorePickOne);
			return;
		}
		var isClone = $('#dfb-restore-modal').hasClass('dfb-is-clone');
		sure(isClone ? (i18n.confirmClone || i18n.confirmRestore) : i18n.confirmRestore, function () {

		closeRestoreModal();
		$('#dfb-restore-progress').removeClass('dfb-hidden');
		setBar($('#dfb-restore-bar'), 2);
		$('#dfb-restore-status').text(i18n.starting);
		$('html, body').animate({ scrollTop: 0 }, 200);

		var payload = $.extend({
			id: id,
			overwrite_config: cfg ? 1 : 0,
			rewrite_urls: rewrite ? 1 : 0
		}, parts);

		var go = function () {
			post('dadsfam_backups_start_restore', payload)
				.done(function (res) {
					if (res && res.success) {
						rememberKey(res.data && res.data.key ? String(res.data.key) : '');
						pollRestore();
					} else {
						failRestore(res && res.data ? res.data.message : i18n.genericError);
					}
				})
				.fail(function () {
					failRestore(i18n.genericError);
				});
		};

		// 1.14.0: protect.js can take a safety copy (or mark an undo) first.
		var protect = window.DadsFamBackupsProtectApi;
		if (protect && typeof protect.beforeRestore === 'function') {
			protect.beforeRestore(payload, go, failRestore);
		} else {
			go();
		}
		}.bind(this), { danger: true, yes: isClone ? i18n.cloneGo : i18n.restoreGo, title: isClone ? i18n.cloneTitle : i18n.titleRestore });
	}

	function pollRestore() {
		if (window.DFBUI && window.DFBUI.pause) { window.DFBUI.pause(true); }
		post('dadsfam_backups_restore_tick', restoreKey ? { key: restoreKey } : {})
			.done(function (res) {
				restoreFailStreak = 0;
				if (!res || !res.success) {
					failRestore(res && res.data ? res.data.message : i18n.genericError);
					return;
				}
				var s = res.data || {};
				setBar($('#dfb-restore-bar'), s.progress);
				if (s.message) {
					$('#dfb-restore-status').text(s.message);
				}

				if (s.done) {
					forgetKey();
					if (s.error) {
						failRestore(s.message || i18n.genericError);
					} else if (s.signed_in === false && CFG.loginUrl) {
						// The restore put back the site's users, so this browser
						// is no longer signed in. Say so, then go to the login.
						setBar($('#dfb-restore-bar'), 100);
						$('#dfb-restore-status').text(i18n.restoreRelogin || s.message || i18n.done)
							.append(' ', $('<a class="button button-primary" />').attr('href', CFG.loginUrl).text(i18n.logInAgain || 'Log in'));
						setTimeout(function () { window.location.href = CFG.loginUrl; }, 8000);
					} else {
						setBar($('#dfb-restore-bar'), 100);
						$('#dfb-restore-status').text(s.message || i18n.done);
						reloadSoon(1800);
					}
					return;
				}
				restoreTimer = setTimeout(pollRestore, 500);
			})
			.fail(function () {
				restoreFailStreak++;
				if (restoreFailStreak >= 12) {
					failRestore(tr('stalledRestore', 'Restore stalled — the server may be hitting a memory or time limit. Open Help & tools → Activity to see why, then try again.'));
					return;
				}
				restoreTimer = setTimeout(pollRestore, POLL_MS * 2);
			});
	}

	function failRestore(message) {
		clearTimeout(restoreTimer);
		$('#dfb-restore-status').text(message || i18n.genericError);
		$('#dfb-restore-bar').addClass('dfb-bar-error');
	}

	function cancelRestore() {
		sure(i18n.confirmCancel, function () {
		clearTimeout(restoreTimer);
		forgetKey();
		post('dadsfam_backups_cancel_restore').always(function () {
			reloadSoon(400);
		});
		}.bind(this), { danger: true, yes: i18n.yesStop, no: i18n.keepGoing, title: i18n.titleStop });
	}

	/* ---------------------------------------------------------------- */
	/* Delete                                                           */
	/* ---------------------------------------------------------------- */

	function deleteBackup($btn) {
		sure(i18n.confirmDelete, function () {
		var id = $btn.data('id');
		$btn.prop('disabled', true);
		post('dadsfam_backups_delete_backup', { id: id })
			.done(function (res) {
				if (res && res.success) {
					$btn.closest('tr').fadeOut(250, function () {
						$(this).remove();
						if (!$('.dfb-table tbody tr').length) {
							window.location.reload();
						}
					});
				} else {
					$btn.prop('disabled', false);
					say(res && res.data ? res.data.message : i18n.genericError);
				}
			})
			.fail(function () {
				$btn.prop('disabled', false);
				say(i18n.genericError);
			});
		}.bind(this), { danger: true, yes: i18n.yesDelete, title: i18n.titleDelete });
	}

	/* ---------------------------------------------------------------- */
	/* Settings save                                                    */
	/* ---------------------------------------------------------------- */

	function gatherSettings() {
		var s = {};

		// Components (settings tab only).
		var $comp = $('input[name^="settings_components"]');
		if ($comp.length) {
			s.components = {};
			$comp.each(function () {
				s.components[$(this).data('comp')] = this.checked ? 1 : 0;
			});
		}

		// Schedule tab.
		if ($('#dfb-schedule-enabled').length) {
			s.schedule_enabled = $('#dfb-schedule-enabled').is(':checked') ? 1 : 0;
		}
		if ($('#dfb-schedule-freq').length) {
			s.schedule_freq = $('#dfb-schedule-freq').val();
		}
		if ($('#dfb-schedule-time').length) {
			s.schedule_time = $('#dfb-schedule-time').val();
		}
		if ($('#dfb-retention').length) {
			s.retention = $('#dfb-retention').val();
		}

		// Settings tab.
		if ($('#dfb-exclusions').length) {
			s.exclusions = $('#dfb-exclusions').val();
		}
		if ($('#dfb-email-enabled').length) {
			s.email_enabled = $('#dfb-email-enabled').is(':checked') ? 1 : 0;
		}
		if ($('#dfb-email-to').length) {
			s.email_to = $('#dfb-email-to').val();
		}
		if ($('#dfb-email-on').length) {
			s.email_on = $('#dfb-email-on').val();
		}
		if ($('#dfb-email-download-link').length) {
			s.email_download_link = $('#dfb-email-download-link').is(':checked') ? 1 : 0;
		}
		if ($('#dfb-dl-hours').length) {
			s.dl_link_hours = $('#dfb-dl-hours').val();
		}
		if ($('#dfb-dl-single').length) {
			s.dl_link_single_use = $('#dfb-dl-single').is(':checked') ? 1 : 0;
		}
		if ($('#dfb-tick-seconds').length) {
			s.tick_seconds = $('#dfb-tick-seconds').val();
		}
		if ($('#dfb-tick-files').length) {
			s.tick_files = $('#dfb-tick-files').val();
		}
		if ($('#dfb-tick-mb').length) {
			s.tick_bytes = (parseInt($('#dfb-tick-mb').val(), 10) || 25) * 1048576;
		}
		if ($('#dfb-db-batch').length) {
			s.db_batch = $('#dfb-db-batch').val();
		}

		// Any other field that names its setting (1.14.0 onwards).
		$('[data-dfb-setting]').each(function () {
			var key = String($(this).data('dfb-setting'));
			if (!key) { return; }
			s[key] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : $(this).val();
		});

		return s;
	}

	function saveSettings($btn) {
		var $status = $btn.siblings('.dfb-save-status').first();
		if (!$status.length) {
			$status = $btn.closest('.dfb-card').find('.dfb-save-status').first();
		}
		$btn.prop('disabled', true);
		$status.removeClass('is-ok is-bad').text(i18n.working);

		post('dadsfam_backups_save_settings', { settings: gatherSettings() })
			.done(function (res) {
				$btn.prop('disabled', false);
				if (res && res.success) {
					var msg = (res.data && res.data.message) ? res.data.message : i18n.done;
					if (res.data && res.data.next_run) {
						$('.dfb-next-run strong').text(res.data.next_run);
					}
					$status.addClass('is-ok').text(msg);
					setTimeout(function () {
						$status.text('');
					}, 4000);
				} else {
					$status.addClass('is-bad').text(res && res.data ? res.data.message : i18n.genericError);
				}
			})
			.fail(function () {
				$btn.prop('disabled', false);
				$status.addClass('is-bad').text(i18n.genericError);
			});
	}

	/* ---------------------------------------------------------------- */
	/* Log                                                              */
	/* ---------------------------------------------------------------- */

	function clearLog() {
		sure(i18n.confirmClear, function () {
		post('dadsfam_backups_clear_log').always(function () {
			reloadSoon(300);
		});
		}.bind(this), { danger: true, yes: i18n.yesClear });
	}

	/* ---------------------------------------------------------------- */
	/* Wire up                                                          */
	/* ---------------------------------------------------------------- */

	/* ---------------------------------------------------------------- */
	/* Import a backup (resumable chunked upload)                       */
	/* ---------------------------------------------------------------- */

	var importing = false;

	function setImportStatus(msg, cls) {
		var $s = $('#dfb-import-status');
		$s.removeClass('is-ok is-bad').text(msg || '');
		if (cls) { $s.addClass(cls); }
	}

	// A stable id for this exact file, so an interrupted upload can be picked
	// up again instead of starting from zero. Same file = same id, every time.
	function importIdFor(file) {
		var raw = file.name + '|' + file.size + '|' + (file.lastModified || 0);
		var h1 = 0x811c9dc5, h2 = 0x01000193;
		for (var i = 0; i < raw.length; i++) {
			h1 ^= raw.charCodeAt(i); h1 = (h1 * 0x01000193) >>> 0;
			h2 = ((h2 << 5) - h2 + raw.charCodeAt(i)) >>> 0;
		}
		return 'imp_' + h1.toString(36) + h2.toString(36) + '_' + (file.size % 100000);
	}

	function importBackup(file) {
		if (importing) { return; }
		if (!file) { setImportStatus(tr('impChoose', 'Please choose a backup file first.'), 'is-bad'); return; }
		// .enc is an encrypted off-site copy. It is a perfectly good backup —
		// the server unlocks it on arrival — so refusing it here was simply
		// telling people their own backup was not a backup.
		if (!/\.zip$/i.test(file.name) && !/\.zip\.enc$/i.test(file.name) && !/\.enc$/i.test(file.name)) {
			setImportStatus(tr('impWrongType', 'That is not a DadsFam backup — choose a .zip, or a .zip.enc if it came from encrypted off-site storage.'), 'is-bad');
			return;
		}

		importing = true;
		// Piece size is measured from the server's own limits (see
		// DadsFam_Backups_Import::max_chunk_bytes). Each request has to load the whole of
		// WordPress before it writes a byte, so fewer, larger pieces is what
		// makes a big upload quick - it is that overhead, not your connection,
		// that dominates. Hosts with tight limits quietly get smaller pieces.
		var CHUNK = parseInt(CFG.chunkBytes, 10) || (2 * 1024 * 1024);
		var MIN_CHUNK = 1024 * 1024;
		var SERVER_MAX = CHUNK;           // Never exceed what the host will accept.
		var MAX_TRIES = 6;                // Per piece, before giving up.
		var uploadId = importIdFor(file);
		var sent = 0;                     // Bytes confirmed stored on the server.
		var cancelled = false;

		// The server picks the piece size from its PHP limits alone, which says
		// nothing about the line the file has to travel down. On a slow uplink a
		// 16 MB piece can take minutes, and if the connection blips the whole
		// piece is sent again. So we aim each piece at roughly TARGET_MS on the
		// speed we actually measure: big pieces on a fast line (fewer round
		// trips), smaller ones on a poor line (less to redo after a drop).
		var TARGET_MS = 40000;            // Comfortable piece duration.
		var pieceStart = 0;
		var speedBps = 0;                 // Smoothed bytes/second.
		var startedAt = Date.now();

		function noteSpeed(bytes, ms) {
			if (ms < 250 || bytes <= 0) { return; }
			var bps = bytes / (ms / 1000);
			// Exponential smoothing so one odd piece does not swing the estimate.
			speedBps = speedBps ? (speedBps * 0.6 + bps * 0.4) : bps;
		}

		function retune(ms) {
			if (!speedBps) { return; }
			var ideal = speedBps * (TARGET_MS / 1000);
			// Move a third of the way toward the ideal, so it settles rather
			// than oscillating on a connection that varies.
			var next = CHUNK + (ideal - CHUNK) / 3;
			next = Math.max(MIN_CHUNK, Math.min(SERVER_MAX, next));
			CHUNK = Math.floor(next / 262144) * 262144 || MIN_CHUNK;
		}

		function human(bytes) {
			if (bytes >= 1073741824) { return (bytes / 1073741824).toFixed(1) + ' GB'; }
			if (bytes >= 1048576) { return (bytes / 1048576).toFixed(1) + ' MB'; }
			if (bytes >= 1024) { return Math.round(bytes / 1024) + ' KB'; }
			return bytes + ' B';
		}

		function eta() {
			if (!speedBps || sent >= file.size) { return ''; }
			var secs = Math.round((file.size - sent) / speedBps);
			if (secs < 45) { return 'under a minute left'; }
			if (secs < 5400) {
				var m = Math.round(secs / 60);
				return 'about ' + m + ' minute' + (1 === m ? '' : 's') + ' left';
			}
			var h = (secs / 3600).toFixed(1);
			return 'about ' + h + ' hours left';
		}

		$('#dfb-import-start').prop('disabled', true);
		$('#dfb-import-progress').removeClass('dfb-hidden');
		$('#dfb-import-live').removeClass('dfb-hidden');
		setBar($('#dfb-import-bar'), 0);
		setImportStatus(tr('impChecking', 'Checking for an earlier upload…'));

		// Closing the tab mid-upload is the single most common way people lose
		// an hour's work, and they do it because nothing told them not to.
		$(window).on('beforeunload.dfbimport', function () {
			if (importing) { return tr('impLeave', 'Your backup is still uploading. Leave now and it pauses — you can carry on later, but it will not finish on its own.'); }
		});

		function endLive() {
			$(window).off('beforeunload.dfbimport');
			$('#dfb-import-live').addClass('dfb-hidden');
		}

		function pct() { return Math.min(100, Math.round((sent / Math.max(1, file.size)) * 100)); }

		function paint(prefix) {
			setBar($('#dfb-import-bar'), pct());

			// A bare percentage tells you nothing about whether it is moving.
			// Sizes, speed and a time estimate are what stop people giving up
			// on an upload that is working perfectly well.
			var bits = [ pct() + '%' ];
			bits.push(human(sent) + ' of ' + human(file.size));
			if (speedBps) { bits.push(human(speedBps) + '/s'); }
			var left = eta();
			if (left) { bits.push(left); }

			setImportStatus((prefix || 'Uploading…') + ' ' + bits.join(' · '));
		}

		// Stop, but KEEP what is already uploaded so it can carry on later.
		function pause(msg) {
			importing = false;
			endLive();
			$('#dfb-import-start').prop('disabled', false);
			setImportStatus(
				tr('impPaused', '{msg} {pct}% is safely on the server — choose the same file and press Upload again to carry on from here.', { msg: msg || tr('impInterrupted', 'Upload interrupted.'), pct: pct() }),
				'is-bad'
			);
		}

		// Give up completely and throw away the part file.
		function fail(msg) {
			importing = false;
			endLive();
			$('#dfb-import-start').prop('disabled', false);
			setImportStatus(msg || tr('impFailed', 'Upload failed.'), 'is-bad');
			$.post(CFG.ajaxurl, { action: 'dadsfam_backups_import_abort', nonce: CFG.nonce, upload_id: uploadId });
		}

		function finalize() {
			setImportStatus(tr('impImporting', 'Checking and importing…'));
			post('dadsfam_backups_import_finalize', { upload_id: uploadId })
				.done(function (res) {
					importing = false;
					endLive();
					$('#dfb-import-start').prop('disabled', false);
					if (!res || !res.success) {
						setImportStatus(res && res.data ? res.data.message : tr('impImportFailed', 'Import failed.'), 'is-bad');
						return;
					}
					setBar($('#dfb-import-bar'), 100);
					if (res.data && res.data.foreign) {
						var cloneOrigin = res.data.origin || '';
						var ready = (i18n.cloneReady || 'Uploaded — ready to clone {from}:').replace('{from}', cloneOrigin);
						$('#dfb-import-status').removeClass('is-bad').addClass('is-ok').empty()
							.append(document.createTextNode(ready + ' '))
							.append(
								$('<button type="button" class="dfb-btn dfb-btn-primary dfb-btn-small dfb-clone-now"></button>')
									.append($('<span class="dashicons dashicons-migrate"></span>'))
									.append(document.createTextNode(' ' + (i18n.cloneNow || 'Clone onto this site now')))
									.attr('data-id', res.data.id)
									.attr('data-has-db', res.data.has_db ? '1' : '0')
									.attr('data-origin', cloneOrigin)
							);
					} else {
						setImportStatus((res.data && res.data.message) ? res.data.message : 'Imported.', 'is-ok');
						setTimeout(function () { window.location.reload(); }, 1600);
					}
				})
				.fail(function () { pause(tr('impNoFinish', 'Could not finish the import.')); });
		}

		function sendFrom(offset, tries) {
			if (cancelled) { return; }
			if (offset >= file.size) { finalize(); return; }

			var blob = file.slice(offset, Math.min(offset + CHUNK, file.size));
			var fd = new FormData();
			fd.append('action', 'dadsfam_backups_import_chunk');
			fd.append('nonce', CFG.nonce);
			fd.append('upload_id', uploadId);
			// The server addresses pieces by offset; index is only a legacy
			// fallback for older callers, where all it decides is "start a new
			// file" versus "append". Deriving it from a piece size that changes
			// (on a 413, or as the size adapts) could make a mid-upload piece
			// look like piece zero and truncate the file. Send the fact itself.
			fd.append('index', 0 === offset ? 0 : 1);
			fd.append('offset', offset);
			fd.append('total', Math.max(1, Math.ceil(file.size / CHUNK)));
			fd.append('chunk', blob);

			pieceStart = Date.now();
			$.ajax({ url: CFG.ajaxurl, method: 'POST', data: fd, processData: false, contentType: false, timeout: 300000 })
				.done(function (res) {
					if (res && res.success && res.data && typeof res.data.received !== 'undefined') {
						var took = Date.now() - pieceStart;
						noteSpeed(blob.size, took);
						retune(took);
						sent = parseInt(res.data.received, 10) || (offset + blob.size);
						paint('Uploading…');
						sendFrom(sent, 0);
						return;
					}
					// Server knows better than we do where we are: re-sync.
					if (res && !res.success && res.data && res.data.have !== null && typeof res.data.have !== 'undefined') {
						sent = parseInt(res.data.have, 10) || 0;
						paint('Re-syncing…');
						sendFrom(sent, 0);
						return;
					}
					fail(res && res.data ? res.data.message : tr('impFailed', 'Upload failed.'));
				})
				.fail(function (xhr) {
					// Some servers (LiteSpeed, ModSecurity and similar) refuse
					// large requests regardless of the PHP settings. If a piece
					// comes back refused, halve it and carry on instead of
					// failing the whole upload.
					if (xhr && (xhr.status === 413 || xhr.status === 400) && CHUNK > MIN_CHUNK) {
						CHUNK = Math.max(MIN_CHUNK, Math.floor(CHUNK / 2));
						setImportStatus(tr('impAdjust', 'Adjusting piece size for this server — continuing from {pct}%…', { pct: pct() }));
						setTimeout(function () { if (!cancelled) { sendFrom(sent, tries || 0); } }, 500);
						return;
					}

					// A dropped connection is not a lost upload any more. Wait,
					// then ask the server how far it actually got and continue.
					var attempt = (tries || 0) + 1;
					if (attempt > MAX_TRIES) {
						pause(tr('impDropped', 'Your connection dropped repeatedly.'));
						return;
					}
					var wait = Math.min(30, Math.pow(2, attempt)) * 1000;
					setImportStatus(
						tr('impRetry', 'Connection hiccup at {pct}% — retrying in {wait}s (attempt {attempt} of {max})…', { pct: pct(), wait: wait / 1000, attempt: attempt, max: MAX_TRIES })
					);
					setTimeout(function () {
						if (cancelled) { return; }
						post('dadsfam_backups_import_status', { upload_id: uploadId })
							.done(function (r) {
								var have = (r && r.success && r.data) ? (parseInt(r.data.received, 10) || 0) : sent;
								sent = have;
								sendFrom(have, attempt);
							})
							.fail(function () { sendFrom(offset, attempt); });
					}, wait);
				});
		}

		// Ask first: is part of this file already here from a previous attempt?
		post('dadsfam_backups_import_status', { upload_id: uploadId })
			.done(function (r) {
				var have = (r && r.success && r.data) ? (parseInt(r.data.received, 10) || 0) : 0;
				if (have > file.size) { have = 0; }
				sent = have;
				if (have > 0) {
					paint(tr('impResume', 'Carrying on from where it stopped —'));
				} else {
					paint('Uploading…');
				}
				sendFrom(have, 0);
			})
			.fail(function () { sent = 0; paint('Uploading…'); sendFrom(0, 0); });
	}

	$(function () {
		$(document).on('click', '#dfb-start', startBackup);
		// The big button in the status panel runs the same backup as the one
		// in the card below, with whatever is currently ticked.
		$(document).on('click', '#dfb-hero-start', startBackup);
		$(document).on('click', '#dfb-setup-start', startBackup);
		consoleStart();
		warmOffsite();
		$(document).on('click', '#dfb-cancel', cancelBackup);
		// The status round has a newer figure than this page's own bar: take it.
		$(document).on('dfb:backup-progress', function (e, b) {
			backupBar(b);
		});

		$(document).on('click', '.dfb-restore-open', function () {
			var $b = $(this);
			openRestoreModal(
				$b.data('id'),
				$b.data('foreign') === 1 || $b.data('foreign') === '1',
				$b.data('origin') || '',
				$b.data('components') || ''
			);
		});
		$(document).on('click', '.dfb-clone-now', function () {
			var $b = $(this);
			openRestoreModal($b.data('id'), true, $b.data('origin') || '', $b.data('components') || '');
		});
		$(document).on('click', '#dfb-restore-close, .dfb-modal-backdrop', closeRestoreModal);
		$(document).on('click', '#dfb-restore-go', startRestore);
		$(document).on('click', '#dfb-restore-cancel', cancelRestore);

		$(document).on('click', '.dfb-delete', function () {
			deleteBackup($(this));
		});

		$(document).on('click', '.dfb-verify', function () {
			verifyBackup($(this));
		});

		$(document).on('click', '#dfb-test-email', function () {
			testEmail($(this));
		});

		$(document).on('click', '.dfb-save-settings', function () {
			saveSettings($(this));
		});

		$(document).on('click', '#dfb-clear-log', clearLog);

		$(document).on('click', '#dfb-import-start', function () {
			var f = $('#dfb-import-file')[0];
			importBackup(f && f.files ? f.files[0] : null);
		});

		$(document).on('click', '#dfb-scan-server', function () {
			var $btn = $(this);
			$btn.prop('disabled', true);
			$('#dfb-scan-status').removeClass('is-bad is-ok').text(i18n.scanning || 'Scanning the server…');
			post('dadsfam_backups_scan_server')
				.done(function (res) {
					$btn.prop('disabled', false);
					if (res && res.success) {
						var found = (res.data && res.data.found) ? res.data.found : 0;
						$('#dfb-scan-status').addClass(found ? 'is-ok' : '').text((res.data && res.data.message) ? res.data.message : '');
						if (found) { setTimeout(function () { window.location.reload(); }, 1500); }
					} else {
						$('#dfb-scan-status').addClass('is-bad').text((res && res.data && res.data.message) ? res.data.message : (i18n.genericError || 'Something went wrong.'));
					}
				})
				.fail(function () {
					$btn.prop('disabled', false);
					$('#dfb-scan-status').addClass('is-bad').text(i18n.genericError || 'Something went wrong.');
				});
		});

		// Resume a backup that is already running (e.g. a scheduled one, or after navigating away).
		if (CFG.backupRunning && $('#dfb-bar').length) {
			if (CFG.backupStatus) {
				backupShow(CFG.backupStatus.progress);
				if (CFG.backupStatus.message) {
					$('#dfb-status').text(CFG.backupStatus.message);
				}
			}
			pollBackup();
		}

		// Resume an in-progress restore.
		if (CFG.restoreRunning && $('#dfb-restore-bar').length) {
			restoreKey = recallKey();
			if (CFG.restoreStatus) {
				setBar($('#dfb-restore-bar'), CFG.restoreStatus.progress);
				if (CFG.restoreStatus.message) {
					$('#dfb-restore-status').text(CFG.restoreStatus.message);
				}
			}
			pollRestore();
		}
	});

	/* ── Server space card (1.13.0) ──────────────────────────────────────────
	 * Scan first so the button says what it will do; clean; then repaint the
	 * tiles from the server's own figures rather than guessing. */
	function human(n) {
		if (n < 1024) { return n + ' B'; }
		var u = ['KB', 'MB', 'GB', 'TB'], i = -1;
		do { n /= 1024; i++; } while (n >= 1024 && i < u.length - 1);
		return n.toFixed(n >= 10 || i === 0 ? 0 : 1) + ' ' + u[i];
	}
	function paintSpace(r) {
		if (!r) { return; }
		var tidy = r.removable.count === 0 && r.recoverable === 0;
		$('#dfb-space-backups').text(r.backups.human);
		$('#dfb-space-removable').text(r.removable.human);
		$('#dfb-space-inuse').text(r.in_use.human);
		$('#dfb-space-removable-label').text(r.removable.count === 1 ? tr('spLeftover1', '1 leftover you can clear') : tr('spLeftoverN', '{n} leftovers you can clear', { n: r.removable.count }));
		$('#dfb-space-inuse-label').text(r.in_use.count === 1 ? tr('spInUse1', '1 working file in use right now') : tr('spInUseN', '{n} working files in use right now', { n: r.in_use.count }));
		$('#dfb-space-verdict').toggleClass('is-tidy', tidy).toggleClass('is-messy', !tidy).text(tidy ? tr('spTidy', '✓ All tidy') : tr('spMessy', 'Leftovers found'));
		$('#dfb-space-tiles .dfb-space-tile').eq(1).toggleClass('is-warn', r.removable.count > 0);
		var $btn = $('#dfb-space-clean');
		$btn.prop('disabled', tidy)
			.toggleClass('dfb-btn-primary', !tidy).toggleClass('dfb-btn-secondary', tidy)
			.html('<span class="dashicons dashicons-trash"></span> ' + (tidy ? tr('spNothing', 'Nothing to clean up') : tr('spClear', 'Clear {size} of leftovers now', { size: r.removable.human })));
		var $list = $('#dfb-space-list');
		if ($list.length) {
			$list.empty();
			$.each(r.items || [], function (_, it) {
				var cls = it.recover ? 'is-recover' : (it.removable ? 'is-removable' : 'is-kept');
				var ico = it.recover ? '↩' : (it.removable ? '🗑' : '🔒');
				var meta = it.human + (it.age ? ' · last touched ' + it.age + ' ago' : '') + (it.why ? ' · ' + it.why : '');
				$list.append($('<li>').addClass(cls)
					.append($('<span class="dfb-space-list__icon" aria-hidden="true">').text(ico))
					.append($('<span class="dfb-space-list__what">').append($('<strong>').text(it.label)).append(' ').append($('<code>').text(it.name)))
					.append($('<span class="dfb-space-list__meta">').text(meta)));
			});
			$('#dfb-space-details').toggle((r.items || []).length > 0);
		}
	}
	$(document).on('click', '#dfb-space-rescan', function () {
		var $b = $(this), $msg = $('#dfb-space-msg');
		$b.prop('disabled', true); $msg.text(tr('spChecking', 'Checking…')).attr('class', 'dfb-space-msg is-busy');
		post('dadsfam_backups_space_scan').done(function (res) {
			if (res && res.success) { paintSpace(res.data); $msg.text('Up to date.').attr('class', 'dfb-space-msg is-ok'); }
			else { $msg.text(tr('spNoCheck', 'Could not check. Try again.')).attr('class', 'dfb-space-msg is-err'); }
		}).fail(function () { $msg.text(tr('spNoServer', 'Could not reach the server.')).attr('class', 'dfb-space-msg is-err'); })
		  .always(function () { $b.prop('disabled', false); });
	});
	$(document).on('click', '#dfb-space-clean', function () {
		var $b = $(this), $msg = $('#dfb-space-msg'), label = $b.html();
		$b.prop('disabled', true).html('<span class="dashicons dashicons-update dfb-spin"></span> ' + tr('spClearing', 'Clearing…'));
		$msg.text('').attr('class', 'dfb-space-msg');
		post('dadsfam_backups_space_clean').done(function (res) {
			if (res && res.success) {
				paintSpace(res.data.report);
				$msg.text(res.data.message).attr('class', 'dfb-space-msg is-ok');
			} else {
				$b.prop('disabled', false).html(label);
				$msg.text((res && res.data && res.data.message) || tr('spCleanFailed', 'Clean-up failed.')).attr('class', 'dfb-space-msg is-err');
			}
		}).fail(function () {
			$b.prop('disabled', false).html(label);
			$msg.text(tr('spNoServerSafe', 'Could not reach the server. Nothing was changed.')).attr('class', 'dfb-space-msg is-err');
		});
	});

	/* ── Settings helpers (1.13.0): find a setting, recommended chips, unsaved bar ── */
	$(function () {
		var $find = $('#dfb-find-input');
		if ($find.length) {
			var $rows = $('.dfb-field, .dfb-field-toggle, .dfb-set');
			$rows.each(function () { this.setAttribute('data-dfb-text', $(this).text().toLowerCase().replace(/\s+/g, ' ')); });
			var run = function () {
				var q = ($find.val() || '').toLowerCase().trim();
				if (!q) {
					$rows.show(); $('.dfb-card, details.dfb-advanced').show(); $('details.dfb-advanced').prop('open', false);
					$('#dfb-find-empty').prop('hidden', true); return;
				}
				var words = q.split(/\s+/), shown = 0;
				$rows.each(function () {
					var t = this.getAttribute('data-dfb-text') || '';
					var ok = words.every(function (w) { return t.indexOf(w) !== -1; });
					$(this).toggle(ok); if (ok) { shown++; }
				});
				$('.dfb-card, details.dfb-advanced').each(function () {
					if ($(this).is('#dfb-save-bar')) { return; }
					// A container hidden by the previous search, or a collapsed
					// <details>, hides its rows — so :visible would lie. Show and
					// open it first, measure, then decide.
					$(this).show();
					if ($(this).is('details')) { this.open = true; }
					var any = $(this).find('.dfb-field:visible, .dfb-field-toggle:visible, .dfb-set:visible').length > 0;
					$(this).toggle(any);
					if ($(this).is('details')) { this.open = any; }
				});
				$('#dfb-find-empty').prop('hidden', shown > 0);
			};
			$find.on('input', run).on('keydown', function (e) { if (e.key === 'Escape') { $find.val(''); run(); } });
		}

		$(document).on('click', '.dfb-rec', function () {
			var $i = $('#' + $(this).data('target'));
			if (!$i.length) { return; }
			$i.val($(this).data('value')).trigger('change').addClass('dfb-flash');
			setTimeout(function () { $i.removeClass('dfb-flash'); }, 700);
		});

		var $bar = $('#dfb-save-bar');
		if ($bar.length) {
			var dirty = false, idle = $('#dfb-save-hint').text();
			$(document).on('change input', '.dfb-wrap input, .dfb-wrap select, .dfb-wrap textarea', function (e) {
				if (dirty || e.target.id === 'dfb-find-input') { return; }
				dirty = true;
				$bar.addClass('is-dirty');
				$('#dfb-save-hint').text('● ' + (i18n.unsaved || 'You have unsaved changes'));
				window.onbeforeunload = function () { return true; };
			});
			$(document).on('click', '.dfb-save-settings', function () {
				dirty = false; $bar.removeClass('is-dirty'); $('#dfb-save-hint').text(idle); window.onbeforeunload = null;
			});
		}
	});
})(jQuery);
