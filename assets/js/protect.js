/**
 * DadsFam Backups 1.14.0 — restore preview, safety copies and undo, pins and
 * notes, other plugins' backups, the privacy check and the weekly report.
 *
 * Loaded after admin.js on the plugin's own screen. admin.js calls
 * window.DadsFamBackupsProtectApi.beforeRestore() just before it starts a
 * restore; everything else here hangs off its own buttons.
 */
(function ($) {
	'use strict';

	var BASE = window.DadsFamBackups || {};
	var CFG = window.DadsFamBackupsProtect || {};
	var T = CFG.i18n || {};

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

	var state = { id: '', undo: false, previewTimer: null, previewXhr: null };

	function post(action, data) {
		data = data || {};
		data.action = action;
		data.nonce = BASE.nonce;
		return $.post(BASE.ajaxurl || window.ajaxurl, data);
	}

	function msgOf(res, fallback) {
		return (res && res.data && res.data.message) ? res.data.message : (fallback || T.genericError);
	}

	function esc(s) {
		return $('<div/>').text(s == null ? '' : String(s)).html();
	}

	function setBar(pct) {
		pct = Math.max(0, Math.min(100, parseInt(pct, 10) || 0));
		$('#dfb-restore-bar').css('width', pct + '%').attr('aria-valuenow', pct);
	}

	/* ---------------------------------------------------------------- */
	/* Restore dialog: preview                                          */
	/* ---------------------------------------------------------------- */

	function chosenParts() {
		var parts = {};
		$('#dfb-restore-modal .dfb-restore-parts .dfb-rc').each(function () {
			parts[$(this).val()] = ($(this).is(':checked') && !$(this).is(':disabled')) ? 1 : 0;
		});
		return parts;
	}

	function renderPreview(d) {
		var $box = $('#dfb-impact');
		var html = '';
		var tone = d.tone || 'info';

		if (d.lost && d.lost.length) {
			html += '<div class="dfb-impact-chips">';
			$.each(d.lost, function (i, item) {
				html += '<span class="dfb-impact-chip"><b>' + esc(Number(item.count).toLocaleString()) + '</b> ' + esc(item.label) + '</span>';
			});
			html += '</div>';
		}
		$.each(d.lines || [], function (i, line) {
			html += '<p>' + esc(line) + '</p>';
		});

		var wantSafety = $('#dfb-restore-safety').is(':checked') && !state.undo;
		if (wantSafety && d.safety && d.safety.ok === false && d.safety.message) {
			html += '<p class="dfb-impact-space">' + esc(d.safety.message) + '</p>';
		}

		$box.removeClass('dfb-hidden dfb-impact-info dfb-impact-warn dfb-impact-risk dfb-impact-loading')
			.addClass('dfb-impact-' + tone)
			.html(html);
	}

	function loadPreview() {
		var $box = $('#dfb-impact');
		if (!$box.length || !state.id) { return; }
		if (state.previewXhr && state.previewXhr.abort) { state.previewXhr.abort(); }

		$box.removeClass('dfb-hidden dfb-impact-warn dfb-impact-risk').addClass('dfb-impact-info dfb-impact-loading')
			.html('<p>' + esc(T.checking) + '</p>');

		state.previewXhr = post('dadsfam_backups_restore_preview', $.extend({ id: state.id }, chosenParts()))
			.done(function (res) {
				if (res && res.success && res.data) {
					renderPreview(res.data);
				} else {
					$box.removeClass('dfb-impact-loading').html('<p>' + esc(msgOf(res, T.previewFailed)) + '</p>');
				}
			})
			.fail(function (xhr, status) {
				if (status === 'abort') { return; }
				$box.removeClass('dfb-impact-loading').html('<p>' + esc(T.previewFailed) + '</p>');
			});
	}

	function schedulePreview() {
		clearTimeout(state.previewTimer);
		state.previewTimer = setTimeout(loadPreview, 250);
	}

	function onRestoreOpen() {
		var $b = $(this);
		state.id = String($b.data('id') || '');
		state.undo = String($b.data('undo') || '') === '1';

		var $row = $('#dfb-restore-safety-row');
		if (state.undo) {
			$row.addClass('dfb-hidden');
			$('#dfb-restore-safety').prop('checked', false);
			$('#dfb-restore-title').text(T.undoTitle);
			$('#dfb-restore-go').text(T.undoGo);
		} else {
			$row.removeClass('dfb-hidden');
			$('#dfb-restore-safety').prop('checked', true);
		}
		loadPreview();
	}

	/* ---------------------------------------------------------------- */
	/* Restore dialog: safety copy, then the restore                    */
	/* ---------------------------------------------------------------- */

	function pollSafety(go, fail, streak) {
		post('dadsfam_backups_tick')
			.done(function (res) {
				if (!res || !res.success) {
					fail(msgOf(res) + ' ' + T.safetyFailed);
					return;
				}
				var s = res.data || {};
				setBar(s.progress);
				$('#dfb-restore-status').text(String(T.safetyProgress || '').replace('{pct}', parseInt(s.progress, 10) || 0));
				if (s.done) {
					if (s.error) {
						fail((s.message || T.genericError) + ' ' + T.safetyFailed);
						return;
					}
					$('#dfb-restore-status').text(T.safetyDone);
					setBar(0);
					go();
					return;
				}
				setTimeout(function () { pollSafety(go, fail, 0); }, POLL_MS);
			})
			.fail(function () {
				streak = (streak || 0) + 1;
				if (streak >= 12) {
					fail(T.safetyFailed);
					return;
				}
				setTimeout(function () { pollSafety(go, fail, streak); }, POLL_MS * 2);
			});
	}

	function beforeRestore(payload, go, fail) {
		if (state.undo && payload && payload.id === state.id) {
			// Putting a safety copy back: stop offering it, then restore.
			post('dadsfam_backups_safety_used', { id: payload.id }).always(go);
			return;
		}
		var wanted = $('#dfb-restore-safety').is(':checked') && !$('#dfb-restore-safety-row').hasClass('dfb-hidden');
		if (!wanted) {
			go();
			return;
		}

		$('#dfb-restore-status').text(T.safetyStarting);
		setBar(1);
		var data = { id: payload.id };
		$.each(['database', 'plugins', 'themes', 'uploads', 'content', 'core'], function (i, c) {
			data[c] = payload[c] ? 1 : 0;
		});
		post('dadsfam_backups_safety_start', data)
			.done(function (res) {
				if (res && res.success) {
					pollSafety(go, fail, 0);
				} else {
					fail(msgOf(res) + ' ' + T.safetyFailed);
				}
			})
			.fail(function () {
				fail(T.safetyFailed);
			});
	}

	window.DadsFamBackupsProtectApi = { beforeRestore: beforeRestore };

	/* ---------------------------------------------------------------- */
	/* Pins and notes                                                   */
	/* ---------------------------------------------------------------- */

	function togglePin() {
		var $b = $(this);
		var next = !$b.hasClass('is-pinned');
		$b.prop('disabled', true);
		post('dadsfam_backups_backup_update', { id: $b.data('id'), pinned: next ? 1 : 0 })
			.done(function (res) {
				if (res && res.success) {
					var on = !!(res.data && res.data.pinned);
					$b.toggleClass('is-pinned', on).attr('aria-pressed', on ? 'true' : 'false').attr('title', on ? T.unpin : T.pin);
				} else {
					say(msgOf(res));
				}
			})
			.fail(function () { say(T.genericError); })
			.always(function () { $b.prop('disabled', false); });
	}

	function closeEditor($row) {
		$row.find('.dfb-note-editor').remove();
	}

	function openNoteEditor() {
		var $b = $(this);
		var id = String($b.data('id'));
		var $row = $b.closest('tr');
		var $note = $row.find('.dfb-note[data-id="' + id + '"]');
		if ($row.find('.dfb-note-editor').length) {
			$row.find('.dfb-note-editor input').trigger('focus');
			return;
		}
		var $ed = $('<span class="dfb-note-editor"><input type="text" maxlength="120" /><button type="button" class="dfb-btn dfb-btn-primary dfb-btn-small dfb-note-save"></button><button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small dfb-note-cancel">&times;</button></span>');
		$ed.find('input').val($b.attr('data-note') || '').attr('placeholder', T.notePrompt).attr('aria-label', T.notePrompt);
		$ed.find('.dfb-note-save').text(T.noteAdd);
		$note.after($ed);
		$ed.find('input').trigger('focus');

		var save = function () {
			var val = $ed.find('input').val();
			$ed.find('button, input').prop('disabled', true);
			$ed.find('.dfb-note-save').text(T.saving);
			post('dadsfam_backups_backup_update', { id: id, note: val })
				.done(function (res) {
					if (res && res.success) {
						var n = (res.data && res.data.note) ? res.data.note : '';
						$note.text(n).toggleClass('dfb-hidden', n === '');
						$b.attr('data-note', n);
						closeEditor($row);
					} else {
						say(msgOf(res));
						$ed.find('button, input').prop('disabled', false);
						$ed.find('.dfb-note-save').text(T.noteAdd);
					}
				})
				.fail(function () {
					say(T.genericError);
					$ed.find('button, input').prop('disabled', false);
					$ed.find('.dfb-note-save').text(T.noteAdd);
				});
		};
		$ed.on('click', '.dfb-note-save', save);
		$ed.on('click', '.dfb-note-cancel', function () { closeEditor($row); });
		$ed.on('keydown', 'input', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); save(); }
			if (e.key === 'Escape') { e.preventDefault(); closeEditor($row); }
		});
	}

	/* ---------------------------------------------------------------- */
	/* Other plugins' backups (dashboard)                               */
	/* ---------------------------------------------------------------- */

	function renderForeign(found) {
		var $box = $('#dfb-foreign');
		if (!found || !found.length) {
			$box.addClass('dfb-hidden').empty();
			return;
		}
		var paths = [];
		var items = '';
		$.each(found, function (i, f) {
			paths.push(f.path);
			items += '<li><strong>' + esc(f.label) + '</strong> <code>' + esc(f.path) + '</code> <span class="dfb-foreign-size">' + (f.partial ? esc(T.foreignAtLeast) + ' ' : '') + esc(f.human) + '</span></li>';
		});
		$box.html(
			'<div class="dfb-card dfb-foreign-card">' +
				'<h2><span class="dashicons dashicons-archive" aria-hidden="true"></span> ' + esc(T.foreignTitle) + '</h2>' +
				'<p class="dfb-muted">' + esc(T.foreignBody) + '</p>' +
				'<ul class="dfb-foreign-list">' + items + '</ul>' +
				'<p class="dfb-foreign-actions">' +
					'<button type="button" class="dfb-btn dfb-btn-primary dfb-foreign-skip">' + esc(T.foreignSkip) + '</button> ' +
					'<button type="button" class="dfb-btn dfb-btn-ghost dfb-foreign-keep">' + esc(T.foreignKeep) + '</button> ' +
					'<span class="dfb-foreign-status" aria-live="polite"></span>' +
				'</p>' +
			'</div>'
		).removeClass('dfb-hidden').data('paths', paths);
	}

	function foreignAction(action) {
		var $box = $('#dfb-foreign');
		var paths = $box.data('paths') || [];
		$box.find('button').prop('disabled', true);
		post(action, { paths: paths })
			.done(function (res) {
				if (res && res.success) {
					$box.find('.dfb-foreign-card').addClass('is-done').html('<p class="dfb-foreign-done"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' + esc(msgOf(res, '')) + '</p>');
				} else {
					$box.find('button').prop('disabled', false);
					$box.find('.dfb-foreign-status').text(msgOf(res));
				}
			})
			.fail(function () {
				$box.find('button').prop('disabled', false);
				$box.find('.dfb-foreign-status').text(T.genericError);
			});
	}

	/* ---------------------------------------------------------------- */
	/* Privacy check, copy buttons, weekly report                       */
	/* ---------------------------------------------------------------- */

	function runPrivacy() {
		var $b = $(this);
		var $scope = $b.closest('.dfb-card');
		var $status = $scope.find('.dfb-privacy-status');
		$b.prop('disabled', true);
		$status.text(T.privacyRun);
		post('dadsfam_backups_privacy_check')
			.done(function (res) {
				if (!res || !res.success) {
					$status.text(msgOf(res));
					return;
				}
				var r = res.data || {};
				$status.text(r.detail || '');
				$scope.find('.dfb-privacy-line').attr('class', 'dfb-privacy-line dfb-privacy-' + (r.status || 'unknown'));
				var $fix = $scope.find('.dfb-privacy-fix');
				if (r.status === 'exposed' && r.fix) {
					$fix.html('<p>' + esc(r.fix.text) + '</p><div class="dfb-snippet"><code>' + esc(r.fix.snippet) + '</code><button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-copy">' + esc(T.copy) + '</button></div>').removeClass('dfb-hidden');
					$fix.find('.dfb-copy').attr('data-copy', r.fix.snippet);
				} else {
					$fix.addClass('dfb-hidden').empty();
					if (r.status === 'private' && $scope.hasClass('dfb-privacy-alert')) {
						$scope.removeClass('dfb-privacy-alert').addClass('dfb-privacy-ok').html('<p><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' + esc(r.detail) + '</p>');
					}
				}
			})
			.fail(function () { $status.text(T.genericError); })
			.always(function () { $b.prop('disabled', false); });
	}

	function copyText() {
		var $b = $(this);
		var text = String($b.attr('data-copy') || $b.siblings('code').text() || '');
		var done = function () {
			var old = T.copy;
			$b.text(T.copied);
			setTimeout(function () { $b.text(old); }, 1600);
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () {});
			return;
		}
		var $t = $('<textarea readonly class="screen-reader-text"></textarea>').val(text).appendTo('body');
		$t[0].select();
		try { document.execCommand('copy'); done(); } catch (e) { /* nothing to do */ }
		$t.remove();
	}

	function weeklyTest() {
		var $b = $(this);
		var $s = $b.siblings('.dfb-weekly-status');
		$b.prop('disabled', true);
		$s.text(T.sending);
		post('dadsfam_backups_weekly_test')
			.done(function (res) { $s.text(msgOf(res, '')); })
			.fail(function () { $s.text(T.genericError); })
			.always(function () { $b.prop('disabled', false); });
	}

	/* ---------------------------------------------------------------- */
	/* Boot                                                             */
	/* ---------------------------------------------------------------- */

	$(function () {
		$(document).on('click', '.dfb-restore-open', onRestoreOpen);
		$(document).on('change', '#dfb-restore-modal .dfb-rc', schedulePreview);
		$(document).on('change', '#dfb-restore-safety', schedulePreview);

		$(document).on('click', '.dfb-pin', togglePin);
		$(document).on('click', '.dfb-note-edit', openNoteEditor);

		$(document).on('click', '.dfb-foreign-skip', function () { foreignAction('dadsfam_backups_foreign_exclude'); });
		$(document).on('click', '.dfb-foreign-keep', function () { foreignAction('dadsfam_backups_foreign_dismiss'); });

		$(document).on('click', '.dfb-privacy-run', runPrivacy);
		$(document).on('click', '.dfb-copy', copyText);
		$(document).on('click', '.dfb-weekly-test', weeklyTest);

		if ($('#dfb-foreign').length) {
			post('dadsfam_backups_foreign_scan').done(function (res) {
				if (res && res.success && res.data) {
					renderForeign(res.data.found);
				}
			});
		}

		if (CFG.autoUndo) {
			var $u = $('.dfb-undo-open').first();
			if ($u.length) {
				setTimeout(function () { $u.trigger('click'); }, 60);
			}
		}
	});
})(jQuery);
