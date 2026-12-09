/* global jQuery, SWBPE */
(function ($) {
	'use strict';

	var $form = $('#swbpe-form');
	if (!$form.length) {
		return;
	}
	var $apply = $('#swbpe-apply');
	var $msg = $('#swbpe-msg');
	var $result = $('#swbpe-result');
	var $progress = $('#swbpe-progress');
	var $history = $('#swbpe-history');
	var t = SWBPE.i18n;
	var busy = false;
	var previewed = 0;

	// sprintf for %d and %1$d placeholders.
	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return str.replace(/%(?:(\d+)\$)?d/g, function (m, pos) {
			return pos ? args[parseInt(pos, 10) - 1] : args[i++];
		});
	}

	function formData(action) {
		return $form.serialize() + '&action=swbpe_' + action + '&nonce=' + encodeURIComponent(SWBPE.nonce);
	}

	function errorText(r) {
		return t.error + ' ' + (r && r.data && r.data.message ? r.data.message : '');
	}

	function syncOps() {
		var sale = $('#swbpe-target').val() === 'sale';
		var $op = $('#swbpe-op');
		$op.find('option[data-sale-only]').prop('disabled', !sale).prop('hidden', !sale);
		if (!sale && $op.find('option:selected').is('[data-sale-only]')) {
			$op.val('set');
		}
		var op = $op.val();
		$('.swbpe-value-row').toggle(op !== 'clear_sale');
		$('#swbpe-unit').text(/pct/.test(op) ? '%' : '');
	}

	function resetPreview() {
		if (previewed) {
			previewed = 0;
			$apply.prop('disabled', true);
			$msg.text(t.previewFirst);
		}
	}

	$form.on('change input', ':input', function () {
		syncOps();
		resetPreview();
	});
	syncOps();

	$('#swbpe-preview').on('click', function () {
		if (busy) {
			return;
		}
		if ($('#swbpe-op').val() !== 'clear_sale' && !$.trim($('#swbpe-value').val())) {
			$msg.text(t.valueRequired);
			return;
		}
		busy = true;
		previewed = 0;
		$apply.prop('disabled', true);
		$msg.text(t.searching);
		$result.empty();
		$.post(SWBPE.ajax, formData('preview'))
			.done(function (r) {
				if (r && r.success) {
					$result.html(r.data.html);
					previewed = r.data.count;
					$apply.prop('disabled', !previewed);
					$msg.text('');
				} else {
					$msg.text(errorText(r));
				}
			})
			.fail(function () {
				$msg.text(t.connection);
			})
			.always(function () {
				busy = false;
			});
	});

	$apply.on('click', function () {
		if (busy || !previewed) {
			return;
		}
		if (!window.confirm(fmt(t.confirmApply, previewed))) {
			return;
		}
		busy = true;
		$apply.prop('disabled', true);
		$msg.text('');
		$.post(SWBPE.ajax, formData('start'))
			.done(function (r) {
				if (r && r.success) {
					step('batch', r.data.run_id, r.data);
				} else {
					finish(errorText(r));
				}
			})
			.fail(function () {
				finish(t.connection);
			});
	});

	function isFinished(kind, st) {
		return kind === 'batch' ? st.status !== 'running' : st.status === 'undone';
	}

	function showProgress(kind, st) {
		var done = kind === 'batch' ? st.processed : st.restored + st.conflicts;
		var total = kind === 'batch' ? st.total : st.updated;
		var pct = total ? Math.round((done / total) * 100) : 100;
		$progress.prop('hidden', false);
		$progress.find('.swbpe-bar span').css('width', pct + '%');
		$progress.find('p').text(fmt(kind === 'batch' ? t.applying : t.undoing, done, total));
	}

	// Runs batches one after another until the run is finished.
	function step(kind, runId, st) {
		busy = true;
		if (st) {
			showProgress(kind, st);
			if (kind === 'batch' && isFinished(kind, st)) {
				return finish(fmt(t.doneApply, st.updated, st.skipped));
			}
		}
		$.post(SWBPE.ajax, { action: 'swbpe_' + kind, nonce: SWBPE.nonce, run: runId })
			.done(function (r) {
				if (!r || !r.success) {
					return finish(errorText(r));
				}
				var s = r.data;
				showProgress(kind, s);
				if (isFinished(kind, s)) {
					finish(kind === 'batch' ? fmt(t.doneApply, s.updated, s.skipped) : fmt(t.doneUndo, s.restored, s.conflicts));
				} else {
					step(kind, runId);
				}
			})
			.fail(function () {
				finish(t.connection);
			});
	}

	function finish(text) {
		busy = false;
		previewed = 0;
		$apply.prop('disabled', true);
		$progress.find('p').text(text);
		$progress.prop('hidden', false);
		refreshHistory();
	}

	function refreshHistory() {
		$.post(SWBPE.ajax, { action: 'swbpe_history', nonce: SWBPE.nonce }).done(function (r) {
			if (r && r.success) {
				$history.html(r.data.html);
			}
		});
	}

	$history.on('click', '.swbpe-continue', function () {
		if (busy) {
			return;
		}
		step('batch', $(this).data('run'));
	});

	$history.on('click', '.swbpe-undo', function () {
		if (busy || !window.confirm(t.confirmUndo)) {
			return;
		}
		step('undo', $(this).data('run'));
	});
})(jQuery);
