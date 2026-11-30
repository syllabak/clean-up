<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Request;
use App\Services\JourneyService;

/** Reçoit les étapes franchies dans le navigateur (POST /api/journey). Liste blanche d'étapes ; aucune donnée personnelle. */
final class JourneyController extends Controller
{
    public function track(): void
    {
        $step = Request::str('step');
        if (in_array($step, JourneyService::FROM_BROWSER, true)) JourneyService::record($step, Request::int('service') ?: null);
        http_response_code(204); exit;
    }
}
