<h1>Délivrabilité des emails</h1>
<p class="text-muted">Pour que vos messages arrivent en boîte de réception et non en indésirables : un expéditeur propre, un domaine authentifié (SPF, DKIM, DMARC) et des textes sobres. Les contrôles ci-dessous interrogent le DNS de votre domaine d'expédition.</p>

<div class="panel mb-3"><h2 class="h6">Contrôles du domaine</h2>
  <ul class="list-unstyled mb-0"><?php foreach ($checks as [$lab, $st, $msg]): ?>
    <li class="mb-2"><span class="fw-bold <?= $st === 'ok' ? 'text-success' : ($st === 'warn' ? 'text-warning' : 'text-danger') ?>"><?= $st === 'ok' ? '✓' : ($st === 'warn' ? '!' : '✗') ?></span> <strong><?= e($lab) ?></strong> : <span class="small"><?= e($msg) ?></span></li><?php endforeach ?></ul>
  <p class="small text-muted mb-0 mt-2">Après chaque modification DNS, comptez quelques minutes à quelques heures avant que le contrôle passe au vert. Réglages d'envoi : <a href="/admin/messagerie-paiement#email">Messagerie et paiement → Email</a>.</p></div>

<div class="panel mb-3"><h2 class="h6">Notification forcée</h2>
  <p class="mb-1">État : <strong class="<?= $forced ? 'text-success' : 'text-muted' ?>"><?= $forced ? 'activée' : 'désactivée' ?></strong>. Pour ces événements, le client reçoit un <strong>email ET un SMS</strong>, afin de ne jamais rater l'information si l'email tombe dans les indésirables :</p>
  <p class="small mb-1"><?= e(implode(', ', $important)) ?>.</p>
  <p class="small text-muted mb-0">Réglage : <a href="/admin/parametres">Paramètres → Notifications</a>. Depuis une réservation, le bouton « Renvoyer la notification » renvoie la confirmation par email et SMS. Si un message ne peut vraiment pas être remis, un bandeau rouge l'indique dans l'administration.</p></div>

<div class="panel"><h2 class="h6">Relecture des modèles d'email</h2>
  <?php if (!$templates): ?><p class="text-muted small mb-0">Aucun modèle d'email actif.</p><?php else: ?>
  <ul class="list-unstyled mb-0"><?php foreach ($templates as $t): ?><li class="mb-2"><strong><?= e($t['name']) ?></strong> :
    <?php if (!$t['warnings']): ?><span class="text-success">rien à signaler</span><?php else: ?><ul class="small text-danger mb-0"><?php foreach ($t['warnings'] as $w): ?><li><?= e($w) ?></li><?php endforeach ?></ul><?php endif ?></li><?php endforeach ?></ul><?php endif ?>
  <p class="small text-muted mt-2 mb-0">Modifiez les textes dans <a href="/admin/crud/notifications">Modèles de messages</a>. Évitez : objet en majuscules, points d'exclamation, mots comme « gratuit » ou « cliquez ici », plus de trois liens.</p></div>
