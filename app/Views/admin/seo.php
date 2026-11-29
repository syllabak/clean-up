<h1>Référencement, Google Analytics et YouTube</h1>
<p class="text-muted">Faites apparaître le site sur Google et Bing, mesurez les visites, et reliez votre chaîne YouTube. Les balises sont ajoutées automatiquement : il n'y a rien à copier dans le code.</p>

<div class="panel mb-3"><h2 class="h6">Où en êtes-vous ?</h2>
  <ul class="list-unstyled small mb-0"><?php foreach ($checklist as [$lab, $ok, $msg]): ?><li class="mb-1"><span class="<?= $ok ? 'text-success' : 'text-warning' ?> fw-bold"><?= $ok ? '✓' : '○' ?></span> <strong><?= e($lab) ?></strong> : <?= e($msg) ?></li><?php endforeach ?></ul></div>

<form method="post" action="/admin/referencement" enctype="multipart/form-data" class="row g-3">
  <?= csrf_field() ?>
  <div class="col-12"><div class="panel"><h2 class="h6">Google Search Console et Bing Webmaster</h2>
    <ol class="small text-muted ps-3">
      <li>Créez un compte gratuit sur <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a> et sur <a href="https://www.bing.com/webmasters" target="_blank" rel="noopener">Bing Webmaster Tools</a>, puis ajoutez votre site <strong><?= e($origin) ?></strong>.</li>
      <li>Choisissez la vérification par <strong>balise HTML</strong>, copiez le code et collez-le ci-dessous (la balise entière est acceptée).</li>
      <li>Enregistrez ici, puis cliquez sur « Valider » chez Google et chez Bing.</li>
      <li>Déclarez le plan du site : <code><?= e($origin) ?>/sitemap.xml</code>. Les premiers résultats apparaissent après quelques jours à quelques semaines.</li>
    </ol>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="seo_google_verification">Code Google Search Console</label><input class="form-control" id="seo_google_verification" name="seo_google_verification" value="<?= e($v['seo_google_verification']) ?>" placeholder="ex. 3k9Xq…"></div>
      <div class="col-md-6"><label class="form-label" for="seo_bing_verification">Code Bing Webmaster (msvalidate.01)</label><input class="form-control" id="seo_bing_verification" name="seo_bing_verification" value="<?= e($v['seo_bing_verification']) ?>" placeholder="ex. 1A2B3C4D5E…"></div>
    </div></div></div>

  <div class="col-12"><div class="panel"><h2 class="h6">Ce que Google affiche</h2>
    <label class="form-label" for="seo_description">Description du site (300 caractères maximum)</label>
    <textarea class="form-control" id="seo_description" name="seo_description" rows="2" maxlength="300" placeholder="Nettoyage à domicile et au bureau à Dakar : lavage auto, canapés, matelas…"><?= e($v['seo_description']) ?></textarea>
    <div class="form-text">C'est le texte sous le titre dans les résultats de recherche. Vide : une description par défaut est utilisée. Chaque page service a sa propre description, tirée de sa fiche.</div>
    <label class="form-label mt-3" for="seo_image">Image de partage (Facebook, WhatsApp, LinkedIn)</label>
    <input class="form-control" type="file" id="seo_image" name="seo_image" accept="image/png,image/jpeg,image/webp"><div class="form-text">1200 × 630 px conseillé. Sans image, l'image Clean Up par défaut est utilisée.</div></div></div>

  <div class="col-12"><div class="panel"><h2 class="h6">YouTube et réseaux sociaux</h2>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="social_youtube">Chaîne YouTube</label><input class="form-control" id="social_youtube" name="social_youtube" value="<?= e($v['social_youtube']) ?>" placeholder="https://www.youtube.com/@votrechaine"></div>
      <div class="col-md-6"><label class="form-label" for="youtube_video">Vidéo à afficher sur l'accueil (facultatif)</label><input class="form-control" id="youtube_video" name="youtube_video" value="<?= e($v['youtube_video']) ?>" placeholder="https://www.youtube.com/watch?v=…"><div class="form-text">La vidéo ne se charge qu'au clic du visiteur : aucun cookie YouTube avant.</div></div>
      <?php foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn'] as $n => $lab): ?>
        <div class="col-md-6"><label class="form-label" for="social_<?= e($n) ?>"><?= e($lab) ?></label><input class="form-control" id="social_<?= e($n) ?>" name="social_<?= e($n) ?>" value="<?= e($v['social_' . $n]) ?>" placeholder="https://…"></div>
      <?php endforeach ?>
    </div><div class="form-text mt-2">Ces liens apparaissent en bas de chaque page et sont déclarés à Google (profils officiels de l'entreprise).</div></div></div>

  <div class="col-12"><div class="panel"><h2 class="h6">Google Analytics</h2>
    <p class="small mb-1">La mesure des visites se règle dans <a href="/admin/marketing/canaux">Marketing → Canaux → Google</a> : saisissez l'identifiant <code>G-XXXXXXXXXX</code> de votre propriété GA4 et activez-le.</p>
    <p class="small text-muted mb-0">Le code ne se charge qu'après l'accord du visiteur (bandeau cookies). Chaque réservation envoyée est comptée comme une conversion « generate_lead ».</p></div></div>

  <div class="col-12"><button class="btn btn-primary">Enregistrer</button></div>
</form>
