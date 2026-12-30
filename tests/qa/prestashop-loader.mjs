import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { setImmediate } from 'node:timers/promises';
import { JSDOM } from 'jsdom';

const read = path => readFileSync(path, 'utf8');
const loader = read(process.argv[2]);
const tracker = read(process.argv[3]);
const layer = read('views/js/dialog-layer.js');
const apiKey = 'demo';
const search = {
    url: 'https://store.example/fr/recherche',
    queryParam: 's',
    formSelector: '#search_widget form',
    resultsSelector: '#main',
    cart: 'prestashop',
};

function storefront(enableSearch) {
    const { window } = new JSDOM('<html lang="fr"><div id="dialog-product-block" data-product-id="11" data-selected-variant-id="2"></div>', {
        url: 'https://store.example/fr/produit',
        runScripts: 'outside-only',
    });
    const suggestions = [];
    const handlers = {};
    const events = [];
    Object.assign(window, {
        TextEncoder, TextDecoder,
        askDialogConfig: {
            apiKey,
            assistant: {
                locale: 'fr', language: 'Français', countryCode: 'CA',
                displayCurrency: { iso: 'CAD', rate: 1.5, baseIso: 'EUR' },
            },
            ...(enableSearch ? { search } : {}),
        },
        prestashop: { on(name, handler) { handlers[name] = handler; } },
        __dialogSearchAutocomplete: { mountSearchSuggestions: config => suggestions.push(config) },
        __dialogProductBlock: {
            mountProductBlock(id, container) {
                container.dataset.mounted = id;
                return { unmount() { container.remove(); } };
            },
        },
        fetch: async (url, options) => {
            if (url.includes('/widget/dialog-config')) return Response.json({});
            assert.ok(url.includes('/storefront-events/collect'), url);
            events.push(...JSON.parse(options.body));
            return new Response(null, { status: 202 });
        },
    });
    // External scripts stay disabled. Only the local tracker and simulated UI exports respond.
    new window.MutationObserver(records => {
        for (const { addedNodes } of records) {
            for (const script of addedNodes) {
                if (script.src?.endsWith('/tracker.js')) window.eval(tracker);
                script.dispatchEvent(new window.Event('load'));
            }
        }
    }).observe(window.document.head, { childList: true });
    return { window, handlers, suggestions, events };
}

async function checkContext(enableSearch, loaderFirst) {
    const { window, handlers, suggestions, events } = storefront(enableSearch);
    const slot = () => window.document.querySelector('#dialog-product-block');
    async function check(variant) {
        await setImmediate();
        const roots = window.document.querySelectorAll('#dialog-shopify-ai');
        assert.equal(roots.length, 1);
        const context = roots[0].dataset;
        assert.equal(context.productId, '11');
        assert.equal(context.variantId, variant);
        assert.equal(context.language, 'Français');
        assert.equal(context.locale, 'fr');
        assert.equal(context.countryCode, 'CA');
        assert.equal(context.currencyIso, 'CAD');
        assert.equal(context.currencyRate, '1.5');
        assert.equal(context.currencyBaseIso, 'EUR');
        assert.equal(slot().querySelectorAll('[data-mounted="11"]').length, 1);
    }
    try {
        if (loaderFirst) window.eval(loader);
        window.eval(layer);
        if (!loaderFirst) window.eval(loader);
        await check('2');
        handlers.updatedProduct({ id_product_attribute: 3 });
        handlers.updatedProduct({ id_product_attribute: 4 });
        await check('4');
        const replacement = slot().cloneNode(false);
        replacement.dataset.selectedVariantId = '5';
        slot().replaceWith(replacement);
        handlers.updatedProduct({});
        await check('5');
        handlers.updatedProduct({ id_product_attribute: 0 });
        await check(undefined);
        assert.equal(suggestions.length, enableSearch ? 1 : 0);
        if (enableSearch) {
            const [options] = suggestions;
            assert.equal(options.searchUrl, search.url);
            assert.equal(options.queryParam, search.queryParam);
            assert.equal(options.formSelector, search.formSelector);
            assert.equal(options.cart, 'prestashop');
            assert.equal(options.currency, 'CAD');
            assert.equal(options.country, 'CA');
            assert.equal(options.locale, 'fr');
        }
        assert.ok(window.dialogLayer.every(([name]) => name === 'config'));
        window.dispatchEvent(new window.Event('pagehide'));
        assert.deepEqual(events, []);
    } finally {
        window.close();
    }
}

for (const enableSearch of [false, true]) {
    for (const loaderFirst of [false, true]) {
        await checkContext(enableSearch, loaderFirst);
        console.log('Context OK', { enableSearch, loaderFirst });
    }
}

async function checkCart(withGtm, granted) {
    const { window, events } = storefront(false);
    const refreshes = [];
    const requests = [];
    window.jQuery = { ajax(options) { requests.push(options); } };
    Object.assign(window.prestashop, {
        urls: { pages: { cart: '/cart' } },
        emit(name, payload) {
            assert.equal(name, 'updateCart');
            refreshes.push(payload);
        },
    });
    try {
        window.eval(layer);
        window.eval(read('views/js/cart-integration.js'));
        window.eval(loader);
        await setImmediate();
        const queue = window.dialogDataLayer;
        assert.ok(queue.every(([action]) => action === 'config' || action === 'init'));
        // Explicit fixture inputs from the banner, widget and GTM, independent of cart UI notifications.
        if (withGtm) queue.push(['init', { apiKey, source: 'gtm' }]);
        if (granted || withGtm) queue.push(['consent', granted]);
        for (let i = 0; i < 2; i++) {
            window.askDialogAddToCart(11, 2, 1);
            const request = requests.shift();
            assert.equal(request.type, 'POST');
            assert.equal(request.data.id_product, 11);
            assert.equal(request.data.id_product_attribute, 2);
            request.success('{"success":true}');
            queue.push(['event', 'dialog_add_to_cart', { productId: '11' }, 'widget']);
            if (withGtm) {
                queue.push(['event', 'add_to_cart', { items: [{ item_id: '11', quantity: 1 }] }, 'gtm']);
            }
        }
        assert.equal(refreshes.length, 2);
        window.askDialogAddToCart(11, 2, 1);
        requests.shift().success('{"hasError":true}');
        assert.equal(requests.length, 0);
        window.prestashop.emit('updateCart', { reason: { action: 'decrease' } });
        window.prestashop.emit('updateCart', { reason: { action: 'refresh' } });
        assert.ok(window.dialogLayer.every(([name]) => name === 'config'));
        if (granted) await window.__dialogTracker.api.identifiers();
        window.dispatchEvent(new window.Event('pagehide'));
        const actions = events.map(event => event.source + '/' + event.type.split('.').at(-1));
        const add = withGtm ? ['widget/dialog_add_to_cart', 'gtm/add_to_cart'] : ['widget/dialog_add_to_cart'];
        assert.deepEqual(actions, granted ? ['gtm/page_view', ...add, ...add] : []);
        assert.equal(new Set(events.map(event => event.id)).size, events.length);
    } finally {
        window.close();
    }
}

for (const [withGtm, granted] of [[false, false], [false, true], [true, false], [true, true]]) {
    await checkCart(withGtm, granted);
    console.log('Cart OK', { withGtm, granted });
}
