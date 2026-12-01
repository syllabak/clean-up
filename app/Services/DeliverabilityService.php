<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Database, Env};
use App\Services\Channels\Mailer;

/**
 * Délivrabilité des emails : ce qui décide qu'un message arrive en boîte de réception plutôt qu'en indésirables.
 * Contrôles DNS du domaine d'expédition (SPF, DKIM, DMARC, MX), cohérence de l'expéditeur, et relecture des modèles de messages.
 * Les analyses sont des fonctions pures (testables sans réseau) ; seule check() interroge le DNS.
 */
final class DeliverabilityService
{
    /** @return array{0:string,1:string} [statut ok|warn|bad, explication] */
    public static function analyzeSpf(array $txt): array
    {
        $spf = array_values(array_filter($txt, fn($t) => stripos(trim($t), 'v=spf1') === 0));
        if (count($spf) === 0) return ['bad', 'Aucun enregistrement SPF. Ajoutez au DNS un enregistrement TXT « v=spf1 include:<votre fournisseur d\'emails> ~all ».'];
        if (count($spf) > 1) return ['bad', 'Plusieurs enregistrements SPF : un seul est permis, les messageries les rejettent tous.'];
        $r = $spf[0]; $lookups = preg_match_all('/\b(include:|a\b|mx\b|ptr\b|exists:|redirect=)/i', $r);
        if (!preg_match('/[~\-]all\b/', $r)) return ['warn', 'SPF sans règle finale « ~all » ou « -all » : il ne protège pas vraiment.'];
        if ($lookups > 10) return ['warn', 'SPF avec plus de 10 recherches DNS : il risque d\'être invalidé.'];
        return ['ok', 'SPF présent : ' . mb_substr($r, 0, 120)];
    }

    public static function analyzeDmarc(array $txt): array
    {
        $d = array_values(array_filter($txt, fn($t) => stripos(trim($t), 'v=DMARC1') === 0));
        if (!$d) return ['bad', 'Aucun enregistrement DMARC. Ajoutez un TXT sur « _dmarc.<votre domaine> » : v=DMARC1; p=none; rua=mailto:<votre email>. Gmail et Yahoo l\'exigent pour les envois réguliers.'];
        $policy = preg_match('/\bp=(none|quarantine|reject)/i', $d[0], $m) ? strtolower($m[1]) : '';
        if ($policy === '') return ['warn', 'DMARC sans politique « p= » : complétez-le.'];
        return ['ok', "DMARC présent (politique « $policy »)."];
    }

    public static function analyzeDkim(array $txt, string $selector): array
    {
        if ($selector === '') return ['warn', 'Sélecteur DKIM non renseigné : saisissez-le dans les réglages Email pour le vérifier (donné par votre hébergeur d\'emails, souvent « default », « mail » ou « google »).'];
        foreach ($txt as $t) if (preg_match('/v=DKIM1|\bp=[A-Za-z0-9+\/=]{20,}/i', $t)) return ['ok', "DKIM trouvé pour le sélecteur « $selector »."];
        return ['bad', "Aucune clé DKIM sur « $selector._domainkey ». Activez la signature DKIM chez votre fournisseur d'emails et publiez la clé qu'il donne."];
    }

    /** Relecture d'un modèle : formulations qui font classer un message en indésirable. @return list<string> */
    public static function lintTemplate(string $subject, string $body): array
    {
        $w = [];
        $letters = preg_replace('/[^\p{L}]/u', '', $subject) ?? '';
        if (mb_strlen($letters) >= 8 && mb_strlen(preg_replace('/[^\p{Lu}]/u', '', $letters) ?? '') / mb_strlen($letters) > 0.6) $w[] = 'Objet presque entièrement en majuscules.';
        if (preg_match('/!{2,}|\?{2,}/', $subject . $body)) $w[] = 'Points d\'exclamation ou d\'interrogation répétés.';
        if (substr_count($subject, '!') >= 1) $w[] = 'Point d\'exclamation dans l\'objet.';
        if (preg_match('/\b(gratuit|gagnez|gagné|100\s?%\s?(gratuit|garanti)|offre\s+limitée|cliquez\s+ici|urgent|argent\s+facile|félicitations|promotion\s+exclusive)\b/iu', $subject . ' ' . $body, $m)) $w[] = 'Formulation typique des indésirables : « ' . mb_strtolower($m[1]) . ' ».';
        if (preg_match_all('~https?://~i', $body) > 3) $w[] = 'Plus de trois liens dans le message.';
        if (preg_match('~https?://(bit\.ly|tinyurl|t\.co|goo\.gl)/~i', $body)) $w[] = 'Lien raccourci : les messageries s\'en méfient.';
        if (trim($subject) === '') $w[] = 'Objet vide.';
        return $w;
    }

