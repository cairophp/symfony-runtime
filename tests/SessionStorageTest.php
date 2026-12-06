<?php

declare(strict_types=1);

namespace Cairo\Symfony\Tests;

use Cairo\Symfony\Session\FileHandler;
use Cairo\Symfony\Session\Storage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The session that is its request's own, without a server: what it does
 * with its save handler, and what it never does with an id from a client.
 */
final class SessionStorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cairo-symfony-session-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    public function testASessionIsStoredUnderARandomIdAndReadAgain(): void
    {
        $first = $this->session();
        $first->set('user', 'ada');
        $id = $first->getId();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $first->save();
        self::assertSame(0600, fileperms("{$this->dir}/sess_{$id}") & 0777);
        self::assertSame(0700, fileperms($this->dir) & 0777);

        $second = $this->session($id);
        self::assertSame('ada', $second->get('user'));
        self::assertSame($id, $second->getId());
        self::assertNotSame($id, $this->started($this->session())->getId());
    }

    /** A session with nothing in it leaves nothing behind, and no file is made for an id that was only asked for. */
    public function testAnEmptySessionIsNotStored(): void
    {
        $session = $this->session();
        self::assertNull($session->get('user'));
        $session->save();
        $this->session(str_repeat('a', 32))->get('user');
        self::assertSame([], glob($this->dir . '/*'));
    }

    public function testAnIdThatTheStoreDoesNotKnowIsNotAdopted(): void
    {
        foreach ([str_repeat('a', 32), '../../etc/passwd', "abc\0def", str_repeat('b', 300), 'short'] as $made) {
            $session = $this->session($made);
            $session->set('user', 'eve');
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $session->getId());
            self::assertNotSame($made, $session->getId());
            $session->save();
        }
        self::assertCount(5, glob($this->dir . '/sess_*'), 'each got a session of its own, in the save path');
    }

    /** A handler that cannot say whether it knows an id: one with nothing stored is not adopted either. */
    public function testAHandlerThatCannotValidateAnId(): void
    {
        $handler = new class () implements \SessionHandlerInterface {
            /** @var array<string, string> */
            public array $stored = [];
            public function open(string $path, string $name): bool { return true; }
            public function close(): bool { return true; }
            public function read(string $id): string|false { return $this->stored[$id] ?? ''; }
            public function write(string $id, string $data): bool { $this->stored[$id] = $data; return true; }
            public function destroy(string $id): bool { unset($this->stored[$id]); return true; }
            public function gc(int $max_lifetime): int|false { return 0; }
        };
        $made = str_repeat('c', 32);
        $first = new Session($storage = new Storage($handler));
        $storage->setId($made);
        $first->set('user', 'ada');
        self::assertNotSame($made, $first->getId());
        $first->save();
        self::assertSame([$first->getId()], array_keys($handler->stored));

        $second = new Session($storage = new Storage($handler));
        $storage->setId($first->getId());
        self::assertSame('ada', $second->get('user'));
        self::assertSame($first->getId(), $second->getId());
    }

    public function testMigrateGivesANewIdAndCanDestroyTheOldSession(): void
    {
        $session = $this->session();
        $session->set('cart', [1, 2]);
        $anonymous = $session->getId();
        $session->save();

        $session = $this->session($anonymous);
        self::assertTrue($session->migrate(true));
        $session->set('user', 'ada');
        $user = $session->getId();
        $session->save();
        self::assertNotSame($anonymous, $user);
        self::assertFileDoesNotExist("{$this->dir}/sess_{$anonymous}");
        self::assertSame([1, 2], $this->session($user)->get('cart'), 'the data moved to the new id');

        $session = $this->session($user);
        self::assertTrue($session->migrate(false));
        $session->save();
        self::assertFileExists("{$this->dir}/sess_{$user}", 'without destroy the old session stays, as under PHP');
        self::assertSame('ada', $this->session($session->getId())->get('user'));
    }

    /** invalidate() on a session that was not read yet still removes what is stored, and nothing of it comes back. */
    public function testInvalidateRemovesTheStoredSession(): void
    {
        $session = $this->session();
        $session->set('user', 'ada');
        $id = $session->getId();
        $session->save();

        $session = $this->session($id);
        self::assertTrue($session->invalidate());
        self::assertNull($session->get('user'));
        self::assertNotSame($id, $session->getId());
        $session->save();
        self::assertSame([], glob($this->dir . '/*'));
        self::assertNull($this->session($id)->get('user'));
    }

    /** A session's file is locked while a request has it, and given back when the session is saved or dropped. */
    public function testTheSessionIsLockedWhileItIsOpen(): void
    {
        $session = $this->session();
        $session->set('n', 1);
        $id = $session->getId();
        $session->save();
        $probe = fopen("{$this->dir}/sess_{$id}", 'r');

        $held = $this->session($id);
        $held->get('n');
        self::assertFalse(flock($probe, LOCK_EX | LOCK_NB), 'locked while it is open');
        $held->save();
        self::assertTrue(flock($probe, LOCK_EX | LOCK_NB), 'free once it is saved');
        flock($probe, LOCK_UN);

        $dropped = $this->session($id);
        $dropped->set('n', 2);
        self::assertFalse(flock($probe, LOCK_EX | LOCK_NB));
        unset($dropped);
        gc_collect_cycles();
        self::assertTrue(flock($probe, LOCK_EX | LOCK_NB), 'free once a session that was never saved is gone');
        flock($probe, LOCK_UN);
        self::assertSame(1, $this->session($id)->get('n'), 'and nothing of it was written');
    }

    public function testOldSessionsAreCollected(): void
    {
        $session = $this->session();
        $session->set('n', 1);
        $old = $session->getId();
        $session->save();
        touch("{$this->dir}/sess_{$old}", time() - 3600);
        file_put_contents($this->dir . '/not-a-session', 'kept');

        $session = new Session(new Storage(new FileHandler($this->dir), ['gc_probability' => 1, 'gc_divisor' => 1, 'gc_maxlifetime' => 60]));
        $session->set('n', 2);
        $session->save();
        self::assertFileDoesNotExist("{$this->dir}/sess_{$old}");
        self::assertFileExists($this->dir . '/not-a-session');
        self::assertFileExists("{$this->dir}/sess_{$session->getId()}");
    }

    /** What PHP's own session wrote is in another format: such a session starts empty, and is not an error. */
    public function testDataInPhpsOwnFormatStartsAnEmptySession(): void
    {
        $id = str_repeat('d', 32);
        mkdir($this->dir, 0700);
        file_put_contents("{$this->dir}/sess_{$id}", '_sf2_attributes|a:1:{s:4:"user";s:3:"ada";}');
        $log = ini_set('error_log', '/dev/null');
        try {
            $session = $this->session($id);
            self::assertNull($session->get('user'));
            self::assertSame($id, $session->getId());
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    public function testTheNameComesFromTheOptions(): void
    {
        self::assertSame('SID', (new Storage(new FileHandler($this->dir), ['name' => 'SID']))->getName());
    }

    private function session(string $id = ''): Session
    {
        $storage = new Storage(new FileHandler($this->dir), ['gc_probability' => 0]);
        if ($id !== '') {
            $storage->setId($id);
        }
        return new Session($storage);
    }

    private function started(Session $session): Session
    {
        $session->start();
        return $session;
    }
}
