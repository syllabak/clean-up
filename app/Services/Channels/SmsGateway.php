<?php
declare(strict_types=1);
namespace App\Services\Channels;

use App\Services\ChannelConfig;

/**
 * SMS. Modes (réglage « sms_driver » ou variable SMS_DRIVER) :
 *  - log : écrit dans storage/logs/sms.log, n'envoie rien ;
 *  - lam : L'Africa Mobile (LAM SMS, API « LAMPUSH ») : POST XML sur https://lamsms.lafricamobile.com/api avec accountid, mot de passe et expéditeur ;
 *  - http : API HTTP générique en JSON, corps défini par SMS_BODY_TEMPLATE.
 * Les identifiants se saisissent dans Administration → Messagerie et paiement ; les variables SMS_ACCOUNT_ID, SMS_PASSWORD, SMS_API_URL et SMS_SENDER du .env servent de valeurs par défaut.
 */
final class SmsGateway
{
    public const LAM_URL = 'https://lamsms.lafricamobile.com/api';
    /** Pour les tests : callable(string $url, array $headers, string $body): array{0:int,1:string}. */
    public static $transport = null;

    /** Corps XML attendu par L'Africa Mobile. Tout est échappé : un nom, un mot de passe ou un message ne peuvent pas casser le document. */
    public static function lamBody(string $accountId, string $password, string $sender, string $to, string $message, string $retId): string
    {
        $x = fn(string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        return '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<push accountid="' . $x($accountId) . '" password="' . $x($password) . '" ret_id="' . $x($retId) . '" sender="' . $x($sender) . '">'
            . '<message><text>' . $x($message) . '</text><to>+' . $x(normalize_phone($to)) . '</to></message></push>';
    }

    /**
     * Réponse de L'Africa Mobile : un identifiant d'envoi (une suite de lettres et de chiffres, ex. « 6b0e944c768b5 » ; la documentation montre un exemple numérique)
     * quand tout va bien. Tout autre texte (espaces, message d'erreur, XML) est traité comme un refus et affiché tel quel pour le diagnostic.
     */
    public static function lamResult(int $status, string $body): string
    {
        $b = trim($body, " \t\r\n\"");
        // « Duplicate SMS ! » : L'Africa Mobile refuse un message identique envoyé au même numéro à court intervalle. Ce n'est pas un problème d'identifiants,
        // et cela prouve qu'un premier envoi identique a bien été accepté : on le traite comme déjà envoyé (sinon les relances renverraient en boucle).
        if (preg_match('/duplicate/i', $b)) return 'doublon';
        if ($status >= 200 && $status < 300 && preg_match('/^[A-Za-z0-9_\-]{4,64}$/', $b) && !preg_match('/^(err|erreur|error|ko|fail|failed|invalid|denied|unauthori[sz]ed|forbidden|bad|no)/i', $b)) return $b;
        $hint = ($status === 401 || $status === 403) && !preg_match('/duplicate/i', $b) ? ' Vérifiez l\'identifiant et le mot de passe du compte, et que l\'adresse de votre serveur est autorisée chez L\'Africa Mobile.' : '';
        throw new \RuntimeException("L'Africa Mobile a refusé l'envoi (HTTP $status" . ($b !== '' ? ' : ' . mb_substr(preg_replace('/\s+/', ' ', strip_tags($b)), 0, 160) : '') . ').' . $hint);
    }

    private static function sendLam(string $to, string $message): void
    {
        $id = ChannelConfig::get('sms_account_id', 'SMS_ACCOUNT_ID'); $pw = ChannelConfig::get('sms_password', 'SMS_PASSWORD'); $sender = ChannelConfig::get('sms_sender', 'SMS_SENDER');
        $url = ChannelConfig::get('sms_api_url', 'SMS_API_URL', self::LAM_URL) ?: self::LAM_URL;
        if ($id === '' || $pw === '') throw new \RuntimeException("L'Africa Mobile : identifiant ou mot de passe du compte manquant (Administration → Messagerie et paiement → SMS).");
        if (!preg_match('/^[A-Za-z][A-Za-z0-9 ._\-]{0,10}$/', $sender)) throw new \RuntimeException("Nom d'expéditeur invalide : 11 caractères maximum, il doit commencer par une lettre (ex. CleanUp).");
        if (!preg_match('#^https://[^\s]+$#i', $url)) throw new \RuntimeException("Adresse de l'API invalide : elle doit commencer par https://.");
        $body = self::lamBody($id, $pw, $sender, $to, $message, 'CU' . bin2hex(random_bytes(4)));
        $headers = ['Content-Type: application/xml; charset=utf-8'];
        if (self::$transport !== null) { [$status, $res] = (self::$transport)($url, $headers, $body); }
        else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 12, 'ignore_errors' => true, 'follow_location' => 0]]);
            $res = @file_get_contents($url, false, $ctx); $status = 0;
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $status = (int) $m[1];
            if ($res === false) throw new \RuntimeException("L'Africa Mobile : connexion impossible (réseau ou adresse de l'API).");
        }
        self::lamResult((int) $status, (string) $res);
    }

    public static function send(string $to, string $message): void
    {
        $driver = ChannelConfig::get('sms_driver', 'SMS_DRIVER', 'log');
        if ($driver === 'log') {
            file_put_contents(BASE_PATH . '/storage/logs/sms.log', sprintf("[%s] TO:%s | %s\n", date('c'), $to, $message), FILE_APPEND | LOCK_EX);
            return;
        }
        if ($driver === 'lam') { self::sendLam($to, $message); return; }
        $url = ChannelConfig::get('sms_api_url', 'SMS_API_URL');
        if ($url === '' || !preg_match('#^https?://#i', $url)) throw new \RuntimeException('Adresse de l\'API SMS non configurée ou invalide.');
        $tpl = ChannelConfig::get('sms_body_template', 'SMS_BODY_TEMPLATE', '{"to":"{to}","from":"{sender}","text":"{message}"}');
        $esc = fn(string $s) => substr(json_encode($s, JSON_UNESCAPED_UNICODE), 1, -1);   // échappement JSON sûr
        $body = strtr($tpl, ['{to}' => $esc($to), '{message}' => $esc($message), '{sender}' => $esc(ChannelConfig::get('sms_sender', 'SMS_SENDER'))]);
        $headers = "Content-Type: application/json\r\n";
        $token = ChannelConfig::get('sms_token', 'SMS_API_TOKEN');
        if ($token !== '') $headers .= 'Authorization: Bearer ' . $token . "\r\n";
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers, 'content' => $body, 'timeout' => 10, 'ignore_errors' => true]]);
        $res = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $status = (int) $m[1];
        if ($res === false || $status < 200 || $status >= 300) throw new \RuntimeException("API SMS : échec (HTTP $status)");
    }
}
