(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		// Confirm single delete actions.
		document.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-confirm]');
			if (!btn) {
				return;
			}
			var msg = btn.getAttribute('data-confirm');
			if (msg && !window.confirm(msg)) {
				e.preventDefault();
			}
		});

		// Pro bulk selection counter & hidden IDs sync.
		var selectAll = document.getElementById('wpfh-um-select-all');
		var countEl = document.getElementById('wpfh-um-bulk-count');
		var idsInput = document.getElementById('wpfh-um-selected-ids');
		var bulkForm = document.getElementById('wpfh-um-pro-bulk-form');

		function updateSelection() {
			var boxes = document.querySelectorAll('.wpfh-um-item-cb');
			var selected = [];
			boxes.forEach(function (cb) {
				if (cb.checked) {
					selected.push(cb.value);
				}
			});
			if (idsInput) {
				idsInput.value = selected.join(',');
			}
			if (countEl) {
				countEl.textContent = String(selected.length) + ' selected';
			}
			return selected;
		}

		if (selectAll) {
			selectAll.addEventListener('change', function () {
				var boxes = document.querySelectorAll('.wpfh-um-item-cb');
				boxes.forEach(function (cb) {
					cb.checked = selectAll.checked;
				});
				updateSelection();
			});
		}

		document.addEventListener('change', function (e) {
			if (e.target && e.target.classList.contains('wpfh-um-item-cb')) {
				updateSelection();
			}
		});

		if (bulkForm) {
			bulkForm.addEventListener('submit', function (e) {
				var selected = updateSelection();
				if (selected.length === 0) {
					e.preventDefault();
					window.alert('Please select at least one unused image first.');
				}
			});
		}
	});
})();
