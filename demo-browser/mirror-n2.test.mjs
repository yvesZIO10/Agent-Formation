import assert from 'node:assert/strict';
import test from 'node:test';
import {
    MIRROR_N2_MAX_DURATION_SECONDS,
    clampMaxDurationSeconds,
    evaluateDomSignals,
} from './mirror-n2.mjs';

test('clampMaxDurationSeconds enforces hard 600s cap for Mirror N2', () => {
    assert.equal(MIRROR_N2_MAX_DURATION_SECONDS, 600);
    assert.equal(clampMaxDurationSeconds(3600, 900, true), 600);
    assert.equal(clampMaxDurationSeconds(null, 900, true), 600);
    assert.equal(clampMaxDurationSeconds(180, 900, true), 180);
    assert.equal(clampMaxDurationSeconds(5, 900, true), 30);
    assert.equal(clampMaxDurationSeconds(1200, 900, false), 900);
});

test('evaluateDomSignals matches URL, visible text, selector and typed input deterministically', () => {
    const snapshot = {
        url: 'https://crm.example.com/invoices/new',
        title: 'Nouvelle facture — FactuPro',
        bodyText: 'Créer une facture Client Acme Corp Montant 450 € Enregistrer',
        inputs: [
            { label: 'Client', value: 'Acme Corp' },
            { label: 'Montant', value: '450' },
        ],
        selectorMatched: true,
    };

    const ok = evaluateDomSignals(snapshot, {
        expected_url_contains: '/invoices/new',
        expected_text: 'Créer une facture',
        expected_selector: 'form#invoice-form',
        expected_input: 'acme corp',
    });
    assert.equal(ok.dom_matched, true);
    assert.equal(ok.confidence, 1);
    assert.equal(ok.missing_signals.length, 0);

    const partial = evaluateDomSignals(snapshot, {
        expected_url_contains: '/invoices/new',
        expected_input: 'Beta Industries',
    });
    assert.equal(partial.dom_matched, false);
    assert.equal(partial.confidence, 0.5);
    assert.deepEqual(partial.missing_signals, ['input_value']);

    const empty = evaluateDomSignals(snapshot, {});
    assert.equal(empty.dom_matched, false);
    assert.equal(empty.checks, 0);
});
