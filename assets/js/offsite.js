/**
 * DadsFam Backups — the Off-site tab.
 *
 * Sending a backup to Google Drive or OneDrive, and pulling one back down.
 * Both run in slices so a large archive never hits the host's request limit,
 * and both survive the page being closed — the server keeps going either way.
 */
(function ($) {
	'use strict';

	var CFG = window.DadsFamBackupsOffsite || {};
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

	var DEST_LABELS = {
		gdrive: 'Google Drive',
		onedrive: 'OneDrive',
		s3: 'Amazon S3',
		ftp: 'FTP',
		sftp: 'SFTP'
	};

	/* ---------------------------------------------------------------- */
	/* Helpers                                                          */
	/* ---------------------------------------------------------------- */

	function post(action, data) {
		data = data || {};
		data.action = action;
		data.nonce = CFG.nonce;
		return $.post(CFG.ajaxurl || window.ajaxurl, data);
	}

	function show(sel) { $(sel).removeClass('dfb-hidden'); }
	function hide(sel) { $(sel).addClass('dfb-hidden'); }

	function setStatus($el, text, cls) {
		$el.removeClass('is-busy is-ok is-bad').addClass(cls || '').text(text || '');
	}

	function fmtBytes(bytes) {
		bytes = parseInt(bytes, 10) || 0;
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var i = 0;
		while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i += 1; }
		return (i === 0 ? bytes : bytes.toFixed(1)) + ' ' + units[i];
	}

	function errorOf(res, fallback) {
		if (res && res.data && res.data.message) { return res.data.message; }
		return fallback || i18n.genericError || 'Something went wrong.';
	}

	/* ---------------------------------------------------------------- */
	/* Settings                                                         */
	/* ---------------------------------------------------------------- */

	function gatherSettings() {
		var out = { destinations: {}, delete_local_after_upload: $('#dfb-offsite-delete-local').is(':checked') ? 1 : 0 };
		$('.dfb-provider').each(function () {
			var $card = $(this);
			var key = $card.data('provider');
			if (!key) { return; }
			out.destinations[key] = {
				enabled: $card.find('.dfb-offsite-enabled').is(':checked') ? 1 : 0,
				folder: $card.find('.dfb-offsite-folder').val() || '',
				retention: parseInt($card.find('.dfb-offsite-retention').val(), 10) || 0
			};
		});
		return out;
	}

	function saveSettings() {
		var $s = $('#dfb-offsite-save-status');
		setStatus($s, i18n.saving || 'Saving…', 'is-busy');
		post('dadsfam_backups_offsite_save', { settings: gatherSettings() })
			.done(function (res) {
				if (res && res.success) {
					setStatus($s, i18n.saved || 'Saved.', 'is-ok');
					window.setTimeout(function () { setStatus($s, ''); }, 2500);
				} else {
					setStatus($s, errorOf(res), 'is-bad');
				}
			})
			.fail(function () { setStatus($s, i18n.genericError, 'is-bad'); });
	}

	function testDestination(which) {
		var $s = $('[data-test-status="' + which + '"]');
		var $card = $('.dfb-provider[data-provider="' + which + '"]');
		setStatus($s, i18n.testing || 'Testing…', 'is-busy');
		post('dadsfam_backups_offsite_test', {
			which: which,
			config: {
				folder: $card.find('.dfb-offsite-folder').val() || '',
				retention: parseInt($card.find('.dfb-offsite-retention').val(), 10) || 0
			}
		})
			.done(function (res) {
				if (res && res.success) {
					setStatus($s, (res.data && res.data.message) || 'OK', 'is-ok');
				} else {
					setStatus($s, errorOf(res), 'is-bad');
				}
			})
			.fail(function () { setStatus($s, i18n.genericError, 'is-bad'); });
	}

	/* ---------------------------------------------------------------- */
	/* Sending a backup off-site                                        */
	/* ---------------------------------------------------------------- */

	var upTimer = null;
	var upStop = false;
	var upFails = 0;
	var upWaiting = false; // Every queued upload is waiting for its next try.

	function upRender(p) {
		if (!p || !p.active) {
			hide('#dfb-offsite-progress');
			hide('#dfb-offsite-stop');
			return;
		}
		show('#dfb-offsite-progress');
		show('#dfb-offsite-stop');
		$('#dfb-offsite-progress-text').text(p.label || i18n.queued);
		$('#dfb-offsite-progress-pct').text((p.pct || 0) + '%');
		$('#dfb-offsite-progress-bar').css('width', (p.pct || 0) + '%');
		$('#dfb-offsite-progress-human').text(p.human || '');
	}

	// Two loops run together on purpose: one asks the server to do a slice of
	// work, the other just reads progress. Keeping them apart means the bar
	// still moves when the background worker is doing the uploading.
	function upTick() {
		if (upStop) { return; }
		post('dadsfam_backups_offsite_tick', { seconds: 20, v: 2 })
			.done(function (res) {
				if (!res || !res.success) {
					upFinish(errorOf(res));
					return;
				}
				upFails = 0;
				var st = res.data || {};
				if (st.state === 'done' || st.state === 'idle') {
					upFinish('');
					return;
				}
				if (st.state === 'error') {
					upFinish(st.message || i18n.genericError);
					return;
				}
				if (st.state === 'cancelled') {
					upFinish(st.message || '');
					return;
				}
				if (st.state === 'waiting') {
					// A destination did not answer and the next try is minutes
					// away. Say when, and look in now and then rather than
					// asking several times a second for the whole wait.
					upWaiting = true;
					hide('#dfb-offsite-progress');
					setStatus($('#dfb-offsite-upload-status'), st.message || '', '');
					upTimer = window.setTimeout(upTick, Math.max(3000, Math.min(15000, (parseInt(st.retry_in, 10) || 15) * 1000)));
					return;
				}
				if (upWaiting) {
					upWaiting = false;
					setStatus($('#dfb-offsite-upload-status'), '', '');
				}
				upTimer = window.setTimeout(upTick, 400);
			})
			.fail(function () {
				upFails += 1;
				if (upFails >= 4) {
					upFinish(i18n.genericError);
					return;
				}
				// A blip is normal on a slow host — the server resumes from the
				// exact byte it reached, so waiting costs nothing.
				upTimer = window.setTimeout(upTick, 3000);
			});
	}

	function upPoll() {
		if (upStop) { return; }
		if (upWaiting) {
			// Nothing is moving until the next try: no need to ask how far it has got.
			window.setTimeout(upPoll, 5000);
			return;
		}
		post('dadsfam_backups_offsite_progress', {})
			.done(function (res) {
				if (res && res.success && !upWaiting) { upRender(res.data); }
			})
			.always(function () {
				if (!upStop) { window.setTimeout(upPoll, 1500); }
			});
	}

	function upFinish(msg) {
		upStop = true;
		upWaiting = false;
		if (upTimer) { window.clearTimeout(upTimer); }
		hide('#dfb-offsite-progress');
		hide('#dfb-offsite-stop');
		$('#dfb-offsite-upload').prop('disabled', false);
		setStatus($('#dfb-offsite-upload-status'), msg || i18n.uploadDone, msg ? 'is-bad' : 'is-ok');
	}

	function upStart() {
		var id = $('#dfb-offsite-backup').val();
		if (!id) { return; }
		var $s = $('#dfb-offsite-upload-status');

		$('#dfb-offsite-upload').prop('disabled', true);
		setStatus($s, i18n.queued || 'Starting…', 'is-busy');

		post('dadsfam_backups_offsite_upload', { id: id })
			.done(function (res) {
				if (!res || !res.success) {
					$('#dfb-offsite-upload').prop('disabled', false);
					setStatus($s, errorOf(res), 'is-bad');
					return;
				}
				setStatus($s, (res.data && res.data.message) || '', '');
				upStop = false;
				upWaiting = false;
				upFails = 0;
				upTimer = window.setTimeout(upTick, 300);
				upPoll();
			})
			.fail(function () {
				$('#dfb-offsite-upload').prop('disabled', false);
				setStatus($s, i18n.genericError, 'is-bad');
			});
	}

	function upCancel() {
		sure(i18n.confirmCancel, function () {
		upStop = true;
		if (upTimer) { window.clearTimeout(upTimer); }
		post('dadsfam_backups_offsite_cancel', {}).always(function (res) {
			hide('#dfb-offsite-progress');
			hide('#dfb-offsite-stop');
			$('#dfb-offsite-upload').prop('disabled', false);
			setStatus($('#dfb-offsite-upload-status'), (res && res.data && res.data.message) || '', '');
		});
		}.bind(this), { danger: true });
	}

	/* ---------------------------------------------------------------- */
	/* Restoring from the cloud                                         */
	/* ---------------------------------------------------------------- */

	var cloudTimer = null;
	var cloudStop = false;
	var cloudFails = 0;
	var cloudRenderedDone = false;

	function cloudResetPanels() {
		hide('#dfb-cloud-progress');
		hide('#dfb-cloud-ready');
		hide('#dfb-cloud-error');
	}

	// Everything the picker knows, kept here rather than read back out of
	// the DOM — the row is a presentation of this, not the source of truth.
	var cloudPoints = [];
	var cloudChosen = null;

	function esc(t) {
		return $('<div/>').text(t == null ? '' : String(t)).html();
	}

	// "31 Aug 2026, 16:36" reads better at a glance than a raw locale string.
	function whenText(ts) {
		if (!ts) { return ''; }
		var d = new Date(ts * 1000);
		var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
		var pad = function (n) { return (n < 10 ? '0' : '') + n; };
		return d.getDate() + ' ' + months[d.getMonth()] + ' ' + d.getFullYear() +
			', ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
	}

	function destTag(d) {
		return '<span class="dfb-tag dfb-tag-' + esc(d) + '">' + esc(DEST_LABELS[d] || d) + '</span>';
	}

	function cloudRow(p, index) {
		var tags = (p.destinations || []).map(destTag).join('');
		if (p.encrypted) {
			tags += '<span class="dfb-tag dfb-tag-locked"><span class="dashicons dashicons-lock"></span>' +
				esc(i18n.encrypted || 'encrypted') + '</span>';
		}
		if (p.on_server) {
			tags += '<span class="dfb-tag dfb-tag-here"><span class="dashicons dashicons-yes-alt"></span>' +
				esc(i18n.onServer || 'already on this site') + '</span>';
		}

		return '' +
			'<div class="dfb-restore-row" role="radio" tabindex="0" aria-checked="false" data-index="' + index + '">' +
				'<span class="dfb-restore-mark" aria-hidden="true"></span>' +
				'<span class="dfb-restore-main">' +
					'<span class="dfb-restore-when">' + esc(p.when || whenText(p.mtime)) + '</span>' +
					'<span class="dfb-restore-tags">' + tags + '</span>' +
				'</span>' +
				'<span class="dfb-restore-size">' + esc(p.size ? fmtBytes(p.size) : '') + '</span>' +
			'</div>';
	}

	function cloudPopulate(points, keepSelection) {
		var $list = $('#dfb-cloud-list');
		if (!$list.length) { return; }

		var prevName = keepSelection && cloudChosen ? cloudChosen.name : '';
		cloudPoints = points || [];
		cloudChosen = null;
		$list.empty();

		if (!cloudPoints.length) {
			$list.append('<p class="dfb-restore-empty">' + esc(i18n.cloudNone) + '</p>');
			hide('#dfb-cloud-chosen');
			$('#dfb-cloud-pull').prop('disabled', true);
			return;
		}

		cloudPoints.forEach(function (p, i) { $list.append(cloudRow(p, i)); });

		// Keep the same backup selected across a refresh where we can; a first
		// visit selects the newest, which is what someone almost always wants.
		var pick = 0;
		if (prevName) {
			cloudPoints.forEach(function (p, i) { if (p.name === prevName) { pick = i; } });
		}
		cloudSelect(pick);
	}

	function cloudSelect(index) {
		var p = cloudPoints[index];
		if (!p) { return; }
		cloudChosen = p;

		$('#dfb-cloud-list .dfb-restore-row')
			.removeClass('is-chosen')
			.attr('aria-checked', 'false')
			.filter('[data-index="' + index + '"]')
			.addClass('is-chosen')
			.attr('aria-checked', 'true');

		show('#dfb-cloud-chosen');

		// Offer a choice only when the same backup sits in more than one place.
		var $dw = $('#dfb-cloud-dest-wrap');
		var $ds = $('#dfb-cloud-dest');
		if (p.destinations && p.destinations.length > 1) {
			$ds.empty();
			p.destinations.forEach(function (d) {
				$ds.append($('<option/>').val(d).text(DEST_LABELS[d] || d));
			});
			$dw.removeClass('dfb-hidden');
		} else {
			$dw.addClass('dfb-hidden');
			$ds.empty();
		}

		// Only ask for a passphrase when this backup actually needs one.
		if (p.encrypted && !p.on_server) {
			show('#dfb-cloud-pass-wrap');
		} else {
			hide('#dfb-cloud-pass-wrap');
		}

		var $note = $('#dfb-cloud-point-note');
		if (p.on_server) {
			$note.text(i18n.onServerNote);
		} else if (p.size) {
			$note.text((i18n.sizeNote || 'About %s will be downloaded.').replace('%s', fmtBytes(p.size)));
		} else {
			$note.text('');
		}

		// Nothing to fetch for a backup that is already here.
		$('#dfb-cloud-pull').prop('disabled', !!p.on_server);
	}

	function cloudRefresh(force) {
		var $list = $('#dfb-cloud-list');
		if (!$list.length) { return; }
		if (force) {
			$list.html('<p class="dfb-restore-empty">' + esc(i18n.checking) + '</p>');
			hide('#dfb-cloud-chosen');
		}
		post('dadsfam_backups_cloud_points', { refresh: force ? 1 : 0 })
			.done(function (res) {
				if (!res || !res.success) {
					setStatus($('#dfb-cloud-status'), errorOf(res), 'is-bad');
					return;
				}
				cloudPopulate(res.data.points, !force);

				// Rejoin a download that is already running (e.g. after a reload).
				var st = res.data.state;
				if (st && st.id && !st.done && !st.error) {
					cloudRender(st);
					cloudStartPolling();
				} else if (st && (st.error || st.done)) {
					cloudRender(st);
				}
			})
			.fail(function () { setStatus($('#dfb-cloud-status'), i18n.genericError, 'is-bad'); });
	}

	function cloudRender(st) {
		if (!st) { return; }
		if (st.error) {
			cloudResetPanels();
			$('#dfb-cloud-error-text').text(st.message || st.error);
			show('#dfb-cloud-error');
			$('#dfb-cloud-pull').prop('disabled', false);
			return;
		}
		if (st.done) {
			cloudResetPanels();
			$('#dfb-cloud-ready-text').text(st.message || i18n.cloudReady);
			show('#dfb-cloud-ready');
			$('#dfb-cloud-pull').prop('disabled', false);
			// The backup is on the site now, so the row should say so.
			if (!cloudRenderedDone) {
				cloudRenderedDone = true;
				cloudRefresh(false);
			}
			return;
		}
		hide('#dfb-cloud-ready');
		hide('#dfb-cloud-error');
		show('#dfb-cloud-progress');
		$('#dfb-cloud-progress-text').text(st.message || i18n.downloading);
		$('#dfb-cloud-progress-pct').text((st.percent || 0) + '%');
		$('#dfb-cloud-progress-bar').css('width', (st.percent || 0) + '%');
	}

	function cloudStartPolling() {
		cloudStop = false;
		cloudRenderedDone = false;
		cloudFails = 0;
		if (cloudTimer) { window.clearTimeout(cloudTimer); }
		cloudTimer = window.setTimeout(cloudTick, 400);
	}

	function cloudTick() {
		if (cloudStop) { return; }
		post('dadsfam_backups_cloud_tick', {})
			.done(function (res) {
				if (!res || !res.success) {
					cloudFail(errorOf(res));
					return;
				}
				cloudFails = 0;
				var st = res.data.state;
				cloudRender(st);
				if (!st || st.done || st.error) { return; }
				cloudTimer = window.setTimeout(cloudTick, 400);
			})
			.fail(function (xhr) {
				cloudFails += 1;
				var msg = '';
				if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
					msg = xhr.responseJSON.data.message;
				}
				if (msg) { cloudFail(msg); return; }
				if (cloudFails >= 4) { cloudFail(i18n.cloudFailed); return; }
				// The server resumes from the exact byte, so a blip is harmless.
				cloudTimer = window.setTimeout(cloudTick, 3000);
			});
	}

	function cloudFail(msg) {
		cloudStop = true;
		cloudResetPanels();
		$('#dfb-cloud-error-text').text(msg);
		show('#dfb-cloud-error');
		$('#dfb-cloud-pull').prop('disabled', false);
	}

	function cloudStart() {
		var p = cloudChosen;
		if (!p || !p.name) { return; }
		var dest = (p.destinations && p.destinations[0]) ? p.destinations[0] : '';
		var file = p.name;
		var $s = $('#dfb-cloud-status');

		// Honour an explicit choice when one was offered.
		var $ds = $('#dfb-cloud-dest');
		if (!$('#dfb-cloud-dest-wrap').hasClass('dfb-hidden') && $ds.val()) { dest = $ds.val(); }

		cloudResetPanels();
		setStatus($s, i18n.starting, 'is-busy');
		$('#dfb-cloud-pull').prop('disabled', true);

		post('dadsfam_backups_cloud_start', {
			dest: dest,
			file: file,
			passphrase: $('#dfb-cloud-pass').val() || ''
		})
			.done(function (res) {
				if (!res || !res.success) {
					setStatus($s, errorOf(res), 'is-bad');
					$('#dfb-cloud-pull').prop('disabled', false);
					return;
				}
				setStatus($s, '');
				// The passphrase has done its job here; it stays on the server.
				$('#dfb-cloud-pass').val('');
				cloudRender(res.data.state);
				if (res.data.state && res.data.state.done) { return; }
				cloudStartPolling();
			})
			.fail(function () {
				setStatus($s, i18n.genericError, 'is-bad');
				$('#dfb-cloud-pull').prop('disabled', false);
			});
	}

	function cloudCancel() {
		cloudStop = true;
		if (cloudTimer) { window.clearTimeout(cloudTimer); }
		post('dadsfam_backups_cloud_cancel', {}).always(function () {
			cloudResetPanels();
			setStatus($('#dfb-cloud-status'), i18n.cancelled, '');
			$('#dfb-cloud-pull').prop('disabled', false);
		});
	}

	function cloudRetry() {
		hide('#dfb-cloud-error');
		setStatus($('#dfb-cloud-status'), i18n.resuming, 'is-busy');
		post('dadsfam_backups_cloud_retry', {})
			.done(function (res) {
				if (!res || !res.success) { cloudFail(errorOf(res)); return; }
				setStatus($('#dfb-cloud-status'), '');
				cloudRender(res.data.state);
				cloudStartPolling();
			})
			.fail(function () { cloudFail(i18n.genericError); });
	}

	function cloudDismiss() {
		post('dadsfam_backups_cloud_dismiss', {}).always(function () {
			cloudResetPanels();
			setStatus($('#dfb-cloud-status'), '');
		});
	}

	/* ---------------------------------------------------------------- */
	/* Wiring                                                           */
	/* ---------------------------------------------------------------- */

	$(function () {
		if (!$('.dfb-offsite').length) { return; }

		$(document).on('click', '#dfb-offsite-save', saveSettings);
		$(document).on('click', '.dfb-offsite-test', function () {
			testDestination($(this).data('which'));
		});
		$(document).on('click', '#dfb-offsite-upload', upStart);
		$(document).on('click', '#dfb-offsite-stop', upCancel);

		if ($('#dfb-cloud-list').length) { cloudRefresh(false); }
		$(document).on('click', '#dfb-cloud-refresh', function () { cloudRefresh(true); });
		$(document).on('click', '#dfb-cloud-list .dfb-restore-row', function () {
			cloudSelect(parseInt($(this).data('index'), 10));
		});
		// A row behaves like a radio, so it answers to the keyboard like one.
		$(document).on('keydown', '#dfb-cloud-list .dfb-restore-row', function (e) {
			var i = parseInt($(this).data('index'), 10);
			if (e.key === ' ' || e.key === 'Enter') {
				e.preventDefault();
				cloudSelect(i);
			} else if (e.key === 'ArrowDown' || e.key === 'ArrowRight') {
				e.preventDefault();
				if (cloudPoints[i + 1]) { cloudSelect(i + 1); $('#dfb-cloud-list .dfb-restore-row[data-index="' + (i + 1) + '"]').focus(); }
			} else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') {
				e.preventDefault();
				if (cloudPoints[i - 1]) { cloudSelect(i - 1); $('#dfb-cloud-list .dfb-restore-row[data-index="' + (i - 1) + '"]').focus(); }
			}
		});
		$(document).on('click', '#dfb-cloud-pull', cloudStart);
		$(document).on('click', '#dfb-cloud-cancel', cloudCancel);
		$(document).on('click', '#dfb-cloud-retry', cloudRetry);
		$(document).on('click', '#dfb-cloud-dismiss', cloudDismiss);

		// An upload may already be running from an earlier visit.
		post('dadsfam_backups_offsite_progress', {}).done(function (res) {
			if (res && res.success && res.data && res.data.active) {
				upStop = false;
				upRender(res.data);
				upPoll();
			}
		});
	});
})(jQuery);
