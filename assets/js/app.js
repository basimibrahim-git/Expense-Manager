/**
 * CSP-safe event wiring.
 *
 * The Content-Security-Policy only allows nonce'd scripts, so inline handlers
 * (onclick="...", onchange="...", onsubmit="...") are blocked by the browser.
 * Pages declare behaviour with data-* attributes instead, and this file wires
 * them up through delegated listeners.
 *
 *   data-onclick="fnName"         call window.fnName on click
 *   data-onchange="fnName"        call window.fnName on change
 *   data-oninput="fnName"         call window.fnName on input
 *   data-args='["a", 1, "$this"]' JSON argument list (optional). Tokens:
 *                                 "$this" -> the element, "$value" -> element.value,
 *                                 "$event" -> the DOM event
 *   data-autosubmit               submit the parent form when the field changes
 *   data-confirm="message"        on a <form> or a submit button: ask before submitting
 *   data-confirm-btn="Label"      optional label for the confirm button (default "Delete")
 *   data-confirm-tone="neutral"   optional: "neutral" (blue) or "danger" (red). Without it, a question
 *                                 about deleting, removing or revoking is red and any other is blue
 *   data-no-busy                  on a <form>: no spinner on its button while it is being sent
 *   data-print                    window.print() on click
 *   data-history-back             history.back() on click
 *
 * Functions are called with `this` bound to the element. If a click handler
 * returns false, the default action is prevented.
 */
(function () {
    'use strict';

    function resolveArgs(el, event) {
        var raw = el.getAttribute('data-args');
        if (!raw) {
            return [];
        }
        var args;
        try {
            args = JSON.parse(raw);
        } catch (e) {
            console.error('Invalid data-args JSON', raw, el);
            return [];
        }
        if (!Array.isArray(args)) {
            args = [args];
        }
        return args.map(function (a) {
            if (a === '$this') return el;
            if (a === '$value') return el.value;
            if (a === '$event') return event;
            return a;
        });
    }

    function invoke(el, attr, event) {
        var name = el.getAttribute(attr);
        var fn = name ? window[name] : null;
        if (typeof fn !== 'function') {
            console.error('Handler not found: ' + name);
            return undefined;
        }
        return fn.apply(el, resolveArgs(el, event));
    }

    function delegate(type, attr) {
        document.addEventListener(type, function (event) {
            var el = event.target.closest('[' + attr + ']');
            if (!el) {
                return;
            }
            var result = invoke(el, attr, event);
            if (result === false) {
                event.preventDefault();
            }
        });
    }

    delegate('click', 'data-onclick');
    delegate('change', 'data-onchange');
    delegate('input', 'data-oninput');

    document.addEventListener('change', function (event) {
        var el = event.target.closest('[data-autosubmit]');
        if (el && el.form) {
            el.form.requestSubmit ? el.form.requestSubmit() : el.form.submit();
        }
    });

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-print]')) {
            event.preventDefault();
            window.print();
        } else if (event.target.closest('[data-history-back]')) {
            event.preventDefault();
            window.history.back();
        }
    });

    // ── Confirmation before submit ──────────────────────────────────────────
    // Works on <form data-confirm> and on <button type="submit" data-confirm>.
    // The real submission is re-issued with requestSubmit(submitter) so the
    // clicked button's name/value is still sent.
    var confirmedForms = new WeakSet();

    /**
     * askConfirm(message, buttonLabel, onConfirm [, tone]): tone is "danger" or "neutral", and is
     * derived from the texts when left out.
     */
    function askConfirm(message, buttonLabel, onConfirm, tone) {
        var modalEl = document.getElementById('globalConfirmModal');
        if (!modalEl || typeof bootstrap === 'undefined') {
            if (window.confirm(message)) onConfirm();
            return;
        }
        buttonLabel = buttonLabel || 'Delete';
        if (document.body.classList.contains('privacy-mode')) {
            message = message.replace(/-?\d[\d,]*\.\d{2}(?!\d)/g, '•••'); // amounts stay hidden here too
        }
        var danger = tone ? tone === 'danger'
            : /\b(delet|remov|revok|eras)/i.test(buttonLabel + ' ' + message);
        document.getElementById('globalConfirmModalTitle').textContent = danger ? 'Are you sure?' : 'Please confirm';
        document.getElementById('globalConfirmModalHeader').classList.toggle('bg-danger-subtle', danger);
        document.getElementById('globalConfirmModalIcon').className =
            'fa-solid me-2 ' + (danger ? 'fa-triangle-exclamation' : 'fa-circle-question text-primary');
        document.getElementById('globalConfirmModalBody').textContent = message;
        var btn = document.getElementById('globalConfirmBtn');
        btn.textContent = buttonLabel;
        btn.classList.toggle('btn-danger', danger);
        btn.classList.toggle('btn-primary', !danger);
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        btn.onclick = function () {
            modal.hide();
            onConfirm();
        };
        modal.show();
    }
    window.askConfirm = askConfirm;

    // ── Password requirement hints (see Layout::passwordRequirements) ─────────
    var pwLabels = { pwLen: '8+ characters', pwLet: 'letter', pwNum: 'number' };
    window.checkPasswordStrength = function (val) {
        var box = document.getElementById('pwRequirements');
        if (!box) return;
        box.style.display = val.length > 0 ? 'block' : 'none';
        var checks = {
            pwLen: val.length >= 8,
            pwLet: /[A-Za-z]/.test(val),
            pwNum: /[0-9]/.test(val)
        };
        Object.keys(checks).forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            el.classList.toggle('text-success', checks[id]);
            el.classList.toggle('text-danger', !checks[id]);
            el.textContent = (checks[id] ? '✓' : '✗') + ' ' + pwLabels[id];
        });
    };

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (confirmedForms.has(form)) {
            confirmedForms.delete(form);
            return;
        }
        var submitter = event.submitter || null;
        var source = (submitter && submitter.hasAttribute('data-confirm')) ? submitter
            : (form.hasAttribute('data-confirm') ? form : null);
        if (!source) {
            return;
        }
        event.preventDefault();
        askConfirm(source.getAttribute('data-confirm'), source.getAttribute('data-confirm-btn'), function () {
            confirmedForms.add(form);
            if (form.requestSubmit) {
                form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
            } else {
                if (submitter && submitter.name) {
                    var hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = submitter.name;
                    hidden.value = submitter.value;
                    form.appendChild(hidden);
                }
                form.submit();
            }
        }, source.getAttribute('data-confirm-tone'));
    }, true);
})();

