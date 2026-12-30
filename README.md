# cairophp/symfony-runtime

Serve a Symfony app on the [Cairo](https://github.com/cairophp/cairo)
application server through its own front controller, with Symfony's
[Runtime component](https://symfony.com/doc/current/components/runtime.html).
No `server.php`, no change to `public/index.php`:

```sh
composer require cairophp/symfony-runtime
```

Name the runtime in `composer.json` (then run `composer dump-autoload`), or
set `APP_RUNTIME=Cairo\\Symfony\\Runtime` in the environment:

```json
"extra": {
    "runtime": {
        "class": "Cairo\\Symfony\\Runtime"
    }
}
```

and serve the front controller:

```sh
cairo run public/index.php
```

Files under `public/` are served by Cairo (Go) and every other path goes to
the kernel. Anywhere else (the console, PHP-FPM, your tests) the
runtime is Symfony's own, so the same front controller and `bin/console` keep
working everywhere. The front controller runs once for the whole server, and
each PHP thread makes its kernels when the first requests need them.
`cairo run bin/console` runs the console.

`cairo run` needs Cairo 0.21, which is the one to run in fiber mode: in 0.20
and older, requests that wait at the same time could get each other's data
from a few of PHP's functions. From Cairo 0.12 on,
`cairo serve public/index.php` serves the app too, and each PHP thread then
runs the front controller. `cairo run public/`, with the folder in place of the
file, answers each request with a fresh run of the front controller, as
PHP-FPM does.

[A Symfony app on Cairo](https://cairophp.github.io/docs/docs.html#symfony)
is a guide that builds one step by step, and
[Frameworks](https://cairophp.github.io/docs/docs.html#frameworks) in
Cairo's documentation has the details. The package's tests run on Cairo
0.21.0.

## Options

From `APP_RUNTIME_OPTIONS` (JSON) or `extra.runtime` in `composer.json`, next
to Symfony's own options:

| Option | Default | |
|---|---|---|
| `listen` | `:8080` | The address of the HTTP server |
| `concurrency` | `fibers` | `fibers`, or `isolated` for one request at a time on a thread |
| `in_flight` | `8` | Fiber mode: the requests a thread has under way at once. Each has a kernel of its own, which the thread keeps |
| `timeout` | `30` | The seconds a request may take before it is stopped and answered with a 504 |
| `threads` | Cairo's | PHP threads |
| `max_requests` | Cairo's | Requests a thread serves before it is replaced by a fresh one |

```sh
APP_RUNTIME_OPTIONS='{"listen":":8000","in_flight":16}' cairo run public/index.php
```

### With a cairo.yml

From Cairo 0.18 an app can keep its server settings in `cairo.yml` in its
root (the [cairo CLI](https://github.com/cairophp/cli) writes one with
`cairo init --symfony`, next to a production `php.ini`), and `cairo run`
in that directory reads it. The kernel is then served on the HTTP server
the file declares, so its `listen` is where the server is and the `listen`
option is not used, and what the file sets wins over the options:
`threads`, `app.mode` (over `concurrency`), `limits.max_in_flight` (over
`in_flight`), `limits.max_requests` and the server's `public_dir`. With
`app.mode: fibers` the app's sessions must be its requests' own, as for
`concurrency: fibers`.

## Routes beside the kernel's: config/cairo.php

`config/cairo.php`, when the app has one, declares routes on Cairo's own HTTP
server, beside the kernel's. It returns a function of the server, as Symfony's
own PHP configuration files return a function of their configurator, and each
thread calls it as it starts. That is the place for a hot route whose answer
needs nothing of the kernel, answered by a handler in Go or Rust that is
compiled into the cairo binary (Cairo 0.18 or later,
[native routes](https://cairophp.github.io/docs/docs.html#native-routes)).
The class names the language, and the name is the one the handler registered:

```php
<?php

use Cairo\Http\GoRoute;
use Cairo\Http\RustRoute;
use Cairo\Http\Server;

return static function (Server $http): void {
    $http->get('/api/posts', new GoRoute('posts.feed'));            // cairo.Route("posts.feed", h) in Go
    $http->get('/api/posts/{slug}', new RustRoute('posts.show'));   // route "posts.show" => show in cairo::module!
};
```

Such a request never reaches the kernel: no firewall, listener or session
runs for it, so the handler checks what it needs itself. A Symfony route with
the same method and path is never reached, and the server says so in its log
as each thread starts. The server does not start when the binary has no route
of that name in that language (`cairo funcs` lists what it has). A PHP handler
works there too (`fn (Cairo\Http\Request $req, Cairo\Context $ctx): Cairo\Http\Response`),
for something the kernel has no part in, such as a health check.

## Fiber mode (the default)

Each PHP thread runs several requests at once, and while one waits on I/O
(the database, HTTP calls, `sleep()`) the others run. A kernel's services
hold one request at a time, so each request in flight on a thread gets a
kernel of its own, booted on first need and reused after `terminate()`;
Symfony resets its services (`kernel.reset`) before its next request.
`in_flight` bounds how many a thread has, and so the kernels and database
connections it keeps: requests beyond it wait for a place.

What a request keeps in a static property or a global is the thread's.
PHP's default locale is not: `Request::setLocale()` sets it
(`Locale::setDefault()`), and from Cairo 0.13.2 it is each request's own, so
a site that answers in several languages formats a number or a date by the
locale of the request it answers. On an older Cairo the default locale is
the thread's: pass the locale to the formatter there, or serve such a site
in isolated mode.

An app that mostly waits (on its database, on other services) serves more
with a higher `in_flight`. Each request in flight can hold a database
connection, so a server opens up to `threads` times `in_flight` of them:
keep that under what the database allows.

## Isolated mode

`"concurrency": "isolated"`: each PHP thread boots the kernel once and
handles one request at a time, as under RoadRunner. For an app whose code is not safe side by side.

## Sessions

PHP has one session for a thread (`session_start()`, `$_SESSION`), which
requests side by side cannot share. `Cairo\Symfony\CairoSymfonyBundle` gives
a fiber-mode app sessions that are their requests' own: Symfony's session
service as it is, on a storage that does not go through PHP's session
module. Symfony Flex registers the bundle when the package is installed;
without Flex, add it to `config/bundles.php`:

```php
Cairo\Symfony\CairoSymfonyBundle::class => ['all' => true],
```

- The session's settings are the app's (`framework.session`): the cookie's
  name and flags, the lifetime, the garbage collection, and the save handler
  (`handler_id`: the files of the save path by default, or the app's own
  handler service, such as Symfony's PDO or Redis handler).
- An id that the store does not know is never taken over from a cookie: the
  session starts under a fresh random id (128 bits), as with PHP's
  `session.use_strict_mode`.
- With the files, a session is locked while a request has it open, so two
  requests of one visitor take turns as they do under PHP-FPM, and other
  visitors are served meanwhile. A request that is stopped at its timeout
  gives its session back.
- A session's file is taken only as PHP's own files handler takes one: a
  regular file of the server's user with no other name (never a symbolic
  or hard link), made 0600 from its first moment. A file that was being
  made when its process stopped is finished where it is next used, and
  the session collector removes the names such a stop leaves. A request
  that changed nothing in its session keeps it alive by
  writing it again through that file, so that too follows no link. With no save path (`framework.session.save_path` unset and PHP's
  `session.save_path` empty), the files are in a directory of their own in
  the system's temporary directory, `cairo-sessions-UID`, 0700, which is
  refused when anyone else may use it. A server that shares its machine
  with other users is best given a save path of its own anyway
  (`%kernel.project_dir%/var/sessions`).
- A session is stored with `serialize()`, not in PHP's own session format.
  A session that was written by PHP's own (the app under PHP-FPM, or in
  isolated mode) starts empty here, and the other way round, so switching
  signs visitors out once.
- In isolated mode, and where Cairo does not serve the kernel, the bundle
  changes nothing: the sessions are PHP's own.

An app with sessions and without the bundle, or with
`storage_factory_id: session.storage.factory.php_bridge`, is served in
isolated mode, which the log says once, and `"concurrency": "fibers"` is
refused for it. An app with a storage factory of its own is served as it
asks: its sessions are its own to keep apart.

## A client that leaves

As under PHP-FPM, a request whose client went away runs on to its end (or
its `timeout`): its work is not cut in the middle, and the kernel and its
database connection are whole for the next request. A streamed response
stops when its client is gone.

## Coding agents

From Cairo 0.15.2, `cairo skills publish --symfony`, run in the app's
directory, writes skills for coding agents (Claude Code, Codex, Copilot,
Cursor, Gemini CLI and others) into `.agents/skills` and `.claude/skills`:
Cairo's own, with its documentation, and one for this runtime, so an agent knows
how to write code that runs well on it. The skills name the binary's
release: run the command again after each upgrade of Cairo
([`cairo skills publish`](https://cairophp.github.io/docs/docs.html#command-line--cairo-skills-publish)).

## Tests

The tests serve a small Symfony app (`tests/fixture`) with a `cairo` binary:

```sh
composer install
tests/fixture/setup.sh
CAIRO_BINARY=/path/to/cairo vendor/bin/phpunit
```

`CAIRO_COMMAND=run` has them serve it with `cairo run` (Cairo 0.21) and not
with `cairo serve`.

## License

Apache-2.0
