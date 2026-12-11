// The storefront's checkout script (stage C1, C1b): drives the one-page checkout on the EXISTING API (GET /api/cart,
// POST /api/shipping/quote, POST /api/checkout). Plain JavaScript, no framework. It reuses storefront-cart.js for the cookie
// gate, the API call with its CSRF handling, the price format and the safe DOM helpers: ONE implementation of each.
//
// Everything that comes from the API is put on the page with textContent / setAttribute, never as markup. Prices are the
// API's own minor units, written in the shop's price format; the only arithmetic is the display sum of the goods the quote
// reports plus the delivery price the customer chose (the order total is goods + shipping, domain rule), the same sum the
// order will carry. The page never prices or decides "free" itself: it shows what the API answered.
//
// The form's markup and labels are server-rendered (resources/views/storefront/checkout.blade.php); this script fills the
// delivery choices, the summary and the totals, validates what the browser can, and submits.
//
// Delivery (storefront-design.md 2.11): ONE request, `delivery_type: "all"`, answers every kind of destination of every
// courier (shipping-domain-design.md 9.3.4). Before a place is typed it is a PREVIEW (indicative prices, no handles, no order);
// with a place it is FINAL. The choice is a (method, kind) pair: first the COURIER, then, if it serves more than one kind, the
// KIND from a native <select> ("To an office - 3.00 EUR"). Switching among already-quoted options needs no new request.
import { api, apiMessage, el, formatMoney, hasCartCookie, lineImage, localUrl, message, promotionBox, setCount, t } from './storefront-cart.js';
import { createPickupPicker } from './storefront-pickup-picker.js';
import { createPlaceSearch } from './storefront-place-search.js';
import { createCourierMap } from './storefront-courier-map.js';

var DEBOUNCE_MS = 500;
var STREET_FIELDS = ['postal_code', 'address_line_1', 'address_line_2'];
// ONE field: the customer types the office's address, name or code, whatever they know (checkout form v2, D3).
var PICKUP_FIELDS = ['pickup_point_address'];
var STALE_QUOTE_REASONS = ['shipping_price_changed', 'shipping_quote_expired', 'shipping_method_unavailable'];
var KIND_ORDER = ['address', 'office', 'locker'];
var REGION_MODES = ['optional', 'required', 'hidden'];
var NOTE_MAX = 1000;
var NOTE_WARN_AT = 0.9;
// A field the API names that has no input of its own is shown where the customer can act on it.
var FIELD_ALIAS = { settlement: 'city', carrier_code: 'shipping_method_id', pickup_point_kind: 'shipping_method_id' };

// The invoice block (order-context-design.md 9.3, stage C2-A): its inputs are named `invoice_*`; the API names the same fields `invoice.*`.
var INVOICE_REQUIRED_ALWAYS = ['invoice_legal_name', 'invoice_country', 'invoice_city', 'invoice_postal_code', 'invoice_address_line_1'];
var INVOICE_API_ALIAS = { 'invoice.company_registration_number': 'invoice_registration_number' };

/** The input that carries an API field: `invoice.tax_id` is `invoice_tax_id`; every other field is its own name. */
function inputNameFor(apiName) {
    if (Object.prototype.hasOwnProperty.call(INVOICE_API_ALIAS, apiName)) {
        return INVOICE_API_ALIAS[apiName];
    }

    return apiName.indexOf('invoice.') === 0 ? 'invoice_' + apiName.slice('invoice.'.length) : apiName;
}

/** A country code the way PHP's strtoupper(trim()) reads it: ASCII letters only are upper-cased. */
function normalizeCountry(country) {
    return String(country).trim().replace(/[a-z]/g, function (letter) {
        return letter.toUpperCase();
    });
}

/**
 * The region rule for a country (checkout RN-1): the country's own entry wins, else the default; the code is compared after the
 * same normalisation PHP applies. EXACTLY CheckoutRegionPolicy::modeFor (a static test feeds both the same table of cases).
 */
function regionModeFor(policy, country) {
    var code = normalizeCountry(country);
    var fallback = policy && REGION_MODES.indexOf(policy.default) !== -1 ? policy.default : 'optional';
    var countries = policy && policy.countries && typeof policy.countries === 'object' ? policy.countries : {};

    if (Object.prototype.hasOwnProperty.call(countries, code) && REGION_MODES.indexOf(countries[code]) !== -1) {
        return countries[code];
    }

    return fallback;
}

/** The length of a text in Unicode CODE POINTS (an emoji is one), the way the server counts the note. */
function codePoints(text) {
    return Array.from(String(text));
}

/** The visible asterisk of a label: the same markup the server renders for an always-required field. */
function markerNode() {
    var marker = el('span', 'sf-required', '*');

    marker.setAttribute('aria-hidden', 'true');

    return marker;
}

function isPickupKind(kind) {
    return kind === 'office' || kind === 'locker';
}

