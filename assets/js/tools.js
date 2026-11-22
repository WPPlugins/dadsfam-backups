/**
 * DadsFam Backups 1.15.0 — move a site by link, convert UpdraftPlus backups,
 * browse a backup and put back single files.
 */
(function ($) {
	'use strict';

	var BASE = window.DadsFamBackups || {};
	var CFG = window.DadsFamBackupsTools || {};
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

	function post(action, data) {
		data = data || {};
		data.action = action;
		data.nonce = BASE.nonce;
		return $.post(BASE.ajaxurl || window.ajaxurl, data);
	}

	function msgOf(res) {
		return (res && res.data && res.data.message) ? res.data.message : T.error;
	}

	// Escapes for text AND attribute values (file names can contain quotes).
	function esc(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function bar($bar, pct) {
		pct = Math.max(0, Math.min(100, parseInt(pct, 10) || 0));
		$bar.css('width', pct + '%');
	}

	/**
	 * Call a tick action until it reports done.
	 */
	function runLoop(action, onStep, onDone) {
		var fails = 0;
		(function step() {
			post(action)
				.done(function (res) {
					fails = 0;
					var s = (res && res.success && res.data) ? res.data : { done: true, error: true, message: msgOf(res) };
					onStep(s);
					if (s.done) {
						onDone(s);
					} else {
						setTimeout(step, 300);
					}
				})
				.fail(function () {
					fails++;
					if (fails >= 8) {
						onDone({ done: true, error: true, message: T.error, interrupted: true });
						return;
					}
					setTimeout(step, 2000);
				});
		})();
	}

	function copyText(text, $btn) {
		var done = function () {
			$btn.text(T.copied);
			setTimeout(function () { $btn.text(T.copy); }, 1600);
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

	/* ---------------------------------------------------------------- */
	/* Move this site: transfer link                                    */
	/* ---------------------------------------------------------------- */

	var currentLink = '';

	function createLink() {
		var $b = $(this);
		$b.prop('disabled', true);
		$('#dfb-move-status').text(T.creating);
		post('dadsfam_backups_transfer_link', { id: $('#dfb-move-backup').val(), hours: $('#dfb-move-hours').val() })
			.done(function (res) {
				if (!res || !res.success) {
					$('#dfb-move-status').text(msgOf(res));
					return;
				}
				currentLink = res.data.url;
				$('#dfb-move-link').text(currentLink);
				$('#dfb-move-note').text(String(T.validUntil).replace('{date}', res.data.expires_label));
				$('#dfb-move-result').removeClass('dfb-hidden');
				$('#dfb-move-status').text('');
			})
			.fail(function () { $('#dfb-move-status').text(T.error); })
			.always(function () { $b.prop('disabled', false); });
	}

	function revokeLink() {
		if (!currentLink) { return; }
		post('dadsfam_backups_transfer_revoke', { url: currentLink }).done(function (res) {
			$('#dfb-move-result').addClass('dfb-hidden');
			$('#dfb-move-status').text(msgOf(res));
			currentLink = '';
		});
	}

	/* ---------------------------------------------------------------- */
	/* Copy a backup from another site                                  */
	/* ---------------------------------------------------------------- */

	function fetchShow(s) {
		$('#dfb-fetch-progress').removeClass('dfb-hidden');
		bar($('#dfb-fetch-bar'), s.progress);
		$('#dfb-fetch-status').text(s.message || '');
	}

	function fetchRun() {
		$('#dfb-fetch-go, #dfb-fetch-url').prop('disabled', true);
		$('#dfb-fetch-actions').removeClass('dfb-hidden');
		$('#dfb-fetch-resume').addClass('dfb-hidden');
		runLoop('dadsfam_backups_fetch_tick', fetchShow, function (s) {
			$('#dfb-fetch-status').text(s.message || '');
			if (s.interrupted) {
				$('#dfb-fetch-resume').removeClass('dfb-hidden');
				return;
			}
			$('#dfb-fetch-actions').addClass('dfb-hidden');
			$('#dfb-fetch-go, #dfb-fetch-url').prop('disabled', false);
			if (!s.error) {
				bar($('#dfb-fetch-bar'), 100);
				setTimeout(function () { window.location.reload(); }, 2500);
			} else {
				$('#dfb-fetch-progress').addClass('dfb-hidden');
			}
		});
	}

	function fetchStart() {
		var url = $.trim($('#dfb-fetch-url').val());
		if (!url) { $('#dfb-fetch-url').trigger('focus'); return; }
		$('#dfb-fetch-status').text(T.checking);
		$('#dfb-fetch-go').prop('disabled', true);
		post('dadsfam_backups_fetch_start', { url: url })
			.done(function (res) {
				if (res && res.success) {
					fetchShow(res.data);
					fetchRun();
				} else {
					$('#dfb-fetch-status').text(msgOf(res));
					$('#dfb-fetch-go').prop('disabled', false);
				}
			})
			.fail(function () {
				$('#dfb-fetch-status').text(T.error);
				$('#dfb-fetch-go').prop('disabled', false);
			});
	}

	function fetchCancel() {
		sure(T.cancelSure, function () {
		post('dadsfam_backups_fetch_cancel').done(function (res) {
			window.location.reload();
			$('#dfb-fetch-status').text(msgOf(res));
		});
		}.bind(this), { danger: true });
	}

	/* ---------------------------------------------------------------- */
	/* UpdraftPlus                                                      */
	/* ---------------------------------------------------------------- */

	function updraftShow(s) {
		$('#dfb-updraft-progress').removeClass('dfb-hidden');
		bar($('#dfb-updraft-bar'), s.progress);
		$('#dfb-updraft-status').text(s.message || '');
	}

	function updraftRun() {
		$('.dfb-updraft-go').prop('disabled', true);
		$('#dfb-updraft-actions').removeClass('dfb-hidden');
		$('#dfb-updraft-resume').addClass('dfb-hidden');
		runLoop('dadsfam_backups_updraft_tick', updraftShow, function (s) {
			$('#dfb-updraft-status').text(s.message || '');
			if (s.interrupted) {
				$('#dfb-updraft-resume').removeClass('dfb-hidden');
				return;
			}
			$('#dfb-updraft-actions').addClass('dfb-hidden');
			$('.dfb-updraft-go').prop('disabled', false);
			if (!s.error) {
				bar($('#dfb-updraft-bar'), 100);
				setTimeout(function () { window.location.reload(); }, 2500);
			} else {
				$('#dfb-updraft-progress').addClass('dfb-hidden');
			}
		});
	}

	function updraftStart() {
		sure(T.convertSure, function () {
		var set = String($(this).attr('data-set'));
		$('.dfb-updraft-go').prop('disabled', true);
		post('dadsfam_backups_updraft_start', { set: set })
			.done(function (res) {
				if (res && res.success) {
					updraftShow(res.data);
					updraftRun();
				} else {
					$('#dfb-updraft-status').text(msgOf(res));
					$('.dfb-updraft-go').prop('disabled', false);
				}
			})
			.fail(function () {
				$('#dfb-updraft-status').text(T.error);
				$('.dfb-updraft-go').prop('disabled', false);
			});
		}.bind(this));
	}

	function updraftCancel() {
		sure(T.cancelSure, function () {
		post('dadsfam_backups_updraft_cancel').done(function () { window.location.reload(); });
		}.bind(this), { danger: true });
	}

	/* ---------------------------------------------------------------- */
	/* Browse a backup                                                  */
	/* ---------------------------------------------------------------- */

	var browse = { id: '', path: '', target: '' };

	function openBrowse() {
		var $b = $(this);
		browse.id = String($b.attr('data-id'));
		$('#dfb-browse-sub').text(String($b.attr('data-date') || ''));
		$('#dfb-putback').addClass('dfb-hidden');
		$('#dfb-browse-modal').removeClass('dfb-hidden');
		if (String($b.attr('data-files')) !== '1') {
			$('#dfb-browse-crumbs').empty();
			$('#dfb-browse-list').html('<p class="dfb-muted">' + esc(T.noFiles) + '</p>');
			return;
		}
		loadFolder('');
	}

	function closeBrowse() {
		$('#dfb-browse-modal').addClass('dfb-hidden');
	}

	function crumbs(path) {
		var html = '<button type="button" class="dfb-linkish dfb-crumb" data-path="">' + esc(T.top) + '</button>';
		var acc = '';
		$.each(path ? path.split('/') : [], function (i, part) {
			acc = acc ? acc + '/' + part : part;
			html += ' <span aria-hidden="true">/</span> <button type="button" class="dfb-linkish dfb-crumb" data-path="' + esc(acc) + '">' + esc(part) + '</button>';
		});
		$('#dfb-browse-crumbs').html(html);
	}

	function fileUrl(path) {
		return CFG.fileUrl + '?action=dadsfam_backups_file&id=' + encodeURIComponent(browse.id) +
			'&path=' + encodeURIComponent(path) + '&_wpnonce=' + encodeURIComponent(CFG.fileNonce);
	}

	function loadFolder(path) {
		browse.path = path;
		crumbs(path);
		$('#dfb-putback').addClass('dfb-hidden');
		$('#dfb-browse-list').html('<p class="dfb-muted">' + esc(T.loading) + '</p>');
		post('dadsfam_backups_browse', { id: browse.id, path: path })
			.done(function (res) {
				if (!res || !res.success) {
					$('#dfb-browse-list').html('<p class="dfb-tool-status">' + esc(msgOf(res)) + '</p>');
					return;
				}
				var d = res.data;
				var rows = '';
				var base = path ? path + '/' : '';
				$.each(d.dirs, function (i, dir) {
					rows += '<li class="dfb-entry is-dir"><button type="button" class="dfb-entry-name dfb-open-dir" data-path="' + esc(base + dir.name) + '">' +
						'<span class="dashicons dashicons-category" aria-hidden="true"></span>' + esc(dir.name) + '</button>' +
						'<span class="dfb-entry-meta">' + esc(String(T.filesIn).replace('%s', Number(dir.files).toLocaleString())) + ' · ' + esc(dir.size) + '</span>' +
						'<span class="dfb-entry-actions"><button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small dfb-putback-open" data-path="' + esc(base + dir.name) + '">' + esc(T.putBack) + '</button></span></li>';
				});
				$.each(d.files, function (i, f) {
					rows += '<li class="dfb-entry"><span class="dfb-entry-name"><span class="dashicons dashicons-media-default" aria-hidden="true"></span>' + esc(f.name) + '</span>' +
						'<span class="dfb-entry-meta">' + esc(f.size) + (f.date ? ' · ' + esc(f.date) : '') + '</span>' +
						'<span class="dfb-entry-actions"><a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="' + esc(fileUrl(base + f.name)) + '">' + esc(T.download) + '</a>' +
						'<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small dfb-putback-open" data-path="' + esc(base + f.name) + '">' + esc(T.putBack) + '</button></span></li>';
				});
				var html = rows ? '<ul class="dfb-entries">' + rows + '</ul>' : '<p class="dfb-muted">' + esc(T.empty) + '</p>';
				if (d.more) {
					html += '<p class="dfb-help">' + esc(T.more) + '</p>';
				}
				$('#dfb-browse-list').html(html);
			})
			.fail(function () {
				$('#dfb-browse-list').html('<p class="dfb-tool-status">' + esc(T.error) + '</p>');
			});
	}

	function openPutback() {
		browse.target = String($(this).attr('data-path'));
		$('#dfb-putback-title').text(String(T.putBackTitle).replace('{path}', browse.target));
		$('#dfb-putback-status').text('');
		$('#dfb-putback-progress').addClass('dfb-hidden');
		$('#dfb-putback-go, #dfb-putback-cancel').prop('disabled', false).removeClass('dfb-hidden');
		$('input[name="dfb-putback-mode"][value="missing"]').prop('checked', true);
		$('#dfb-putback').removeClass('dfb-hidden');
		$('#dfb-putback')[0].scrollIntoView({ block: 'nearest' });
	}

	function putbackDone(s) {
		var html = esc(s.message || '');
		if (s.held && s.held.length) {
			html += '<br><strong>' + esc(T.heldTitle) + '</strong> ' + esc(s.held.join(', '));
		}
		$('#dfb-putback-status').html(html);
		$('#dfb-putback-cancel').prop('disabled', false);
		if (!s.error && s.can_undo) {
			$('#dfb-putback-go').addClass('dfb-hidden');
			$('#dfb-putback-status').append(' <button type="button" class="dfb-linkish dfb-putback-undo">' + esc(T.undo) + '</button>');
		} else {
			$('#dfb-putback-go').prop('disabled', false);
		}
		if (!s.error) {
			bar($('#dfb-putback-bar'), 100);
		}
	}

	function putbackStart() {
		var mode = $('input[name="dfb-putback-mode"]:checked').val();
		$('#dfb-putback-go, #dfb-putback-cancel').prop('disabled', true);
		$('#dfb-putback-progress').removeClass('dfb-hidden');
		bar($('#dfb-putback-bar'), 1);
		$('#dfb-putback-status').text(T.working);
		post('dadsfam_backups_putback_start', { id: browse.id, path: browse.target, mode: mode })
			.done(function (res) {
				if (!res || !res.success) {
					putbackDone({ error: true, message: msgOf(res) });
					return;
				}
				runLoop('dadsfam_backups_putback_tick', function (s) {
					bar($('#dfb-putback-bar'), s.progress);
					if (!s.done) { $('#dfb-putback-status').text(s.message || ''); }
				}, putbackDone);
			})
			.fail(function () { putbackDone({ error: true, message: T.error }); });
	}

	function putbackUndo() {
		var $b = $(this);
		$b.prop('disabled', true);
		var $status = $b.closest('.dfb-putback-banner').length ? $('.dfb-putback-undo-status') : $('#dfb-putback-status');
		$status.text(T.working);
		post('dadsfam_backups_putback_undo')
			.done(function (res) {
				$status.text(msgOf(res));
				if (res && res.success) {
					$('#dfb-putback-banner .dfb-putback-undo').remove();
					$b.remove();
				} else {
					$b.prop('disabled', false);
				}
			})
			.fail(function () {
				$status.text(T.error);
				$b.prop('disabled', false);
			});
	}

	/* ---------------------------------------------------------------- */
	/* Boot                                                             */
	/* ---------------------------------------------------------------- */

	$(function () {
		$(document).on('click', '#dfb-move-go', createLink);
		$(document).on('click', '#dfb-move-copy', function () { copyText(currentLink, $(this)); });
		$(document).on('click', '#dfb-move-revoke', revokeLink);

		$(document).on('click', '#dfb-fetch-go', fetchStart);
		$(document).on('keydown', '#dfb-fetch-url', function (e) { if (e.key === 'Enter') { e.preventDefault(); fetchStart(); } });
		$(document).on('click', '#dfb-fetch-resume', fetchRun);
		$(document).on('click', '#dfb-fetch-cancel', fetchCancel);

		$(document).on('click', '.dfb-updraft-go', updraftStart);
		$(document).on('click', '#dfb-updraft-resume', updraftRun);
		$(document).on('click', '#dfb-updraft-cancel', updraftCancel);

		$(document).on('click', '.dfb-browse-open', openBrowse);
		$(document).on('click', '#dfb-browse-close, #dfb-browse-modal .dfb-modal-backdrop', closeBrowse);
		$(document).on('keydown', function (e) {
			if (e.key === 'Escape' && !$('#dfb-browse-modal').hasClass('dfb-hidden')) { closeBrowse(); }
		});
		$(document).on('click', '.dfb-open-dir, .dfb-crumb', function () { loadFolder(String($(this).attr('data-path') || '')); });
		$(document).on('click', '.dfb-putback-open', openPutback);
		$(document).on('click', '#dfb-putback-cancel', function () { $('#dfb-putback').addClass('dfb-hidden'); });
		$(document).on('click', '#dfb-putback-go', putbackStart);
		$(document).on('click', '.dfb-putback-undo', putbackUndo);

		// A copy or conversion left running (tab closed, page reloaded): offer to carry on.
		if (CFG.fetch && $('#dfb-fetch').length) {
			fetchShow(CFG.fetch);
			$('#dfb-fetch-go, #dfb-fetch-url').prop('disabled', true);
			$('#dfb-fetch-actions, #dfb-fetch-resume').removeClass('dfb-hidden');
		}
		if (CFG.updraft && $('#dfb-updraft').length) {
			updraftShow(CFG.updraft);
			$('.dfb-updraft-go').prop('disabled', true);
			$('#dfb-updraft-actions, #dfb-updraft-resume').removeClass('dfb-hidden');
		}
	});
})(jQuery);
