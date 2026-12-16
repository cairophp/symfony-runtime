<?php

declare(strict_types=1);

// Routes on Cairo's server beside the kernel's (ServerTest).

use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;

return static function (Server $http): void {
    $http->get('/from-cairo-file', static fn (Request $req): Response => new Response(200, [], "cairo\n"));
    // The kernel has /beside/{name} too: Cairo answers it, and the kernel's is never reached.
    $http->get('/beside/{id}', static fn (Request $req): Response => new Response(200, [], 'cairo ' . $req->param('id') . "\n"));
};
