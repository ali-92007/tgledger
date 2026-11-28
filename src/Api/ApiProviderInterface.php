<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Container;

/** A module that also exposes mini-app API routes (Invoice module → /invoices ...). */
interface ApiProviderInterface
{
    public function registerApi(ApiRouter $router, Container $di): void;
}
