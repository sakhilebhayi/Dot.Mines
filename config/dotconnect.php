<?php

/*
 * Dot Connect on Dot.Mines (R-81). The package (packages/dot-connect) carries every default; this file only names this
 * platform and reuses the key and the secret Dot.Mines already shares with InfoDot, so switching Connect on needs one
 * setting on the host: DOTCONNECT_ENABLED=true. With it false (the default) nothing here does anything.
 *
 * TENANT ISOLATION: Mines stays the authority on who may work in which mine team. Connect never adds or removes a team
 * member and never changes a role or permission here. The one thing read from InfoDot is the company a person is
 * working in, at central sign-in, to open a team they ALREADY belong to (App\Sso\MinesProvisioner::afterSignIn).
 */

return [

    'platform' => env('DOTCONNECT_PLATFORM', env('INFODOT_PLATFORM_KEY', 'mines')),

    'secret' => env('DOTCONNECT_SECRET', env('INFODOT_SERVICE_SECRET')),

];
