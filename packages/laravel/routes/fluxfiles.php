<?php

use FluxFiles\Laravel\Http\RouteTable;

/*
|--------------------------------------------------------------------------
| FluxFiles API Routes (proxy mode)
|--------------------------------------------------------------------------
|
| These routes proxy the FluxFiles API endpoints through Laravel, so there's
| no need to deploy FluxFiles as a separate server.
|
| Which routes exist comes from core's route manifest (FluxFiles\Http\RouteManifest:
| every row whose `laravel` host is true); RouteTable::HANDLERS names the controller
| method for each. Inside this group: every bearer route, plus the translations
| (lang, lang/{locale}) with the auth layers removed. The public recipient routes and
| the gated media routes are registered outside any group, in FluxFilesServiceProvider.
|
*/

RouteTable::registerProxied();
