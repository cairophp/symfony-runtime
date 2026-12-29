<?php

// A script of the app that returns no kernel, as bin/console does.

use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

return static fn (array $context): Response => new Response("Hello from {$context['APP_ENV']}\n");
