<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Request;
use App\Services\McpService;

/** Point d'entrée MCP (POST /mcp). Jeton « Bearer » obligatoire ; hors du contrôle CSRF du navigateur (appelé par Claude, pas par un formulaire). */
final class McpController extends Controller
{
    private function bearer(): string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        return preg_match('/^Bearer\s+(.+)$/i', $h, $m) ? trim($m[1]) : '';
    }

    private function out(int $code, ?array $body = null): never
    {
        http_response_code($code);
        header('Cache-Control: no-store');
        if ($body !== null) { header('Content-Type: application/json; charset=utf-8'); echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        exit;
    }

    public function handle(): void
    {
        if (!McpService::enabled()) $this->out(404, ['error' => 'Serveur MCP désactivé.']);
        if (!McpService::validToken($this->bearer())) { header('WWW-Authenticate: Bearer realm="clean-up-mcp"'); $this->out(401, ['error' => 'Jeton invalide ou absent.']); }
        $raw = file_get_contents('php://input') ?: '';
        if (strlen($raw) > 100000) $this->out(413, ['error' => 'Requête trop volumineuse.']);
        $req = json_decode($raw, true);
        if (!is_array($req)) $this->out(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'JSON invalide.']]);
        if (array_is_list($req)) {   // lot de requêtes
            $res = array_values(array_filter(array_map(fn($r) => is_array($r) ? McpService::handle($r) : null, array_slice($req, 0, 20))));
            $res ? $this->out(200, $res) : $this->out(202);
        }
        $res = McpService::handle($req);
        $res === null ? $this->out(202) : $this->out(200, $res);
    }

    public function notAllowed(): void { header('Allow: POST'); $this->out(405, ['error' => 'Utilisez POST (JSON-RPC).']); }
}
