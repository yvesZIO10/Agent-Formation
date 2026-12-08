import test from 'node:test';
import assert from 'node:assert/strict';
import { PII_MASK, containsPii, isValidLuhn, redactGuideSteps, redactPiiText } from './pii-blur.mjs';

test('isValidLuhn validates real payment cards and rejects non-Luhn order numbers', () => {
    assert.equal(isValidLuhn('4532 0151 1283 0366'), true);
    assert.equal(isValidLuhn('4532-0151-1283-0367'), false);
    assert.equal(isValidLuhn('0000000000000000'), false);
    assert.equal(isValidLuhn('1234567890'), false);
});

test('redactPiiText masks email, IBAN, Luhn card, phone, and secret tokens without false positives', () => {
    assert.equal(redactPiiText('Contact: awa.diallo@entreprise.ci'), `Contact: ${PII_MASK}`);
    assert.equal(redactPiiText('IBAN FR76 3000 6000 0112 3456 7890 189'), `IBAN ${PII_MASK}`);
    assert.equal(redactPiiText('Carte 4532 0151 1283 0366'), `Carte ${PII_MASK}`);
    assert.equal(redactPiiText('Commande 123456789012345'), 'Commande 123456789012345');
    assert.equal(redactPiiText('Tel +225 07 08 09 10 11'), `Tel ${PII_MASK}`);
    assert.equal(redactPiiText('Token dbx_scim_0123456789abcdef0123456789abcdef'), `Token ${PII_MASK}`);
    assert.equal(containsPii('Facture FAC-2026-0042 validée'), false);
});

test('redactGuideSteps masks PII in labels and redacts expected_input', () => {
    const out = redactGuideSteps([
        { label: 'Saisir awa@corp.ci', expected_input: 'awa@corp.ci', redacted: false },
        { label: 'Cliquer sur Valider', expected_input: 'Valider', redacted: false },
    ]);
    assert.equal(out[0].label, `Saisir ${PII_MASK}`);
    assert.equal(out[0].expected_input, null);
    assert.equal(out[0].redacted, true);
    assert.equal(out[1].expected_input, 'Valider');
    assert.equal(out[1].redacted, false);
});
