<?php
/**
 * A short recording has no separate cover or table of contents. Use the original still
 * at the selected timestamp, keeping the entire view available on paper and on a projector.
 *
 * @var array<string,mixed> $doc
 * @var bool $isSlide
 * @var callable $e
 */
$root = dirname(__DIR__, 2);
$brand = $doc['theme']['accent'] ?? '';
$accent = is_string($brand) && preg_match('/\A#[a-f0-9]{6}\z/i', $brand) ? $brand : 'var(--ds-brand)';
$count = count($doc['steps']);
$pages = $isSlide ? array_chunk($doc['steps'], 1) : [$doc['steps']];
$fold = static fn(string $text): string => trim(mb_strtolower(preg_replace('/[\p{Z}\s\p{P}]+/u', ' ', $text) ?? ''));
// Keep French punctuation, quotes and hours with their words in the printed layout.
// Only rendered text changes. The source title, narration and quiz remain unmodified.
$printText = static fn(string $text): string => $e(preg_replace(
    '/\h+(?=[;:!?%»])|(?<=«)\h+|(?<=\d)\h+(?=h\b)/u',
    "\u{00A0}",
    $text,
) ?? $text);
?><!doctype html>
<html lang="fr" data-mode="light" data-theme="light">
<head>
<meta charset="utf-8">
<title><?= $e($doc['title']) ?></title>
<style>
    <?= file_get_contents($root . '/resources/assets/css/design-system/tokens.css') ?>
    <?php foreach (['Inter', 'Newsreader'] as $face):
        $fonts = glob($root . '/public/assets/' . strtolower($face) . '-latin-standard-normal-*.woff2');
        if (!$fonts) { continue; } ?>
    @font-face {
        font-family: "<?= $face ?> Variable";
        src: url('data:font/woff2;base64,<?= base64_encode((string) file_get_contents($fonts[0])) ?>') format('woff2');
        font-weight: 400 600;
        font-style: normal;
    }
    <?php endforeach; ?>
    @page { size: <?= $isSlide ? '1600px 900px' : 'A4' ?>; margin: <?= $isSlide ? '0' : '15mm 17mm' ?>; }
    * { box-sizing: border-box; }
    body {
        --ds-print-accent: <?= $e($accent) ?>;
        margin: 0;
        color: var(--ds-text-primary);
        background: var(--ds-surface-2);
        font: 400 11pt/1.48 var(--ds-font-ui);
        font-feature-settings: "cv02", "cv03", "cv04", "cv11";
        print-color-adjust: exact;
        overflow-wrap: anywhere;
    }
    .sheet { display: flex; flex-direction: column; min-height: 264mm; }
    header, footer, .company { display: flex; justify-content: space-between; align-items: center; gap: 3mm; }
    header, footer { font-size: 9pt; color: var(--ds-text-secondary); }
    .company { max-width: 75%; font-weight: 600; color: var(--ds-text-primary); }
    header img { max-width: 28mm; max-height: 9mm; }
    .format { white-space: nowrap; font-variant-numeric: tabular-nums; }
    .rule { width: 13mm; height: 1.1mm; margin: 15mm 0 6mm; background: var(--ds-print-accent); }
    h1, h2, p { margin: 0; }
    h1, h2 { font-family: var(--ds-font-serif); font-weight: 500; line-height: 1.09; text-wrap: balance; }
    h1 { max-width: 166mm; font-size: 29pt; letter-spacing: -0.022em; }
    h2 { font-size: 18pt; margin-bottom: 3mm; }
    article { margin: 8mm 0; }
    .still {
        display: block; width: 100%; max-height: 102mm; object-fit: contain;
        border-radius: var(--ds-radius-card); border: 1px solid var(--ds-border);
        margin-bottom: 7mm;
    }
    .action, .note { text-wrap: pretty; }
    .action { font-size: 13pt; max-width: 164mm; }
    .note { border-left: 0.9mm solid var(--ds-print-accent); margin-top: 6mm; padding-left: 4mm; color: var(--ds-text-secondary); }
    .note strong { display: block; color: var(--ds-text-primary); font-weight: 600; margin-bottom: 1mm; }
    footer { margin-top: auto; padding-top: 6mm; }
    .sheet.pair h1 { font-size: 25pt; }
    .pair .rule { margin-top: 8mm; }
    .pair article { break-inside: avoid; }
    .pair .still { max-width: 80mm; float: left; margin: 0 5mm 3mm 0; }
    .pair .action { font-size: 11pt; }
    .pair .note { clear: both; font-size: 10pt; }
    .screen { break-after: page; height: 900px; padding: 58px 72px; display: flex; flex-direction: column; }
    .screen:last-child { break-after: auto; }
    .screen header, .screen footer { font-size: 20px; }
    .screen .rule { margin: 38px 0 20px; width: 76px; height: 6px; }
    .screen h1 { font-size: 56px; max-width: 1390px; }
    .screen article { margin: auto 0; padding: 24px 0; display: flex; align-items: center; gap: 50px; }
    .screen .still { width: 910px; flex: none; max-height: 510px; margin: 0; }
    .screen .action { font-size: 33px; line-height: 1.39; max-width: 48ch; }
    .screen .note { font-size: 23px; line-height: 1.41; }
    .screen .dense .action { font-size: 25px; }
    .screen .dense .note { font-size: 20px; }
    .screen footer { margin-top: 0; padding: 0; }