function initCheckout(root) {
    var i18n = document.getElementById('sf-i18n');
    var form = root.querySelector('[data-sf-checkout-form]');
    var loading = root.querySelector('[data-sf-checkout-loading]');
    var summaryLines = root.querySelector('[data-sf-summary-lines]');
    var summaryTotals = root.querySelector('[data-sf-summary-totals]');
    var summaryPanel = root.querySelector('#sf-summary-panel');
    var summaryToggle = root.querySelector('[data-sf-summary-toggle]');
    var summaryToggleLabel = root.querySelector('[data-sf-summary-toggle-label]');
    var summaryToggleTotal = root.querySelector('[data-sf-summary-toggle-total]');
    var quoteStatus = root.querySelector('[data-sf-quote-status]');
    var hintLine = root.querySelector('[data-sf-shipping-hint]');
    var courierBox = root.querySelector('[data-sf-courier-box]');
    var courierList = root.querySelector('[data-sf-couriers]');
    var kindBox = root.querySelector('[data-sf-type-box]');
    var kindSelect = root.querySelector('[data-sf-kind-select]');
    var kindText = root.querySelector('[data-sf-kind-text]');
    var errorSummary = root.querySelector('[data-sf-error-summary]');
    var statusLine = root.querySelector('[data-sf-checkout-status]');
    var placeOrder = root.querySelector('[data-sf-place-order]');
    var addressBox = root.querySelector('[data-sf-address-fields]');
    var postalBox = root.querySelector('[data-sf-postal-field]');     // the postal code next to the place: shown for a street address and before a kind is chosen
    var pickupBox = root.querySelector('[data-sf-pickup-fields]');
    var pickerHost = root.querySelector('[data-sf-picker]');           // COUR-2a: the list picker (absent on a page without it)
    var pickupManual = root.querySelector('[data-sf-pickup-manual]');   // the free-text field's wrapper
    var regionBox = root.querySelector('[data-sf-region-field]');
    var noteCounter = root.querySelector('[data-sf-note-counter]');
    var promoHost = root.querySelector('[data-sf-promo]');
    var termsBox = form.elements.terms_accepted || null;          // the terms checkbox exists only when the merchant asks for it
    var invoiceToggle = form.elements.invoice_requested || null;  // the invoice box exists only when the merchant offers invoices
    var invoiceRoot = root.querySelector('[data-sf-invoice]');
    var invoiceBox = root.querySelector('[data-sf-invoice-block]');
    var invoiceCompanyBox = root.querySelector('[data-sf-invoice-company]');
    var invoiceCopy = root.querySelector('[data-sf-invoice-copy]');
    var defaultOrderLabel = placeOrder.textContent;               // the button's own label; a payment method may replace it while chosen
    var layout = root.querySelector('[data-sf-checkout-layout]');
    var promoError = root.querySelector('[data-sf-promo-error]');

    var cartUrl = localUrl(i18n ? i18n.getAttribute('data-cart-url') : null) || '/cart';
    var regionPolicy = { default: 'optional', countries: {} };

    try {
        var rawPolicy = root.getAttribute('data-region-policy');

        if (rawPolicy) {
            regionPolicy = JSON.parse(rawPolicy);
        }
    } catch (e) {
        // an unreadable policy is "optional": the server stays the authority and answers a 422 on `region` when it is required
    }

    var invoiceRules = {};     // ISO code => the merchant's rule for it (labels and requirements; never a format)
    var invoiceCountryTouched = false; // the customer chose the invoice country (or copied the delivery address): it stops following the delivery country

    try {
        var rawInvoiceRules = invoiceRoot ? invoiceRoot.getAttribute('data-invoice-rules') : null;

        if (rawInvoiceRules) {
            invoiceRules = JSON.parse(rawInvoiceRules);
        }
    } catch (e) {
        // an unreadable rule set is "no rules": the generic rule applies and the server stays the judge
    }

    var cart = null;
    var cartId = null;
    var quote = null;          // the last `all` answer (it carries the goods figure and whether it is a preview)
    var couriers = [];         // [{key, name, fromMinor, currency, options: [{id, kind, method, dest, price}]}]
    var selection = null;      // {id, handle, priceMinor, currency, kind, carrier, final}
    var chosenCourier = null;  // the key of the courier the customer picked
    var preferredCourier = null; // the (courier, method, kind) the customer last chose: kept across re-quotes while still offered
    var preferredMethod = null;
    var preferredKind = null;
    var timer = null;
    var quoteInFlight = false;
    var quoteDirty = false;    // the destination changed while a quote was running: that answer is stale
    var quotePending = false;  // a new quote is scheduled or running: the chosen handle may be outdated
    var submitting = false;
    var termsStale = false;    // the terms changed while the form was filled: the page must be reloaded to show the new version
    var paymentLocked = false; // every payment method was refused for this customer (a block, cod-protection-design.md 4): nothing can be ordered here
    var promoBusy = false;     // a promo request (and the reload and re-quote it starts) is running
    var promoCompare = null;   // the chosen option and its price before a promo change: the first fresh quote is compared with it
    var announcedMinor = null; // the delivery price the status line last announced as changed (until the next press)

    function fieldValue(name) {
        var node = form.elements[name];

        return node && typeof node.value === 'string' ? node.value.trim() : '';
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    /** The kind of the chosen option: 'address' | 'office' | 'locker' | null (nothing chosen yet). */
    function deliveryKind() {
        return selection === null ? null : selection.kind;
    }

    /** What the API calls it: 'street_address' | 'pickup_point' | null. */
    function deliveryType() {
        var kind = deliveryKind();

        if (kind === null) {
            return null;
        }

        return isPickupKind(kind) ? 'pickup_point' : 'street_address';
    }

    function kindLabel(kind) {
        var known = { address: 'ck_kind_address', office: 'ck_kind_office', locker: 'ck_kind_locker' };

        return known[kind] ? t(known[kind]) : '';
    }

    /**
     * The requirement of a field that CHANGES on this page (the street line by kind, the pick-up field by kind, the region by country):
     * `required`, `aria-required` and the label's asterisk all follow ONE state, so the marker can never disagree with the rule
     * (checkout form v2, section 4). The always-required fields carry their marker in the server-rendered markup.
     */
    /**
     * CHK-fix-1: the browser's own check cannot focus a control that is not on screen («An invalid form control ... is not focusable») and then blocks the
     * submit silently. Whatever state the page was left in, a field the customer cannot see is never `required`; the server validates every field anyway.
     */
    function releaseHiddenRequired() {
        Array.prototype.forEach.call(form.elements, function (input) {
            if (input.name && input.required && input.type !== 'hidden' && input.offsetParent === null && typeof input.getClientRects === 'function' && input.getClientRects().length === 0) {
                setRequired(input.name, false);
            }
        });
    }

    // the browser validates BEFORE it fires `submit`: the guard has to run on the button's own click (and so also on Enter, which clicks the default button)
    placeOrder.addEventListener('click', releaseHiddenRequired, true);

    function setRequired(name, on) {
        var input = form.elements[name];
        var label = input && input.id ? root.querySelector('label[for="' + input.id + '"]') : null;
        var marker = label ? label.querySelector('[data-sf-marker]') : null;

        input.required = on;

        if (on) {
            input.setAttribute('aria-required', 'true');
        } else {
            input.removeAttribute('aria-required');
        }

        if (on && label && ! marker) {
            marker = markerNode();
            marker.setAttribute('data-sf-marker', 'true');
            label.appendChild(marker);
        } else if (! on && marker) {
            label.removeChild(marker);
        }
    }

    function pointFieldsFilled() {
        if (pickerOn()) {
            return picker.chosenId() !== '';
        }

        return PICKUP_FIELDS.every(function (name) {
            return fieldValue(name) !== '';
        });
    }

    /** The payment method that is chosen, or null (none is, until the customer picks one after a refusal). */
    function chosenPayment() {
        return form.querySelector('input[name="payment_method"]:checked');
    }

    /**
     * The API refused the chosen method for this customer: `payment_method_blocked` (cod-protection-design.md 4). The answer is deliberately
     * neutral and so is the page: every BLOCKABLE method (cash on delivery) is marked unavailable and unchosen, and the customer is told to choose
     * another; when no other method remains the order button is locked and she is told to contact the shop. Never "blocked", never which identifier.
     * There is no pre-check: this happens only as the answer to a real attempt.
     */
    function applyBlockedPayment() {
        var remaining = 0;

        form.querySelectorAll('input[name="payment_method"]').forEach(function (radio) {
            if (radio.getAttribute('data-blockable') === '1') {
                radio.checked = false;
                radio.disabled = true;
                radio.setAttribute('aria-disabled', 'true');
                radio.setAttribute('data-state', 'unavailable');
            } else if (! radio.disabled) {
                remaining += 1;
            }
        });

        var text = remaining === 0 ? t('ck_contact_shop') : t('ck_payment_unavailable');
        var holder = root.querySelector('[data-sf-error-for="payment_method"]');

        paymentLocked = remaining === 0;
        holder.textContent = text;
        holder.hidden = false;
        refreshOrderLabel();
        showSummary([{ field: null, text: text }]);
    }

    function refreshOrderLabel() {
        var chosen = form.querySelector('input[name="payment_method"]:checked');
        var label = chosen ? chosen.getAttribute('data-place-order-label') : null;

        placeOrder.textContent = label ? label : defaultOrderLabel;
    }

    function refreshPlaceOrder() {
        // Never while a quote is unfinished, before a FINAL (non-preview) price is chosen, or while a pick-up point is half typed.
        placeOrder.disabled = submitting || promoBusy || termsStale || paymentLocked || chosenPayment() === null || cart === null || selection === null || quotePending || ! selection.final || (isPickupKind(selection.kind) && ! pointFieldsFilled());
    }

    function setStatus(text, state) {
        message(statusLine, text);

        if (state) {
            statusLine.setAttribute('data-state', state);
        } else {
            statusLine.removeAttribute('data-state');
        }
    }

    // ------------------------------------------------------------------------------------------ errors

    function clearErrors() {
        errorSummary.hidden = true;
        clear(errorSummary);

        root.querySelectorAll('[data-sf-error-for]').forEach(function (node) {
            node.hidden = true;
            node.textContent = '';
        });

        form.querySelectorAll('[aria-invalid]').forEach(function (input) {
            input.removeAttribute('aria-invalid');

            // The field's own hint (the pick-up help line, the note counter) stays linked; only the error id goes.
            if (input.getAttribute('data-sf-describedby')) {
                input.setAttribute('aria-describedby', input.getAttribute('data-sf-describedby'));
            } else {
                input.removeAttribute('aria-describedby');
            }
        });
    }

    /** The summary at the top takes focus (role="alert"); every item links to its field. */
    function showSummary(items) {
        clear(errorSummary);
        errorSummary.appendChild(el('p', 'sf-error-summary-title', t('ck_errors_intro')));

        var list = el('ul', 'sf-error-summary-list');

        items.forEach(function (item) {
            var li = el('li', 'sf-error-summary-item');

            if (item.field && form.elements[item.field] && form.elements[item.field].id) {
                var link = el('a', '', item.text);
                link.setAttribute('href', '#' + form.elements[item.field].id);
                li.appendChild(link);
            } else {
                li.textContent = item.text;
            }

            list.appendChild(li);
        });

        errorSummary.appendChild(list);
        errorSummary.hidden = false;
        errorSummary.focus();
    }

    function fieldErrors(errors) {
        var items = [];

        Object.keys(errors).forEach(function (name) {
            var field = FIELD_ALIAS[name] || inputNameFor(name);
            var messages = Array.isArray(errors[name]) ? errors[name] : [errors[name]];
            var text = String(messages[0] === undefined ? '' : messages[0]);
            var holder = root.querySelector('[data-sf-error-for="' + field.replace(/[^a-z_0-9]/gi, '') + '"]');
            var input = form.elements[field];

            if (holder) {
                holder.textContent = text;
                holder.hidden = false;
            }

            if (input && holder && typeof input.setAttribute === 'function') {
                input.setAttribute('aria-invalid', 'true');
                input.setAttribute('aria-describedby', holder.id + (input.getAttribute('data-sf-describedby') ? ' ' + input.getAttribute('data-sf-describedby') : ''));
            }

            items.push({ field: field, text: text });

            // the chosen point is no longer offered: forget it and show the list again (the message stands beside the picker)
            if (name === 'pickup_point_id' && picker !== null) {
                picker.invalidate(text);

                // the message is at the picker: bring the picker into view
                if (pickerHost !== null && typeof pickerHost.scrollIntoView === 'function') {
                    pickerHost.scrollIntoView({ block: 'center', behavior: 'smooth' });
                }
            }
        });

        return items;
    }

    function clearFieldError(field) {
        var holder = root.querySelector('[data-sf-error-for="' + field + '"]');

        if (holder) {
            holder.hidden = true;
            holder.textContent = '';
        }
    }

    // ------------------------------------------------------------------------------------------- cart

    function renderSummary() {
        clear(summaryLines);

        (cart && Array.isArray(cart.lines) ? cart.lines : []).forEach(function (line) {
            var li = el('li', 'sf-summary-line');
            var picture = lineImage(line.image);

            if (picture) {
                var box = el('div', 'sf-summary-line-image');
                box.appendChild(picture);
                li.appendChild(box);
            }

            var info = el('div', 'sf-summary-line-info');
            info.appendChild(el('p', 'sf-summary-line-name', t('ck_item_count', { count: line.quantity, name: line.product_name === null || line.product_name === undefined ? line.sku : line.product_name })));

            var values = [];
            (Array.isArray(line.attributes) ? line.attributes : []).forEach(function (attribute) {
                values.push(attribute.value);
            });

            if (values.length > 0) {
                info.appendChild(el('p', 'sf-summary-line-label', values.join(' / ')));
            }

            li.appendChild(info);
            li.appendChild(el('p', 'sf-summary-line-total', formatMoney(line.line_total)));
            summaryLines.appendChild(li);
        });

        // No lines (nothing loaded yet, or an empty cart): there is no peek to show, so no empty strip.
        summaryPanel.hidden = ! (cart && Array.isArray(cart.lines) && cart.lines.length > 0);

        renderPromo();
        renderTotals();
        scheduleSummaryFit();
    }

    // ------------------------------------------------------------------------------------------ the sticky summary

    var fitTimer = null;

    /** Debounced: measure and place the summary again (a resize, or a change of its content). */
    function scheduleSummaryFit() {
        window.clearTimeout(fitTimer);
        fitTimer = window.setTimeout(fitSummary, 120);
    }

    /**
     * Desktop only (>= 1024px). The summary is `position: sticky`; its top is `--sf-summary-top`: the header's height + 8px, or, when the
     * summary starts lower than that, its own natural top minus 24px, so it moves at most ~24px before it sticks and its top is never
     * covered by the sticky header. A summary taller than the space below that top gets a scrolling ITEM LIST (max-height), while the
     * promo box and the totals stay in view. The mobile panel is not touched.
     */
    function fitSummary() {
        if (typeof summaryPanel.getBoundingClientRect !== 'function' || ! layout || typeof layout.getBoundingClientRect !== 'function') {
            return;
        }

        if (window.innerWidth < 1024) {
            summaryPanel.style.removeProperty('--sf-summary-top');
            summaryLines.style.removeProperty('max-height');
            summaryLines.style.removeProperty('overflow-y');

            return;
        }

        var header = document.querySelector('header');
        var headerHeight = header && typeof header.getBoundingClientRect === 'function' ? header.getBoundingClientRect().height : 0;
        var naturalTop = layout.getBoundingClientRect().top + (window.pageYOffset || 0);
        var top = Math.max(headerHeight + 8, naturalTop - 24);

        summaryPanel.style.setProperty('--sf-summary-top', Math.round(top) + 'px');

        // Is the summary taller than the viewport below its top? Then only the item list scrolls.
        summaryLines.style.removeProperty('max-height');
        summaryLines.style.removeProperty('overflow-y');

        var available = window.innerHeight - top - 16;
        var panelHeight = summaryPanel.getBoundingClientRect().height;
        var linesHeight = summaryLines.getBoundingClientRect().height;

        if (panelHeight > available && linesHeight > 0) {
            summaryLines.style.setProperty('max-height', Math.max(120, Math.floor(linesHeight - (panelHeight - available))) + 'px');
            summaryLines.style.setProperty('overflow-y', 'auto');
        }
    }

    // ------------------------------------------------------------------------------------------- promo code

    /** The cart page's promo box (ONE implementation, storefront-cart.js), in the summary: it only ever fills its own host, never the form. */
    function renderPromo() {
        clear(promoHost);
        promoHost.hidden = cart === null;

        if (cart !== null) {
            promoHost.appendChild(promotionBox(cart, runPromo, { compact: true }));

            // The floating label (CSS only) needs a one-space placeholder; the label itself is the promo text, shown inside the field.
            var promoInput = promoHost.querySelector('input');

            if (promoInput) {
                promoInput.setAttribute('placeholder', ' ');
            }
        }
    }

    function lockPromo(locked) {
        promoHost.querySelectorAll('button, input').forEach(function (node) {
            node.disabled = locked;
        });
    }

    /**
     * What a promo call means on the checkout: lock the box and "Place order", ask, then on success reload the cart (the summary and the
     * totals follow) and ask for ONE fresh `all` quote (the goods total moved, thresholds and handles may too; the (courier, method, kind)
     * is kept by renderQuote when still offered). The form's fields are never touched. An error stays under the field.
     */
    async function runPromo(call) {
        if (promoBusy || submitting) {
            return;
        }

        promoBusy = true;
        promoError.hidden = true;
        promoError.textContent = '';
        lockPromo(true);
        refreshPlaceOrder();

        try {
            var result = await call();

            if (result.status >= 200 && result.status < 300) {
                promoCompare = selection !== null && selection.final ? { id: selection.id, kind: selection.kind, minor: selection.priceMinor } : null;

                // The goods figure of the old quote is stale now: until the new quote the totals use the cart's own total.
                if (quote !== null) {
                    quote.goods_after_discount = null;
                }

                if (await loadCart()) {
                    scheduleQuote(true);
                }
            } else {
                promoError.textContent = apiMessage(result);
                promoError.hidden = false;
            }
        } catch (e) {
            promoError.textContent = t('generic_error');
            promoError.hidden = false;
        }

        promoBusy = false;
        lockPromo(false);
        refreshPlaceOrder();
    }

    function renderTotals() {
        clear(summaryTotals);

        if (cart === null) {
            summaryToggleTotal.textContent = '';

            return;
        }

        function row(caption, text, className) {
            var wrap = el('div', 'sf-cart-total-row ' + (className || ''));
            wrap.appendChild(el('dt', 'sf-cart-total-caption', caption));
            wrap.appendChild(el('dd', 'sf-cart-total-amount', text));
            summaryTotals.appendChild(wrap);
        }

        row(t('subtotal'), formatMoney(cart.subtotal));

        // CHK-PP-2: «Доставка · Еконт, до офис» once a courier is chosen; nothing more before that
        var courier = chosenCourier === null ? null : findCourier(chosenCourier);
        var delivery = t('ck_delivery');

        if (courier !== null) {
            var name = courier.name === null ? (selection === null ? t('ck_courier_other') : selection.carrier) : courier.name;

            delivery += ' · ' + name + (selection === null ? '' : ', ' + kindLabel(selection.kind).toLowerCase());
        }

        if (cart.promotion && cart.promotion.valid && cart.promotion.discount_amount) {
            var discount = cart.promotion.discount_amount;
            row(t('discount', { code: cart.promotion.code }), formatMoney({ minor: -Math.abs(discount.minor), currency: discount.currency }), 'sf-cart-total-discount');
        }

        var goods = quote && quote.goods_after_discount ? quote.goods_after_discount : cart.total;

        // A PREVIEW price is indicative: it is never summed into a total the customer could take for the final one.
        if (selection === null || ! selection.final) {
            row(delivery, t('ck_to_be_chosen'));
            row(t('total'), formatMoney(goods) + ' + ' + t('ck_delivery').toLowerCase(), 'sf-cart-total-grand');
            summaryToggleTotal.textContent = formatMoney(goods);

            return;
        }

        var grand = formatMoney({ minor: goods.minor + selection.priceMinor, currency: goods.currency });

        var price = formatMoney({ minor: selection.priceMinor, currency: selection.currency });

        // CHK-PP-3: only the amount (a free delivery reads as zero), kept on one line at the right; the caption may wrap
        row(delivery, price, 'sf-cart-total-delivery');
        row(t('total'), grand, 'sf-cart-total-grand');
        // The collapsed bar on a narrow screen carries the same total and follows the delivery choice.
        summaryToggleTotal.textContent = grand;
    }

    async function loadCart() {
        if (! hasCartCookie()) {
            window.location.replace(cartUrl);

            return false;
        }

        try {
            var result = await api('GET', '/api/cart');

            if (result.status !== 200 || ! result.data || ! Array.isArray(result.data.lines) || result.data.lines.length === 0 || result.data.cart_id === null) {
                window.location.replace(cartUrl);

                return false;
            }

            cart = result.data;
            cartId = result.data.cart_id;
            setCount(cart);
            renderSummary();
            refreshPlaceOrder();

            return true;
        } catch (e) {
            message(quoteStatus, t('generic_error'));

            return false;
        }
    }

    // ------------------------------------------------------------------ ACC-3c: the account, the saved addresses, the other recipient
    //
    // The page itself is the SAME for a guest and a signed-in customer (cookie-free, cacheable). Who is signed in, and the saved addresses, are learned
    // here from the account API AFTER load; a guest (401) keeps the plain form. Everything the API says is validated again and written with textContent.

    var account = null;        // {email} while signed in (GET /api/account/me), else null
    var saved = [];            // the account's addresses, cleaned: closed lists, strings only
    var savedMode = 'new';     // 'saved' = a saved row is chosen and shown without its fields | 'edit' = «Промени» (fields shown) | 'new' = typed
    var savedId = null;
    var savedAuto = false;     // «new» only because nothing saved fit the courier and kind for a moment (not the customer's choice): a saved row is taken again when one fits
    var savedPending = false;  // the first choice (the default address) has not been made yet
    var savedExpanded = false; // «Още адреси (N)» was pressed
    var savedSignature = '';
    var loginHint = root.querySelector('[data-sf-login-hint]');
    var orderAs = root.querySelector('[data-sf-order-as]');
    var orderAsEmail = root.querySelector('[data-sf-order-as-email]');
    var logoutButton = root.querySelector('[data-sf-logout]');
    var emailField = root.querySelector('[data-sf-email-field]');
    var recipientToggle = root.querySelector('[data-sf-recipient-toggle]');
    var recipientField = root.querySelector('[data-sf-recipient-field]');
    var savedBox = root.querySelector('[data-sf-saved]');
    var savedList = root.querySelector('[data-sf-saved-list]');
    var savedMore = root.querySelector('[data-sf-saved-more]');
    var SAVED_SHOWN = 3;
    var SAVED_TEXT_FIELDS = ['recipient_first_name', 'recipient_last_name', 'phone', 'country', 'city', 'postal_code', 'address_line_1', 'address_line_2', 'carrier_code', 'settlement', 'pickup_point_address', 'region'];

    /** The checkout-only texts travel as data attributes of the saved-address box (NOT in the i18n block every storefront page carries). */
    function savedText(name) {
        return savedBox.getAttribute('data-text-' + name) || '';
    }

    function sameText(a, b) {
        return String(a === null || a === undefined ? '' : a).trim().toLowerCase() === String(b === null || b === undefined ? '' : b).trim().toLowerCase();
    }

    /** One address of the API, validated: an id of digits, one of the two delivery types, strings or null, a closed pick-up kind. Anything else is dropped. */
    function cleanRow(raw) {
        if (! raw || typeof raw !== 'object' || ! /^[0-9]{1,19}$/.test(String(raw.id))) {
            return null;
        }

        // CHK-PP-2: the address book is STREET addresses only: a stored office or locker is never offered, and no point is remembered
        if (raw.delivery_type !== 'street_address') {
            return null;
        }

        var row = { id: String(raw.id), delivery_type: raw.delivery_type, is_default: raw.is_default === true };

        SAVED_TEXT_FIELDS.forEach(function (name) {
            row[name] = typeof raw[name] === 'string' ? raw[name].slice(0, 255) : null;
        });
        return row;
    }

    /** One line: name · street · city postcode. */
    function rowText(row) {
        var name = [row.recipient_first_name, row.recipient_last_name].filter(Boolean).join(' ');
        var place = [row.city, row.postal_code].filter(Boolean).join(' ');

        return [name, row.address_line_1, place].filter(Boolean).join(' · ');
    }

    function defaultRow() {
        for (var i = 0; i < saved.length; i += 1) {
            if (saved[i].is_default) {
                return saved[i];
            }
        }

        return saved.length > 0 ? saved[0] : null;
    }

    /** The saved addresses the chosen delivery can use: all of them for an address (or before a choice), none for an office or a locker. */
    function eligibleSaved() {
        var rows = isPickupKind(deliveryKind()) ? [] : saved;

        // the default first, the others in the order the API gave them
        return rows.filter(function (row) { return row.is_default; }).concat(rows.filter(function (row) { return ! row.is_default; }));
    }

    function setValue(name, value) {
        var node = form.elements[name];

        if (! node) {
            return;
        }

        if (node.tagName === 'SELECT') {
            var known = Array.prototype.some.call(node.options, function (option) { return option.value === value; });

            if (known) {
                node.value = value;
            }

            return;
        }

        node.value = value === null || value === undefined ? '' : value;
    }

    function fillFromRow(row) {
        setValue('recipient_first_name', row.recipient_first_name);
        setValue('recipient_last_name', row.recipient_last_name);
        setValue('phone', row.phone);
        setValue('country', row.country);

        setValue('city', row.city);
        setValue('postal_code', row.postal_code);
        setValue('address_line_1', row.address_line_1);
        setValue('address_line_2', row.address_line_2);
        setValue('region', row.region);
        setValue('pickup_point_address', '');

        applyRegionMode();
        followDeliveryCountry();
        placeTextSet();
    }

    /** «Нов адрес»: the name and the phone come from the default address (always editable); the address itself starts empty. */
    function prefillPerson() {
        var row = defaultRow();

        if (row !== null) {
            setValue('recipient_first_name', row.recipient_first_name);
            setValue('recipient_last_name', row.recipient_last_name);
            setValue('phone', row.phone);
        }
    }

    function clearAddressFields() {
        ['city', 'postal_code', 'address_line_1', 'address_line_2', 'region', 'pickup_point_address'].forEach(function (name) {
            setValue(name, '');
            clearFieldError(name);
        });
        placeTextSet();
    }

    function applySavedMode() {
        if (savedMode === 'saved') {
            form.setAttribute('data-sf-saved-mode', 'saved');
        } else {
            form.removeAttribute('data-sf-saved-mode');
        }
    }

    function chooseSaved(row, mode, quoteAgain) {
        // a saved address without a postcode (saved before it was required) is opened for editing: the empty required field must be seen
        if (mode === 'saved' && String(row.postal_code || '').trim() === '') {
            mode = 'edit';
        }

        savedAuto = false;
        savedId = row.id;
        savedMode = mode;
        fillFromRow(row);
        applySavedMode();
        savedSignature = '';
        renderSaved(eligibleSaved());

        if (quoteAgain) {
            scheduleQuote(true);
        }

        ensurePlaceResolved();
    }

    /** The delivery is to an address again: the address fields come back; who receives it stays as the customer has it now. */
    function returnToSaved(rows) {
        var person = ['recipient_first_name', 'recipient_last_name', 'phone'].map(function (name) {
            return [name, form.elements[name].value];
        });

        chooseSaved(rows[0], 'saved', true);
        person.forEach(function (pair) {
            if (pair[1] !== '') {
                form.elements[pair[0]].value = pair[1];
            }
        });
    }

    function chooseNew(quoteAgain) {
        savedAuto = false;
        savedId = null;
        savedMode = 'new';
        prefillPerson();
        clearAddressFields();
        applySavedMode();
        savedSignature = '';
        renderSaved(eligibleSaved());

        if (quoteAgain) {
            scheduleQuote(true);
        }
    }

    /** Called whenever the delivery choice changes (toggleDestination): re-filters the list and keeps the form consistent. */
    function refreshSaved() {
        if (account === null) {
            return;
        }

        var rows = eligibleSaved();
        var current = rows.filter(function (row) { return row.id === savedId; })[0];

        if (savedPending) {
            savedPending = false;

            if (rows.length > 0) {
                chooseSaved(rows[0], 'saved', false);

                return;
            }

            prefillPerson();
        } else if (savedMode === 'saved' && current === undefined) {
            if (rows.length > 0) {
                chooseSaved(rows[0], 'saved', true);

                return;
            }

            // an office or a locker: the usual place field, with what was filled kept; a delivery to an address brings the saved row back
            savedId = null;
            savedMode = 'new';
            savedAuto = true;
            applySavedMode();
        } else if (savedMode === 'new' && savedAuto && rows.length > 0) {
            savedAuto = false;
            returnToSaved(rows);

            return;
        } else if (savedMode === 'edit' && current === undefined) {
            savedId = null;
            savedMode = 'new';
            savedAuto = rows.length === 0;
            applySavedMode();
        }

        renderSaved(rows);
    }

    function renderSaved(rows) {
        var selectedIndex = rows.map(function (row) { return row.id; }).indexOf(savedId);

        if (selectedIndex >= SAVED_SHOWN) {
            savedExpanded = true;
        }

        var signature = [account === null ? 'x' : 'a', savedMode, savedId, savedExpanded ? 1 : 0, rows.map(function (row) { return row.id; }).join(',')].join('|');

        if (signature === savedSignature) {
            return;
        }

        savedSignature = signature;
        clear(savedList);

        if (account === null || rows.length === 0) {
            savedBox.hidden = true;
            savedMore.hidden = true;

            return;
        }

        savedBox.hidden = false;

        var shown = savedExpanded ? rows : rows.slice(0, SAVED_SHOWN);

        shown.forEach(function (row) {
            var selected = row.id === savedId && savedMode !== 'new';
            var wrap = el('div', 'sf-saved-row');
            var label = el('label', 'sf-choice');
            var radio = el('input');

            radio.setAttribute('type', 'radio');
            radio.setAttribute('name', 'saved_address');
            radio.setAttribute('value', row.id);
            radio.checked = selected;
            radio.addEventListener('click', function () {
                chooseSaved(row, 'saved', true);
            });
            label.appendChild(radio);
            label.appendChild(el('span', 'sf-saved-row-text', ' ' + rowText(row)));

            if (selected && savedMode === 'saved') {
                var edit = el('button', 'sf-link-button', savedText('change'));

                edit.setAttribute('type', 'button');
                edit.addEventListener('click', function (event) {
                    event.preventDefault();
                    savedMode = 'edit';
                    applySavedMode();
                    savedSignature = '';
                    renderSaved(eligibleSaved());
                });
                label.appendChild(edit);
            }

            wrap.appendChild(label);
            savedList.appendChild(wrap);
        });

        var newLabel = el('label', 'sf-choice');
        var newRadio = el('input');

        newRadio.setAttribute('type', 'radio');
        newRadio.setAttribute('name', 'saved_address');
        newRadio.setAttribute('value', 'new');
        newRadio.checked = savedMode === 'new';
        newRadio.addEventListener('click', function () {
            chooseNew(true);
        });
        newLabel.appendChild(newRadio);
        newLabel.appendChild(el('span', 'sf-saved-row-text', ' ' + savedText('new')));
        savedList.appendChild(newLabel);

        if (! savedExpanded && rows.length > SAVED_SHOWN) {
            savedMore.hidden = false;
            savedMore.textContent = savedText('more').replace(':count', String(rows.length - SAVED_SHOWN));
        } else {
            savedMore.hidden = true;
        }
    }

    /** The saved row the form still shows UNCHANGED (names, phone and every address field), or null: then the full fields go out and the server's dedupe decides. */
    function unchangedSavedRow() {
        if (account === null || savedMode !== 'saved' || savedId === null || selection === null) {
            return null;
        }

        var row = saved.filter(function (candidate) { return candidate.id === savedId; })[0];

        if (row === undefined || eligibleSaved().indexOf(row) === -1) {
            return null;
        }

        // an address without a postcode never goes out as its id: the full fields go, and the server asks for the postcode
        if (String(row.postal_code || '').trim() === '') {
            return null;
        }

        var same = fieldValue('recipient_first_name') === (row.recipient_first_name || '')
            && fieldValue('recipient_last_name') === (row.recipient_last_name || '')
            && fieldValue('phone') === (row.phone || '')
            && fieldValue('country') === (row.country || '')
            && fieldValue('city') === (row.city || '') && fieldValue('postal_code') === (row.postal_code || '')
            && fieldValue('address_line_1') === (row.address_line_1 || '') && fieldValue('address_line_2') === (row.address_line_2 || '');

        if (regionMode() !== 'hidden') {
            same = same && fieldValue('region') === (row.region || '');
        }

        return same ? row : null;
    }

    /** Signed in: no email field («Поръчвате като …»); a guest: the field and «Имате профил? Вход». */
    function applyAccount() {
        var signed = account !== null;
        var email = form.elements.email;

        setRequired('email', ! signed);
        loginHint.hidden = signed;

        // SEC-4a.1: a signed-in customer never sees «Имате профил с този имейл.»
        if (signed && prompt) {
            hidePrompt();
        }

        orderAs.hidden = ! signed;
        emailField.hidden = signed;

        if (signed) {
            orderAsEmail.textContent = account.email;
            email.value = '';
            clearFieldError('email');
        }
    }

    /** keepTyped (SEC-4a.1, after the in-place login of the account prompt): the saved addresses are offered, but the default is NOT chosen over what was typed. */
    async function loadAccount(keepTyped) {
        try {
            var me = await api('GET', '/api/account/me');

            if (me.status !== 200 || ! me.data || typeof me.data.email !== 'string' || me.data.email === '') {
                return;
            }

            account = { email: me.data.email };

            var list = await api('GET', '/api/addresses');

            saved = list.status === 200 && list.data && Array.isArray(list.data.data) ? list.data.data.map(cleanRow).filter(function (row) { return row !== null; }) : [];
            savedPending = keepTyped !== true;
        } catch (e) {
            account = null;
            saved = [];
            savedPending = false;
        }

        applyAccount();
        refreshSaved();
    }

    // ------------------------------------------------------------------ SEC-4a.1: «Имате профил с този имейл.»
    //
    // A GUEST who typed the email of an existing account sees a calm notice beside the field; nothing is blocked. The question goes to
    // POST /api/checkout/email-check once the field CHANGES or loses focus (never per key), at most once per address; a signed-in customer never asks.
    // «Продължи като гост» hides it for that address. «Вход» opens a password field HERE: the login merges the guest cart into the account's, then the
    // cart and the account are read again and every typed field stays (the default saved address is not chosen over it).

    var prompt = root.querySelector('[data-sf-account-prompt]');
    var promptLogin = root.querySelector('[data-sf-account-prompt-login]');
    var promptGuest = root.querySelector('[data-sf-account-prompt-guest]');
    var promptForm = root.querySelector('[data-sf-account-prompt-form]');
    var promptPassword = root.querySelector('[data-sf-account-prompt-password]');
    var promptSubmit = root.querySelector('[data-sf-account-prompt-submit]');
    var promptError = root.querySelector('[data-sf-account-prompt-error]');
    var promptChecked = '';   // the address the last answer was for
    var promptShownFor = '';  // the address the notice is shown for
    var promptGuestFor = {};  // the addresses «Продължи като гост» was pressed for
    var promptTimer = null;
    var promptBusy = false;

    function promptEmail() {
        return String(form.elements.email.value || '').trim().toLowerCase();
    }

    function hidePrompt() {
        if (! prompt) {
            return;
        }

        prompt.hidden = true;
        promptShownFor = '';
        promptForm.hidden = true;
        promptLogin.setAttribute('aria-expanded', 'false');
        promptPassword.value = '';
        promptError.hidden = true;
    }

    function scheduleEmailCheck() {
        if (promptTimer !== null) {
            clearTimeout(promptTimer);
        }

        promptTimer = setTimeout(function () {
            promptTimer = null;
            checkEmail();
        }, 300);
    }

    async function checkEmail() {
        var email = promptEmail();

        if (! prompt || account !== null || email === promptChecked || ! /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
            return;
        }

        promptChecked = email;

        if (promptGuestFor[email] === true) {
            hidePrompt();

            return;
        }

        var result = null;

        try {
            result = await api('POST', '/api/checkout/email-check', { email: email });
        } catch (e) {
            return;
        }

        // the field moved on while the answer travelled, or the visitor signed in meanwhile
        if (promptEmail() !== email || account !== null) {
            return;
        }

        if (result !== null && result.status === 200 && result.data && result.data.has_account === true) {
            prompt.hidden = false;
            promptShownFor = email;
        } else {
            hidePrompt();
        }
    }

    function promptFailed(result) {
        var text = result && result.data && typeof result.data.message === 'string' && result.data.message !== '' ? result.data.message : prompt.getAttribute('data-text-error');

        promptError.textContent = text;
        promptError.hidden = false;
    }

    async function promptSignIn() {
        if (promptBusy || promptPassword.value === '') {
            return;
        }

        promptBusy = true;
        promptSubmit.disabled = true;
        promptError.hidden = true;

        try {
            var result = await api('POST', '/api/account/login', { email: String(form.elements.email.value || '').trim(), password: promptPassword.value });

            if (result.status !== 200) {
                promptFailed(result);

                return;
            }

            hidePrompt();
            // the login merged the guest cart into the account's: read both again, keep what was typed
            if (await loadCart()) {
                await loadAccount(true);
                scheduleQuote(true);
            }
        } catch (e) {
            promptFailed(null);
        } finally {
            promptBusy = false;
            promptSubmit.disabled = false;
        }
    }

    if (prompt) {
        form.elements.email.addEventListener('change', scheduleEmailCheck);
        form.elements.email.addEventListener('blur', scheduleEmailCheck);
        // typing another address hides a notice that was for the previous one (no call per key)
        form.elements.email.addEventListener('input', function () {
            if (promptShownFor !== '' && promptEmail() !== promptShownFor) {
                hidePrompt();
            }
        });

        promptGuest.addEventListener('click', function () {
            promptGuestFor[promptShownFor || promptEmail()] = true;
            hidePrompt();
        });

        promptLogin.addEventListener('click', function () {
            promptForm.hidden = false;
            promptLogin.setAttribute('aria-expanded', 'true');
            promptPassword.focus();
        });

        promptSubmit.addEventListener('click', promptSignIn);
        // Enter in the password field signs in; it never submits the order form
        promptPassword.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                promptSignIn();
            }
        });
    }

    /** The session ended while the customer was filling the form: back to the guest form, EVERYTHING else they typed kept. */
    function sessionExpired() {
        account = null;
        saved = [];
        savedId = null;
        savedPending = false;
        savedMode = 'new';
        applySavedMode();
        savedSignature = '';
        renderSaved([]);
        applyAccount();
        showSummary([{ field: 'email', text: savedText('expired') }]);
    }

    // ACC-3c: the fields a chosen saved address hides. A 422 that names one of them (the typed fields went out, e.g. after the name or phone was changed)
    // switches to «Промени»: the fields show and the error stands beside its field.
    var HIDDEN_BY_SAVED = ['country', 'city', 'postal_code', 'address_line_1', 'address_line_2', 'region', 'pickup_point_address'];

    function revealFieldsWithErrors(errors) {
        if (savedMode !== 'saved') {
            return;
        }

        var hit = Object.keys(errors).some(function (name) {
            return HIDDEN_BY_SAVED.indexOf(FIELD_ALIAS[name] || inputNameFor(name)) !== -1;
        });

        if (hit) {
            savedMode = 'edit';
            applySavedMode();
            savedSignature = '';
            renderSaved(eligibleSaved());
        }
    }

    function sessionLost(result) {
        return result.status === 401 || result.status === 419 || (result.status === 422 && result.data && result.data.errors && typeof result.data.errors === 'object' && result.data.errors.email !== undefined);
    }

    function toggleRecipient() {
        var open = recipientField.hidden;

        recipientField.hidden = ! open;
        recipientToggle.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (! open) {
            form.elements.recipient_email.value = '';
            clearFieldError('recipient_email');
        } else {
            form.elements.recipient_email.focus();
        }
    }

    recipientToggle.addEventListener('click', toggleRecipient);
    savedMore.addEventListener('click', function () {
        savedExpanded = true;
        savedSignature = '';
        renderSaved(eligibleSaved());
    });
    logoutButton.addEventListener('click', async function () {
        logoutButton.disabled = true;

        try {
            await api('POST', '/api/account/logout');
        } catch (e) {
            // the reload below shows whatever the session really is
        }

        window.location.reload();
    });

    // ------------------------------------------------------------------------------------ region and note

    function regionMode() {
        return regionModeFor(regionPolicy, fieldValue('country'));
    }

    /** The region field follows the policy of the CURRENT country: optional, required (marker + client check) or hidden (cleared, not sent). */
    function applyRegionMode() {
        var mode = regionMode();
        var street = deliveryKind() === 'address';
        var input = form.elements.region;

        regionBox.hidden = mode === 'hidden';
        setRequired('region', street && mode === 'required');

        if (mode === 'hidden') {
            input.value = '';
            clearFieldError('region');
        }
    }

    // --------------------------------------------------------------------------------------------------------------- invoice

    function invoiceOn() {
        return invoiceToggle !== null && invoiceToggle.checked === true;
    }

    function invoiceType() {
        var chosen = form.querySelector('input[name="invoice_recipient_type"]:checked');

        return chosen ? chosen.value : 'company';
    }

    /** The merchant's rule for the INVOICE country, or null (the generic rule: a company's tax id is required, nothing else). */
    function invoiceRule() {
        var code = normalizeCountry(fieldValue('invoice_country'));
        var rule = Object.prototype.hasOwnProperty.call(invoiceRules, code) ? invoiceRules[code] : null;

        return rule && typeof rule === 'object' ? rule : null;
    }

    function labelHolder(name) {
        var input = form.elements[name];
        var label = input && input.id ? root.querySelector('label[for="' + input.id + '"]') : null;

        return label ? label.querySelector('[data-sf-label-text]') : null;
    }

    /** The visible words of a label (its asterisk is the marker, kept apart): textContent only, never markup. */
    function setLabelText(name, text) {
        var holder = labelHolder(name);

        if (holder) {
            holder.textContent = text;
        }
    }

    /**
     * The WHOLE invoice block follows ONE state: the box. Unticked: the block is hidden and NOTHING in it is required (so the browser's own
     * check passes with every invoice field empty) and nothing in it is sent. Ticked: it is shown, the always-required fields are marked,
     * and what a company must give follows the rule of the invoice country. Typed values stay in the inputs while it is hidden.
     */
    function applyInvoice() {
        if (invoiceToggle === null) {
            return;
        }

        var on = invoiceOn();
        var company = invoiceType() === 'company';
        var rule = invoiceRule();
        var nameHolder = labelHolder('invoice_legal_name');

        invoiceBox.hidden = ! on;
        invoiceCompanyBox.hidden = ! on || ! company;
        invoiceCopy.hidden = ! on || deliveryKind() !== 'address';

        INVOICE_REQUIRED_ALWAYS.forEach(function (name) {
            setRequired(name, on);
        });

        setRequired('invoice_tax_id', on && company && (rule === null || rule.tax_id_required_for_company !== false));
        setRequired('invoice_registration_number', on && company && rule !== null && rule.registration_number_required === true);

        if (nameHolder) {
            nameHolder.textContent = nameHolder.getAttribute(company ? 'data-label-company' : 'data-label-individual') || nameHolder.textContent;
        }

        [['invoice_tax_id', 'tax_id_label'], ['invoice_registration_number', 'registration_number_label'], ['invoice_representative', 'representative_label']].forEach(function (pair) {
            var holder = labelHolder(pair[0]);
            var configured = rule !== null && typeof rule[pair[1]] === 'string' && rule[pair[1]] !== '' ? rule[pair[1]] : null;

            if (holder) {
                setLabelText(pair[0], configured !== null ? configured : holder.getAttribute('data-label-default'));
            }
        });

        // The invoice email is optional: its placeholder says what is used when it is left empty.
        form.elements.invoice_email.setAttribute('placeholder', fieldValue('email'));
    }

    /** What the customer typed, as the API's `invoice` object. An individual never sends a tax id, a registration number or a representative. */
    function invoicePayload() {
        var company = invoiceType() === 'company';
        var invoice = {
            recipient_type: invoiceType(),
            legal_name: fieldValue('invoice_legal_name'),
            country: fieldValue('invoice_country'),
            city: fieldValue('invoice_city'),
            postal_code: fieldValue('invoice_postal_code'),
            address_line_1: fieldValue('invoice_address_line_1'),
        };

        if (fieldValue('invoice_address_line_2') !== '') {
            invoice.address_line_2 = fieldValue('invoice_address_line_2');
        }

        if (fieldValue('invoice_email') !== '') {
            invoice.email = fieldValue('invoice_email');
        }

        if (company) {
            [['tax_id', 'invoice_tax_id'], ['company_registration_number', 'invoice_registration_number'], ['representative', 'invoice_representative']].forEach(function (pair) {
                if (fieldValue(pair[1]) !== '') {
                    invoice[pair[0]] = fieldValue(pair[1]);
                }
            });
        }

        return invoice;
    }

    /** The invoice country follows the delivery country until the customer chooses one herself. */
    function followDeliveryCountry() {
        if (invoiceToggle === null || invoiceCountryTouched) {
            return;
        }

        var country = fieldValue('country');
        var known = Array.prototype.some.call(form.elements.invoice_country.options || [], function (option) {
            return option.value === country;
        });

        if (known) {
            form.elements.invoice_country.value = country;
        }

        applyInvoice();
    }

    /** "Same as the delivery address": copies the STREET delivery fields into the invoice address (the button exists only for a street delivery). */
    function copyDeliveryToInvoice() {
        var country = fieldValue('country');
        var known = Array.prototype.some.call(form.elements.invoice_country.options || [], function (option) {
            return option.value === country;
        });

        if (known) {
            form.elements.invoice_country.value = country;
        }

        form.elements.invoice_city.value = fieldValue('city');
        form.elements.invoice_postal_code.value = fieldValue('postal_code');
        form.elements.invoice_address_line_1.value = fieldValue('address_line_1');
        form.elements.invoice_address_line_2.value = fieldValue('address_line_2');
        invoiceCountryTouched = true;
        applyInvoice();
    }

    function updateNoteCounter() {
        var note = form.elements.customer_note;
        var chars = codePoints(note.value);

        // The browser's maxlength counts UTF-16 units, so it can only be stricter than the server; this is the code-point guard.
        if (chars.length > NOTE_MAX) {
            chars = chars.slice(0, NOTE_MAX);
            note.value = chars.join('');
        }

        noteCounter.textContent = t('ck_note_counter', { count: chars.length, max: NOTE_MAX });

        if (chars.length >= NOTE_MAX * NOTE_WARN_AT) {
            noteCounter.setAttribute('data-state', 'warning');
        } else {
            noteCounter.removeAttribute('data-state');
        }
    }

    // ----------------------------------------------------------------------------------- delivery options

    /** What the chosen kind asks for: the street fields (and the region), the pick-up point's fields, or nothing yet. */
    function toggleDestination() {
        var kind = deliveryKind();
        var street = kind === 'address';
        var pickup = isPickupKind(kind);

        addressBox.hidden = ! street;
        postalBox.hidden = pickup;
        pickupBox.hidden = ! pickup;

        setRequired('address_line_1', street);
        // COUR-2a.5: the postcode is required for a delivery to an address (the server checks it too); an office or a locker takes it from the place
        setRequired('postal_code', street);
        syncPlace();
        PICKUP_FIELDS.forEach(function (name) {
            setRequired(name, pickup);
        });
        // COUR-2a: while the list picker is what the customer fills in, the free-text field is not required (the SAME function decides)
        syncPicker();

        applyRegionMode();
        applyInvoice();
        refreshSaved();
        ensurePlaceResolved();
    }

    /** A pick-up point belongs to ONE courier and kind: when either changes, what was typed for it is dropped. */
    function clearPickupFields() {
        PICKUP_FIELDS.forEach(function (name) {
            form.elements[name].value = '';
            clearFieldError(name);
        });
    }

    // ------------------------------------------------------------------------------------------ the list picker (COUR-2a)

    var picker = null;

    if (pickerHost !== null && pickupManual !== null) {
        picker = createPickupPicker(pickerHost, {
            onChange: function () {
                clearFieldError('pickup_point_id');
                refreshPlaceOrder();
            },
            // the place was found without this courier's filter (a prefilled city, another courier's choice) and it has nothing there: the notice
            // (CHK-UX-1) adds the line for the other kind when the same settlement search says the courier has it there
            onEmpty: function (show) {
                if (placeSearch) {
                    placeSearch.explain().then(show);
                }
            },
            // the office area went back to its list: the place field must be a search again, or no place could be chosen
            onBack: function () {
                if (placeSearch) {
                    placeSearch.useList();
                }
            },
            onManual: function (on, note) {
                pickupManual.hidden = ! on;
                setRequired('pickup_point_address', on && isPickupKind(deliveryKind()) && savedMode !== 'saved');
                manualNoteLine.textContent = on && note ? note : '';
                manualNoteLine.hidden = ! (on && note);
                syncMap();
                refreshPlaceOrder();
            },
        });
    }

    var manualNoteLine = root.querySelector('[data-sf-pickup-note]') || el('p', 'sf-field-help');
    var manualBackHost = root.querySelector('[data-sf-pickup-back]');

    if (picker !== null && manualBackHost !== null) {
        manualBackHost.appendChild(picker.backButton);
    }

    /** The list picker (not the free-text field) is what the customer fills in for the chosen method. */
    function pickerOn() {
        return picker !== null && picker.active() && isPickupKind(deliveryKind()) && savedMode !== 'saved';
    }

    /** Shows the picker or the free-text field for the chosen method; called whenever the destination is toggled. */
    function syncPicker() {
        if (picker === null) {
            return;
        }

        var pickup = isPickupKind(deliveryKind());
        var integration = pickup && selection !== null ? selection.integration : null;

        picker.configure(integration, pickup ? deliveryKind() : null, selection === null ? '' : selection.id + ':' + selection.kind, pickup && selection !== null ? selection.carrier : '');
        // the place is chosen ONCE, in the page's place field: the list only receives it (the same place changes nothing)
        picker.setSettlement(! placeSearch ? null : placeSearch.chosen());

        if (placeSearch && placeSearch.isManual()) {
            picker.useFreeText();
        }
        pickupManual.hidden = picker.available() && picker.active();
        // CHK-fix-1: required ONLY while the free-text field is on screen (the same state that shows it), never on a field the customer cannot see
        setRequired('pickup_point_address', pickup && ! pickupManual.hidden && savedMode !== 'saved');
        syncMap();
    }

    // ------------------------------------------------------------------------------------------ the courier's own map (COUR-2b)

    var mapEntry = root.querySelector('[data-sf-map-entry]');
    var mapDialog = root.querySelector('[data-sf-map]');
    var courierMap = null;

    if (picker !== null && mapEntry !== null && mapDialog !== null && typeof mapDialog.showModal === 'function') {
        courierMap = createCourierMap(mapEntry, mapDialog, {
            context: function () {
                if (! pickerOn() || selection === null || selection.integration === null) {
                    return null;
                }

                var place = placeSearch ? placeSearch.chosen() : null;

                return { carrier: selection.integration, kind: deliveryKind(), name: selection.carrier, settlement: place === null ? null : String(place.id) };
            },
            // the same path as the list: the place first (it may be another one), then the point
            onPoint: function (point, settlement) {
                placeSearch.select(settlement);
                picker.choose(point);
            },
        });
    }

    function syncMap() {
        // also called before the map is set up (it is created further down)
        if (courierMap) {
            courierMap.show(pickerOn() && selection !== null && selection.integration !== null && selection.map === true);
        }
    }

    // ------------------------------------------------------------------------------------------ the one place field (COUR-2a.4)

    var anyIntegration = false;  // the last quote has at least one method with a courier list: only then (and only for BG) the place is a search
    var placeSearch = createPlaceSearch(form.elements.city, {
        // a suggestion was chosen: city, region and postcode are filled ONCE, then the real quote runs for that place
        onChoose: function (item, kept) {
            if (kept && savedMode === 'saved') {
                // a saved address that is shown unchanged stays exactly as stored (it goes out as its id): only the place is known now
            } else if (kept) {
                // COUR-2a.5: resolved from the place the form already held: what it holds stays, only an empty postcode / region is filled
                if (fieldValue('postal_code') === '') {
                    form.elements.postal_code.value = item.postcode || '';
                }

                if (fieldValue('region') === '') {
                    form.elements.region.value = item.region || '';
                }
            } else {
                form.elements.city.value = item.name;
                form.elements.postal_code.value = item.postcode || '';
                form.elements.region.value = item.region || '';
            }

            clearFieldError('city');
            clearFieldError('postal_code');

            if (picker !== null) {
                picker.setPlaceHint(false);
                picker.setSettlement(item);
            }

            applyRegionMode();
            scheduleQuote(true);
        },
        // CHK-UX-1: what the search found for the typed text, for an office / locker: null = places (the notice goes), {other} = none with such a point
        onNoPoint: function (info) {
            if (picker !== null) {
                picker.setNoPoint(info);
            }
        },
        // the text was typed over: the chosen place is gone, and so is the office chosen in it
        onCleared: function () {
            if (picker !== null) {
                picker.setSettlement(null);
            }
        },
        // «Не намирам населеното си място»: today's text field; the office list cannot know the place either, so the free-text office field is used
        onManual: function (on) {
            if (picker !== null) {
                if (on) {
                    picker.useFreeText();
                } else {
                    picker.useList();
                }
            }

            // back to the search: the customer asked for the LIST, so the same text is not resolved behind their back
            if (! on) {
                resolveTried = resolveKey();
            }

            scheduleQuote(true);
        },
    });

    var resolveTried = '';       // the (place, postcode, method) the page last tried to resolve: never tried twice unchanged

    /** The place text was set by the PAGE (a saved address, «Нов адрес»), not typed: a choice that no longer fits is dropped, and the new text may be resolved. */
    function placeTextSet() {
        resolveTried = '';

        if (placeSearch) {
            placeSearch.sync();
        }
    }

    function resolveKey() {
        return [fieldValue('city'), fieldValue('postal_code'), selection === null ? '' : selection.id + ':' + selection.kind].join('|');
    }

    /**
     * COUR-2a.5 / CHK-PP-2, THE ONE RULE: when the place field holds text but no resolved settlement and the place is needed (an integrated courier's office or
     * locker is chosen) or was just prefilled (a saved address shown as it is), resolve it ONCE through the settlements endpoint the field uses. One confident
     * match is chosen; otherwise the field's suggestions open, without focus. Called by every trigger (the destination changing, the address book, a change /
     * autofill of the field, a restored page) and by nothing else, so they cannot drift apart. No courier, kind or point is ever chosen here.
     */
    function ensurePlaceResolved() {
        if (! placeSearch || picker === null || ! placeSearch.engaged()) {
            return;
        }

        var forCourier = isPickupKind(deliveryKind()) && selection !== null && selection.integration !== null;

        if (! forCourier && ! (account !== null && savedMode === 'saved')) {
            return;
        }

        if (fieldValue('city') === '' || placeSearch.chosen() !== null) {
            return;
        }

        var attempt = resolveKey();

        if (attempt === resolveTried) {
            return;
        }

        resolveTried = attempt;

        placeSearch.resolve({ postcode: fieldValue('postal_code'), region: fieldValue('region') }).then(function (outcome) {
            if (picker !== null && outcome !== 'stale' && outcome !== 'skipped') {
                // CHK-UX-1: 'empty' = the office area already shows the «choose the nearest place» notice; 'hint' = choose the place from the list
                picker.setPlaceHint(outcome === 'hint');
            }
        });
    }

    /** Is the city a search (BG, and the shop has courier lists)? Called whenever the destination or the quote changes. */
    function syncPlace() {
        if (! placeSearch) {
            return;
        }

        var pickup = isPickupKind(deliveryKind());
        var integration = pickup && selection !== null ? selection.integration : null;

        placeSearch.configure(fieldValue('country') === 'BG' && anyIntegration, integration, integration !== null ? deliveryKind() : 'address');
    }

    /** The ONE request: every kind of every courier. No place yet = a preview; the pick-up kind is never sent with `all`. */
    function quoteBody() {
        var country = fieldValue('country');

        if (country.length !== 2) {
            return null;
        }

        var body = { delivery_type: 'all', country: country };
        var place = fieldValue('city');

        if (place !== '') {
            body.settlement = place;

            if (fieldValue('postal_code') !== '') {
                body.postal_code = fieldValue('postal_code');
            }
        }

        return body;
    }

    function clearOptions(statusText) {
        quote = null;
        promoCompare = null;
        selection = null;
        couriers = [];
        chosenCourier = null;
        quotePending = false;
        clear(courierList);
        clear(kindSelect);
        courierBox.hidden = true;
        kindBox.hidden = true;
        hintLine.hidden = true;
        hintLine.textContent = '';
        message(quoteStatus, statusText || '');
        toggleDestination();
        renderTotals();
        refreshPlaceOrder();
    }

    function scheduleQuote(immediately) {
        quotePending = true;
        refreshPlaceOrder();
        window.clearTimeout(timer);
        timer = window.setTimeout(runQuote, immediately ? 0 : DEBOUNCE_MS);
    }

    async function fetchQuote(body) {
        try {
            var result = await api('POST', '/api/shipping/quote', body);

            if (result.status === 200 && result.data) {
                return { data: result.data, text: null };
            }

            if (result.status === 422 && result.data && typeof result.data.message === 'string') {
                return { data: null, text: result.data.message };
            }
        } catch (e) {
            // falls through: an unreadable answer is the generic message
        }

        return { data: null, text: null };
    }

    async function runQuote() {
        var body = quoteBody();

        if (body === null) {
            clearOptions(t('ck_enter_country'));

            return;
        }

        if (quoteInFlight) {
            // One request at a time: remember that the destination moved on; the running answer is stale.
            quoteDirty = true;

            return;
        }

        quoteInFlight = true;
        message(quoteStatus, t('ck_loading_options'));

        var result = await fetchQuote(body);

        quoteInFlight = false;

        if (quoteDirty) {
            quoteDirty = false;
            runQuote();

            return;
        }

        if (result.data !== null) {
            renderQuote(result.data);
        } else {
            clearOptions(result.text || t('generic_error'));
        }
    }

    // ---- the model: couriers, each with the (method, kind) options the one answer offers

    function buildCouriers(data) {
        var list = [];
        var byKey = {};
        var other = null;
        var byId = {};

        (data.methods || []).forEach(function (method) {
            byId[String(method.id)] = method;
        });

        var groups = data.groups && data.groups.length > 0
            ? data.groups
            : [{ courier: null, methods: (data.methods || []).map(function (method) { return method.id; }), from_minor: null, currency: data.currency }];

        function courierFor(name) {
            if (name === null || name === undefined || String(name).trim() === '') {
                if (other === null) {
                    other = { key: '', name: null, fromMinor: null, currency: data.currency, options: [] };
                }

                return other;
            }

            var key = String(name).trim().toLowerCase();

            if (! byKey[key]) {
                byKey[key] = { key: key, name: String(name).trim(), fromMinor: null, currency: data.currency, options: [] };
                list.push(byKey[key]);
            }

            return byKey[key];
        }

        groups.forEach(function (group) {
            var courier = courierFor(group.courier);

            if (typeof group.from_minor === 'number' && (courier.fromMinor === null || group.from_minor < courier.fromMinor)) {
                courier.fromMinor = group.from_minor;
                courier.currency = group.currency || data.currency;
            }

            (group.methods || []).forEach(function (id) {
                var method = byId[String(id)];

                if (! method || ! method.destinations || typeof method.destinations !== 'object') {
                    return;
                }

                KIND_ORDER.forEach(function (kind) {
                    var dest = method.destinations[kind];

                    if (dest) {
                        courier.options.push({ id: String(method.id), kind: kind, method: method, dest: dest, price: dest.available && dest.price ? dest.price : null });
                    }
                });
            });
        });

        if (other !== null) {
            list.push(other);
        }

        list.forEach(function (courier) {
            courier.options.sort(function (a, b) {
                return KIND_ORDER.indexOf(a.kind) - KIND_ORDER.indexOf(b.kind);
            });
        });

        return list.filter(function (courier) {
            return courier.options.length > 0;
        });
    }

    /** The options of a courier the customer can actually pick: unavailable kinds are NOT offered (see storefront-design.md 2.11). */
    function available(courier) {
        return courier.options.filter(function (option) {
            return option.price !== null;
        });
    }

    function priceText(price) {
        return price.minor === 0 ? t('ck_free') : formatMoney(price);
    }

    function findCourier(key) {
        for (var n = 0; n < couriers.length; n++) {
            if (couriers[n].key === key) {
                return couriers[n];
            }
        }

        return null;
    }

    function courierTitle(courier) {
        return courier.name === null ? t('ck_courier_other') : courier.name;
    }

    function previewing() {
        return quote !== null && quote.preview === true;
    }

    /** The status line under the place fields, from the state alone: what the customer can do next. */
    function statusForState() {
        if (couriers.length === 0) {
            return t('ck_no_methods');
        }

        if (previewing()) {
            return t('ck_preview_note');
        }

        if (selection !== null) {
            return '';
        }

        return chosenCourier === null ? t('ck_choose_courier') : t('ck_choose_type');
    }

    function afterChoice(keepStatus) {
        toggleDestination();
        renderTotals();
        refreshPlaceOrder();

        if (! keepStatus) {
            message(quoteStatus, statusForState());
        }
    }

    function selectOption(courier, option) {
        // carrier_code is the chosen courier; a method without one is named by itself (the API requires the field).
        selection = {
            id: option.id,
            handle: option.dest.handle === undefined ? null : option.dest.handle,
            priceMinor: option.price.minor,
            currency: option.price.currency,
            kind: option.kind,
            carrier: courier.name === null ? option.method.name : courier.name,
            // COUR-2a: the courier whose list this method offers (the quote's `integration`), or null: the free-text field, as always
            integration: option.method.integration && typeof option.method.integration.carrier === 'string' ? option.method.integration.carrier : null,
            // COUR-2b: that courier also offers its own map
            map: !! (option.method.integration && option.method.integration.map === true),
            final: ! previewing(),
        };
        preferredCourier = courier.key;
        preferredMethod = option.id;
        preferredKind = option.kind;
        clearFieldError('shipping_method_id');
    }

    function radioRow(name, value, checked, disabled, text, onChange) {
        var label = el('label', 'sf-choice');
        var radio = el('input');
        radio.setAttribute('type', 'radio');
        radio.setAttribute('name', name);
        radio.setAttribute('value', value);
        radio.checked = checked;
        radio.disabled = disabled;
        radio.addEventListener('change', onChange);
        label.appendChild(radio);
        label.appendChild(el('span', '', ' ' + text));

        return label;
    }

    function optionKey(option) {
        return option.id + ':' + option.kind;
    }

    /** The kinds of the chosen courier: a native <select> for two or more, plain text for exactly one, nothing without a courier. */
    function renderKinds() {
        var courier = chosenCourier === null ? null : findCourier(chosenCourier);
        var options = courier === null ? [] : available(courier);

        clear(kindSelect);

        if (options.length === 0) {
            kindBox.hidden = true;

            return;
        }

        kindBox.hidden = false;

        if (options.length === 1) {
            kindSelect.hidden = true;
            kindText.hidden = false;
            kindText.textContent = kindLabel(options[0].kind) + ' — ' + priceText(options[0].price);

            return;
        }

        kindText.hidden = true;
        kindText.textContent = '';
        kindSelect.hidden = false;

        var placeholder = el('option', '', t('ck_choose_type'));
        placeholder.setAttribute('value', '');
        kindSelect.appendChild(placeholder);

        options.forEach(function (option) {
            // Two methods of ONE courier serving the same kind are told apart by the method's name.
            var twins = options.filter(function (other) { return other.kind === option.kind; }).length > 1;
            var text = kindLabel(option.kind) + (twins ? ' (' + option.method.name + ')' : '') + ' — ' + priceText(option.price);
            var node = el('option', '', text);
            node.setAttribute('value', optionKey(option));
            kindSelect.appendChild(node);
        });

        kindSelect.value = selection === null ? '' : selection.id + ':' + selection.kind;
    }

    function renderCouriers() {
        clear(courierList);

        couriers.forEach(function (courier) {
            var options = available(courier);
            var text = courierTitle(courier);

            if (options.length === 0) {
                text += ' — ' + t('ck_unavailable');
            } else if (options.length === 1 && ! previewing()) {
                // ONE kind: the courier's own row says which and what it costs, and no second choice is asked.
                text += ' — ' + kindLabel(options[0].kind) + ' — ' + priceText(options[0].price);
            } else if (courier.fromMinor !== null) {
                text += ' — ' + t('ck_from', { price: priceText({ minor: courier.fromMinor, currency: courier.currency }) });
            }

            courierList.appendChild(radioRow('courier', courier.key, chosenCourier === courier.key, options.length === 0, text, function () {
                chooseCourier(courier);
            }));
        });

        courierBox.hidden = couriers.length === 0;
    }

    /** A courier was picked: its kind is kept when it serves it, picked for the customer when it serves only one, else asked. */
    function chooseCourier(courier) {
        var wanted = preferredKind;
        var options = available(courier);
        var keep = options.filter(function (option) { return option.kind === wanted; })[0];

        chosenCourier = courier.key;
        preferredCourier = courier.key;
        preferredMethod = null;
        selection = null;
        clearPickupFields();

        if (keep) {
            selectOption(courier, keep);
        } else if (options.length === 1) {
            selectOption(courier, options[0]);
        } else {
            preferredKind = null;
        }

        renderKinds();
        afterChoice();
    }

    function chooseKind(key) {
        var courier = chosenCourier === null ? null : findCourier(chosenCourier);
        var option = courier === null ? undefined : available(courier).filter(function (candidate) { return optionKey(candidate) === key; })[0];

        selection = null;
        preferredMethod = null;
        preferredKind = null;
        clearPickupFields();

        if (option) {
            selectOption(courier, option);
        }

        afterChoice();
    }

    function renderQuote(data) {
        var previousCourier = preferredCourier;
        var previousMethod = preferredMethod;
        var previousKind = preferredKind;

        quote = data;
        anyIntegration = (data.methods || []).some(function (method) {
            return method.integration && typeof method.integration.carrier === 'string';
        });
        quotePending = false;
        selection = null;
        chosenCourier = null;
        couriers = buildCouriers(data);

        var hint = data.free_shipping_hint;

        hintLine.textContent = hint && typeof hint.text === 'string' ? hint.text : '';
        hintLine.hidden = ! (hint && typeof hint.text === 'string' && hint.text !== '');

        // A choice made before is kept when this answer still offers that (method, kind) (re-captured with the NEW handle and
        // price) and is cleared, with a short message, when it does not. Nothing is ever swapped for another option silently.
        var gone = false;
        var courier = previousCourier === null ? null : findCourier(previousCourier);

        if (previousCourier !== null && courier === null) {
            gone = true;
            preferredCourier = null;
            preferredMethod = null;
            preferredKind = null;
        } else if (courier !== null) {
            chosenCourier = courier.key;

            if (previousMethod !== null) {
                var kept = available(courier).filter(function (option) {
                    return option.id === previousMethod && option.kind === previousKind;
                })[0];

                if (kept) {
                    selectOption(courier, kept);
                } else {
                    gone = true;
                    preferredMethod = null;
                    preferredKind = null;
                }
            } else if (available(courier).length === 1) {
                selectOption(courier, available(courier)[0]);
            }
        }

        renderCouriers();
        renderKinds();
        afterChoice(true);
        message(quoteStatus, gone ? t('ck_choice_gone') : statusForState());

        // Rule (A) after a promo change: the kept choice costs another delivery price now. Shown and announced; nothing is submitted.
        if (promoCompare !== null) {
            if (selection !== null && selection.final && selection.id === promoCompare.id && selection.kind === promoCompare.kind && selection.priceMinor !== promoCompare.minor) {
                announcePrice({ minor: selection.priceMinor, currency: selection.currency });
            }

            promoCompare = null;
        }

        // A fresh quote that disagrees with the price announced after a refusal: the latest figure, one line.
        if (announcedMinor !== null && selection !== null && selection.final && selection.priceMinor !== announcedMinor) {
            announcePrice({ minor: selection.priceMinor, currency: selection.currency });
        }
    }

    // ------------------------------------------------------------------------------------------ submit

    function payload() {
        var pickup = isPickupKind(selection.kind);
        var body = {
            cart_id: cartId,
            recipient_first_name: fieldValue('recipient_first_name'),
            recipient_last_name: fieldValue('recipient_last_name'),
            phone: fieldValue('phone'),
            payment_method: form.querySelector('input[name="payment_method"]:checked').value,
            delivery_type: deliveryType(),
            country: fieldValue('country'),
            // The delivery choice exactly as the resolver reads it: the method, the handle the quote issued, the price shown.
            shipping_method_id: selection.id,
            quote_handle: selection.handle,
            expected_shipping_minor: selection.priceMinor,
        };

        if (! pickup) {
            body.city = fieldValue('city');

            STREET_FIELDS.forEach(function (name) {
                if (fieldValue(name) !== '') {
                    body[name] = fieldValue(name);
                }
            });

            // A hidden region is never sent; an empty optional one is omitted.
            if (regionMode() !== 'hidden' && fieldValue('region') !== '') {
                body.region = fieldValue('region');
            }
        } else {
            // The place the pick-up point was quoted for is the point's settlement; the courier is the one the customer chose.
            body.settlement = fieldValue('city');
            // COUR-2a.6: an integrated courier is sent (and so saved) under its CODE; a method without an integration keeps the name, no code is invented
            body.carrier_code = selection.integration !== null ? selection.integration : selection.carrier;
            // The kind the customer chose (a client claim until the courier stage; the handle is bound to it).
            body.pickup_point_kind = selection.kind;

            if (pickerOn()) {
                // OUR id of the chosen point and nothing else about it: the server reads the point from its own table
                body.pickup_point_id = picker.chosenId();
            } else {
                PICKUP_FIELDS.forEach(function (name) {
                    if (fieldValue(name) !== '') {
                        body[name] = fieldValue(name);
                    }
                });

                // the page showed the free-text field although the method has a list (the customer chose it, or a list failed to load)
                if (picker !== null && picker.available()) {
                    body.pickup_point_manual = true;
                }
            }
        }

        // ACC-3c: a signed-in customer sends no email (the server takes the account's own); a guest sends the typed one.
        if (account === null) {
            body.email = fieldValue('email');
        }

        // The optional second recipient of the DELIVERY mails: only while its field is open and filled.
        if (! recipientField.hidden && fieldValue('recipient_email') !== '') {
            body.recipient_email = fieldValue('recipient_email');
        }

        // ACC-3c: a saved address that is still shown UNCHANGED goes out as its id (the server reuses the record). «Промени», «Нов адрес» or any edit
        // sends the full fields, as before, and the server's dedupe decides between reuse and a new record. The two never travel together.
        var unchanged = unchangedSavedRow();

        if (unchanged !== null) {
            ['delivery_type', 'country', 'city', 'postal_code', 'address_line_1', 'address_line_2', 'region', 'settlement', 'carrier_code', 'pickup_point_kind', 'pickup_point_address', 'pickup_point_id', 'pickup_point_manual'].forEach(function (name) {
                delete body[name];
            });
            body.address_id = unchanged.id;
        }

        // The optional choices and the consent (checkout form v2, section 6): ONLY when the box is on the page, i.e. when the merchant shows
        // it. An unticked box is sent as false ("offered, not ticked"); nothing is ever pre-ticked. The terms carry the version the page
        // displayed so the server can refuse a stale one.
        ['call_before_shipping', 'marketing_consent'].forEach(function (name) {
            if (form.elements[name]) {
                body[name] = form.elements[name].checked === true;
            }
        });

        if (termsBox) {
            body.terms_accepted = true;
            body.terms_version = termsBox.getAttribute('data-sf-terms-version');
        }

        // The invoice: ONLY while the box is ticked. Unticked, there is no `invoice` key at all, whatever is typed in the hidden block.
        if (invoiceOn()) {
            body.invoice = invoicePayload();
        }

        // P8d: the honeypot travels with the other fields (always empty for a person); the server decides what a filled one means.
        var trap = form.querySelector('[data-sf-hp]');

        if (trap && trap.value !== '') {
            body[trap.name] = trap.value;
        }

        // The note is sent as typed (the server trims it); an empty one is omitted.
        var note = form.elements.customer_note.value;

        if (note.trim() !== '') {
            body.customer_note = note;
        }

        return body;
    }

    /** Only a page of THIS site under /order/received/ is ever navigated to. */
    function confirmationTarget(value) {
        try {
            var url = new URL(String(value), window.location.href);

            return url.origin === window.location.origin && url.pathname.indexOf('/order/received/') === 0 ? url.href : null;
        } catch (e) {
            return null;
        }
    }

    /** Rule (A): a changed delivery price is shown and CONFIRMED by the customer, never resubmitted silently. */
    function adoptFreshPrice(price) {
        selection.priceMinor = price.minor;
        selection.currency = price.currency;

        couriers.forEach(function (courier) {
            courier.options.forEach(function (option) {
                if (option.id === selection.id && option.kind === selection.kind) {
                    option.price = { minor: price.minor, currency: price.currency };
                }
            });
        });

        renderCouriers();
        renderKinds();
        renderTotals();
        announcePrice(price);
    }

    /** The one "price changed" line of the status line (never stacked): shown for the latest figure. */
    function announcePrice(price) {
        announcedMinor = price.minor;
        setStatus(t('ck_price_changed', { price: priceText(price) }), 'price-changed');
    }

    /** COUR-2a.5: the empty postcode of a delivery to an address: the translated error under the field and in the summary (never only the browser's bubble). */
    function refusePostalCode() {
        var holder = root.querySelector('[data-sf-error-for="postal_code"]');
        var text = t('ck_postal_required');

        holder.textContent = text;
        holder.hidden = false;
        form.elements.postal_code.setAttribute('aria-invalid', 'true');
        form.elements.postal_code.setAttribute('aria-describedby', holder.id);
        showSummary([{ field: 'postal_code', text: text }]);
        form.elements.postal_code.focus();
    }

    // The browser checks `required` BEFORE the submit event and would show its own bubble, in the browser's language: the same translated error is shown instead.
    form.elements.postal_code.addEventListener('invalid', function (event) {
        event.preventDefault();
        refusePostalCode();
    });

    async function submit(event) {
        event.preventDefault();

        if (submitting || cart === null || paymentLocked || chosenPayment() === null) {
            return;
        }

        clearErrors();
        setStatus('');
        announcedMinor = null;

        if (selection === null) {
            showSummary([{ field: null, text: couriers.length > 0 && chosenCourier === null ? t('ck_choose_courier') : t('ck_choose_method') }]);

            return;
        }

        if (! selection.final) {
            return;
        }

        if (selection.kind === 'address' && regionMode() === 'required' && fieldValue('region') === '') {
            var holder = root.querySelector('[data-sf-error-for="region"]');
            var text = t('ck_region_required');

            holder.textContent = text;
            holder.hidden = false;
            form.elements.region.setAttribute('aria-invalid', 'true');
            form.elements.region.setAttribute('aria-describedby', holder.id);
            showSummary([{ field: 'region', text: text }]);

            return;
        }

        if (selection.kind === 'address' && fieldValue('postal_code') === '') {
            refusePostalCode();

            return;
        }

        if (termsBox && termsBox.checked !== true) {
            var termsHolder = root.querySelector('[data-sf-error-for="terms_accepted"]');
            var termsText = t('ck_terms_required');

            termsHolder.textContent = termsText;
            termsHolder.hidden = false;
            termsBox.setAttribute('aria-invalid', 'true');
            termsBox.setAttribute('aria-describedby', termsHolder.id);
            showSummary([{ field: 'terms_accepted', text: termsText }]);

            return;
        }

        releaseHiddenRequired();

        if (! form.checkValidity()) {
            form.reportValidity();

            return;
        }

        submitting = true;
        refreshPlaceOrder();
        setStatus(t('ck_placing'));

        var keepLocked = false;

        try {
            var result = await api('POST', '/api/checkout', payload());

            if (account !== null && sessionLost(result)) {
                // ACC-3c: the session ended between loading the page and pressing the button: guest form back, nothing else cleared.
                setStatus('');
                sessionExpired();
            } else if (result.status === 201 && result.data) {
                var target = confirmationTarget(result.data.confirmation_url);

                if (target !== null) {
                    keepLocked = true;
                    window.location.replace(target);

                    return;
                }

                setStatus('');
                showSummary([{ field: null, text: t('generic_error') }]);
            } else if (result.status === 422 && result.data && result.data.errors && typeof result.data.errors === 'object') {
                setStatus('');
                revealFieldsWithErrors(result.data.errors);
                showSummary(fieldErrors(result.data.errors));
            } else if (result.status === 422 || result.status === 409 || result.status === 404) {
                setStatus('');
                var reason = result.data && result.data.reason ? result.data.reason : null;
                var price = result.data && result.data.price;

                if (reason === 'shipping_price_changed' && price && Number.isInteger(price.minor) && typeof price.currency === 'string') {
                    // Rule (A): the new figure is on the page and the preference is kept, NOTHING is resent. The old handle is bound to the
                    // old amount, so it is dropped and ONE fresh quote captures the new handle for the same (courier, method, kind);
                    // the button is locked until it ends and the customer presses again.
                    adoptFreshPrice(price);
                    selection.handle = null;
                    scheduleQuote(true);
                } else if (reason === 'payment_method_blocked') {
                    // A block on the IP, the phone or the email: the method is marked unavailable and nothing is resubmitted (see applyBlockedPayment).
                    applyBlockedPayment();
                } else if (reason === 'terms_version_changed') {
                    // The merchant edited the terms while this form was open: the checkbox is cleared and the order is locked until the page is
                    // reloaded (the page shows the NEW version); nothing is ever resubmitted by itself.
                    showSummary([{ field: null, text: apiMessage(result) + ' ' + t('ck_terms_reload') }]);
                    termsBox.checked = false;
                    termsStale = true;
                } else if (STALE_QUOTE_REASONS.indexOf(reason) !== -1) {
                    // The handle is no longer good: it is dropped and a fresh quote re-captures the SAME (method, kind) when it is
                    // still offered. The customer presses "Place order" again; nothing is resubmitted by itself.
                    showSummary([{ field: null, text: apiMessage(result) }]);
                    selection.handle = null;
                    scheduleQuote(true);
                } else {
                    showSummary([{ field: null, text: apiMessage(result) }]);

                    if (result.status !== 422 || reason === 'empty_cart') {
                        // Stock, price or cart changed: show the cart as it is now (an empty one sends the visitor to /cart).
                        await loadCart();
                        setStatus(t('ck_cart_changed'));
                    }
                }
            } else {
                setStatus('');
                showSummary([{ field: null, text: t('generic_error') }]);
            }
        } catch (e) {
            setStatus('');
            showSummary([{ field: null, text: t('generic_error') }]);
        }

        if (! keepLocked) {
            submitting = false;
            refreshPlaceOrder();
        }
    }

    // --------------------------------------------------------------------------------------------- wiring

    // The destination moved: ask again after a pause. The choice stays on screen (and is re-captured with the new handle when
    // the new answer still offers it) so the fields the customer is typing in never disappear under the cursor; the button
    // stays locked until the new answer is in. Choosing among the options already quoted sends nothing.
    ['country', 'city', 'postal_code'].forEach(function (name) {
        var onMove = function () {
            if (name === 'country') {
                applyRegionMode();
            }

            // COUR-2a.4: while the city is a search it quotes when a suggestion is CHOSEN, not on every keystroke (a half-typed name is no place)
            if (! (name === 'city' && placeSearch && placeSearch.engaged())) {
                scheduleQuote(false);
            }
        };

        form.elements[name].addEventListener('input', onMove);

        if (name === 'country') {
            form.elements[name].addEventListener('change', followDeliveryCountry);
        }

        // The country is a native <select>: it announces a choice with `change`.
        if (name === 'country') {
            form.elements[name].addEventListener('change', onMove);
        }
    });

    // COUR-2a.5: a place that is typed over while a saved office stands is the customer leaving that office: the same step as «Промени». A change event
    // (the browser's autofill, a text left behind) and a page shown again from the history run the SAME resolve rule as everything else.
    form.elements.city.addEventListener('input', function () {
        if (savedMode === 'saved' && account !== null) {
            savedMode = 'edit';
            applySavedMode();
            savedSignature = '';
            renderSaved(eligibleSaved());
            syncPicker();
        }
    });
    form.elements.city.addEventListener('change', ensurePlaceResolved);

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('pageshow', function (event) {
            // CHK-PP-2: no point is remembered: a page restored from the back / forward history asks for it again
            if (event && event.persisted && picker !== null) {
                picker.forgetPoint();
            }

            placeTextSet();
            ensurePlaceResolved();
        });
    }

    // The order button's label follows the chosen payment method when its descriptor has its own (it must keep the obligation wording).
    form.querySelectorAll('input[name="payment_method"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            refreshOrderLabel();
            clearFieldError('payment_method');
            refreshPlaceOrder();
        });
    });

    PICKUP_FIELDS.forEach(function (name) {
        form.elements[name].addEventListener('input', refreshPlaceOrder);
    });

    kindSelect.addEventListener('change', function () {
        chooseKind(kindSelect.value);
    });

    form.elements.customer_note.addEventListener('input', updateNoteCounter);

    // The invoice: the box shows and hides the block; the type, the invoice country and the order email re-apply what depends on them.
    if (invoiceToggle !== null) {
        invoiceToggle.addEventListener('change', applyInvoice);
        form.querySelectorAll('input[name="invoice_recipient_type"]').forEach(function (radio) {
            radio.addEventListener('change', applyInvoice);
        });
        form.elements.invoice_country.addEventListener('change', function () {
            invoiceCountryTouched = true;
            applyInvoice();
        });
        form.elements.email.addEventListener('input', applyInvoice);
        invoiceCopy.addEventListener('click', copyDeliveryToInvoice);
        applyInvoice();
    }

    // The mobile bar: the same summary, opened in place. Collapsed, the panel is only a PEEK (the faded top of the first row, drawn by the
    // stylesheet): below 1024px it is hidden from assistive technology (`aria-hidden`) and everything IN it is inert (no focus can land in it);
    // from 1024px it is the sticky right column and is always interactive. The panel ITSELF is not made inert: a browser does not deliver a tap to
    // an inert element, and tapping the peek must open the summary (measured in Chromium).
    function syncSummaryAccess() {
        var peek = summaryPanel.getAttribute('data-open') === 'false' && window.innerWidth < 1024;

        if (peek) {
            summaryPanel.setAttribute('aria-hidden', 'true');
        } else {
            summaryPanel.removeAttribute('aria-hidden');
        }

        Array.prototype.forEach.call(summaryPanel.children, function (child) {
            if (peek) {
                child.setAttribute('inert', '');
            } else {
                child.removeAttribute('inert');
            }
        });
    }

    function toggleSummary() {
        var open = summaryToggle.getAttribute('aria-expanded') !== 'true';

        summaryToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        summaryPanel.setAttribute('data-open', open ? 'true' : 'false');
        summaryToggleLabel.textContent = open ? t('ck_summary_hide') : t('ck_summary_show');
        syncSummaryAccess();
    }

    summaryToggle.addEventListener('click', toggleSummary);
    // Tapping the peek is the same as tapping the bar: the SAME function, and only while collapsed (an open summary has nothing extra to do).
    summaryPanel.addEventListener('click', function () {
        if (summaryPanel.getAttribute('data-open') === 'false') {
            toggleSummary();
        }
    });
    syncSummaryAccess();

    form.addEventListener('submit', submit);
    toggleDestination();
    updateNoteCounter();
    refreshOrderLabel();

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('resize', scheduleSummaryFit);
        window.addEventListener('resize', syncSummaryAccess);
    }

    scheduleSummaryFit();

    // The cart and the account (who is signed in, the saved addresses) load together; the first quote waits for both, so a default address
    // that fills the place is the place that is quoted.
    Promise.all([loadCart(), loadAccount()]).then(function (results) {
        if (loading) {
            loading.hidden = true;
        }

        if (results[0]) {
            scheduleQuote(true);
        }
    });
}

var checkoutRoot = document.querySelector('[data-sf-checkout]');

if (checkoutRoot) {
    initCheckout(checkoutRoot);
}

// The pure region rule, exported so that a test can feed it the same table of cases as the PHP rule.
export { regionModeFor };
