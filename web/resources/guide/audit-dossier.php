<?php

declare(strict_types=1);

/** @var array<string,mixed> $doc */
$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$fmtDate = static fn(?int $ts): string => $ts !== null && $ts > 0 ? date('d/m/Y', $ts) : '—';
$fmtDateTime = static fn(?int $ts): string => $ts !== null && $ts > 0 ? date('d/m/Y H:i', $ts) : '—';

$accent = $e($doc['accent'] ?? '#fa5d19');
$company = $e($doc['company'] ?? 'Entreprise');
$generated = $fmtDateTime(isset($doc['generated_at']) ? (int) $doc['generated_at'] : time());
$summary = is_array($doc['summary'] ?? null) ? $doc['summary'] : [];
$courses = is_array($doc['courses'] ?? null) ? $doc['courses'] : [];
$certificates = is_array($doc['certificates'] ?? null) ? $doc['certificates'] : [];
$approvals = is_array($doc['approvals'] ?? null) ? $doc['approvals'] : [];
$logoUri = is_string($doc['logo_uri'] ?? null) ? $doc['logo_uri'] : null;

$approvalLabel = static fn(string $s): string => match ($s) {
    'approved' => 'Approuvée',
    'pending' => 'En attente',
    'rejected' => 'Rejetée',
    default => 'Aucune',
};
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Dossier d'audit conformité — <?= $company ?></title>
<style>
  @page { size: A4; margin: 18mm 16mm; }
  * { box-sizing: border-box; }
  body { font-family: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; color: #1f2328; font-size: 11px; line-height: 1.5; margin: 0; }
  .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid <?= $accent ?>; padding-bottom: 12px; margin-bottom: 18px; }
  .brand { display: flex; align-items: center; gap: 10px; }
  .brand img { max-height: 34px; max-width: 120px; object-fit: contain; }
  .title { font-size: 20px; font-weight: 700; margin: 0 0 2px 0; color: #111827; }
  .subtitle { font-size: 11px; color: #6b7280; margin: 0; }
  .meta { text-align: right; font-size: 10px; color: #4b5563; }
  .kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 18px; }
  .kpi { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; background: #fafafa; }
  .kpi-val { font-size: 18px; font-weight: 700; color: #111827; }
  .kpi-lbl { font-size: 10px; color: #6b7280; margin-top: 2px; }
  h2 { font-size: 13px; font-weight: 700; color: #111827; margin: 18px 0 8px 0; padding-left: 8px; border-left: 3px solid <?= $accent ?>; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 12px; font-size: 10px; }
  th, td { border: 1px solid #e5e7eb; padding: 6px 8px; text-align: left; vertical-align: top; word-break: break-word; }
  th { background: #f3f4f6; font-weight: 600; color: #374151; }
  .badge { display: inline-block; padding: 2px 6px; border-radius: 999px; font-size: 9px; font-weight: 600; background: #f3f4f6; color: #374151; }
  .badge-ok { background: #dcfce7; color: #166534; }
  .badge-warn { background: #fef3c7; color: #92400e; }
  .badge-err { background: #fee2e2; color: #991b1b; }
  .empty { font-style: italic; color: #6b7280; font-size: 10px; }
  .footer { margin-top: 20px; padding-top: 8px; border-top: 1px solid #e5e7eb; font-size: 9px; color: #6b7280; display: flex; justify-content: space-between; }
</style>
</head>
<body>
  <div class="header">
    <div>
      <div class="brand">
        <?php if ($logoUri !== null): ?>
          <img src="<?= $e($logoUri) ?>" alt="<?= $company ?>">
        <?php endif; ?>
        <div>
          <p class="title">Dossier d'audit conformité</p>
          <p class="subtitle"><?= $company ?> — Preuves de formation, recertification Delta et approbations</p>
        </div>
      </div>
    </div>
    <div class="meta">
      <div><strong>Édité le :</strong> <?= $e($generated) ?></div>
      <div><strong>Périmètre :</strong> <?= $e((string) ($summary['courses_count'] ?? 0)) ?> formation(s)</div>
    </div>
  </div>

  <div class="kpis">
    <div class="kpi"><div class="kpi-val"><?= $e((string) ($summary['courses_count'] ?? 0)) ?></div><div class="kpi-lbl">Formations auditées</div></div>
    <div class="kpi"><div class="kpi-val"><?= $e((string) ($summary['certificates_valid'] ?? 0)) ?></div><div class="kpi-lbl">Attestations valides</div></div>
    <div class="kpi"><div class="kpi-val"><?= $e((string) ($summary['deltas_completed'] ?? 0)) ?> / <?= $e((string) (((int) ($summary['deltas_completed'] ?? 0)) + ((int) ($summary['deltas_pending'] ?? 0)))) ?></div><div class="kpi-lbl">Recertifications Delta</div></div>
    <div class="kpi"><div class="kpi-val"><?= $e((string) ($summary['reviews_overdue'] ?? 0)) ?></div><div class="kpi-lbl">Revues échues</div></div>
  </div>

  <h2>1. État des formations &amp; dates de revue</h2>
  <?php if ($courses === []): ?>
    <p class="empty">Aucune formation enregistrée dans ce périmètre.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Formation</th>
          <th>Version</th>
          <th>Prochaine revue</th>
          <th>Approbation</th>
          <th>Inscrits / Terminés</th>
          <th>Attestations</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($courses as $c): ?>
          <tr>
            <td><strong><?= $e($c['title'] ?? '') ?></strong></td>
            <td><?= $e($c['version_label'] ?? 'v1.0') ?></td>
            <td>
              <?= $e($fmtDate(isset($c['review_due_at']) ? (int) $c['review_due_at'] : null)) ?>
              <?php if (!empty($c['review_overdue'])): ?><span class="badge badge-err">Échue</span><?php endif; ?>
            </td>
            <td><span class="badge <?= ($c['approval_status'] ?? '') === 'approved' ? 'badge-ok' : (($c['approval_status'] ?? '') === 'rejected' ? 'badge-err' : 'badge-warn') ?>"><?= $e($approvalLabel((string) ($c['approval_status'] ?? 'none'))) ?></span></td>
            <td><?= $e((string) ($c['enrolled'] ?? 0)) ?> / <?= $e((string) ($c['completed'] ?? 0)) ?></td>
            <td><?= $e((string) ($c['certificates'] ?? 0)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <h2>2. Journal immuable des approbations</h2>
  <?php if ($approvals === []): ?>
    <p class="empty">Aucune demande d'approbation formelle enregistrée.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Formation</th>
          <th>Version</th>
          <th>Statut</th>
          <th>Demandé par / le</th>
          <th>Décidé par / le</th>
          <th>Commentaire / Motif</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($approvals as $a): ?>
          <tr>
            <td><?= $e($a['course_title'] ?? '') ?></td>
            <td>v<?= $e((string) ($a['version_number'] ?? 1)) ?></td>
            <td><?= $e($approvalLabel((string) ($a['status'] ?? ''))) ?></td>
            <td><?= $e($a['requested_by'] ?? '—') ?><br><?= $e($fmtDateTime(isset($a['requested_at']) ? (int) $a['requested_at'] : null)) ?></td>
            <td><?= $e($a['decided_by'] ?? '—') ?><br><?= $e($fmtDateTime(isset($a['decided_at']) ? (int) $a['decided_at'] : null)) ?></td>
            <td><?= $e($a['decision_note'] ?? $a['request_note'] ?? '—') ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <h2>3. Registre des attestations délivrées</h2>
  <?php if ($certificates === []): ?>
    <p class="empty">Aucune attestation délivrée dans ce périmètre.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Code</th>
          <th>Formation</th>
          <th>Version</th>
          <th>Apprenant</th>
          <th>Délivrée le</th>
          <th>Statut</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($certificates as $cert): ?>
          <tr>
            <td><code><?= $e($cert['code'] ?? '') ?></code></td>
            <td><?= $e($cert['course_title'] ?? '') ?></td>
            <td>v<?= $e((string) ($cert['version_number'] ?? 1)) ?></td>
            <td><?= $e($cert['learner_name'] ?? '') ?></td>
            <td><?= $e($fmtDateTime(isset($cert['issued_at']) ? (int) $cert['issued_at'] : null)) ?></td>
            <td><?= !empty($cert['revoked']) ? '<span class="badge badge-err">Révoquée</span>' : '<span class="badge badge-ok">Valide</span>' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <div class="footer">
    <span>Document confidentiel — <?= $company ?></span>
    <span>Généré automatiquement le <?= $e($generated) ?></span>
  </div>
</body>
</html>
