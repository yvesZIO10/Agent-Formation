import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

const root = process.cwd();
const template = fs.readFileSync(path.join(root, 'resources/views/templates/app/veille.twig'), 'utf8');
const folderTemplate = fs.readFileSync(path.join(root, 'resources/views/templates/app/work-folder.twig'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'resources/assets/css/veille.css'), 'utf8');
// The inline-citation rules were lifted out so the chat could wear the
// same chip; the Veille templates still use them, so they are still part
// of this contract.
const citationStyles = fs.readFileSync(path.join(root, 'resources/assets/css/citation.css'), 'utf8');
const luminance = ([red, green, blue]) => [red, green, blue]
  .map((channel) => channel / 255)
  .map((channel) => channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
  .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
const contrast = (left, right) => {
  const [lighter, darker] = [luminance(left), luminance(right)].sort((a, b) => b - a);
  return (lighter + 0.05) / (darker + 0.05);
};

describe('veille responsive and accessibility shell', () => {
  it('creates a watch in a V5 modal (Escape, scrim and focus come from modal-element)', () => {
    expect(template).toContain('<modal-element name="watch-create-modal">');
    expect(template).toContain('aria-labelledby="watch-create-title"');
    expect(template).toContain('{% include "snippets/modal-close.twig" with { click: \'closeCreate()\' } %}');
    expect(template).not.toContain('trapCreateFocus');
    expect(template).not.toContain('bg-black/50');
    expect(template).toContain('x-ref="createTrigger"');
  });

  it('lists watches as the V5 library does: skeletons, rows, empty state', () => {
    expect(template).toContain('class="group/list"');
    expect(template).toContain(':data-state="listState()"');
    expect(template).toContain('x-for="watch in sorted(watches, (watch) => watch.name)"');
    // Empty, it reads as Claude's: one line, a wavy rule, then the templates.
    expect(template).toContain("{{ __('No routines yet.') }}");
    expect(template).toContain('{{ templates_grid }}');
    expect(template).toContain('sm:grid-cols-2');
  });

  it('uses concise row actions, the Routines tabs and server-side overview controls', () => {
    expect(template).toContain(':aria-label="openWatchLabel(watch)"');
    // Built on Claude's Routines page: « Les vôtres » and « Modèles », no stat tiles.
    expect(template).toContain("routinesTab === 'templates'");
    expect(template).not.toContain('{{ stats.tile(');
    // Claude's toolbar: search, state and sort as icons; the overview reloads
    // from the server on each change.
    expect(template).toContain('@input.debounce.300ms="reloadOverview()"');
    expect(template).toContain('x-ref="stateMenu"');
    expect(template).toContain('x-ref="sortMenu"');
    expect(template).toContain("value: 'attention'");
    expect(template).toContain('@click="loadMore()"');
    expect(template).not.toContain('x-text="watch.status"');
  });

  it('keeps every user facing string inside the translation catalog', () => {
    // Literal French inside an Alpine expression can never be translated.
    expect(template).not.toContain("'Ouvrir la veille '");
    expect(template).toContain('x-for="mode in watchModes()"');
    expect(template).not.toContain("label:'Known URLs'");
  });

  it('exposes archived watches and makes archiving reversible', () => {
    expect(template).toContain("value: 'archived'");
    expect(template).toContain('@click="restoreWatch()"');
    expect(template).toContain("x-show=\"selectedWatch.status === 'archived'\"");
    // Archiving asks first, through V5's one confirmation.
    expect(template).toContain("name: 'watch-archive-modal'");
    expect(template).toContain('sections/delete-modal.twig');
    // The empty state offers to reset the filters.
    expect(template).toContain("{{ __('No routines match this search.') }}");
    expect(template).toContain('@click="resetFilters()"');
  });

  it('reads as a briefing rather than a flat log of every signal', () => {
    // Sources, lead paragraph, grouped signals, then the way forward.
    // The AI briefing leads; the deterministic line is the permanent fallback.
    expect(template).toContain('x-for="source in sources()"');
    expect(template).toContain('x-for="group in signalGroups()"');
    expect(template).toContain('x-for="action in followUps()"');
  });

  it('borrows the Chat reading column and its message typography', () => {
    // No container override: the briefing inherits the same width and margins
    // as a Chat conversation.
    expect(template).not.toContain('main_container_class');
    expect(template).not.toContain('main_content_max_width');
    // Rendered by the component the Chat uses, so headings, lists, tables and
    // quotes get the assistant-reply typography.
    expect(template).toContain('<div class="message">');
    expect(template).toContain('x-effect="$el.setContent(runSummaryText() || timelineLead())"');
  });

  it('lays everything open, without a single thing to unfold first', () => {
    // Reading a briefing must not require clicking through accordions.
    expect(template).not.toContain('toggleGroup');
    expect(template).not.toContain('isGroupOpen');
    // Evidence stays behind a disclosure: it is reference, not reading matter.
    // The disclosure is the chat's (cards/message.twig), not a native <details>.
    expect(template).not.toContain('<details');
    expect(template).toContain("{{ __('See the evidence') }}");
    expect(template).toContain(':aria-expanded="expanded"');
  });

  it('pins the real Chat composer, not a lookalike', () => {
    // At the foot of the column, as in the Chat.
    expect(template).toContain('<div class="sticky bottom-0 z-20 mt-auto"');
    // The Chat component itself is mounted, so model picker, attachments and
    // dictation are the real controls rather than decorative buttons.
    expect(template).toContain('snippets/chat/composer-host.twig');
    expect(template).toContain('chat_handoff: true');
    expect(template).toContain('chat_services: chat_services');
    expect(template).toContain('chat_file_types: chat_file_types');
    // The composer belongs to the briefing, and never shows over skeletons.
    expect(template).toContain(`x-show="!detailLoading && detailTab === 'timeline'"`);

    const host = fs.readFileSync(
      path.join(root, 'resources/views/snippets/chat/composer-host.twig'),
      'utf8',
    );
    expect(host).toContain('snippets/chat/composer.twig');
    // Hosted elsewhere, it must not rewrite the page URL behind the reader.
    expect(host).toContain("'preserveCurrentUrl': true");
  });

  it('reads each item as a short article rather than a bare sentence', () => {
    // Headline, plain-language summary, expert reading, what to remember and
    // what it changes for this reader.
    expect(template).toContain('x-text="signalHeadline(signal)"');
    expect(template).toContain('x-text="signalSummary(signal)"');
    expect(template).toContain('x-effect="$el.setContent(signalAnalysis(signal))"');
    expect(template).toContain('x-for="(takeaway, index) in signalTakeaways(signal)"');
    expect(template).toContain('x-text="signalSoWhat(signal)"');
    expect(template).toContain("{{ __('Why it matters to you') }}");
    // The one-line claim is gone as a primary rendering: it survives only as
    // the fallback inside signalHeadline().
    expect(template).not.toContain('<p class="text-base" x-text="signal.claim"></p>');
  });

  it('attributes the sentence inline, and previews the source on hover', () => {
    expect(template).toContain('x-for="(citation, index) in signalCitations(signal).slice(0, 1)"');
    expect(template).toContain('class="watch-cite-chip"');
    expect(template).toContain('x-text="`+${citationOverflow(signal)}`"');
    expect(template).toContain('x-text="citation.title || citation.domain"');
    expect(template).toContain(':aria-label="citationAriaLabel(signal, citation)"');
    // Leaving the app is a deliberate act, and never gives the target page a
    // handle on the opener.
    expect(template).toContain('rel="noopener noreferrer"');

    // The card is data the watch already collected: no request leaves for the
    // source site just to render a citation.
    expect(citationStyles).toContain('.watch-cite-card');
    expect(citationStyles).toContain('.watch-cite:focus-within .watch-cite-card');
    expect(citationStyles).not.toMatch(/https?:\/\/[^)]*favicon/i);
  });

  it('asks what the reader expects, because a generic analysis serves nobody', () => {
    expect(template).toContain('x-model="model.objective"');
    expect(template).toContain('x-model="selectedWatch.objective"');
    expect(template).toContain("{{ p__('label', 'What you expect from this watch') }}");
  });

  it('picks the watch mode with a single-track switch, not three standalone boxes', () => {
    // Boxed radio cards read as distinct, unrelated options; these three are
    // mutually exclusive positions of the same choice. Reuses the .tabs
    // component already on this page for the detail tabs, rather than a new
    // pattern.
    expect(template).toMatch(/class="[^"]*\btabs\b[^"]*" role="radiogroup"/);
    expect(template).toContain(':aria-checked="model.mode === mode.id"');
    expect(template).toContain(':class="{ active: model.mode === mode.id }"');
    expect(template).toContain('@click="model.mode = mode.id"');
    expect(template).not.toContain('name="watch-mode"');
  });

  it('explains each mode on its own hover, not one combined tooltip for the group', () => {
    // A single tooltip on the group label forces the reader to hold three
    // explanations in mind for a choice they make one option at a time.
    expect(template).toContain('x-tooltip="mode.help"');
    expect(template).not.toContain('URL connues : seules les adresses que vous listez');
  });

  it('explains the topic and objective fields under the field, as V5 does', () => {
    // V5 writes a field's help as a `ul.info` list under it; the info-icon
    // tooltip (snippets/field-help.twig) is gone.
    expect(template).not.toContain('field-help');
    expect((template.match(/<ul class="info/g) || []).length).toBeGreaterThanOrEqual(4);
    expect(template).toContain('Not the topic: you.');
  });

  it('answers what is new since the reader last visited', () => {
    expect(template).toContain('x-text="unseenLabel()"');
    expect(template).toContain('@click="markRead()"');
    // Nothing new is information, never a screen that reads like a breakdown.
    expect(template).toContain('x-text="quietStateLabel()"');
  });

  it('shows provenance and freshness instead of constant metrics', () => {
    expect(template).toContain('x-text="signalTime(signal)"');
    expect(template).toContain(':datetime="signalDateTime(signal)"');
    // Provenance is carried by the inline citation, so the raw host badge that
    // used to sit in the metadata row would only say the same thing twice.
    expect(template).not.toContain('x-for="domain in sourceDomains(signal)"');
    expect(template).toContain('x-text="citation.label"');
    expect(template).toContain('x-if="showsCorroboration(signal)"');
    expect(template).toContain('x-if="showsConfidence(signal)"');

    // Confidence at 100% and "1 independent source" on every row were noise.
    expect(template).not.toContain("{{ __('Nouveauté') }}");
    expect(template).not.toContain("{{ __('Sources indépendantes') }}");
    expect(template).not.toContain('x-text="score(signal.novelty)"');
  });

  it('wires every detail tab to the panel it controls', () => {
    for (const tab of ['timeline', 'runs', 'review']) {
      expect(template).toContain(`aria-controls="watch-panel-${tab}"`);
      expect(template).toContain(`id="watch-panel-${tab}"`);
      expect(template).toContain(`aria-labelledby="watch-tab-${tab}"`);
    }
    // Settings are a V5 modal opened from the head bar and from Details.
    expect(template).toContain('<modal-element name="watch-settings-modal">');
    // The page keeps a single first level heading, detail included.
    expect(template.match(/<h1[\s>]/g)).toHaveLength(1);
  });

  it('never prints raw technical states in the Work Folder watch panel', () => {
    expect(folderTemplate).not.toContain('x-text="watch.status"');
    expect(folderTemplate).not.toContain('x-text="watch.health"');
  });

  it('scopes accessible secondary text colors to the watch page', () => {
    expect(template).toContain('class="watch-page');
    expect(styles).toContain('--color-content-dimmed: rgb(96, 98, 101)');
    expect(styles).toContain(':root[data-mode="dark"] .watch-page');
    expect(styles).toContain('rgb(172, 174, 175)');
    expect(contrast([96, 98, 101], [255, 255, 255])).toBeGreaterThanOrEqual(4.5);
    expect(contrast([96, 98, 101], [245, 246, 246])).toBeGreaterThanOrEqual(4.5);
    expect(contrast([172, 174, 175], [38, 40, 43])).toBeGreaterThanOrEqual(4.5);
    expect(contrast([172, 174, 175], [25, 26, 28])).toBeGreaterThanOrEqual(4.5);
  });

  it('renders an opaque modal and unblocks workspaces without folders', () => {
    expect(template).toContain('class="flex flex-col gap-8 modal"');
    expect(template).not.toContain('data-select-native');
    // x-if, so V5's modal focuses the watch name when folders exist.
    expect(template).toContain('x-if="!folderLoading && !folders.length"');
    expect(template).toContain('@click="createFolder()"');
  });

  it('uses V5 form primitives throughout the assistant', () => {
    expect(template).not.toContain('data-icon=');
    expect(template).toContain('class="radio-button"');
    // On/off choices are V5's switch, kept keyboard-reachable (sr-only); the 6th reports every change of a page (trou n°14).
    expect(template.match(/peer-checked:bg-success/g)).toHaveLength(6);
    expect(template.match(/type="checkbox" class="sr-only peer"/g)).toHaveLength(6);
  });

  it('presents watch settings as SaaS choices instead of technical values', () => {
    expect(template).not.toContain('Fréquence (minutes)');
    expect(template).not.toContain('Confiance minimale');
    expect(template).not.toContain('Nouveauté minimale');
    expect(template).toContain('Filtering level');
    expect(template).toContain('Every day — recommended');
    expect(template).not.toContain('data-select-search');
    // V5 has no slider: the thresholds are discrete radio-button pills.
    expect(template).not.toContain('range-input');
    expect(template).toContain("@change=\"setThreshold('min_confidence', value)\"");
    expect(template).toContain('x-text="settingsSummary()"');
    expect(template).not.toContain('type="time"');
    expect(template.match(/\/snippets\/time-picker\.twig/g)).toHaveLength(3);
  });

  it('integrates the application in Work Folders with create and detail deep links', () => {
    expect(folderTemplate).toContain("activePanel === 'watches'");
    expect(folderTemplate).toContain('x-show="activePanel === \'watches\'"');
    expect(folderTemplate).toContain('/app/routines?folder_id=${folder.id}');
    expect(folderTemplate).toContain('/app/routines?watch_id=${watch.id}');
  });
});
