<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Env, Request};

/**
 * Référencement : balises <head> (description, adresse canonique, Open Graph, Twitter), données structurées JSON-LD (entreprise locale, service,
 * questions fréquentes, vidéo), codes de vérification Google Search Console et Bing Webmaster, réseaux sociaux (dont YouTube).
 * Tout est réglé dans l'administration (Configuration → Référencement). Les adresses sociales sont validées (https, domaine attendu).
 */
final class SeoService
{
    /** Réseau => [libellé, domaines acceptés]. */
    public const SOCIAL = [
        'youtube'   => ['YouTube', ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be']],
        'facebook'  => ['Facebook', ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'web.facebook.com']],
        'instagram' => ['Instagram', ['instagram.com', 'www.instagram.com']],
        'tiktok'    => ['TikTok', ['tiktok.com', 'www.tiktok.com']],
        'linkedin'  => ['LinkedIn', ['linkedin.com', 'www.linkedin.com']],
    ];

    public static function origin(): string
    {
        $u = app_origin();
        return $u !== '' ? $u : (Request::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    public static function canonical(): string { return self::origin() . (Request::path() === '/' ? '/' : Request::path()); }

    /** Adresse d'un réseau social si elle est valide, sinon chaîne vide. */
    public static function socialUrl(string $net): string
    {
        $v = trim((string) setting('social_' . $net, ''));
        if ($v === '' || !isset(self::SOCIAL[$net])) return '';
        $p = parse_url($v);
        $host = strtolower((string) ($p['host'] ?? ''));
        return (($p['scheme'] ?? '') === 'https' && in_array($host, self::SOCIAL[$net][1], true)) ? $v : '';
    }

    /** @return array<string,string> réseaux renseignés : id => adresse */
    public static function socials(): array
    {
        $o = [];
        foreach (array_keys(self::SOCIAL) as $n) if (($u = self::socialUrl($n)) !== '') $o[$n] = $u;
        return $o;
    }

    /** Identifiant (11 caractères) d'une vidéo YouTube, à partir d'une adresse watch, youtu.be, embed, shorts, ou de l'identifiant seul. */
    public static function youtubeId(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $v)) return $v;
        $p = parse_url($v);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (!in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtube-nocookie.com'], true)) return '';
        if ($host === 'youtu.be' && preg_match('~^/([A-Za-z0-9_-]{11})~', (string) ($p['path'] ?? ''), $m)) return $m[1];
        parse_str((string) ($p['query'] ?? ''), $q);
        if (isset($q['v']) && preg_match('/^[A-Za-z0-9_-]{11}$/', (string) $q['v'])) return (string) $q['v'];
        if (preg_match('~^/(?:embed|shorts|live)/([A-Za-z0-9_-]{11})~', (string) ($p['path'] ?? ''), $m)) return $m[1];
        return '';
    }

    public static function videoId(): string { return self::youtubeId((string) setting('youtube_video', '')); }

    public static function defaultDescription(): string
    {
        $d = trim((string) setting('seo_description', ''));
        return $d !== '' ? $d : 'Nettoyage à domicile et au bureau à Dakar : lavage auto, canapés, matelas, tapis, ménage, vitres. Réservation en ligne, équipes mobiles, prix annoncés d\'avance.';
    }

    public static function shareImage(): string
    {
        $i = (string) setting('seo_image', '');
        return self::origin() . (preg_match('~^/uploads/site/[a-f0-9]{24}\.(png|jpg|webp|gif)$~', $i) ? $i : '/assets/img/partage.png');
    }

    /** Entreprise locale : lue par Google pour la fiche et les résultats enrichis. */
    public static function localBusiness(): array
    {
        $o = self::origin();
        $d = ['@context' => 'https://schema.org', '@type' => 'CleaningService', '@id' => $o . '/#entreprise', 'name' => (string) setting('company_name', 'Clean Up'), 'url' => $o . '/',
            'description' => self::defaultDescription(), 'image' => self::shareImage(), 'priceRange' => 'FCFA',
            'areaServed' => ['@type' => 'City', 'name' => 'Dakar'],
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => (string) setting('company_address', ''), 'addressLocality' => 'Dakar', 'addressCountry' => 'SN']];
        if (($t = trim((string) setting('company_phone', ''))) !== '') $d['telephone'] = $t;
        if (($m = trim((string) setting('company_email', ''))) !== '') $d['email'] = $m;
        if (($logo = ThemeService::logo()) !== null) $d['logo'] = $o . $logo;
        if ($s = array_values(self::socials())) $d['sameAs'] = $s;
        if ($d['address']['streetAddress'] === '') unset($d['address']['streetAddress']);
        return $d;
    }

    public static function service(array $s, int $fromPrice, ?string $image = null): array
    {
        $o = self::origin();
        $d = ['@context' => 'https://schema.org', '@type' => 'Service', 'name' => (string) $s['name'], 'serviceType' => (string) $s['name'], 'url' => $o . '/services/' . $s['slug'],
            'provider' => ['@id' => $o . '/#entreprise'], 'areaServed' => ['@type' => 'City', 'name' => 'Dakar'],
            'description' => mb_substr(trim(strip_tags((string) ($s['short_description'] ?: $s['description']))), 0, 300)];
        if ($fromPrice > 0) $d['offers'] = ['@type' => 'Offer', 'priceCurrency' => 'XOF', 'price' => (string) $fromPrice, 'availability' => 'https://schema.org/InStock', 'url' => $o . '/reserver?service=' . $s['slug']];
        if ($image) $d['image'] = str_starts_with($image, 'http') ? $image : $o . $image;
        return $d;
    }

