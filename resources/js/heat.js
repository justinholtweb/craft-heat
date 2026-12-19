/**
 * Heat control panel behaviour, for Craft 6.
 *
 * Craft 6 loads this on every control panel page, in <head>, before Vue renders the page, and swaps
 * page content with Inertia visits. So nothing binds to elements directly: submits are delegated from
 * `document`, and the status poll looks for its element after each Inertia navigation. No jQuery and
 * no `Craft.*` helpers, which Craft 6 doesn't provide.
 *
 * Everything here is an enhancement. The forms post without it, and the status region says what was
 * true when the page loaded without it.
 */
(function () {
    'use strict';

    // Destructive forms ask first. Capture phase, so a cancel stops the submit before anything else
    // on the page sees it.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        var message = form && form.dataset ? form.dataset.heatConfirm : null;

        if (message && !window.confirm(message)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    // A queued pass: poll for its state, and say each change once in the polite live region. -----
    var POLL_MS = 5000;
    var timer = null;

    function region() {
        return document.querySelector('[data-heat-status]');
    }

    function say(node, text) {
        // Only change the text when it changes: a live region re-announces every write.
        if (node.textContent.trim() !== text) {
            node.textContent = text;
        }
    }

    function offerReload(node) {
        if (node.querySelector('a')) {
            return;
        }

        var link = document.createElement('a');
        link.href = window.location.href;
        link.textContent = node.dataset.heatReloadLabel || 'Reload';
        node.appendChild(document.createTextNode(' '));
        node.appendChild(link);
    }

    function poll() {
        var node = region();
        timer = null;

        if (!node || !node.dataset.heatStatusUrl) {
            return;
        }

        fetch(node.dataset.heatStatusUrl, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function (response) { return response.ok ? response.json() : null; })
            .then(function (data) {
                if (!data || !region()) {
                    return;
                }

                var previous = node.dataset.heatStatus;
                node.dataset.heatStatus = data.state;

                if (data.message) {
                    say(node, data.message);
                }

                if (data.state === 'finished' && previous !== 'finished') {
                    offerReload(node);
                }

                if (data.state === 'queued' || data.state === 'running') {
                    timer = window.setTimeout(poll, POLL_MS);
                }
            })
            .catch(function () {
                // A failed poll changes nothing on screen; the next page load tells the truth.
            });
    }

    function start() {
        var node = region();

        if (timer) {
            window.clearTimeout(timer);
            timer = null;
        }

        if (node && (node.dataset.heatStatus === 'queued' || node.dataset.heatStatus === 'running')) {
            timer = window.setTimeout(poll, POLL_MS);
        }
    }

    // Vue renders the page after this script runs; look again once it has, and after every visit.
    document.addEventListener('DOMContentLoaded', function () { window.setTimeout(start, 500); });
    document.addEventListener('inertia:navigate', function () { window.setTimeout(start, 100); });
})();
