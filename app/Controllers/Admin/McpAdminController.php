<?php
declare(strict_types=1);
namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\{Audit, Session};
use App\Services\{McpService, SeoService};

/** Connexion de Claude à Clean Up (MCP) : génération et retrait du jeton d'accès. */
final class McpAdminController extends Controller
{
    public function index(): void
    {
        $new = Session::get('mcp_new_token'); Session::forget('mcp_new_token');   // affiché une seule fois
        $this->admin('admin/mcp', ['title' => 'Connexion Claude (MCP)', 'enabled' => McpService::enabled(), 'hint' => (string) setting('mcp_token_hint', ''),
            'url' => SeoService::origin() . '/mcp', 'new_token' => is_string($new) ? $new : null, 'tools' => McpService::tools()]);
    }

    public function generate(): void
    {
        $token = McpService::generateToken();
        Session::set('mcp_new_token', $token);
        Audit::log('mcp.token', 'settings', null, ['action' => 'generé']);
        $this->ok('Jeton créé. Copiez-le maintenant : il ne sera plus affiché.');
        redirect('/admin/connexion-claude');
    }

    public function revoke(): void
    {
        McpService::revoke();
        Audit::log('mcp.token', 'settings', null, ['action' => 'révoqué']);
        $this->ok('Accès retiré : Claude ne peut plus consulter Clean Up.');
        redirect('/admin/connexion-claude');
    }
}
