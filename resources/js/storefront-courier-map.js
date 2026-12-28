// The courier's OWN office / locker map in the checkout (COUR-2b, courier-integration-design.md 4.4): an extra way to make the choice the list
// makes. NOTHING of a courier is loaded until the button is pressed: the map's address is asked from our server then, the iframe is created then
// and removed when the dialog closes.
//
// THE MESSAGE IS NOT TRUSTED. It is read only when it comes from the open iframe AND from the courier's exact origin; only the point's reference
// is taken from it (never a name, an address or markup), and our own server says whether we have such a point.
import { api } from './storefront-cart.js';

var LOAD_TIMEOUT_MS = 10000;

/**
 * What each courier's map sends when a point is chosen (verified 2026-12-04): the one field that is its reference, by the SHAPE of the message. Which
 * courier speaks which shape is the server's (CourierDirectory, in the dialog's `data-couriers`: code -> shape): no courier code is written in this file.
 */
var REFERENCE = {
    locker: function (data) { return data.boxnowLockerId; },
    office: function (data) { return data.office ? data.office.code : undefined; },
    point: function (data) { return data.id; },
};

/** The server's map of courier code -> message shape ({} when the page gave none or it is not an object). */
export function courierShapes(dialog) {
    try {
        var shapes = JSON.parse(dialog.getAttribute('data-couriers') || '{}');

        return shapes !== null && typeof shapes === 'object' ? shapes : {};
    } catch (error) {
        return {};
    }
}

/** The reference in a courier's message, or null: a short code or a whole number, nothing else. `shapes` is courierShapes(dialog). */
export function mapReference(carrier, data, shapes) {
    var shape = Object.prototype.hasOwnProperty.call(shapes, carrier) ? shapes[carrier] : undefined;

    if (! Object.prototype.hasOwnProperty.call(REFERENCE, shape) || data === null || typeof data !== 'object') {
        return null;
    }

    var value = REFERENCE[shape](data);

    if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
        value = String(value);
    }

    return typeof value === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(value) ? value : null;
}

/**
 * @param {HTMLElement} entry  the button's block, under the list
 * @param {HTMLDialogElement} dialog
 * @param {{context: function(): ?{carrier: string, kind: string, name: string, settlement: ?string}, onPoint: function(object, object): void}} hooks
 * @returns {{show: function(boolean): void}}
 */
export function createCourierMap(entry, dialog, hooks) {
    var opener = entry.querySelector('[data-sf-map-open]');
    var status = entry.querySelector('[data-sf-map-status]');
    var title = dialog.querySelector('.sf-map-title');
    var body = dialog.querySelector('[data-sf-map-body]');
    var loading = dialog.querySelector('[data-sf-map-loading]');
    var failedLine = dialog.querySelector('[data-sf-map-failed]');
    var shapes = courierShapes(dialog);
    var open = null; // the open map: {context, frame, origin, timer, busy}

    function fail(mine) {
        if (open !== mine) {
            return;
        }

        window.clearTimeout(mine.timer);
        loading.hidden = true;
        failedLine.hidden = false;

        if (mine.frame !== null) {
            mine.frame.remove();
            mine.frame = null;
        }
    }

    function close() {
        if (open === null) {
            return;
        }

        window.clearTimeout(open.timer);
        window.removeEventListener('message', receive);

        if (open.frame !== null) {
            open.frame.remove();
        }

        open = null;
        document.documentElement.classList.remove('sf-map-locked');

        if (dialog.open) {
            dialog.close();
        }

        opener.focus();
    }

    async function receive(event) {
        var mine = open;

        if (mine === null || mine.frame === null || event.origin !== mine.origin || event.source !== mine.frame.contentWindow) {
            return;
        }

        var data = event.data;

        if (shapes[mine.context.carrier] === 'locker' && data !== null && typeof data === 'object' && data.boxnowClose !== undefined) {
            close();

            return;
        }

        var reference = mapReference(mine.context.carrier, data, shapes);

        if (reference === null || mine.busy) {
            return;
        }

        mine.busy = true;

        var result;

        try {
            result = await api('GET', '/api/shipping/pickup-points/' + encodeURIComponent(mine.context.carrier) + '/' + encodeURIComponent(reference) + '?kind=' + encodeURIComponent(mine.context.kind));
        } catch (e) {
            result = null;
        }

        // closed while we asked: the customer did not wait for this choice
        if (open !== mine) {
            return;
        }

        close();

        var found = result !== null && result.status === 200 && result.data && result.data.data;

        if (! found || ! found.point || ! found.settlement) {
            status.textContent = dialog.getAttribute('data-unavailable');

            return;
        }

        hooks.onPoint(found.point, found.settlement);
    }

    async function start() {
        var context = hooks.context();

        if (context === null || open !== null) {
            return;
        }

        var mine = { context: context, frame: null, origin: '', timer: 0, busy: false };

        open = mine;
        status.textContent = '';
        loading.hidden = false;
        failedLine.hidden = true;
        title.textContent = dialog.getAttribute('data-title').replace(':courier', function () { return context.name; });
        document.documentElement.classList.add('sf-map-locked');
        dialog.showModal();
        window.addEventListener('message', receive);
        mine.timer = window.setTimeout(function () { fail(mine); }, LOAD_TIMEOUT_MS);

        var result;

        try {
            result = await api('GET', '/api/shipping/map?carrier=' + encodeURIComponent(context.carrier) + '&kind=' + encodeURIComponent(context.kind)
                + (context.settlement === null ? '' : '&settlement=' + encodeURIComponent(context.settlement)));
        } catch (e) {
            result = null;
        }

        // closed meanwhile, or already given up
        if (open !== mine || ! failedLine.hidden) {
            return;
        }

        var map = result !== null && result.status === 200 && result.data ? result.data.data : null;

        if (! map || typeof map.url !== 'string' || typeof map.origin !== 'string' || map.origin.indexOf('https://') !== 0 || map.url.indexOf(map.origin + '/') !== 0) {
            fail(mine);

            return;
        }

        var frame = document.createElement('iframe');

        frame.className = 'sf-map-frame';
        frame.setAttribute('title', title.textContent);
        frame.setAttribute('allow', 'geolocation');
        frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups');
        frame.addEventListener('load', function () {
            window.clearTimeout(mine.timer);
            loading.hidden = true;
        });
        frame.setAttribute('src', map.url);
        mine.origin = map.origin;
        mine.frame = frame;
        body.appendChild(frame);
    }

    opener.addEventListener('click', start);
    dialog.querySelector('[data-sf-map-close]').addEventListener('click', close);
    // Esc closes a modal dialog by itself: the same clean-up
    dialog.addEventListener('close', close);

    return {
        /** The button is there only for a method whose courier offers a map, while the list is what the customer fills in. */
        show: function (on) {
            if (entry.hidden === on) {
                status.textContent = '';
            }

            entry.hidden = ! on;
        },
    };
}
