/**
 * Phone/browser notifications: the buttons on notifications.php, and the owner check that stops
 * alerts on a shared device when another person signs in.
 *
 * Settings come from the script tag: data-base, data-user, data-csrf and (only needed to turn
 * notifications on) data-key. Safe to include on every page: without the buttons it only does the
 * owner check, which costs one request the first time a user is seen on a device.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    if (window.pushLoaded || !script) {
        return;
    }
    window.pushLoaded = true;

    var config = script.dataset;
    var api = config.base + 'push_actions.php';
    var supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    var OWNER_KEY = 'pushOwner'; // "<user id>:<endpoint hash>" once the server confirmed it

    function remember(value) {
        try {
            value ? localStorage.setItem(OWNER_KEY, value) : localStorage.removeItem(OWNER_KEY);
        } catch (e) { /* storage blocked: the check simply runs again next time */ }
    }

    function remembered() {
        try {
            return localStorage.getItem(OWNER_KEY);
        } catch (e) {
            return null;
        }
    }

    async function readJson(response) {
        var type = response.headers.get('Content-Type') || '';
        if (type.indexOf('application/json') === -1) {
            throw new Error('Your session has ended. Reload the page and try again.');
        }
        var data = await response.json();
        if (!response.ok) {
            throw new Error(data.error || 'Something went wrong. Please try again.');
        }
        return data;
    }

    function post(action, fields) {
        var body = new URLSearchParams(Object.assign({ action: action, csrf_token: config.csrf }, fields || {}));
        return fetch(api, { method: 'POST', body: body, credentials: 'same-origin', cache: 'no-store' }).then(readJson);
    }

    async function hash(endpoint) {
        var digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(endpoint));
        return Array.from(new Uint8Array(digest), function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    }

    function keyBytes(base64Url) {
        var base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(base64 + '='.repeat((4 - base64.length % 4) % 4));
        return Uint8Array.from(raw, function (c) { return c.charCodeAt(0); });
    }

    function sameKey(subscription, key) {
        var used = subscription.options && subscription.options.applicationServerKey;
        if (!used) {
            return true; // the browser does not tell
        }
        var a = new Uint8Array(used);
        return a.length === key.length && a.every(function (b, i) { return b === key[i]; });
    }

    async function currentSubscription() {
        var registration = await navigator.serviceWorker.getRegistration(config.base);
        return registration ? registration.pushManager.getSubscription() : null;
    }

    /** End this browser's notifications on the server and locally. */
    async function release(subscription) {
        await post('unsubscribe', { endpoint: subscription.endpoint });
        await subscription.unsubscribe();
        remember(null);
        // Alerts of the previous person may still be on the screen
        var registration = await navigator.serviceWorker.getRegistration(config.base);
        if (registration && registration.getNotifications) {
            (await registration.getNotifications()).forEach(function (n) { n.close(); });
        }
    }

    /**
     * The endpoint hash when this device is registered to the signed-in user, else null.
     * A registration of somebody else is ended here.
     */
    async function checkOwner(trustMemory) {
        var subscription = await currentSubscription();
        if (!subscription) {
            remember(null);
            return null;
        }
        var id = await hash(subscription.endpoint);
        if (trustMemory && remembered() === config.user + ':' + id) {
            return id;
        }
        var answer = await fetch(api + '?action=unread&device=' + id, { credentials: 'same-origin', cache: 'no-store' }).then(readJson);
        if (answer.mine) {
            remember(config.user + ':' + id);
            return id;
        }
        if (answer.known) {
            await release(subscription);
        }
        return null;
    }

    var state = document.getElementById('pushState');
    if (!state) {
        if (supported) {
            checkOwner(true).catch(function () { /* checked again on the next page */ });
        }
        return;
    }

    // ── notifications.php ───────────────────────────────────────────────────

    var buttons = {
        enable: document.getElementById('pushEnable'),
        disable: document.getElementById('pushDisable'),
        test: document.getElementById('pushTest')
    };

    function show(text, visible) {
        state.textContent = text;
        Object.keys(buttons).forEach(function (name) {
            if (buttons[name]) {
                buttons[name].hidden = visible.indexOf(name) === -1;
                buttons[name].disabled = false;
            }
        });
    }

    async function refresh(message) {
        var id = await checkOwner(false);
        document.querySelectorAll('[data-push-device]').forEach(function (badge) {
            badge.hidden = badge.getAttribute('data-push-device') !== id;
        });
        if (id) {
            show(message || 'Notifications are on for this device.', ['disable', 'test']);
        } else if (Notification.permission === 'denied') {
            show('Notifications are blocked for this site. Allow them in the browser’s site settings, then reload this page.', []);
        } else {
            show(message || 'Notifications are off for this device.', ['enable']);
        }
    }

    async function enable() {
        // Ask first: Safari only allows the question directly after a tap
        var permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            return refresh(permission === 'denied' ? null : 'Notifications stay off because they were not allowed.');
        }
        await navigator.serviceWorker.register(config.base + 'sw.js');
        var registration = await navigator.serviceWorker.ready;
        var key = keyBytes(config.key);
        var subscription = await registration.pushManager.getSubscription();
        if (subscription && !sameKey(subscription, key)) {
            await subscription.unsubscribe();
            subscription = null;
        }
        subscription = subscription || await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
        var keys = subscription.toJSON().keys || {};
        try {
            await post('subscribe', { endpoint: subscription.endpoint, p256dh: keys.p256dh || '', auth: keys.auth || '' });
        } catch (e) {
            await subscription.unsubscribe();
            throw e;
        }
        window.location.reload(); // shows the new device in the list
    }

    async function disable() {
        var subscription = await currentSubscription();
        if (subscription) {
            await release(subscription);
        }
        window.location.reload();
    }

    async function test() {
        var answer = await post('test');
        return refresh(answer.sent > 0
            ? 'Test sent. It should appear within a few seconds.'
            : 'The test could not be delivered. Turn notifications off and on again, then retry.');
    }

    function wire(button, action) {
        if (!button) {
            return;
        }
        button.addEventListener('click', function () {
            button.disabled = true;
            action().catch(function (e) {
                state.textContent = e.message;
                button.disabled = false;
            });
        });
    }

    wire(buttons.enable, enable);
    wire(buttons.disable, disable);
    wire(buttons.test, test);

    if (!supported) {
        show(/iPhone|iPad/.test(navigator.userAgent)
            ? 'On iPhone and iPad, add this app to the Home Screen first. The steps are on this page.'
            : 'This browser does not support notifications.', []);
        return;
    }
    refresh().catch(function (e) { show(e.message, []); });
})();
