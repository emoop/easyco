// The checkout's office / locker list (COUR-2a, COUR-2a.4; courier-integration-design.md 4.2). Plain JavaScript, no framework, no third-party
// request: it reads only our own endpoint GET /api/shipping/pickup-points.
//
// THE PLACE IS NOT ASKED HERE. The customer chooses the place once, in the page's one place field (storefront-place-search.js); the page hands it
// to `setSettlement`. This module then shows:
//   1. the courier's offices / lockers of that place as ONE radio list (a filter box over it when it is long), one choice only;
//   2. the chosen point as a summary with «Промени».
//
// NEVER A DEAD END: the list is only a convenience over the free-text office field. When the endpoint fails, or the customer says they cannot
// find the office, the page falls back to the free-text field exactly as before (`setManual`). What the order stores about a chosen point
// is decided by the server from OUR point id; nothing shown here is sent back except that id.
//
// Everything that comes from the API goes on the page with textContent, never as markup.
import { api, el, t } from './storefront-cart.js';

var FILTER_FROM = 12;
var uid = 0;

/** A text for the filter box: lower case, one space. */
function plain(text) {
    return String(text).toLowerCase().replace(/\s+/g, ' ').trim();
}

/**
 * @param {HTMLElement} host   the empty element the list builds itself in (inside the checkout form)
 * @param {{onChange: function(): void, onManual: function(boolean, string): void}} hooks
 */
