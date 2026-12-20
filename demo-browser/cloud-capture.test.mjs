import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildGuideStep,
    buildOpenScreenCursorTrack,
    buildSyntheticCursorScript,
    detectAuthWall,
    isSensitiveDomInput,
    isSsoAuthRedirect,
    normalizeCaptureSteps,
    validatePresignedUploadUrl,
    validateResolvedStepTarget,
} from './cloud-capture.mjs';

test('normalizeCaptureSteps bounds actions and flags password/secret fields', () => {
    const steps = normalizeCaptureSteps([
        { action: 'click', selector: '[data-testid="new-invoice"]', label: 'Nouvelle facture' },
        { action: 'fill', selector: 'input[name="password"]', value: 'TopSecret123!', label: 'Mot de passe' },
        { action: 'fill', selector: '#customer-name', value: 'Acme Corp', label: 'Client' },
        { action: 'invalid_op', selector: '#nope' },
    ]);

    assert.equal(steps.length, 3);
    assert.equal(steps[0].action, 'click');
    assert.equal(steps[0].secret, false);
    assert.equal(steps[1].secret, true);
    assert.equal(steps[2].secret, false);
    assert.equal(steps[2].value, 'Acme Corp');
});

test('normalizeCaptureSteps translates French TrainingRequest scenario steps cleanly', () => {
    const steps = normalizeCaptureSteps([
        { action: 'left_click', cible: 'Zone de saisie du message', selecteur: '[data-testid="chat-input"]', valeur: '' },
        { action: 'type', cible: 'Zone de saisie du message', valeur: 'Bonjour Claude !' },
        { action: 'key', cible: 'Clavier', valeur: 'Return' },
        { action: 'double_click', cible: '#item-1' },
    ]);

    assert.equal(steps.length, 4);
    assert.equal(steps[0].action, 'click');
    assert.equal(steps[0].selector, '[data-testid="chat-input"]');
    assert.equal(steps[0].label, 'Zone de saisie du message');
    assert.equal(steps[1].action, 'type');
    assert.equal(steps[1].text, 'Zone de saisie du message');
    assert.equal(steps[1].value, 'Bonjour Claude !');
    assert.equal(steps[2].action, 'press_key');
    assert.equal(steps[2].key, 'Enter');
    assert.equal(steps[3].action, 'click');
    assert.equal(steps[3].clickCount, 2);
});

test('buildGuideStep emits canonical hotspot_rect and redacts secret expected_input', () => {
    const publicStep = buildGuideStep({
        stepIndex: 0,
        action: 'fill',
        selector: '#customer-name',
        label: 'Client',
        hotspotRect: { x: 100.4, y: 200.6, w: 240, h: 40, cx: 220, cy: 221 },
        viewport: { width: 1280, height: 720 },
        expectedInput: 'Acme Corp',
        secret: false,
        url: 'https://app.example.com/invoices/new',
        timestampMs: 1245.7,
        beforeScreenshotBase64: 'ZmFrZQ==',
    });

    assert.deepEqual(publicStep.hotspot_rect, { x: 100, y: 201, w: 240, h: 40, cx: 220, cy: 221 });
    assert.ok(publicStep.norm_rect.x >= 0 && publicStep.norm_rect.x <= 1);
    assert.ok(publicStep.norm_rect.cx >= 0 && publicStep.norm_rect.cx <= 1);
    assert.equal(publicStep.expected_input, 'Acme Corp');
    assert.equal(publicStep.before_screenshot_base64, 'ZmFrZQ==');
    assert.equal(publicStep.timestamp_ms, 1246);

    // Out-of-bounds hotspot_rect is strictly clamped within [0..width] × [0..height].
    const clampedStep = buildGuideStep({
        stepIndex: 2,
        action: 'click',
        selector: '#edge-btn',
        label: 'Bord écran',
        hotspotRect: { x: 1250, y: 710, w: 120, h: 60, cx: 1310, cy: 740 },
        viewport: { width: 1280, height: 720 },
    });
    assert.ok(clampedStep.hotspot_rect.x >= 0);
    assert.ok(clampedStep.hotspot_rect.y >= 0);
    assert.ok(clampedStep.hotspot_rect.x + clampedStep.hotspot_rect.w <= 1280);
    assert.ok(clampedStep.hotspot_rect.y + clampedStep.hotspot_rect.h <= 720);
    assert.ok(clampedStep.norm_rect.x + clampedStep.norm_rect.w <= 1.0001);

    const secretStep = buildGuideStep({
        stepIndex: 1,
        action: 'fill',
        selector: 'input[type="password"]',
        label: 'Mot de passe',
        hotspotRect: { x: 100, y: 260, w: 240, h: 40, cx: 220, cy: 280 },
        expectedInput: 'SuperSecret!',
        secret: true,
        url: 'https://app.example.com/settings',
        timestampMs: 2100,
    });

    assert.equal(secretStep.expected_input, null);
});

