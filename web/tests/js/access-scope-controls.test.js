import { readFileSync } from 'node:fs';
import path from 'node:path';

import { describe, expect, it } from 'vitest';

const root = process.cwd();
const read = (file) => readFileSync(path.join(root, file), 'utf8');

const badge = read('resources/views/snippets/access/scope-badge.twig');
const trigger = read('resources/views/snippets/access/scope-trigger.twig');
const sharePanel = read('resources/views/snippets/access/share-panel.twig');
const audience = read('resources/views/snippets/audience.twig');
const workFolder = read('resources/views/templates/app/work-folder.twig');
const assistant = read('resources/views/templates/app/assistant.twig');
const promptkit = read('resources/views/templates/app/promptkit-template.twig');

describe('access scope controls', () => {
  it('names the three scopes in one place, so no control can drift from another', () => {
    for (const scope of ['PRIVATE', 'RESTRICTED', 'WORKSPACE']) {
      expect(badge).toContain(`=== '${scope}'`);
    }
    expect(badge).toContain("p__('audience', 'Only me')");
    expect(badge).toContain("p__('audience', 'Members invited')");
    expect(badge).toContain("p__('audience', 'Workspace')");

    // Only the trigger renders the badge; every host reaches it through the
    // trigger, so a label can be changed in exactly one place.
    expect(trigger).toContain('snippets/access/scope-badge.twig');
    for (const template of [trigger, sharePanel]) {
      expect(template).not.toContain("p__('audience', 'Only me')");
    }

    // audience.twig keeps its own legacy chooser modal, which lists the same
    // audiences as selectable rows; only its trigger button was extracted.
    const audienceTrigger = audience.slice(0, audience.indexOf('<modal-element'));
    expect(audienceTrigger).not.toContain("p__('audience', 'Only me')");
  });

  it('keeps the legacy visibility fallback only where old items still need it', () => {
    // Conversations and documents predate scoped access; the share triggers do
    // not, so they must not carry a fallback that would mislabel them.
    expect(audience).toContain("item.visibility === 1 ? 'WORKSPACE' : 'PRIVATE'");
    expect(trigger).not.toContain('item.visibility');
    expect(sharePanel).not.toContain('item.visibility');
  });

  it('lays the scopes out as V5 audience rows', () => {
    // One `.box` row per situation with its Select button, as in V5's
    // audience modal; roles are picked from a `.menu`, with their hint.
    expect(sharePanel).toContain('class="flex gap-4 items-center box group"');
    expect(sharePanel).toContain('text-xs text-content-dimmed" x-text="choice.hint"');
    expect(sharePanel).toContain('@click="setScope(choice.id)"');
    expect(sharePanel).toContain('x-text="roleHint(role)"');
    expect(sharePanel).toContain('class="menu w-72"');
  });

  it('keeps every helper and warning line in the modal at the same description size', () => {
    // The inheritance note, the "already has access" note, the public-link
    // hint, the transfer warning and the revoke warning are all descriptions
    // in the same modal: one of them sitting at text-sm while the rest use
    // text-xs is the drift this test exists to catch.
    expect(sharePanel).not.toMatch(/text-sm text-content-dimmed/);
    expect(sharePanel).not.toContain('text-sm text-warning');
    expect(sharePanel).toContain('text-xs text-content-dimmed mt-1"');
    // The revoke warning: V5 has no `warning` token; the line stays a
    // text-xs description with an `alert` glyph.
    expect(sharePanel).not.toContain('text-warning');
    expect(sharePanel).toContain('text-xs text-content-dimmed" x-show="choice.id === \'PRIVATE\'');
  });

  it('never injects a translated string straight into an Alpine attribute', () => {
    // `|json_encode` emits double quotes, which close the attribute they sit
    // in and shatter the rest of the tag. Labels that vary belong in the
    // component, where quoting is not a hazard.
    const attributeExpressions = sharePanel.match(/(?:x-text|x-show|:class|@click)="[^"]*"/g) || [];
    for (const expression of attributeExpressions) {
      expect(expression).not.toContain('json_encode');
    }
    expect(sharePanel).toContain('x-text="publicLinkHint()"');
  });

  it('is one button, not three that merely look alike', () => {
    // The primitive lives in the trigger only. A screen that rebuilt its own
    // button is how the share controls drifted from the audience control in
    // the first place.
    expect(trigger).toContain("trigger_class ?? 'button button-outline button-sm'");
    // A work folder is a V5 tool page: its Share is the head bar's, and its
    // Details chip is audience.twig's trigger, pointed at the folder's type.
    expect(workFolder).toContain("access_type: 'work_folder'");
    expect(workFolder).toContain("access_resource_type: 'work_folder'");
    for (const template of [audience]) {
      expect(template).toContain('snippets/access/scope-trigger.twig');
      // Rendering the badge directly would mean rebuilding the button around
      // it. Other buttons in these files — copy, close — are not scope
      // controls and are none of this test's business.
      expect(template).not.toContain('snippets/access/scope-badge.twig');
    }
    expect(audience).not.toContain('button button-dimmed button-xs');
  });

  it('updates the label the moment the scope changes, before any refetch', () => {
    expect(trigger).toContain('@resource-access-updated.window');
    expect(trigger).toContain('(scopeOverride || ');
    // The audience host already patches its own item on that event; listening
    // twice would be two sources of truth for one label.
    expect(audience).toContain('track_updates: false');
    expect(audience).toContain('item.access = $event.detail?.state?.access');
  });

  it('is one panel, mounted once and opened through the global entry', () => {
    // Every Share entry point dispatches `resource-access-open`; no screen
    // mounts a second copy of the panel.
    expect(sharePanel).toContain('@resource-access-open.window="openFor(');
    expect(sharePanel).not.toContain('scope-trigger.twig');
    expect(workFolder).not.toContain('snippets/access/share-panel.twig');
  });

  it('feeds each share trigger the scope its own API already returns', () => {
    // The folder's Details chip reads the envelope the folder API returns.
    expect(audience).toContain('item.access?.scope');
    expect(assistant).toContain("scope_expression: 'assistant.access?.scope'");
    expect(promptkit).toContain("scope_expression: 'currentTemplate.access?.scope'");

    // The old fixed-label buttons are gone from these screens.
    for (const template of [assistant, promptkit]) {
      expect(template).not.toContain('<i class="ti ti-users"></i>');
    }
  });
});
