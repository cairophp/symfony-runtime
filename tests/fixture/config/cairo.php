<?php

declare(strict_types=1);

// Routes on Cairo's server beside the kernel's (ServerTest).

use Cairo\Http\GoRoute;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;

return static function (Server $http): void {
    $http->get('/from-cairo-file', static fn (Request $req): Response => new Response(200, [], "cairo\n"));
    // The kernel has /visit/{name} too: with TEST_GO_ROUTE set, Go answers it.
    if (($route = getenv('TEST_GO_ROUTE')) !== false) {
        $http->get('/visit/{point}', new GoRoute($route));
    }
};
