<?php
declare(strict_types=1);
namespace App\Services\Channels;

use App\Core\Env;
use App\Services\ChannelConfig;

/** Envoi d'emails. MAIL_DRIVER : log (fichier), mail (fonction PHP mail()), smtp (client SMTP intégré, SSL/STARTTLS + AUTH LOGIN). */
final class Mailer
{
    /** Domaine de l'adresse d'expédition : c'est lui que SPF, DKIM et DMARC doivent couvrir ; les identifiants du message s'y alignent. */
    public static function fromDomain(): string
    {
        $from = ChannelConfig::get('email_from_address', 'MAIL_FROM_ADDRESS', 'noreply@localhost');
        $d = strtolower((string) substr(strrchr($from, '@') ?: '', 1));
        return $d !== '' ? $d : (parse_url(app_origin(), PHP_URL_HOST) ?: 'localhost');
    }

    /** Version HTML sobre du texte (paragraphes, liens cliquables) : les messages « texte seul » sont plus souvent classés indésirables. */
    public static function htmlVersion(string $text): string
    {
        $e = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $e = preg_replace('~(https?://[^\s<]+)~i', '<a href="$1">$1</a>', $e);
        $paras = array_map(fn($p) => '<p style="margin:0 0 12px">' . nl2br(trim($p)) . '</p>', preg_split('/\n{2,}/', trim($e)));
        return '<!doctype html><html lang="fr"><body style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1b2b3a">' . implode('', $paras) . '</body></html>';
    }

    /** @param array{marketing?:bool} $opts marketing : ajoute l'en-tête de désinscription ; sinon le message est marqué comme automatique (transactionnel). */
    public static function send(string $to, string $subject, string $body, array $opts = []): void
    {
        $driver = ChannelConfig::get('email_driver', 'MAIL_DRIVER', 'log');
        $from = ChannelConfig::get('email_from_address', 'MAIL_FROM_ADDRESS', 'noreply@localhost');
        $fromName = ChannelConfig::get('email_from_name', 'MAIL_FROM_NAME', 'Clean Up');
        if ($driver === 'log') {
            file_put_contents(BASE_PATH . '/storage/logs/mail.log', sprintf("[%s] TO:%s | %s\n%s\n---\n", date('c'), $to, $subject, $body), FILE_APPEND | LOCK_EX);
            return;
        }
        if (preg_match('/[\r\n]/', $to . $subject . $from . $fromName)) throw new \RuntimeException('En-tête email invalide.');
        $bnd = '=_cu_' . bin2hex(random_bytes(8));
        $headers = [
            'From' => self::encodeName($fromName) . " <$from>", 'To' => $to, 'Subject' => '=?UTF-8?B?' . base64_encode($subject) . '?=',
            'Date' => date('r'), 'Message-ID' => '<' . bin2hex(random_bytes(10)) . '@' . self::fromDomain() . '>',
            'MIME-Version' => '1.0', 'Content-Type' => 'multipart/alternative; boundary="' . $bnd . '"',
        ];
        $reply = trim((string) setting('company_email', ''));
        if ($reply !== '' && filter_var($reply, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $reply)) $headers['Reply-To'] = $reply;
        if (!empty($opts['marketing'])) {   // offre promotionnelle : désinscription visible par les messageries (réduit les signalements « spam »)
            if (isset($headers['Reply-To'])) $headers['List-Unsubscribe'] = '<mailto:' . $reply . '?subject=STOP>';
            $headers['Precedence'] = 'bulk';
        } else {
            $headers['Auto-Submitted'] = 'auto-generated'; $headers['X-Auto-Response-Suppress'] = 'OOF, AutoReply';
        }
        $part = fn(string $type, string $content) => "--$bnd\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content));
        $encoded = $part('text/plain', $body) . $part('text/html', self::htmlVersion($body)) . "--$bnd--\r\n";
        if ($driver === 'mail') {
            $h = $headers; unset($h['To'], $h['Subject']);
            $ok = @mail($to, $headers['Subject'], $encoded, implode("\r\n", array_map(fn($k, $v) => "$k: $v", array_keys($h), $h)));
            if (!$ok) throw new \RuntimeException('mail() a échoué.');
            return;
        }
        self::smtp($to, $from, $headers, $encoded);
    }

    private static function encodeName(string $n): string { return '=?UTF-8?B?' . base64_encode($n) . '?='; }

    private static function smtp(string $to, string $from, array $headers, string $body): void
    {
        $host = ChannelConfig::get('email_host', 'MAIL_HOST'); $port = (int) ChannelConfig::get('email_port', 'MAIL_PORT', '587'); $enc = strtolower(ChannelConfig::get('email_encryption', 'MAIL_ENCRYPTION', 'tls'));
        if ($host === '') throw new \RuntimeException('MAIL_HOST non configuré.');
        $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 10);
        if (!$fp) throw new \RuntimeException("Connexion SMTP impossible ($errstr)");
        stream_set_timeout($fp, 10);
        $read = function () use ($fp): string {
            $out = '';
            while (($l = fgets($fp, 515)) !== false) { $out .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
            return $out;
        };
        $cmd = function (string $c, array $ok) use ($fp, $read): string {
            fwrite($fp, $c . "\r\n");
            $r = $read();
            if (!in_array((int) substr($r, 0, 3), $ok, true)) throw new \RuntimeException('SMTP : ' . trim($r));
            return $r;
        };
        try {
            $r = $read();
            if ((int) substr($r, 0, 3) !== 220) throw new \RuntimeException('SMTP : ' . trim($r));
            $name = self::fromDomain();   // EHLO sur le domaine d'expédition, pas « localhost »
            $cmd("EHLO $name", [250]);
            if ($enc === 'tls') {
                $cmd('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new \RuntimeException('STARTTLS refusé.');
                $cmd("EHLO $name", [250]);
            }
            if (ChannelConfig::get('email_username', 'MAIL_USERNAME') !== '') {
                $cmd('AUTH LOGIN', [334]);
                $cmd(base64_encode(ChannelConfig::get('email_username', 'MAIL_USERNAME')), [334]);
                $cmd(base64_encode(ChannelConfig::get('email_password', 'MAIL_PASSWORD')), [235]);
            }
            $cmd("MAIL FROM:<$from>", [250]);
            $cmd("RCPT TO:<$to>", [250, 251]);
            $cmd('DATA', [354]);
            $msg = implode("\r\n", array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers)) . "\r\n\r\n" . $body;
            $msg = preg_replace('/^\./m', '..', $msg);
            fwrite($fp, $msg . "\r\n.\r\n");
            $r = $read();
            if ((int) substr($r, 0, 3) !== 250) throw new \RuntimeException('SMTP : ' . trim($r));
            @fwrite($fp, "QUIT\r\n");
        } finally {
            fclose($fp);
        }
    }
}
