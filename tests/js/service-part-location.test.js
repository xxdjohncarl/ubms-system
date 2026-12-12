import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const blade = readFileSync(
    new URL('../../resources/views/services/show.blade.php', import.meta.url),
    'utf8',
);
const script = blade.match(/<script>([\s\S]*?)<\/script>/)?.[1];

assert.ok(script, 'The service-part location behavior should be present in the view.');

function renderPartForm(stockByLocation, quantity, locations, selectedLocation = '') {
    const listeners = new Map();
    const formListeners = new Map();
    const form = {
        addEventListener: (event, listener) => formListeners.set(event, listener),
    };
    const productOption = {
        value: 'product-1',
        dataset: {
            stock: JSON.stringify(stockByLocation),
            unit: 'pc',
        },
    };
    const product = {
        selectedOptions: [productOption],
        addEventListener: (event, listener) => listeners.set(`product:${event}`, listener),
        closest: () => form,
    };
    const warehouse = {
        value: selectedLocation,
        options: [
            { value: '', dataset: { locationName: 'Choose location' }, textContent: 'Choose location' },
            ...locations.map(({ id, name }) => ({
                value: id,
                dataset: { locationName: name },
                textContent: name,
            })),
        ],
        addEventListener: (event, listener) => listeners.set(`warehouse:${event}`, listener),
    };
    const quantityInput = {
        value: quantity,
        addEventListener: (event, listener) => listeners.set(`quantity:${event}`, listener),
    };
    const available = { textContent: '' };
    const remaining = { textContent: '' };
    const message = { textContent: '' };
    const submit = { disabled: false };
    const elements = new Map([
        ['#service-part-product', product],
        ['#service-part-warehouse', warehouse],
        ['#service-part-quantity', quantityInput],
        ['#service-part-available', available],
        ['#service-part-remaining', remaining],
        ['#service-part-stock-message', message],
        ['#service-part-submit', submit],
    ]);

    runInNewContext(script, {
        document: { querySelector: (selector) => elements.get(selector) },
    });

    return {
        available,
        listeners,
        message,
        quantityInput,
        remaining,
        submit,
        warehouse,
    };
}

test('selects the only stocked location and displays its quantity', () => {
    const form = renderPartForm(
        { 'retail-store': 5 },
        '2',
        [{ id: 'warehouse-1', name: 'Warehouse 1' }, { id: 'retail-store', name: 'Retail Store' }],
    );

    assert.equal(form.warehouse.value, 'retail-store');
    assert.equal(form.available.textContent, '5 pc');
    assert.equal(form.remaining.textContent, '3 pc');
    assert.match(
        form.warehouse.options.find((option) => option.value === 'retail-store').textContent,
        /Retail Store \(5 pc\)/,
    );
    assert.equal(form.submit.disabled, false);
});

test('chooses the highest-stock eligible location and blocks insufficient quantities', () => {
    const form = renderPartForm(
        { 'warehouse-1': 2, 'warehouse-2': 12, 'retail-store': 7 },
        '3',
        [
            { id: 'warehouse-1', name: 'Warehouse 1' },
            { id: 'warehouse-2', name: 'Warehouse 2' },
            { id: 'retail-store', name: 'Retail Store' },
        ],
    );

    assert.equal(form.warehouse.value, 'warehouse-2');
    assert.equal(form.available.textContent, '12 pc');
    assert.equal(form.remaining.textContent, '9 pc');

    form.quantityInput.value = '13';
    form.listeners.get('quantity:input')();

    assert.equal(form.warehouse.value, '');
    assert.match(form.message.textContent, /Insufficient stock at every location/);
    assert.equal(form.submit.disabled, true);
});

test('keeps a manually selected source when the new quantity is still available there', () => {
    const form = renderPartForm(
        { 'warehouse-1': 2, 'warehouse-2': 12, 'retail-store': 7 },
        '3',
        [
            { id: 'warehouse-1', name: 'Warehouse 1' },
            { id: 'warehouse-2', name: 'Warehouse 2' },
            { id: 'retail-store', name: 'Retail Store' },
        ],
    );
    form.warehouse.value = 'retail-store';
    form.listeners.get('warehouse:change')();
    form.quantityInput.value = '7';
    form.listeners.get('quantity:input')();

    assert.equal(form.warehouse.value, 'retail-store');
    assert.equal(form.remaining.textContent, '0 pc');
    assert.equal(form.submit.disabled, false);
});
