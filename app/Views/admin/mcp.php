<h1>Connexion Claude (MCP)</h1>
<p class="text-muted">Permet à Claude de consulter Clean Up : activité, réservations, planning, prix, parcours client, canaux d'acquisition. <strong>Lecture seule</strong>, et <strong>aucune donnée personnelle de client</strong> (ni nom, ni téléphone, ni email, ni adresse) n'est transmise.</p>

<?php if ($new_token): ?><div class="alert alert-warning"><strong>Votre jeton (affiché une seule fois) :</strong>
  <input class="form-control mt-2 font-monospace" readonly value="<?= e($new_token) ?>" data-select-on-click aria-label="Jeton d'accès MCP">
  <div class="small mt-2">Gardez-le secret, comme un mot de passe. Si vous le perdez ou s'il est exposé, retirez l'accès et créez-en un nouveau.</div></div><?php endif ?>

<div class="panel mb-3"><h2 class="h6">État</h2>
  <p class="mb-2">Accès Claude : <strong class="<?= $enabled ? 'text-success' : 'text-muted' ?>"><?= $enabled ? 'actif (jeton se terminant par …' . e($hint) . ')' : 'désactivé' ?></strong></p>
  <div class="d-flex flex-wrap gap-2">
    <form method="post" action="/admin/connexion-claude/jeton"><?= csrf_field() ?><button class="btn btn-primary"><?= $enabled ? 'Créer un nouveau jeton (remplace l\'ancien)' : 'Activer et créer un jeton' ?></button></form>
    <?php if ($enabled): ?><form method="post" action="/admin/connexion-claude/retirer"><?= csrf_field() ?><button class="btn btn-outline-danger" data-confirm="Retirer l'accès de Claude ? Le jeton actuel cessera de fonctionner.">Retirer l'accès</button></form><?php endif ?>
  </div></div>

<div class="panel mb-3"><h2 class="h6">Brancher Claude</h2>
  <ol class="small mb-0">
    <li>Dans Claude : Paramètres → Connecteurs → <em>Ajouter un connecteur personnalisé</em>.</li>
    <li>Adresse du serveur : <code><?= e($url) ?></code></li>
    <li>Authentification : jeton « Bearer » (Authorization : <code>Bearer …</code>) avec le jeton créé ci-dessus.</li>
    <li>Demandez ensuite, par exemple : « Quel est mon chiffre d'affaires sur 30 jours ? », « Où perd-on le plus de visiteurs dans la réservation ? », « Quel est le planning de demain ? ».</li>
  </ol></div>

<div class="panel"><h2 class="h6">Ce que Claude peut consulter (<?= count($tools) ?> outils, tous en lecture seule)</h2>
  <ul class="small mb-0"><?php foreach ($tools as $t): ?><li><strong><?= e($t['title']) ?></strong> : <?= e($t['description']) ?></li><?php endforeach ?></ul></div>
