import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('client presentation folder assets', () => {
  let editorSource;
  let publicSource;
  let cardSource;

  beforeAll(async () => {
    // The Presenter's editor, with the media block it shares with documents.
    const [presenter, assetBlock] = await Promise.all([
      readFile(path.join(repositoryRoot, 'resources/assets/js/app/client-presentation.js'), 'utf8'),
      readFile(path.join(repositoryRoot, 'resources/assets/js/app/editor-asset-block.js'), 'utf8'),
    ]);
    editorSource = presenter + assetBlock;
    publicSource = await readFile(path.join(repositoryRoot, 'resources/assets/js/client-presentation-public.js'), 'utf8');
    cardSource = await readFile(path.join(repositoryRoot, 'resources/assets/js/app/asset-card.js'), 'utf8');
  });

  it('turns every native_text asset into editable blocks', () => {
    expect(editorSource).toContain("assetPresentationMode(asset) !== 'native_text'");
    expect(editorSource).toContain('nativeBlocksForAsset(asset)');
    expect(editorSource).toContain('expandNativeAssetBlock(block)');
    expect(editorSource).toContain("'artifact',");
    expect(editorSource).not.toContain('.slice(0, 6000)');
    expect(editorSource).not.toContain('return blocks.slice(0, 40)');
  });

  it('keeps contacts and unknown linked types available as attachments', () => {
    expect(editorSource).toContain('const presentableAssets = this.assets;');
    expect(editorSource).toContain("presentation_mode: assetPresentationMode(asset)");
    expect(cardSource).toContain("data.presentation_mode !== 'attachment'");
  });

  it('shows the same card in the public presentation, attachments included', () => {
    expect(publicSource).toContain('assetCardHtml(data, {');
    expect(editorSource).toContain('assetCardHtml(this.data, { editable: this.editable, appLinks: true })');
    expect(cardSource).toContain("data.presentation_mode !== 'attachment'");
    expect(cardSource).toContain('data.download_url');
    expect(cardSource).toContain('avata-presentation-asset--attachment');
  });
});
