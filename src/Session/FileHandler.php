<?php

declare(strict_types=1);

namespace Cairo\Symfony\Session;

use Symfony\Component\HttpFoundation\Session\Storage\Handler\AbstractSessionHandler;

/**
 * Sessions in files, one per session, as PHP's own "files" handler keeps
 * them (sess_<id> in the save path, readable by the server's user alone),
 * for a session that PHP's session module did not start: PHP's handler only
 * works inside one that it did.
 *
 * A session's file is locked from read() to close(), so the requests of one
 * visitor take turns with their session, as they do under PHP. The lock is
 * flock()'s: on Cairo a fiber that waits for it lets its thread go on. A
 * session with nothing stored has no file, and so none is made for an id
 * that a client made up.
 */
final class FileHandler extends AbstractSessionHandler
{
    private const ID = '/^[a-zA-Z0-9,-]{22,250}$/';

    private readonly string $dir;
    /** @var ?resource the locked file of the session that was read */
    private $file = null;
    private string $held = '';

    /**
     * @param ?string $dir where the files are; PHP's session.save_path when null, and the system's temporary directory when that is empty
     */
    public function __construct(?string $dir = null)
    {
        $dir ??= (string) ini_get('session.save_path');
        if (str_contains($dir, ';')) {
            throw new \InvalidArgumentException(sprintf('session.save_path "%s" spreads the files over subdirectories, which this handler does not: give framework.session a save_path', $dir));
        }
        $this->dir = rtrim($dir === '' ? sys_get_temp_dir() : $dir, '/');
    }

    public function __destruct()
    {
        $this->close();
    }

    public function open(string $savePath, string $sessionName): bool
    {
        $this->close();
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException(sprintf('Session save path "%s" cannot be created', $this->dir));
        }
        return parent::open($savePath, $sessionName);
    }

    public function close(): bool
    {
        if ($this->file !== null) {
            flock($this->file, LOCK_UN);
            fclose($this->file);
            $this->file = null;
            $this->held = '';
        }
        return true;
    }

    /** Whether the session exists. Not by reading it, as the parent does: that is what makes its file. */
    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        return preg_match(self::ID, $sessionId) === 1 && is_file($this->path($sessionId));
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return touch($this->path($sessionId));
    }

    public function gc(int $maxlifetime): int|false
    {
        $removed = 0;
        $before = time() - $maxlifetime;
        foreach (new \FilesystemIterator($this->dir, \FilesystemIterator::SKIP_DOTS) as $file) {
            if (str_starts_with($file->getFilename(), 'sess_') && $file->isFile() && $file->getMTime() < $before && @unlink($file->getPathname())) {
                $removed++;
            }
        }
        return $removed;
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string
    {
        if (!is_file($this->path($sessionId))) {
            return '';
        }
        $this->hold($sessionId);
        return (string) stream_get_contents($this->file, null, 0);
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        $this->hold($sessionId);
        return ftruncate($this->file, 0) && rewind($this->file) && fwrite($this->file, $data) === strlen($data) && fflush($this->file);
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        $path = $this->path($sessionId);
        // Removed while it is still locked: a request that waits for it finds the file gone and makes its own.
        if (is_file($path) && !unlink($path)) {
            return false;
        }
        if ($this->held === $sessionId) {
            $this->close();
        }
        return true;
    }

    /** The file of a session. The id is checked right here: it is a client's, and it names a file. */
    private function path(string $id): string
    {
        if (preg_match(self::ID, $id) !== 1) {
            throw new \InvalidArgumentException('Not a session id');
        }
        return $this->dir . '/sess_' . $id;
    }

    /**
     * Opens and locks the session's file, unless it is the one held. A file
     * that was removed while this request waited for its lock (the session
     * was destroyed or regenerated) is not this session's any more: it is
     * opened again, so nothing is written to a file that has no name.
     */
    private function hold(string $id): void
    {
        if ($this->held === $id && $this->file !== null) {
            return;
        }
        $this->close();
        $path = $this->path($id);
        for ($try = 0; $try < 8; $try++) {
            $new = !is_file($path);
            $file = fopen($path, 'c+b');
            if ($file === false) {
                throw new \RuntimeException(sprintf('Session file in "%s" cannot be opened', $this->dir));
            }
            if ($new) {
                chmod($path, 0600);
            }
            if (!flock($file, LOCK_EX)) {
                fclose($file);
                throw new \RuntimeException('Session file cannot be locked');
            }
            clearstatcache(true, $path);
            $named = @stat($path);
            if ($named !== false && $named['ino'] === fstat($file)['ino']) {
                $this->file = $file;
                $this->held = $id;
                return;
            }
            flock($file, LOCK_UN);
            fclose($file);
        }
        throw new \RuntimeException('Session file kept being replaced while it was opened');
    }
}
