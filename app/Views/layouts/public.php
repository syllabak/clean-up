<?php
$company = setting('company_name', "Clean Up");
$wa = setting('company_whatsapp', '');
$logo = \App\Services\ThemeService::logo();
$brandMark = ($logo ? '<img class="brand-logo" src="' . e($logo) . '" alt="' . ($logo && setting('brand_show_name', '1') !== '0' ? '' : e($company)) . '">' : '<span class="brand-drop" aria-hidden="true"></span>') . (!$logo || setting('brand_show_name', '1') !== '0' ? e($company) : '');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="base-path" content="<?= e(base_path()) ?>">
<meta name="csrf-token" content="<?= e(\App\Core\Csrf::token()) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
<title><?= e($title ?? $company) ?></title>
<?= \App\Services\SeoService::head(['title' => $title ?? $company, 'description' => $meta ?? '', 'noindex' => !empty($noindex), 'image' => $og_image ?? '', 'schemas' => $schemas ?? [], 'og_type' => $og_type ?? 'website']) ?>
<meta name="theme-color" content="<?= e(\App\Services\ThemeService::get('theme_dark')) ?>">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" type="image/png" href="/assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="/assets/icons/icon-192.png">
<link rel="stylesheet" href="<?= asset('vendor/bootstrap.min.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<?php foreach ((array) ($page_css ?? []) as $css): ?><link rel="stylesheet" href="<?= asset($css) ?>"><?php endforeach ?>
<?php if (\App\Services\ThemeService::isCustom()): ?><style><?= \App\Services\ThemeService::css() ?></style><?php endif ?>
<?php $mkOn = \App\Services\TrackingService::enabled(); if ($mkOn): ?>
<meta name="mk-config" content="<?= e(json_encode(\App\Services\TrackingService::publicConfig())) ?>">
<?php if (!empty($mk_event)): ?><meta name="mk-event" content="<?= e(json_encode($mk_event)) ?>"><?php endif ?>
<script src="<?= asset('js/marketing.js') ?>" defer></script>
<?php endif ?>
</head>
<body class="site<?= in_array('booking.js', (array) ($page_js ?? []), true) ? " is-booking" : "" ?>">
<a class="skip" href="#main">Aller au contenu</a>
<header class="site-header">
  <nav class="navbar navbar-expand-lg container">
    <a class="brand" href="/"><?= $brandMark ?></a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav" aria-controls="nav" aria-expanded="false" aria-label="Menu"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="nav">
      <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-1">
        <li class="nav-item"><a class="nav-link" href="/services">Services</a></li>
        <li class="nav-item"><a class="nav-link" href="/abonnements">Abonnements</a></li>
        <li class="nav-item"><a class="nav-link" href="/faq">Questions</a></li>
        <li class="nav-item"><a class="nav-link" href="/contact">Contact</a></li>
        <li class="nav-item"><a class="nav-link" href="/suivi">Suivre ma réservation</a></li>
        <li class="nav-item ms-lg-2"><a class="btn btn-lemon" href="/reserver">Réserver</a></li>
      </ul>
    </div>
  </nav>
</header>
<main id="main">
  <?= View_flash($flash_ok ?? null, $flash_err ?? null) ?>
  <?= $content ?>
</main>
<footer class="site-footer">
  <div class="container">
    <div class="row g-4">
      <div class="col-md-5">
        <p class="brand mb-2"><?= $brandMark ?></p>
        <p class="mb-1">Nettoyage mobile à Dakar et environs.</p>
        <p class="mb-0 small opacity-75"><?= e(setting('company_address')) ?></p>
        <?php if ($socials = \App\Services\SeoService::socials()): ?><p class="mt-3 mb-0 d-flex flex-wrap gap-2" aria-label="Suivez-nous">
          <?php foreach ($socials as $net => $url): ?><a class="social-link" href="<?= e($url) ?>" target="_blank" rel="me noopener" aria-label="<?= e(\App\Services\SeoService::SOCIAL[$net][0]) ?>"><?= e(\App\Services\SeoService::SOCIAL[$net][0]) ?></a><?php endforeach ?></p><?php endif ?>
      </div>
      <div class="col-6 col-md-3">
        <p class="fw-semibold mb-2">Nous joindre</p>
        <p class="mb-1"><a href="tel:<?= e(preg_replace('/[^\d+]/', '', (string) setting('company_phone'))) ?>"><?= e(setting('company_phone')) ?></a></p>
        <p class="mb-1"><a href="mailto:<?= e(setting('company_email')) ?>"><?= e(setting('company_email')) ?></a></p>
        <p class="small opacity-75 mb-0"><?= e(setting('opening_text')) ?></p>
      </div>
      <div class="col-6 col-md-4">
        <p class="fw-semibold mb-2">Informations</p>
        <p class="mb-1"><a href="/abonnements">Abonnements</a></p>
        <p class="mb-1"><a href="/a-propos">À propos</a></p>
        <p class="mb-1"><a href="/conditions-generales">Conditions générales</a></p>
        <p class="mb-1"><a href="/confidentialite">Confidentialité</a></p>
        <p class="mb-1"><a href="/recrutement">Rejoindre l'équipe</a></p>
        <p class="mb-1"><a href="/connexion">Espace équipe</a></p>
        <?php if ($mkOn): ?><p class="mb-0"><a href="#" data-mk-reset>Cookies publicitaires</a></p><?php endif ?>
      </div>
    </div>
  </div>
</footer>
<?php if ($wa !== ''): ?>
<a class="wa-float" href="https://wa.me/<?= e(preg_replace('/\D/', '', $wa)) ?>" target="_blank" rel="noopener" aria-label="Écrire sur WhatsApp">WhatsApp</a>
<?php endif ?>
<?php if (setting('chatbot_enabled', '1') === '1' && !in_array('booking.js', (array) ($page_js ?? []), true)): ?><div id="cb-root" data-label="<?= e(\App\Services\ThemeService::chatLabel()) ?>"></div><script src="<?= asset('js/photos.js') ?>" defer></script><script src="<?= asset('js/chatbot.js') ?>" defer></script><?php endif ?>
<script src="<?= asset('vendor/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
<script src="<?= asset('js/journey.js') ?>"></script>
<?php foreach ((array) ($page_js ?? []) as $js): ?><script src="<?= asset(str_contains($js, '/') ? $js : 'js/' . $js) ?>"></script><?php endforeach ?>
</body>
</html>
