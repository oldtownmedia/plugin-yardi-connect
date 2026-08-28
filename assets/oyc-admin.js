/**
 * Admin behaviour: connection tests and sync progress polling.
 *
 * Deliberately dependency-free and unbuilt. This is a handful of listeners on
 * an admin screen; a build step would cost more than it returns.
 */
(function () {
	'use strict';

	/**
	 * Wires the Test connection buttons.
	 */
	function initTests() {
		document.querySelectorAll('.oyc-test').forEach(function (button) {
			button.addEventListener('click', function () {
				var target = button.getAttribute('data-target');
				var out = document.querySelector('.oyc-test-result[data-for="' + target + '"]');

				button.disabled = true;
				out.textContent = oycAdmin.testing;

				var body = new URLSearchParams();
				body.append('action', 'oyc_test_connection');
				body.append('nonce', button.getAttribute('data-nonce'));
				body.append('target', target);

				fetch(oycAdmin.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: body
				})
					.then(function (r) { return r.json(); })
					.then(function (res) {
						var message = (res.data && res.data.message) || oycAdmin.failed;

						if (res.success && res.data && res.data.properties && res.data.properties.length) {
							message += ' ' + res.data.properties.join(', ');
						}

						out.textContent = message;
						out.style.color = res.success ? '' : 'var(--otm-error)';
					})
					.catch(function () {
						out.textContent = oycAdmin.failed;
						out.style.color = 'var(--otm-error)';
					})
					.finally(function () {
						button.disabled = false;
					});
			});
		});
	}

	/**
	 * Polls a running sync and updates the progress card in place.
	 *
	 * Backs off after the first few polls and gives up after repeated network
	 * failures, so a dead endpoint cannot leave this loop running for the life
	 * of the page. The server-side stall sweep is the backstop for a job that
	 * dies quietly; this is the backstop for the browser.
	 */
	function initProgress() {
		var card = document.getElementById('oyc-progress');

		if (!card || card.getAttribute('data-running') !== '1') {
			return;
		}

		var runId = card.getAttribute('data-run');
		var bar = document.getElementById('oyc-sync-bar');
		var track = document.getElementById('oyc-sync-track');
		var counts = document.getElementById('oyc-sync-counts');
		var note = document.getElementById('oyc-sync-note');
		var errorStreak = 0;
		var delay = 2000;

		function poll() {
			fetch(oycAdmin.restUrl + 'run/' + runId, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': oycAdmin.restNonce }
			})
				.then(function (r) { return r.json(); })
				.then(function (res) {
					errorStreak = 0;

					bar.style.width = res.percent + '%';
					track.setAttribute('aria-valuenow', String(res.percent));

					counts.textContent = oycAdmin.counts
						.replace('%1$d', res.processed)
						.replace('%2$d', res.total)
						.replace('%3$d', res.ok)
						.replace('%4$d', res.unchanged)
						.replace('%5$d', res.skipped)
						.replace('%6$d', res.failed);

					if (!res.running) {
						note.textContent = res.summary;
						window.location.reload();
						return;
					}

					delay = Math.min(5000, delay + 500);
					window.setTimeout(poll, delay);
				})
				.catch(function () {
					errorStreak++;

					if (errorStreak >= 5) {
						note.textContent = oycAdmin.lostContact;
						return;
					}

					window.setTimeout(poll, 5000);
				});
		}

		window.setTimeout(poll, delay);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { initTests(); initProgress(); });
	} else {
		initTests();
		initProgress();
	}
}());
