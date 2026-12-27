const { existsSync, readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');

const slot = { dataset: { productId: '11', selectedVariantId: '2' } };
const handlers = {};
const page = {
    askDialogConfig: { apiKey: 'fixture' },
    document: { getElementById: () => slot },
    prestashop: {
        urls: { pages: { cart: '/cart' } },
        on(name, handler) { handlers[name] = handler; },
        emit(name, { reason }) { console.log(name, reason.idProduct, reason.quantity); },
    },
    jQuery: {
        ajax(request) {
            console.log(request.type, request.url, request.data.id_product, request.data.qty);
            request.success('{}');
        },
    },
};
page.window = page;

for (const file of ['views/js/dialog-layer.js', 'views/js/cart-integration.js']) {
    if (existsSync(file)) runInNewContext(readFileSync(file, 'utf8'), page);
}
handlers.updatedProduct?.({ id_product_attribute: 3 });
for (const [command, options] of page.dialogLayer ?? []) {
    console.log(command, options.productId, options.variantId);
}
for (const product of [11, 11, 22]) page.askDialogAddToCart(product, 0, 1);