    /** @return list<array{0:string,1:string,2:string}> [libellé, statut, explication] */
    public static function check(): array
    {
        $out = []; $from = ChannelConfig::get('email_from_address', 'MAIL_FROM_ADDRESS', 'noreply@localhost'); $driver = ChannelConfig::get('email_driver', 'MAIL_DRIVER', 'log');
        $domain = Mailer::fromDomain();
        $out[] = ['Mode d\'envoi', $driver === 'smtp' ? 'ok' : ($driver === 'log' ? 'bad' : 'warn'),
            $driver === 'smtp' ? 'SMTP : le meilleur choix pour arriver en boîte de réception.' : ($driver === 'log' ? 'Mode test : aucun email ne part. Choisissez SMTP dans les réglages Email.' : 'Fonction mail() du serveur : réputation faible, souvent classée en indésirables. Préférez un SMTP (votre hébergeur, Brevo, Mailjet…).')];
        $bad = !filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/@(localhost|example\.|test\.)/i', $from);
        $out[] = ['Adresse d\'expédition', $bad ? 'bad' : 'ok', $bad ? "« $from » n'est pas une vraie adresse de votre domaine : utilisez par exemple contact@votre-domaine." : "Les messages partent de $from."];
        $site = (string) parse_url(app_origin(), PHP_URL_HOST); $root = fn(string $h) => implode('.', array_slice(explode('.', $h), -2));
        if (!$bad && $site !== '' && $root($domain) !== $root($site)) $out[] = ['Cohérence avec le site', 'warn', "L'expéditeur ($domain) n'est pas sur le même domaine que le site ($site) : préférez une adresse en @$site."];
        if ($bad || !function_exists('dns_get_record')) return $out;
        $txt = fn(string $name) => array_map(fn($r) => (string) ($r['txt'] ?? ''), (array) @dns_get_record($name, DNS_TXT));
        $out[] = array_merge(['SPF'], self::analyzeSpf($txt($domain)));
        $out[] = array_merge(['DKIM'], self::analyzeDkim($txt(trim((string) ChannelConfig::get('email_dkim_selector')) . '._domainkey.' . $domain), trim((string) ChannelConfig::get('email_dkim_selector'))));
        $out[] = array_merge(['DMARC'], self::analyzeDmarc($txt('_dmarc.' . $domain)));
        $mx = (array) @dns_get_record($domain, DNS_MX);
        $out[] = ['Réponses des clients (MX)', $mx ? 'ok' : 'warn', $mx ? 'Le domaine peut recevoir les réponses.' : 'Aucun serveur de réception (MX) : les clients ne pourront pas répondre aux emails.'];
        return $out;
    }

    /** Modèles d'email actifs avec leurs alertes. @return list<array{name:string,warnings:list<string>}> */
    public static function templates(): array
    {
        $o = [];
        foreach (Database::all("SELECT * FROM notifications WHERE company_id = ? AND channel = 'email' AND active = 1 ORDER BY event", [Env::companyId()]) as $t) {
            $o[] = ['name' => (NotificationService::EVENTS[$t['event']] ?? $t['event']) . ($t['audience'] === 'client' ? ' (client)' : ' (équipe)'), 'warnings' => self::lintTemplate((string) $t['subject'], (string) $t['body'])];
        }
        return $o;
    }
}
