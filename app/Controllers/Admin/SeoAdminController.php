<?php
declare(strict_types=1);
namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\{Audit, Request, Upload};
use App\Services\SeoService;

/** Référencement (Google, Bing), réseaux sociaux et YouTube : tout se règle ici, sans toucher au code. */
final class SeoAdminController extends Controller
{
    public function index(): void
    {
        $v = ['seo_description' => (string) setting('seo_description', ''), 'seo_google_verification' => (string) setting('seo_google_verification', ''),
            'seo_bing_verification' => (string) setting('seo_bing_verification', ''), 'youtube_video' => (string) setting('youtube_video', '')];
        foreach (array_keys(SeoService::SOCIAL) as $n) $v['social_' . $n] = (string) setting('social_' . $n, '');
        $this->admin('admin/seo', ['title' => 'Référencement', 'v' => $v, 'checklist' => SeoService::checklist(), 'origin' => SeoService::origin()]);
    }

    public function save(): void
    {
        $desc = mb_substr(trim(Request::str('seo_description')), 0, 300);
        $g = trim(Request::str('seo_google_verification')); $b = trim(Request::str('seo_bing_verification'));
        // On accepte aussi la balise complète collée telle quelle : on en extrait le code.
        if (preg_match('/content="([^"]+)"/', $g, $m)) $g = $m[1];
        if (preg_match('/content="([^"]+)"/', $b, $m)) $b = $m[1];
        if ($g !== '' && !preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $g)) { $this->err('Le code Google Search Console n\'est pas valide : collez la valeur du champ content de la balise fournie par Google.'); redirect('/admin/referencement'); }
        if ($b !== '' && !preg_match('/^[A-Fa-f0-9]{20,64}$/', $b)) { $this->err('Le code Bing Webmaster n\'est pas valide : collez la valeur du champ content de la balise msvalidate.01.'); redirect('/admin/referencement'); }
        $video = trim(Request::str('youtube_video'));
        if ($video !== '' && SeoService::youtubeId($video) === '') { $this->err('Adresse de vidéo YouTube non reconnue (exemple : https://www.youtube.com/watch?v=XXXXXXXXXXX).'); redirect('/admin/referencement'); }
        $social = [];
        foreach (SeoService::SOCIAL as $n => [$label, $hosts]) {
            $u = trim(Request::str('social_' . $n));
            if ($u !== '') {
                $p = parse_url($u);
                if (($p['scheme'] ?? '') !== 'https' || !in_array(strtolower((string) ($p['host'] ?? '')), $hosts, true)) { $this->err("L'adresse {$label} doit commencer par https:// et pointer vers {$hosts[0]}."); redirect('/admin/referencement'); }
            }
            $social[$n] = mb_substr($u, 0, 300);
        }
        try { $img = Upload::image($_FILES['seo_image'] ?? ['error' => UPLOAD_ERR_NO_FILE], BASE_PATH . '/public/uploads/site'); }
        catch (\RuntimeException $e) { $this->err($e->getMessage()); redirect('/admin/referencement'); }
        setting_set('seo_description', $desc); setting_set('seo_google_verification', $g); setting_set('seo_bing_verification', $b); setting_set('youtube_video', $video);
        foreach ($social as $n => $u) setting_set('social_' . $n, $u);
        if ($img) setting_set('seo_image', '/uploads/site/' . $img);
        Audit::log('seo.save', 'settings', null, ['google' => $g !== '', 'bing' => $b !== '', 'youtube_video' => $video !== '']);
        $this->ok('Référencement enregistré. Les balises sont déjà sur le site.');
        redirect('/admin/referencement');
    }
}
