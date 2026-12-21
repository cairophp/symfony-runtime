<?php

declare(strict_types=1);

namespace Cairo\Symfony\Tests;

use Cairo\Symfony\Session\FileHandler;
use PHPUnit\Framework\TestCase;

/**
 * What the file handler takes for a session's file: one it could have
 * made itself, as PHP's own files handler does.
 */
final class SessionFileSafetyTest extends TestCase
{
    private string $dir;
    private string $victim;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cairo-symfony-safety-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->victim = $this->dir . '-victim';
        file_put_contents($this->victim, 'mine');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        @unlink($this->victim);
    }

    /** A link at a session's name is no session: it is not read, and nothing is written through it. */
    public function testALinkAtASessionsNameIsNotFollowed(): void
    {
        $id = str_repeat('A', 26);
        symlink($this->victim, "{$this->dir}/sess_{$id}");
        $handler = new FileHandler($this->dir);
        $handler->open($this->dir, 'SID');
        self::assertFalse($handler->validateId($id));
        self::assertSame('', $handler->read($id));
        try {
            $handler->write($id, 'session data');
        } catch (\RuntimeException) {
            // refused: what matters is the file it points to
        }
        $handler->close();
        self::assertSame('mine', file_get_contents($this->victim));
    }

    /**
     * A hard link at a session's name, another name of a file of the server's user, is no
     * session either: not read, not written, kept alive, removed or collected through.
     */
    public function testAHardLinkAtASessionsNameIsNotUsed(): void
    {
        $id = str_repeat('K', 26);
        touch($this->victim, 1_000_000_000);
        if (!@link($this->victim, "{$this->dir}/sess_{$id}")) {
            self::markTestSkipped('link() is not available here');
        }
        $handler = new FileHandler($this->dir);
        $handler->open($this->dir, 'SID');
        self::assertFalse($handler->validateId($id));
        self::assertSame('', $handler->read($id));
        try {
            $handler->write($id, 'session data');
        } catch (\RuntimeException) {
            // refused: what matters is the file it names
        }
        $handler->close();
        self::assertFalse($handler->updateTimestamp($id, 'session data'));
        $handler->destroy($id);
        $handler->gc(0);
        $handler->close();
        clearstatcache();
        self::assertFileExists("{$this->dir}/sess_{$id}");
        self::assertSame('mine', file_get_contents($this->victim));
        self::assertSame(1_000_000_000, filemtime($this->victim));
    }

    /**
     * A file that make() left with its second name (its process stopped between its link() and
     * its unlink()) is its session's: read, written, kept alive, destroyed and collected as any.
     */
    public function testASessionThatMakeLeftWithTwoNamesIsUsedAsAnyOther(): void
    {
        $handler = new FileHandler($this->dir);
        $handler->open($this->dir, 'SID');
        $id = $this->halfMade('L', 'stored');
        self::assertTrue($handler->validateId($id));
        self::assertFileDoesNotExist("{$this->dir}/sess-new_{$id}");
        self::assertSame(1, stat("{$this->dir}/sess_{$id}")['nlink']);

        $id = $this->halfMade('M', 'stored');
        self::assertSame('stored', $handler->read($id));
        self::assertTrue($handler->write($id, 'written'));
        $handler->close();
        self::assertSame('written', file_get_contents("{$this->dir}/sess_{$id}"));

        $id = $this->halfMade('N', 'stored');
        self::assertTrue($handler->updateTimestamp($id, 'stored'));
        $handler->close();

        $id = $this->halfMade('O', 'stored');
        self::assertTrue($handler->destroy($id));
        self::assertFileDoesNotExist("{$this->dir}/sess_{$id}");

        $id = $this->halfMade('P', 'stored');
        touch("{$this->dir}/sess_{$id}", time() - 3600);
        touch("{$this->dir}/sess-new-Ab12Cd", time() - 3600);   // tempnam()'s name that a stopped make() left
        $handler->gc(60);
        self::assertSame([], glob("{$this->dir}/*{$id}"));
        self::assertSame([], glob("{$this->dir}/sess-new*"));
        self::assertCount(3, glob("{$this->dir}/sess_*"), 'the sessions that are not old stay');
    }

    /**
     * A second name that is not the new name of the session is refused, also beside a new name that
     * is another name of the same file: a file of the server's user then has three names.
     */
    public function testAHardLinkBesideAPlantedNewNameIsNotUsed(): void
    {
        $id = str_repeat('Q', 26);
        if (!@link($this->victim, "{$this->dir}/sess_{$id}") || !@link($this->victim, "{$this->dir}/sess-new_{$id}")) {
            self::markTestSkipped('link() is not available here');
        }
        $handler = new FileHandler($this->dir);
        $handler->open($this->dir, 'SID');
        self::assertFalse($handler->validateId($id));
        self::assertSame('', $handler->read($id));
        self::assertFalse($handler->updateTimestamp($id, 'session data'));
        $handler->close();
        self::assertSame('mine', file_get_contents($this->victim));

        // The new name of another session, taken first by a link to a file: make() replaces the
        // link itself, and the session is made.
        $new = str_repeat('R', 26);
        symlink($this->victim, "{$this->dir}/sess-new_{$new}");
        self::assertTrue($handler->write($new, 'session data'));
        $handler->close();
        self::assertSame('mine', file_get_contents($this->victim));
        self::assertSame('session data', file_get_contents("{$this->dir}/sess_{$new}"));
        self::assertFileDoesNotExist("{$this->dir}/sess-new_{$new}");
    }

    /**
     * Two processes that begin the same new session at once, one of them keeping it alive while
     * the other makes its file: neither fails, and the session has one file of one name.
     */
    public function testTwoProcessesBeginTheSameSession(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('no pcntl here');
        }
        for ($round = 0; $round < 300; $round++) {
            $id = sprintf('S%025d', $round);
            $start = microtime(true) + 0.02;
            $children = [];
            foreach (['a', 'b'] as $who) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    $code = 1;
                    try {
                        $handler = new FileHandler($this->dir);
                        $handler->open($this->dir, 'SID');
                        while (microtime(true) < $start) {
                        }
                        $ok = true;
                        if ($who === 'a') {
                            $ok = $handler->write($id, 'a');
                        } else {
                            for ($i = 0; $i < 200 && $ok; $i++) {
                                $ok = $handler->updateTimestamp($id, 'b');
                                $handler->close();
                            }
                            $ok = $ok && $handler->write($id, 'b');
                        }
                        $handler->close();
                        $code = $ok && $handler->validateId($id) ? 0 : 2;
                    } finally {
                        // An exception leaves 1. The process ends without PHPUnit's shutdown functions.
                        pcntl_exec('/bin/sh', ['-c', "exit {$code}"]);
                    }
                }
                $children[$who] = $pid;
            }
            foreach ($children as $who => $pid) {
                pcntl_waitpid($pid, $status);
                self::assertSame(0, pcntl_wexitstatus($status), "round {$round}: process {$who} failed");
            }
            clearstatcache();
            self::assertSame(1, stat("{$this->dir}/sess_{$id}")['nlink']);
            self::assertSame(["{$this->dir}/sess_{$id}"], glob("{$this->dir}/*{$id}"));
        }
    }

    /** A session's file left as make() leaves it between its link() and its unlink(): two names. */
    private function halfMade(string $letter, string $data): string
    {
        $id = str_repeat($letter, 26);
        file_put_contents("{$this->dir}/sess-new_{$id}", $data);
        chmod("{$this->dir}/sess-new_{$id}", 0600);
        if (!@link("{$this->dir}/sess-new_{$id}", "{$this->dir}/sess_{$id}")) {
            self::markTestSkipped('link() is not available here');
        }
        return $id;
    }

    /** Keeping a session alive goes through its own file: not through a link at its name, and no file for a session that has none. */
    public function testUpdateTimestampFollowsNoLink(): void
    {
        $id = str_repeat('F', 26);
        touch($this->victim, 1_000_000_000);
        symlink($this->victim, "{$this->dir}/sess_{$id}");
        $handler = new FileHandler($this->dir);
        $handler->open($this->dir, 'SID');
        self::assertFalse($handler->updateTimestamp($id, 'session data'));
        $handler->close();
        clearstatcache();
        self::assertSame(1_000_000_000, filemtime($this->victim));
        self::assertSame('mine', file_get_contents($this->victim));

        $none = str_repeat('G', 26);
        self::assertTrue($handler->updateTimestamp($none, ''));
        self::assertFileDoesNotExist("{$this->dir}/sess_{$none}");

        $own = str_repeat('H', 26);
        self::assertTrue($handler->write($own, 'kept'));
        $handler->close();
        touch("{$this->dir}/sess_{$own}", 1_000_000_000);
        self::assertTrue($handler->updateTimestamp($own, 'kept'));
        $handler->close();
        clearstatcache();
        self::assertGreaterThan(1_000_000_000, filemtime("{$this->dir}/sess_{$own}"));
        self::assertSame('kept', $handler->read($own));
        $handler->close();
    }

    /** A new session's file is the server user's alone, and no other file is left beside it. */
    public function testANewFileIsTheServersAlone(): void
    {
        $id = str_repeat('B', 26);
        $handler = new FileHandler($this->dir);
        $handler->open($this->dir, 'SID');
        self::assertTrue($handler->write($id, 'data'));
        $handler->close();
        self::assertSame(0600, fileperms("{$this->dir}/sess_{$id}") & 0777);
        self::assertSame(["{$this->dir}/sess_{$id}"], glob($this->dir . '/*'));
        self::assertTrue($handler->validateId($id));
        self::assertSame('data', $handler->read($id));
        $handler->close();
    }

    /** A save path that goes through a link, or is relative, is the directory it names: a new session's file is made there. */
    public function testASavePathThroughALinkOrRelative(): void
    {
        $link = $this->dir . '-link';
        symlink($this->dir, $link);
        $was = getcwd();
        chdir(dirname($this->dir));
        try {
            foreach (['C' => $link, 'D' => basename($this->dir), 'E' => './' . basename($this->dir) . '/'] as $letter => $path) {
                $id = str_repeat($letter, 26);
                $handler = new FileHandler($path);
                $handler->open($path, 'SID');
                self::assertTrue($handler->write($id, "data $letter"), $path);
                $handler->close();
                self::assertSame(0600, fileperms("{$this->dir}/sess_{$id}") & 0777, $path);
                self::assertTrue($handler->validateId($id), $path);
                self::assertSame("data $letter", $handler->read($id), $path);
                $handler->close();
            }
            self::assertCount(3, glob($this->dir . '/*'));
        } finally {
            chdir($was);
            unlink($link);
        }
    }

    /** With no save path, the files are in a directory of its own, which it refuses when anyone else may use it. */
    public function testWithoutASavePathItsOwnDirectory(): void
    {
        $saved = ini_get('session.save_path');
        ini_set('session.save_path', '');
        try {
            $handler = new FileHandler();
            $dir = (new \ReflectionProperty(FileHandler::class, 'dir'))->getValue($handler);
            self::assertStringStartsWith(sys_get_temp_dir() . '/cairo-sessions-', $dir);
            @mkdir($dir, 0700);
            chmod($dir, 0777);
            try {
                $handler->open($dir, 'SID');
                self::fail('a directory that anyone may use was taken');
            } catch (\RuntimeException) {
            }
            chmod($dir, 0700);
            self::assertTrue($handler->open($dir, 'SID'));
        } finally {
            ini_set('session.save_path', (string) $saved);
        }
    }
}
