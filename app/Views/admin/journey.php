<h1>Parcours client</h1>
<p class="text-muted">Où les visiteurs avancent, où ils s'arrêtent. Mesure interne, anonyme et sans cookie : un visiteur n'est compté qu'une fois par étape.</p>
<form method="get" class="d-flex flex-wrap gap-2 mb-3 align-items-center">
  <?php foreach ([7 => '7 jours', 30 => '30 jours', 90 => '90 jours'] as $d => $lab): ?><a class="btn btn-sm <?= $days === $d ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?jours=<?= $d ?><?= $device ? '&appareil=' . e($device) : '' ?>"><?= e($lab) ?></a><?php endforeach ?>
  <span class="text-muted mx-1">|</span>
  <?php foreach (['' => 'Tous les appareils', 'mobile' => 'Téléphone', 'desktop' => 'Ordinateur'] as $k => $lab): ?><a class="btn btn-sm <?= $device === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?jours=<?= $days ?><?= $k ? '&appareil=' . e($k) : '' ?>"><?= e($lab) ?></a><?php endforeach ?>
</form>

<?php if ($loss): ?><div class="alert alert-warning" role="status"><strong>Point à améliorer :</strong> c'est à l'étape « <?= e($loss['label']) ?> » que l'on perd le plus de visiteurs (<?= (int) $loss['lost'] ?> sur la période).</div><?php endif ?>

<div class="panel mb-3"><h2 class="h6">Entonnoir de réservation</h2>
  <?php $max = max(1, ...array_column($funnel, 'n')); foreach ($funnel as $r): ?>
    <div class="mb-2"><div class="d-flex justify-content-between small"><span><?= e($r['label']) ?></span><span><strong><?= (int) $r['n'] ?></strong> visiteur<?= $r['n'] > 1 ? 's' : '' ?> · <?= (int) $r['of_start'] ?> % du départ<?= $r['lost'] > 0 ? ' · <span class="text-danger">−' . (int) $r['lost'] . ' depuis l\'étape précédente</span>' : '' ?></span></div>
      <div class="progress" style="height:14px" role="img" aria-label="<?= e($r['label']) ?> : <?= (int) $r['n'] ?>"><div class="progress-bar" style="width:<?= round($r['n'] * 100 / $max) ?>%"></div></div></div>
  <?php endforeach ?>
  <p class="small text-muted mb-0 mt-2">Taux de transformation (page ouverte → réservation confirmée) : <strong><?= (int) end($funnel)['of_start'] ?> %</strong></p></div>

<div class="row g-3">
  <div class="col-lg-6"><div class="panel h-100"><h2 class="h6">Autres actions</h2>
    <ul class="list-unstyled mb-0"><?php foreach ($actions as $a): ?><li class="d-flex justify-content-between border-bottom py-1"><span><?= e($a['label']) ?></span><strong><?= (int) $a['n'] ?></strong></li><?php endforeach ?></ul></div></div>
  <div class="col-lg-6"><div class="panel h-100"><h2 class="h6">D'où viennent les réservations</h2>
    <?php if (!$sources): ?><p class="text-muted small mb-0">Pas encore de données sur la période.</p><?php else: ?>
    <table class="table table-sm mb-0"><thead><tr><th>Origine</th><th class="text-end">Pages ouvertes</th><th class="text-end">Confirmées</th><th class="text-end">Taux</th></tr></thead><tbody>
      <?php foreach ($sources as $s): ?><tr><td><?= e($s['source']) ?></td><td class="text-end"><?= (int) $s['opened'] ?></td><td class="text-end"><?= (int) $s['confirmed'] ?></td><td class="text-end"><?= e(number_format($s['rate'], 1, ',', ' ')) ?> %</td></tr><?php endforeach ?></tbody></table><?php endif ?>
    <p class="small text-muted mt-2 mb-0">L'origine vient des liens de campagne (paramètres utm_source) et des clics Facebook ou Google. « direct » : arrivée sans repère.</p></div></div>
</div>

<div class="panel mt-3"><h2 class="h6">Pixel Meta et Google Analytics</h2>
  <ul class="small mb-2">
    <li>Pixel Meta : <strong><?= $pixel ? 'actif (' . e($pixel) . ')' : 'non configuré' ?></strong></li>
    <li>Google Analytics 4 : <strong><?= $ga4 ? 'actif (' . e($ga4) . ')' : 'non configuré' ?></strong></li>
  </ul>
  <p class="small text-muted mb-0">Quand le visiteur accepte les cookies, chaque étape est aussi envoyée à Meta (ViewContent, CustomizeProduct, FindLocation, Schedule, InitiateCheckout, Contact, AddPaymentInfo, puis Lead à la réservation, également remontée par le serveur) et à Google Analytics (view_item, select_item, begin_checkout, generate_lead…). Réglage des identifiants : <a href="/admin/marketing/canaux">Marketing → Canaux</a>.</p></div>
