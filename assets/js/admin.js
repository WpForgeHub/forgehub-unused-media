(function () {
	'use strict';

	if (typeof wpfhUmConfig === 'undefined') {
		return;
	}

	var scanBtn = document.getElementById('wpfh-um-scan-btn');
	var filterInput = document.getElementById('wpfh-um-filter-input');
	var resultsBody = document.getElementById('wpfh-um-results-body');
	var noticeEl = document.getElementById('wpfh-um-notice');
	var statTotal = document.getElementById('wpfh-um-stat-total');
	var statUsed = document.getElementById('wpfh-um-stat-used');
	var statUnused = document.getElementById('wpfh-um-stat-unused');
	var statSize = document.getElementById('wpfh-um-stat-size');
	var selectAll = document.getElementById('wpfh-um-select-all');
	var proBackupBtn = document.getElementById('wpfh-um-pro-backup-btn');
	var proBulkDeleteBtn = document.getElementById('wpfh-um-pro-bulk-delete-btn');
	var excludeInput = document.getElementById('wpfh-um-exclude-ids');

	function showNotice(text, isError, linkUrl, linkLabel) {
		if (!noticeEl) {
			return;
		}
		noticeEl.hidden = false;
		noticeEl.className = 'wpfh-um-inline-notice' + (isError ? ' is-error' : '');
		noticeEl.textContent = text;
		if (linkUrl && linkLabel) {
			var a = document.createElement('a');
			a.href = linkUrl;
			a.textContent = linkLabel;
			noticeEl.appendChild(a);
		}
	}

	function postAjax(action, payload) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', wpfhUmConfig.nonce);
		Object.keys(payload || {}).forEach(function (key) {
			body.append(key, payload[key]);
		});

		return fetch(wpfhUmConfig.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (resp) {
			return resp.json();
		});
	}

	function renderRows(items) {
		if (!resultsBody) {
			return;
		}
		resultsBody.innerHTML = '';

		if (!items || !items.length) {
			var emptyTr = document.createElement('tr');
			emptyTr.className = 'wpfh-um-empty-row';
			var emptyTd = document.createElement('td');
			emptyTd.colSpan = wpfhUmConfig.isPro ? 7 : 6;
			emptyTd.textContent = wpfhUmConfig.i18n.noUnusedItems;
			emptyTr.appendChild(emptyTd);
			resultsBody.appendChild(emptyTr);
			return;
		}

		items.forEach(function (item) {
			var tr = document.createElement('tr');
			tr.setAttribute('data-id', String(item.id));
			tr.setAttribute('data-search', ((item.title || '') + ' ' + (item.filename || '')).toLowerCase());

			if (wpfhUmConfig.isPro) {
				var tdCheck = document.createElement('td');
				tdCheck.className = 'wpfh-um-col-check';
				var cb = document.createElement('input');
				cb.type = 'checkbox';
				cb.className = 'wpfh-um-row-check';
				cb.value = String(item.id);
				cb.setAttribute('aria-label', item.filename || String(item.id));
				tdCheck.appendChild(cb);
				tr.appendChild(tdCheck);
			}

			var tdThumb = document.createElement('td');
			tdThumb.className = 'wpfh-um-col-thumb';
			if (item.thumb_url) {
				var img = document.createElement('img');
				img.src = item.thumb_url;
				img.alt = '';
				img.className = 'wpfh-um-thumb';
				img.loading = 'lazy';
				tdThumb.appendChild(img);
			}
			tr.appendChild(tdThumb);

			var tdTitle = document.createElement('td');
			var strong = document.createElement('strong');
			strong.textContent = item.title || item.filename;
			tdTitle.appendChild(strong);
			var metaDiv = document.createElement('div');
			metaDiv.className = 'wpfh-um-filename';
			var code = document.createElement('code');
			code.textContent = item.filename || '';
			metaDiv.appendChild(code);
			metaDiv.appendChild(document.createTextNode(' (#' + item.id + ')'));
			tdTitle.appendChild(metaDiv);
			tr.appendChild(tdTitle);

			var tdMime = document.createElement('td');
			tdMime.textContent = item.mime_type || '';
			tr.appendChild(tdMime);

			var tdSize = document.createElement('td');
			tdSize.textContent = item.file_size_human || '0 B';
			tr.appendChild(tdSize);

			var tdDate = document.createElement('td');
			tdDate.textContent = item.date || '';
			tr.appendChild(tdDate);

			var tdActions = document.createElement('td');
			tdActions.className = 'wpfh-um-col-actions';

			var editLink = document.createElement('a');
			editLink.href = item.edit_url || '#';
			editLink.className = 'button button-small';
			editLink.target = '_blank';
			editLink.rel = 'noopener noreferrer';
			editLink.textContent = wpfhUmConfig.i18n.editBtn;
			tdActions.appendChild(editLink);

			var protectBtn = document.createElement('button');
			protectBtn.type = 'button';
			protectBtn.className = 'button button-small wpfh-um-protect-btn';
			protectBtn.setAttribute('data-id', String(item.id));
			protectBtn.textContent = wpfhUmConfig.i18n.protectBtn;
			tdActions.appendChild(protectBtn);

			var deleteBtn = document.createElement('button');
			deleteBtn.type = 'button';
			deleteBtn.className = 'button button-small wpfh-um-delete-btn';
			deleteBtn.setAttribute('data-id', String(item.id));
			deleteBtn.textContent = wpfhUmConfig.i18n.deleteBtn;
			tdActions.appendChild(deleteBtn);

			tr.appendChild(tdActions);
			resultsBody.appendChild(tr);
		});
	}

	function getSelectedIds() {
		var boxes = document.querySelectorAll('.wpfh-um-row-check:checked');
		var ids = [];
		boxes.forEach(function (box) {
			ids.push(box.value);
		});
		return ids;
	}

	function decrementUnusedCount(removedCount) {
		if (statUnused) {
			var current = parseInt(statUnused.textContent, 10) || 0;
			statUnused.textContent = String(Math.max(0, current - removedCount));
		}
	}

	if (scanBtn) {
		scanBtn.addEventListener('click', function () {
			scanBtn.disabled = true;
			showNotice(wpfhUmConfig.i18n.scanning, false);

			postAjax('wpfh_um_run_scan', {})
				.then(function (res) {
					scanBtn.disabled = false;
					if (!res || !res.success || !res.data) {
						showNotice((res && res.data && res.data.message) || wpfhUmConfig.i18n.scanError, true);
						return;
					}
					var data = res.data;
					if (statTotal) statTotal.textContent = String(data.total_scanned || 0);
					if (statUsed) statUsed.textContent = String(data.used_count || 0);
					if (statUnused) statUnused.textContent = String(data.unused_count || 0);
					if (statSize) statSize.textContent = data.reclaimable_human || '0 B';
					if (selectAll) selectAll.checked = false;
					renderRows(data.items || []);
					showNotice(wpfhUmConfig.i18n.scanComplete, false);
				})
				.catch(function () {
					scanBtn.disabled = false;
					showNotice(wpfhUmConfig.i18n.scanError, true);
				});
		});
	}

	if (filterInput && resultsBody) {
		filterInput.addEventListener('input', function () {
			var q = filterInput.value.trim().toLowerCase();
			var rows = resultsBody.querySelectorAll('tr[data-id]');
			rows.forEach(function (row) {
				var hay = row.getAttribute('data-search') || '';
				row.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
			});
		});
	}

	if (resultsBody) {
		resultsBody.addEventListener('click', function (e) {
			var target = e.target;
			if (!target) {
				return;
			}

			if (target.classList.contains('wpfh-um-delete-btn')) {
				var delId = target.getAttribute('data-id');
				if (!delId || !window.confirm(wpfhUmConfig.i18n.confirmDelete)) {
					return;
				}
				target.disabled = true;
				postAjax('wpfh_um_delete_single', { attachment_id: delId })
					.then(function (res) {
						if (!res || !res.success) {
							target.disabled = false;
							showNotice((res && res.data && res.data.message) || wpfhUmConfig.i18n.scanError, true);
							return;
						}
						var row = target.closest('tr');
						if (row) {
							row.remove();
						}
						decrementUnusedCount(1);
						showNotice(res.data.message || wpfhUmConfig.i18n.scanComplete, false);
					})
					.catch(function () {
						target.disabled = false;
						showNotice(wpfhUmConfig.i18n.scanError, true);
					});
			}

			if (target.classList.contains('wpfh-um-protect-btn')) {
				var protId = target.getAttribute('data-id');
				if (!protId) {
					return;
				}
				target.disabled = true;
				postAjax('wpfh_um_whitelist_add', { attachment_id: protId })
					.then(function (res) {
						if (!res || !res.success) {
							target.disabled = false;
							showNotice((res && res.data && res.data.message) || wpfhUmConfig.i18n.scanError, true);
							return;
						}
						var row = target.closest('tr');
						if (row) {
							row.remove();
						}
						decrementUnusedCount(1);
						if (excludeInput && res.data && typeof res.data.exclude_ids === 'string') {
							excludeInput.value = res.data.exclude_ids;
						}
						showNotice(res.data.message || wpfhUmConfig.i18n.protectedSuccess, false);
					})
					.catch(function () {
						target.disabled = false;
						showNotice(wpfhUmConfig.i18n.scanError, true);
					});
			}
		});
	}

	if (selectAll) {
		selectAll.addEventListener('change', function () {
			var checked = selectAll.checked;
			document.querySelectorAll('.wpfh-um-row-check').forEach(function (box) {
				var row = box.closest('tr');
				if (!row || row.style.display !== 'none') {
					box.checked = checked;
				}
			});
		});
	}

	if (proBackupBtn) {
		proBackupBtn.addEventListener('click', function () {
			var ids = getSelectedIds();
			if (!ids.length) {
				showNotice(wpfhUmConfig.i18n.selectAtLeastOne, true);
				return;
			}
			proBackupBtn.disabled = true;
			showNotice(wpfhUmConfig.i18n.processing, false);
			postAjax('wpfh_um_pro_backup_only', { attachment_ids: ids.join(',') })
				.then(function (res) {
					proBackupBtn.disabled = false;
					if (!res || !res.success || !res.data) {
						showNotice((res && res.data && res.data.message) || wpfhUmConfig.i18n.scanError, true);
						return;
					}
					showNotice(res.data.message, false, res.data.download_url, wpfhUmConfig.i18n.downloadBackupLink);
				})
				.catch(function () {
					proBackupBtn.disabled = false;
					showNotice(wpfhUmConfig.i18n.scanError, true);
				});
		});
	}

	if (proBulkDeleteBtn) {
		proBulkDeleteBtn.addEventListener('click', function () {
			var ids = getSelectedIds();
			if (!ids.length) {
				showNotice(wpfhUmConfig.i18n.selectAtLeastOne, true);
				return;
			}
			if (!window.confirm(wpfhUmConfig.i18n.confirmBulkDelete)) {
				return;
			}
			proBulkDeleteBtn.disabled = true;
			showNotice(wpfhUmConfig.i18n.bulkBackupProcessing, false);
			postAjax('wpfh_um_pro_bulk_delete', { attachment_ids: ids.join(',') })
				.then(function (res) {
					proBulkDeleteBtn.disabled = false;
					if (!res || !res.success || !res.data) {
						showNotice((res && res.data && res.data.message) || wpfhUmConfig.i18n.scanError, true);
						return;
					}
					var deletedIds = res.data.deleted_ids || [];
					deletedIds.forEach(function (id) {
						var row = resultsBody ? resultsBody.querySelector('tr[data-id="' + id + '"]') : null;
						if (row) {
							row.remove();
						}
					});
					decrementUnusedCount(deletedIds.length);
					if (selectAll) selectAll.checked = false;
					showNotice(
						res.data.message,
						false,
						res.data.download_url || '',
						res.data.download_url ? wpfhUmConfig.i18n.downloadBackupLink : ''
					);
				})
				.catch(function () {
					proBulkDeleteBtn.disabled = false;
					showNotice(wpfhUmConfig.i18n.scanError, true);
				});
		});
	}
})();