/**
 * Ignore a second submit of the same POST form while the first is in flight (double-click on Save
 * would otherwise record the entry, and its bank deduction, twice). Runs last, so forms stopped by
 * validation or a confirmation are not affected; the lock expires for forms that download a file.
 */
(function () {
    'use strict';
    var inFlight = new WeakMap();
    window.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || (form.getAttribute('method') || '').toLowerCase() !== 'post') {
            return;
        }
        if (Date.now() - (inFlight.get(form) || 0) < 8000) {
            event.preventDefault();
            return;
        }
        inFlight.set(form, Date.now());
        showBusy(form, event.submitter);
    });

    // Spinner on the clicked button until the next page arrives. The button is not disabled, so its
    // name and value are still sent; it comes back with the lock when the answer was a download.
    function showBusy(form, button) {
        if (!button || form.hasAttribute('data-no-busy') || (button.formTarget || form.target) === '_blank') {
            return;
        }
        setTimeout(function () {
            button.style.setProperty('--busy-color', getComputedStyle(button).color);
            button.classList.add('is-busy');
            button.setAttribute('aria-busy', 'true');
            setTimeout(function () {
                button.classList.remove('is-busy');
                button.removeAttribute('aria-busy');
            }, 8000);
        }, 0);
    }
})();

/**
 * Side menu on phones and tablets: opens over the page, closes with Escape, the backdrop or a wider
 * screen. While it is open the page behind it cannot be reached with the keyboard.
 */