    public static function faq(array $rows): ?array
    {
        $items = [];
        foreach ($rows as $r) $items[] = ['@type' => 'Question', 'name' => (string) $r['question'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => trim(strip_tags((string) $r['answer']))]];
        return $items ? ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $items] : null;
    }

    public static function video(string $id, string $name): array
    {
        return ['@context' => 'https://schema.org', '@type' => 'VideoObject', 'name' => $name, 'description' => self::defaultDescription(), 'thumbnailUrl' => ['https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg'],
            'embedUrl' => 'https://www.youtube-nocookie.com/embed/' . $id, 'contentUrl' => 'https://www.youtube.com/watch?v=' . $id, 'uploadDate' => '2026-01-01'];
    }

    /**
     * Balises du <head>. $p : title, description, noindex, image, schemas (liste de tableaux JSON-LD supplémentaires), og_type.
     */
    public static function head(array $p): string
    {
        $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = (string) ($p['title'] ?? setting('company_name', 'Clean Up'));
        $desc = mb_substr(trim((string) ($p['description'] ?? '')) !== '' ? trim((string) $p['description']) : self::defaultDescription(), 0, 300);
        $img = (string) ($p['image'] ?? '') !== '' ? (string) $p['image'] : self::shareImage();
        if (!str_starts_with($img, 'http')) $img = self::origin() . $img;
        $h = '<meta name="description" content="' . $e($desc) . '">' . "\n";
        if (!empty($p['noindex'])) return $h . '<meta name="robots" content="noindex">' . "\n";   // pages privées : rien d'autre à publier
        $h .= '<meta name="robots" content="index, follow, max-image-preview:large">' . "\n" . '<link rel="canonical" href="' . $e(self::canonical()) . '">' . "\n";
        $og = ['og:type' => (string) ($p['og_type'] ?? 'website'), 'og:site_name' => (string) setting('company_name', 'Clean Up'), 'og:locale' => 'fr_SN', 'og:title' => $title, 'og:description' => $desc,
            'og:url' => self::canonical(), 'og:image' => $img];
        foreach ($og as $k => $v) $h .= '<meta property="' . $k . '" content="' . $e($v) . '">' . "\n";
        $h .= '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="' . $e($title) . '"><meta name="twitter:description" content="' . $e($desc) . '"><meta name="twitter:image" content="' . $e($img) . '">' . "\n";
        $g = trim((string) setting('seo_google_verification', '')); $b = trim((string) setting('seo_bing_verification', ''));
        if (preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $g)) $h .= '<meta name="google-site-verification" content="' . $e($g) . '">' . "\n";
        if (preg_match('/^[A-Fa-f0-9]{20,64}$/', $b)) $h .= '<meta name="msvalidate.01" content="' . $e($b) . '">' . "\n";
        $schemas = array_merge(Request::path() === '/' || Request::path() === '/contact' ? [self::localBusiness()] : [], array_values(array_filter((array) ($p['schemas'] ?? []))));
        foreach ($schemas as $s) $h .= '<script type="application/ld+json">' . json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
        return $h;
    }

    /** État du référencement, pour le tableau de bord de l'administration. @return list<array{0:string,1:bool,2:string}> */
    public static function checklist(): array
    {
        $g = TrackingService::google();
        $https = str_starts_with(self::origin(), 'https://');
        return [
            ['Adresse du site (APP_URL)', !str_contains((string) Env::get('APP_URL', ''), 'localhost') && str_starts_with((string) Env::get('APP_URL', ''), 'https://'), str_contains((string) Env::get('APP_URL', ''), 'localhost') ? 'APP_URL vaut encore « ' . Env::get('APP_URL', '') . ' » dans le fichier .env : mettez l\'adresse réelle (https://votre-domaine). En attendant, le site utilise l\'adresse de la page visitée.' : (str_starts_with((string) Env::get('APP_URL', ''), 'https://') ? self::origin() : 'APP_URL du fichier .env doit commencer par https:// (Google favorise le https).')],
            ['Plan du site (sitemap.xml)', true, self::origin() . '/sitemap.xml : à déclarer dans Google Search Console et Bing Webmaster.'],
            ['Google Search Console', trim((string) setting('seo_google_verification', '')) !== '', 'Code de vérification à saisir ci-dessous (balise HTML).'],
            ['Bing Webmaster Tools', trim((string) setting('seo_bing_verification', '')) !== '', 'Code de vérification à saisir ci-dessous (balise HTML).'],
            ['Pixel Meta (Facebook / Instagram)', TrackingService::metaPixel() !== null, TrackingService::metaPixel() ? 'Pixel ' . TrackingService::metaPixel() . ' actif (après accord du visiteur).' : 'À renseigner dans Marketing → Canaux → Meta (identifiant du pixel).'],
            ['Google Analytics 4', $g['ga4'] !== null, $g['ga4'] ? 'Mesure ' . $g['ga4'] . ' active (après accord du visiteur).' : 'À renseigner dans Marketing → Canaux (identifiant G-XXXXXXX).'],
            ['Chaîne YouTube', self::socialUrl('youtube') !== '', self::socialUrl('youtube') ?: 'Adresse de votre chaîne à saisir ci-dessous.'],
            ['Vidéo sur la page d\'accueil', self::videoId() !== '', self::videoId() ? 'Vidéo ' . self::videoId() . ' affichée sur l\'accueil.' : 'Adresse d\'une vidéo YouTube à saisir ci-dessous (facultatif).'],
        ];
    }
}
