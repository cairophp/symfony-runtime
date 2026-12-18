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