(function () {
    'use strict';
    var menu = document.getElementById('appSidebar');
    var overlay = document.querySelector('.sidebar-overlay');
    var button = document.getElementById('menuButton');
    var main = document.querySelector('.main-content');
    if (!menu || !overlay || !button || !main) {
        return;
    }

    function setOpen(open) {
        if (open === menu.classList.contains('show')) {
            return;
        }
        menu.classList.toggle('show', open);
        overlay.classList.toggle('show', open);
        document.body.classList.toggle('sidebar-open', open);
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        main.inert = open;
        (open ? menu : button).focus({ preventScroll: true });
    }

    window.toggleSidebar = function () {
        setOpen(!menu.classList.contains('show'));
    };
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setOpen(false);
        }
    });
    window.matchMedia('(min-width: 992px)').addEventListener('change', function (event) {
        if (event.matches) {
            setOpen(false);
        }
    });
})();

/**
 * Chart.js: axis, grid and legend colours follow the theme, and amounts (value axes and tooltips)
 * are hidden in privacy mode. Applies to every chart, whether it was created before this file ran
 * or later, and redraws them when one of the switches changes ("displaychange", see header.php).
 */
(function () {
    'use strict';
    var originals = new WeakMap(); // chart -> what the page itself asked for
    var registered = false;

    function isPrivate() {
        return document.body.classList.contains('privacy-mode');
    }

    function colours() {
        var dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        return dark ? { text: '#b3bdc8', grid: 'rgba(240, 246, 252, 0.12)' } : { text: '#4b5563', grid: 'rgba(0, 0, 0, 0.08)' };
    }

    function prepare(chart) {
        var options = chart.config.options;
        var scales = options.scales || {};
        var plugins = options.plugins = options.plugins || {};
        var legend = plugins.legend;
        var tooltip = plugins.tooltip;
        var colour = colours();
        var hide = isPrivate();
        var original = originals.get(chart);

        if (tooltip === undefined) {
            tooltip = plugins.tooltip = {};
        }
        if (!original) {
            original = { ticks: {}, tooltip: !tooltip || tooltip.enabled };
            originals.set(chart, original);
        }
        if (tooltip) {
            tooltip.enabled = hide ? false : original.tooltip !== false;
        }
        if (legend !== false) {
            legend = plugins.legend = legend || {};
            legend.labels = legend.labels || {};
            legend.labels.color = colour.text;
        }
        Object.keys(scales).forEach(function (id) {
            var scale = scales[id];
            if (!scale || typeof scale !== 'object') {
                return;
            }
            scale.ticks = scale.ticks || {};
            scale.grid = scale.grid || {};
            scale.ticks.color = colour.text;
            scale.grid.color = colour.grid;
            if (scale.title) {
                scale.title.color = colour.text;
            }
            if (scale.type === 'category' || scale.type === 'time' || scale.type === 'timeseries') {
                return; // names and dates, no amounts
            }
            if (!(id in original.ticks)) {
                original.ticks[id] = scale.ticks.display !== false;
            }
            scale.ticks.display = hide ? false : original.ticks[id];
        });
    }

    function refresh() {
        if (!registered) {
            return;
        }
        var colour = colours();
        Chart.defaults.color = colour.text;
        Chart.defaults.borderColor = colour.grid;
        Object.keys(Chart.instances).forEach(function (id) {
            var chart = Chart.instances[id];
            prepare(chart);
            if (isPrivate() && chart.tooltip) {
                chart.tooltip.setActiveElements([], { x: 0, y: 0 });
            }
            chart.update('none');
        });
    }

    function setup() {
        if (!registered && window.Chart && window.Chart.register) {
            registered = true;
            Chart.register({ id: 'displaySettings', beforeInit: prepare });
            refresh();
            document.body.classList.add('charts-ready');
        }
    }

    setup();
    document.addEventListener('DOMContentLoaded', setup);
    window.addEventListener('load', function () {
        setup();
        document.body.classList.add('charts-ready'); // canvases that are not charts
    });
    document.addEventListener('displaychange', refresh);
})();

/**
 * A page restored from the back/forward cache shows the numbers from when it was left
 * (e.g. Back after adding an expense or a card payment). Reload it so figures are current.
 */
window.addEventListener('pageshow', function (event) {
    if (event.persisted) {
        window.location.reload();
    }
});