test('detectAuthWall catches login redirects without false positives on app pages', () => {
    const redirected = detectAuthWall({
        url: 'https://app.example.com/login?next=/invoices',
        title: 'Sign in - Example',
        hasPasswordInput: true,
        hasLoginForm: true,
        initialUrl: 'https://app.example.com/invoices',
    });
    assert.equal(redirected.auth_required, true);

    const normalApp = detectAuthWall({
        url: 'https://app.example.com/invoices',
        title: 'Factures - Example',
        hasPasswordInput: false,
        hasLoginForm: false,
        initialUrl: 'https://app.example.com/invoices',
    });
    assert.equal(normalApp.auth_required, false);

    const alreadyOnLogin = detectAuthWall({
        url: 'https://app.example.com/login',
        title: 'Connexion',
        hasPasswordInput: true,
        hasLoginForm: true,
        initialUrl: 'https://app.example.com/login',
    });
    assert.equal(alreadyOnLogin.auth_required, false);
});

test('validatePresignedUploadUrl accepts http(s) and rejects non-http protocols', () => {
    assert.equal(validatePresignedUploadUrl(''), '');
    assert.equal(
        validatePresignedUploadUrl('https://r2.example.com/bucket/video.mp4?X-Amz-Signature=abc'),
        'https://r2.example.com/bucket/video.mp4?X-Amz-Signature=abc',
    );
    assert.throws(() => validatePresignedUploadUrl('file:///etc/passwd'), /Protocole/);
    assert.throws(() => validatePresignedUploadUrl('not-a-url'), /invalide/);
});

test('buildSyntheticCursorScript defines __demoboxCursor API with pixel-aligned tip offset', () => {
    const script = buildSyntheticCursorScript();
    assert.ok(script.includes('window.__demoboxCursor'));
    assert.ok(script.includes('demobox-synthetic-cursor'));
    assert.ok(script.includes('demobox-synthetic-ripple'));
    assert.ok(script.includes('margin:-2.5px 0 0 -4px;'));
});

test('validateResolvedStepTarget rejects missing DOM targets on interactive actions', () => {
    const missingClick = validateResolvedStepTarget(
        { action: 'click', selector: '#ghost-btn', label: 'Bouton fantôme' },
        { locator: null, hotspotRect: null },
    );
    assert.equal(missingClick.ok, false);
    assert.match(missingClick.reason, /Bouton fantôme/);

    const missingFill = validateResolvedStepTarget(
        { action: 'fill', selector: '#ghost-input', label: 'Champ nom' },
        { locator: null, hotspotRect: { x: 10, y: 10, w: 20, h: 20, cx: 20, cy: 20 } },
    );
    assert.equal(missingFill.ok, false);

    const validClickByCoords = validateResolvedStepTarget(
        { action: 'click', label: 'Clic coordonnées' },
        { locator: null, hotspotRect: { x: 10, y: 10, w: 32, h: 32, cx: 26, cy: 26 } },
    );
    assert.equal(validClickByCoords.ok, true);

    const validWait = validateResolvedStepTarget(
        { action: 'wait', label: 'Pause' },
        { locator: null, hotspotRect: null },
    );
    assert.equal(validWait.ok, true);
});

test('isSsoAuthRedirect detects cross-domain SSO and login redirects while ignoring allowed domains', () => {
    assert.equal(
        isSsoAuthRedirect({
            targetUrl: 'https://accounts.google.com/o/oauth2/v2/auth',
            allowedDomains: ['app.example.com'],
            isRedirect: true,
        }),
        true,
    );
    assert.equal(
        isSsoAuthRedirect({
            targetUrl: 'https://login.microsoftonline.com/common/oauth2/authorize',
            allowedDomains: ['app.example.com'],
            isRedirect: false,
        }),
        true,
    );
    assert.equal(
        isSsoAuthRedirect({
            targetUrl: 'https://app.example.com/invoices',
            allowedDomains: ['app.example.com'],
            isRedirect: true,
        }),
        false,
    );
});

test('isSensitiveDomInput detects password and OTP inputs regardless of selector or label', () => {
    assert.equal(isSensitiveDomInput({ type: 'password', id: 'f2' }), true);
    assert.equal(isSensitiveDomInput({ type: 'text', autocomplete: 'one-time-code', id: 'f3' }), true);
    assert.equal(isSensitiveDomInput({ type: 'text', autocomplete: 'current-password' }), true);
    assert.equal(isSensitiveDomInput({ type: 'text', placeholder: 'Votre jeton personnel' }), true);
    assert.equal(isSensitiveDomInput({ type: 'text', name: 'customer_name', placeholder: 'Nom client' }), false);
});

test('buildOpenScreenCursorTrack emits OpenScreen v2 eased glide + click + mouseup sidecar', () => {
    const track = buildOpenScreenCursorTrack([
        { atMs: 1500, x: 0.4, y: 0.6, click: true, cursorType: 'pointer' },
        { atMs: 3200, x: 0.75, y: 0.3, click: true, cursorType: 'text' },
    ], 6000);

    assert.equal(track.version, 2);
    assert.equal(track.provider, 'native');
    assert.ok(track.samples.length > 50);
    const clicks = track.samples.filter((s) => s.interactionType === 'click');
    const ups = track.samples.filter((s) => s.interactionType === 'mouseup');
    assert.equal(clicks.length, 2);
    assert.equal(ups.length, 2);
    assert.equal(clicks[0].timeMs, 1500);
    assert.equal(clicks[0].cursorType, 'pointer');
    assert.equal(clicks[1].timeMs, 3200);
    assert.equal(clicks[1].cursorType, 'text');
    assert.equal(ups[0].timeMs, 1580);
    assert.ok(track.samples[track.samples.length - 1].timeMs <= 6000);
    assert.ok(track.samples[track.samples.length - 1].timeMs >= 5950);
});