</style>
</head>
<body>
<?php foreach ($pages as $page => $items):
    $main = $isSlide && $count > 1 ? $items[0]['title'] : $doc['title']; ?>
    <section class="<?= $isSlide ? 'screen' : ($count === 2 ? 'sheet pair' : 'sheet') ?>">
        <header>
            <div class="company">
                <?php if ($doc['logo']): ?><img src="<?= $e($doc['logo']) ?>" alt=""><?php endif; ?>
                <?= $e($doc['company']) ?>
            </div>
            <span class="format">Aide-mémoire · <?= (int) $doc['reminder']['seconds'] ?> s</span>
        </header>
        <div class="rule"></div>
        <h1><?= $printText($main) ?></h1>
        <?php foreach ($items as $step):
            $number = (int) $step['number'];
            $notes = $doc['reminder']['notes'][$number] ?? [];
            $warning = trim((string) ($notes['warning'] ?? ''));
            $comment = trim((string) $step['comment']);
            $check = trim((string) ($notes['check'] ?? ''));
            if ($comment === '') {
                $comment = $check ?: $step['title'];
            }
            // Match entire sentences only. A missing negation, condition or number matters.
            $printed = [$fold($main), $fold($comment)];
            if (!$isSlide && $count > 1) {
                $printed[] = $fold($step['title']);
            }
            foreach (preg_split('/(?<=[.!?…])\s+/u', $comment) ?: [] as $sentence) {
                $printed[] = $fold($sentence);
            }
            $note = '';
            foreach ([$warning, $check] as $candidate) {
                $key = $fold($candidate);
                if ($key !== '' && !in_array($key, $printed, true)) {
                    $note = $candidate;
                    break;
                }
            }
            $dense = mb_strlen($comment . $note) > 290;
            ?>
            <article class="<?= $dense ? 'dense' : 'standard' ?>">
                <?php if ($step['image']): ?>
                    <img class="still" alt="<?= $e($step['title']) ?>" src="<?= $e($step['image']) ?>">
                <?php endif; ?>
                <div>
                    <?php if (!$isSlide && $count > 1): ?><h2><?= $number ?>. <?= $printText($step['title']) ?></h2><?php endif; ?>
                    <p class="action"><?= $printText($comment) ?></p>
                    <?php if ($note !== ''): ?>
                        <p class="note"><strong><?= $note === $warning ? 'Point de vigilance' : 'Repère à vérifier' ?></strong><?= $printText($note) ?></p>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
        <footer>
            <span><?= $e($doc['date']) ?> · DemoBox</span>
            <?php if ($isSlide && $count > 1): ?><span><?= $page + 1 ?> / <?= $count ?></span><?php endif; ?>
        </footer>
    </section>
<?php endforeach; ?>
</body>
</html>
