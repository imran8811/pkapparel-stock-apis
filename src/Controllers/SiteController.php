<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\Settings;

/**
 * GET /v1/site: the public settings (the company's details and how buyers contact us) for the website's header, footer
 * and contact page. The stock rules and payment accounts are private.
 */
final class SiteController
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function show(Request $request): Response
    {
        return Response::data($this->settings->public());
    }
}
