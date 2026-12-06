<?php

declare(strict_types=1);

namespace Cairo\Symfony\Session;

use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\SessionUtils;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * A session that is its request's own: its id, its name and its data are in
 * this object, which Symfony makes for each request, and nothing of it is in
 * PHP's session module or in $_SESSION, which a thread has once for all the
 * requests it runs side by side.
 *
 * It does with the app's save handler what PHP's session module does, in the
 * same order (open, validateId, read, write or updateTimestamp, close), so a
 * handler behaves as under PHP: its locks, its lifetime, its marshaller. Two
 * things are stricter than PHP's defaults: an id that the store does not know
 * is never adopted (session.use_strict_mode), and an id is 128 random bits.
 *
 * The data is stored with serialize() (PHP's "php_serialize" format), because
 * PHP's default format can only be read by a session that PHP started.
 */
final class Storage implements SessionStorageInterface
{
    /** What PHP accepts as an id, as Symfony's native storage checks it. */
    private const ID = '/^[a-zA-Z0-9,-]{22,250}$/';

    private string $id = '';
    private string $name;
    private bool $started = false;
    /** What the store had for the id, to write only what changed. */
    private string $loaded = '';
    /** @var array<string, mixed> */
    private array $data = [];
    /** @var array<string, SessionBagInterface> */
    private array $bags = [];
    private MetadataBag $metadata;

    /**
     * @param array<string, mixed> $options framework.session's: name, gc_probability, gc_divisor, gc_maxlifetime
     */
    public function __construct(
        private readonly \SessionHandlerInterface $handler,
        private readonly array $options = [],
        ?MetadataBag $metadata = null,
    ) {
        $this->name = (string) ($options['name'] ?? ini_get('session.name') ?: 'PHPSESSID');
        $this->metadata = $metadata ?? new MetadataBag();
    }

    /** A session that was never saved gives its lock back; nothing is written. */
    public function __destruct()
    {
        if (!$this->started) {
            return;
        }
        $this->started = false;
        try {
            $this->handler->close();
        } catch (\Throwable $e) {
            error_log('Cairo\\Symfony\\Session: closing a session that was not saved: ' . $e->getMessage());
        }
    }

    public function start(): bool
    {
        if ($this->started) {
            return true;
        }
        $this->open();
        try {
            $validates = $this->handler instanceof \SessionUpdateTimestampHandlerInterface;
            $id = $this->id;
            $known = preg_match(self::ID, $id) === 1 && (!$validates || $this->handler->validateId($id));
            if (!$known) {
                $id = self::newId();
            }
            $raw = (string) $this->handler->read($id);
            if ($known && $raw === '' && !$validates) {
                // A handler that cannot say whether it knows an id: one with nothing stored is not adopted.
                $this->handler->close();
                $this->open();
                $id = self::newId();
                $raw = (string) $this->handler->read($id);
            }
            $this->data = $this->decode($raw);
            $this->collect();
        } catch (\Throwable $e) {
            $this->handler->close();
            throw $e;
        }
        $this->id = $id;
        $this->loaded = $raw;
        $this->started = true;
        $this->load();
        return true;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(#[\SensitiveParameter] string $id): void
    {
        if ($this->started) {
            throw new \LogicException('Cannot set session ID after the session has started.');
        }
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        if (!$this->started) {
            $this->start();
        }
        if ($destroy || $lifetime !== null) {
            $this->metadata->stampNew($lifetime);
        }
        // PHP's order: the old id is destroyed or written, then the new one is read, which is what locks it.
        if ($destroy) {
            $this->destroy();
        } else {
            $this->write($this->encode());
        }
        $this->handler->close();
        $this->open();
        $this->id = self::newId();
        $this->handler->read($this->id);
        $this->loaded = '';
        return true;
    }

    public function save(): void
    {
        if (!$this->started) {
            return;
        }
        // From here the destructor has nothing to close, whatever the handler throws.
        $this->started = false;
        try {
            $raw = $this->encode();
            if ($raw !== '' && $raw === $this->loaded && $this->handler instanceof \SessionUpdateTimestampHandlerInterface) {
                $this->handler->updateTimestamp($this->id, $raw);
            } elseif ($raw !== '' || $this->loaded !== '') {
                $this->write($raw);
            }
        } finally {
            $this->handler->close();
        }
    }

    public function clear(): void
    {
        // Started first: a session that is cleared and read afterwards would have its stored data back.
        if (!$this->started) {
            $this->start();
        }
        foreach ($this->bags as $bag) {
            $bag->clear();
        }
        $this->data = [];
        $this->load();
    }

    public function getBag(string $name): SessionBagInterface
    {
        if (!isset($this->bags[$name])) {
            throw new \InvalidArgumentException(sprintf('The SessionBagInterface "%s" is not registered.', $name));
        }
        if (!$this->started) {
            $this->start();
        }
        return $this->bags[$name];
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        if ($this->started) {
            throw new \LogicException('Cannot register a bag when the session is already started.');
        }
        $this->bags[$bag->getName()] = $bag;
    }

    public function getMetadataBag(): MetadataBag
    {
        return $this->metadata;
    }

    /** 128 bits from the system's random source, as hexadecimal: PHP's own default length. */
    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function open(): void
    {
        if (!$this->handler->open((string) (ini_get('session.save_path') ?: sys_get_temp_dir()), $this->name)) {
            throw new \RuntimeException(sprintf('Failed to start the session: the "%s" handler did not open.', get_debug_type($this->handler)));
        }
    }

    /** Nothing to store is a session to remove, as Symfony's handlers have it. */
    private function write(string $raw): void
    {
        if ($raw === '') {
            $this->destroy();
        } elseif (!$this->handler->write($this->id, $raw)) {
            throw new \RuntimeException(sprintf('Failed to write session data with "%s" handler', get_debug_type($this->handler)));
        }
    }

    /**
     * Symfony's handlers ask PHP for a cookie that deletes the session's
     * when they destroy one (setcookie()). The session's cookie is written
     * by Symfony's listener on its response; PHP's headers are a thread's,
     * reach no client from a request that runs beside others, and would
     * pile up there: what the handler added is taken off again.
     */
    private function destroy(): void
    {
        if (!$this->handler->destroy($this->id)) {
            throw new \RuntimeException(sprintf('Failed to destroy the session with "%s" handler', get_debug_type($this->handler)));
        }
        if (!headers_sent()) {
            SessionUtils::popSessionCookie($this->name, 'deleted');
        }
    }

    /** Binds the bags to the session's data, as Symfony's own storages do. */
    private function load(): void
    {
        foreach ([...array_values($this->bags), $this->metadata] as $bag) {
            $key = $bag->getStorageKey();
            $this->data[$key] = isset($this->data[$key]) && is_array($this->data[$key]) ? $this->data[$key] : [];
            $bag->initialize($this->data[$key]);
        }
    }

    /** The data to store: nothing for a session whose bags are all empty, as Symfony's native storage has it. */
    private function encode(): string
    {
        $data = $this->data;
        foreach ($this->bags as $bag) {
            if (empty($data[$key = $bag->getStorageKey()])) {
                unset($data[$key]);
            }
        }
        if (array_keys($data) === [$this->metadata->getStorageKey()]) {
            return '';
        }
        return $data === [] ? '' : serialize($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        // The store is the app's own, as it is for PHP's session module, which unserializes the same.
        $data = @unserialize($raw);
        if (!is_array($data)) {
            error_log(sprintf('Cairo\\Symfony\\Session: what the "%s" handler has for a session is not in this storage\'s format (PHP\'s own sessions write another); the session starts empty', get_debug_type($this->handler)));
            return [];
        }
        return $data;
    }

    /** Old sessions are removed as PHP removes them: at a start, once in gc_divisor/gc_probability. */
    private function collect(): void
    {
        $probability = (int) ($this->options['gc_probability'] ?? ini_get('session.gc_probability'));
        $divisor = (int) ($this->options['gc_divisor'] ?? ini_get('session.gc_divisor'));
        if ($probability > 0 && $divisor > 0 && random_int(0, $divisor - 1) < $probability) {
            $this->handler->gc((int) ($this->options['gc_maxlifetime'] ?? ini_get('session.gc_maxlifetime')));
        }
    }
}