export function createPickupPicker(host, hooks) {
    uid += 1;

    var base = 'sf-pk' + uid;
    var carrier = null;       // the courier whose points are offered, or null (no list for this method)
    var courierName = '';     // CHK-UX-1: the courier as the customer knows it (the «no office here» notice names it)
    var kind = null;          // 'office' | 'locker': the destination the CUSTOMER chose, asked of the API as it is
    var key = '';             // what the list belongs to (method + kind): when it changes the chosen point is dropped
    var manual = false;       // the customer (or a failure) switched to the free-text field
    var settlement = null;    // the chosen place (an item of the settlement search), handed in by the page
    var listHint = false;     // COUR-2a.5: the page tried to resolve the place already in its field and could not: the status says to choose it from the list
    var points = [];
    var chosen = null;        // the chosen point
    var pointsSeq = 0;

    // ------------------------------------------------------------------------------------------ markup

    var wrap = el('div', 'sf-pickup');
    var status = el('p', 'sf-field-help');
    var idInput = el('input');

    status.setAttribute('id', base + '-status');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');

    // CHK-UX-1: the place has no office / locker of this courier (or the search does not know it): what to do next, in ONE polite live region
    var noPoint = el('div', 'sf-pickup-nopoint');

    noPoint.setAttribute('id', base + '-nopoint');
    noPoint.setAttribute('role', 'status');
    noPoint.setAttribute('aria-live', 'polite');
    noPoint.setAttribute('data-sf-no-point', '');
    noPoint.hidden = true;

    // the ONE value that goes to the server: OUR id of the chosen point ('' = none)
    idInput.setAttribute('type', 'hidden');
    idInput.setAttribute('name', 'pickup_point_id');
    idInput.setAttribute('id', 'sf-pickup-point-id');
    idInput.value = '';

    var pointsBox = el('fieldset', 'sf-pickup-points');
    var legend = el('legend', 'sf-pickup-legend');
    var filterField = el('div', 'sf-field sf-float');
    var filterLabel = el('label', '', t('ck_pick_filter'));
    var filter = el('input');
    var radios = el('div', 'sf-choice-stack sf-pickup-radios');

    filter.setAttribute('id', base + '-f');
    filterLabel.setAttribute('for', base + '-f');
    filter.setAttribute('type', 'text');
    filter.setAttribute('autocomplete', 'off');
    filter.setAttribute('maxlength', '60');
    filter.setAttribute('placeholder', ' ');
    filterField.appendChild(filterLabel);
    filterField.appendChild(filter);
    filterField.hidden = true;
    pointsBox.hidden = true;
    pointsBox.appendChild(legend);
    pointsBox.appendChild(filterField);
    pointsBox.appendChild(radios);

    var summary = el('div', 'sf-pickup-summary');
    var summaryText = el('p', 'sf-pickup-summary-text');
    var change = el('button', 'sf-link-button', t('ck_pick_change'));

    summaryText.setAttribute('aria-live', 'polite');
    summary.setAttribute('data-sf-picker-summary', '');
    summaryText.setAttribute('data-sf-picker-summary-text', '');
    change.setAttribute('data-sf-picker-change', '');
    change.setAttribute('type', 'button');
    summary.hidden = true;
    summary.appendChild(summaryText);
    summary.appendChild(change);

    // SEC-1: there is NO «I cannot find the office, I will type the address» button here. This picker is shown only while the courier's list applies,
    // and then the server refuses a typed point; the free-text field is shown by the page itself when the list is genuinely unavailable.
    var backButton = el('button', 'sf-link-button sf-pickup-back', t('ck_pick_back'));
    var errorLine = el('p', 'sf-field-error');
    var retryButton = el('button', 'sf-link-button sf-pickup-retry', t('ck_pick_retry'));
    var loadError = false;    // SEC-1: the error shown is "the list did not load" (cleared by a new load), not a server refusal

    backButton.setAttribute('type', 'button');
    errorLine.setAttribute('id', 'sf-err-pickup_point_id');
    errorLine.setAttribute('data-sf-error-for', 'pickup_point_id');
    errorLine.hidden = true;
    retryButton.setAttribute('type', 'button');
    retryButton.setAttribute('data-sf-picker-retry', '');
    retryButton.hidden = true;

    wrap.appendChild(noPoint);
    wrap.appendChild(status);
    wrap.appendChild(pointsBox);
    wrap.appendChild(summary);
    wrap.appendChild(errorLine);
    wrap.appendChild(retryButton);
    wrap.appendChild(idInput);
    host.appendChild(wrap);
    host.hidden = true;

    // ------------------------------------------------------------------------------------------ state

    function say(text) {
        status.textContent = text;
    }

    function notify() {
        hooks.onChange();
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    /**
     * CHK-UX-1: «В това населено място няма офис на Еконт. Изберете най-близкото населено място с офис.», and, when the courier's own answer says it has
     * the OTHER kind there, «Има автомат на Еконт в това населено място.». `other` is 'office' | 'locker' | null. The status line is emptied: one message.
     * `known` false (the search does not know the place: a typo like «Пловдв» must not be told Plovdiv has no office): «Не намерихме населено място с офис на
     * Еконт с това име. Проверете името…», never with the other kind's line.
     */
    function showNoPoint(other, known) {
        var key = known ? (kind === 'locker' ? 'ck_no_locker_here' : 'ck_no_office_here') : (kind === 'locker' ? 'ck_no_locker_match' : 'ck_no_office_match');

        clear(noPoint);
        noPoint.appendChild(el('p', 'sf-pickup-nopoint-text', t(key, { courier: courierName })));

        if (known && (other === 'office' || other === 'locker') && other !== kind) {
            noPoint.appendChild(el('p', 'sf-pickup-nopoint-other', t(other === 'locker' ? 'ck_has_locker_here' : 'ck_has_office_here', { courier: courierName })));
        }

        noPoint.hidden = false;
        say('');
    }

    function hideNoPoint() {
        noPoint.hidden = true;
        clear(noPoint);
    }

    function clearPoint(silent) {
        var had = chosen !== null;

        chosen = null;
        idInput.value = '';
        summary.hidden = true;
        summaryText.textContent = '';

        if (had && ! silent) {
            notify();
        }
    }

    /** Everything about the place and the point is dropped (a new list context). */
    function resetAll() {
        pointsSeq += 1;
        settlement = null;
        points = [];
        clear(radios);
        filter.value = '';
        filterField.hidden = true;
        pointsBox.hidden = true;
        say('');
        hideNoPoint();
        clearPoint(true);
        errorLine.hidden = true;
        errorLine.textContent = '';
        retryButton.hidden = true;
        loadError = false;
    }

    var manualNote = '';

    function failed() {
        // SEC-1: the list could not be read. The server accepts no typed point while the courier's list applies, so there is no silent
        // fall-back to the free-text field: the error stands at the picker with a button to try again.
        loadError = true;
        say('');
        errorLine.textContent = t('ck_pick_failed');
        errorLine.hidden = false;
        retryButton.hidden = false;
    }

    function setManual(on) {
        manual = on;
        wrap.hidden = on;
        manualNote = on ? manualNote : '';
        hooks.onManual(on, manualNote);
    }

    /** What the status line says while there is no list: the place first. */
    function askForPlace() {
        if (! noPoint.hidden) {
            say('');

            return;
        }

        say(settlement === null ? t(listHint ? 'ck_pick_choose_from_list' : 'ck_pick_choose_place') : '');
    }

    // ------------------------------------------------------------------------------------------ the points

    async function loadPoints() {
        var mine = ++pointsSeq;

        if (loadError) {
            loadError = false;
            errorLine.hidden = true;
            errorLine.textContent = '';
        }

        retryButton.hidden = true;
        clear(radios);
        pointsBox.hidden = true;
        say(t('ck_pick_loading'));

        var result;

        try {
            result = await api('GET', '/api/shipping/pickup-points?carrier=' + encodeURIComponent(carrier) + '&kind=' + encodeURIComponent(kind) + '&settlement=' + encodeURIComponent(settlement.id));
        } catch (e) {
            result = null;
        }

        if (mine !== pointsSeq) {
            return;
        }

        if (result === null || result.status < 200 || result.status >= 300 || ! result.data || ! Array.isArray(result.data.data)) {
            failed();

            return;
        }

        points = result.data.data;
        say('');
        renderPoints();

        // CHK-UX-1: a chosen place where this courier has no point of this kind: the notice at once, and the other kind's line when the courier's own
        // answer for the place says it has it (the page asks the settlement search it already uses: no new endpoint)
        if (points.length === 0) {
            showNoPoint(null, true);

            if (hooks.onEmpty) {
                hooks.onEmpty(function (other) {
                    if (mine === pointsSeq && other) {
                        showNoPoint(other, true);
                    }
                });
            }
        }
    }

    function renderPoints() {
        var needle = plain(filter.value);
        var mixed = points.some(function (point) { return point.kind !== points[0].kind; });

        clear(radios);
        legend.textContent = t(kind === 'locker' ? 'ck_pick_legend_locker' : 'ck_pick_legend_office');
        filterField.hidden = points.length < FILTER_FROM;
        pointsBox.hidden = points.length === 0 || chosen !== null;

        points.forEach(function (point) {
            if (needle !== '' && plain((point.name || '') + ' ' + (point.address || '')).indexOf(needle) === -1) {
                return;
            }

            var label = el('label', 'sf-choice');
            var radio = el('input');
            var text = el('span', 'sf-pickup-point');

            radio.setAttribute('type', 'radio');
            radio.setAttribute('autocomplete', 'off');
            radio.setAttribute('name', base + '-point');
            radio.setAttribute('value', String(point.id));
            radio.checked = chosen !== null && chosen.id === point.id;
            radio.addEventListener('change', function () {
                choosePoint(point);
            });

            text.appendChild(el('strong', 'sf-pickup-point-name', point.name));

            if (mixed) {
                text.appendChild(el('span', 'sf-pickup-badge', t(point.kind === 'locker' ? 'ck_pick_kind_locker' : 'ck_pick_kind_office')));
            }

            text.appendChild(el('span', 'sf-pickup-point-address', (point.address || '') + (point.postcode ? (point.address ? ', ' : '') + point.postcode : '')));
            label.appendChild(radio);
            label.appendChild(text);
            radios.appendChild(label);
        });
    }

    function choosePoint(point) {
        chosen = point;
        idInput.value = String(point.id);
        pointsBox.hidden = true;
        summaryText.textContent = point.address ? t('ck_pick_chosen', { name: point.name, address: point.address }) : point.name;
        summary.hidden = false;
        errorLine.hidden = true;
        errorLine.textContent = '';
        notify();
        change.focus();
    }

    function changePoint() {
        clearPoint(false);
        pointsBox.hidden = points.length === 0;
        renderPoints();

        var first = radios.querySelector('input');

        if (first) {
            first.focus();
        }
    }

    // ------------------------------------------------------------------------------------------ events

    filter.addEventListener('input', renderPoints);
    filter.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });
    change.addEventListener('click', changePoint);
    retryButton.addEventListener('click', function () {
        if (settlement !== null) {
            loadPoints();
        }
    });
    /** From the free-text field back to the list: always something to see (the points, or what to do to get them). */
    function backToList() {
        setManual(false);

        if (settlement === null) {
            askForPlace();
        } else if (points.length === 0) {
            loadPoints();
        }
    }

    backButton.addEventListener('click', function () {
        backToList();

        if (hooks.onBack) {
            hooks.onBack();
        }
    });

    // ------------------------------------------------------------------------------------------ the page's side

    return {
        /** The button that returns from the free-text field to the list; the page puts it where the free-text field is. */
        backButton: backButton,

        /**
         * @param {?string} courier  the courier whose points the method offers, or null: no list for this method
         * @param {?string} wantedKind  'office' | 'locker', the destination the customer chose
         * @param {string} identity  method + kind: a change drops the chosen point (the place is kept: the page hands it in again)
         * @param {string} [displayName]  the courier as the customer knows it
         */
        configure: function (courier, wantedKind, identity, displayName) {
            var changed = identity !== key || courier !== carrier;

            carrier = courier;
            kind = wantedKind;
            courierName = displayName || '';

            if (courier === null) {
                key = '';
                resetAll();
                manual = false;
                host.hidden = true;

                return;
            }

            if (changed) {
                key = identity;
                resetAll();
                manual = false;
                wrap.hidden = false;
                askForPlace();
            }

            host.hidden = false;
        },

        /**
         * The page's place field made a choice (an item of the settlement search) or lost it (null). A new place drops the chosen point;
         * the SAME place changes nothing, so a re-quote never resets the choice.
         */
        setSettlement: function (item) {
            if (carrier === null) {
                return;
            }

            if (item !== null && settlement !== null && String(item.id) === String(settlement.id)) {
                return;
            }

            pointsSeq += 1;
            settlement = item;
            points = [];

            // CHK-UX-1: a chosen place clears the notice (its own list may bring it back); a place typed over keeps it until the search answers
            if (item !== null) {
                hideNoPoint();
            }

            clear(radios);
            pointsBox.hidden = true;
            filter.value = '';
            clearPoint(false);

            if (item === null) {
                askForPlace();

                return;
            }

            if (! manual) {
                loadPoints();
            }
        },

        /** The page could not resolve the place that was already in its field (or has resolved it, or it was edited): the status line says what to do. */
        setPlaceHint: function (on) {
            listHint = on === true;

            if (carrier !== null && settlement === null) {
                askForPlace();
            }
        },

        /**
         * CHK-UX-1: what the place search found for the typed text: null = places were found (or nothing to say), the notice goes;
         * {other: 'office' | 'locker' | null, known: boolean} = none of them has a point of this kind of this courier; `known` = the place itself exists
         * (the search knows the text), else it is a name the search does not know (CHK-UX-1 follow-up: «check the name»).
         */
        setNoPoint: function (info) {
            if (carrier === null || settlement !== null) {
                return;
            }

            if (info === null) {
                hideNoPoint();
                askForPlace();
            } else {
                showNoPoint(info.other || null, info.known === true);
            }
        },

        /** The list (not the free-text field) is what the customer fills in now. */
        active: function () {
            return carrier !== null && ! manual;
        },

        /** The method has a list, whether or not the customer switched to the free-text field. */
        available: function () {
            return carrier !== null;
        },

        /** Switch to the free-text field (the place could not be chosen from the list either). */
        useFreeText: function () {
            if (carrier !== null && ! manual) {
                manualNote = '';
                setManual(true);
            }
        },

        /** The place field is a search again: so is this. */
        useList: function () {
            if (carrier !== null && manual) {
                backToList();
            }
        },

        /** CHK-PP-2: no point is remembered: a page brought back from the history starts without one. */
        forgetPoint: function () {
            if (chosen !== null) {
                clearPoint(false);
                renderPoints();
            }
        },

        /** COUR-2b: a point chosen on the courier's map goes the same way as one chosen in the list (the page has set its place first). */
        choose: function (point) {
            if (carrier !== null && settlement !== null) {
                choosePoint(point);
                renderPoints();
                pointsBox.hidden = true;
            }
        },

        chosenId: function () {
            return idInput.value;
        },

        /** The server refused the chosen point: forget it and show the list again. */
        invalidate: function (text) {
            // SEC-1: the refusal is shown AT THE PICKER: when the page is on the free-text field the list comes back so it can be seen
            if (manual) {
                backToList();
            }

            clearPoint(true);
            // the page re-checks its button first (it also clears this field's old error), then the message is put back
            notify();
            errorLine.textContent = text;
            errorLine.hidden = false;

            if (settlement !== null) {
                loadPoints();
            }
        },
    };
}
