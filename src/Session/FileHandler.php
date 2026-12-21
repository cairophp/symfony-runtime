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
 * As PHP's handler does, it takes only a file that it could have made: a
 * regular file (no link) of the server's user, with no other name (a hard
 * link). A file is made 0600 from its first moment (tempnam(), renamed to
 * the new name of its session, sess-new_<id>, then link() to the session's
 * name, which fails where the name is taken and follows no link, and the
 * new name removed), and opened without being created, so nothing at a
 * session's name in a directory others may write can point it at another
 * file or hand it another user's data. A file whose other name is the new
 * name of its own session is one that make() has not finished (it is in
 * the middle, or its process stopped there): look() finishes it. With no
 * save path set, the files are in a directory of its own in the temporary
 * directory, 0700 and the server user's.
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

    /** As it was given until open(), and from then on with every link in it resolved. */
    private string $dir;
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
        $this->own = $dir === '';
        $this->dir = $this->own ? rtrim(sys_get_temp_dir(), '/') . '/cairo-sessions-' . self::uid() : rtrim($dir, '/');
    }

    /** The files are in a directory that this handler made for itself (no save path was set). */
    private readonly bool $own;

    /** The user the server runs as: the owner of a file it makes. */
    private static function uid(): int
    {
        static $uid = null;
        if ($uid === null) {
            $probe = tmpfile();
            $uid = $probe === false ? -1 : (int) fstat($probe)['uid'];
            $probe === false || fclose($probe);
        }
        return $uid;
    }

    /**
     * Whether lstat() $st is of a regular file (not a link) of the server's user, with
     * one name: another name of the same file (a hard link) is another file's to write.
     */
    private static function mine(array|false $st): bool
    {
        return self::ours($st) && $st['nlink'] === 1;
    }

    /** Whether lstat() $st is of a regular file of the server's user, whatever its names. */
    private static function ours(array|false $st): bool
    {
        return $st !== false && ($st['mode'] & 0170000) === 0100000 && $st['uid'] === self::uid();
    }

    /** Whether lstat()s $a and $b are of the same file. */
    private static function same(array|false $a, array|false $b): bool
    {
        return $a !== false && $b !== false && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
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
        // The directory of its own may have been made first by another user.
        // What PHP remembers of it is forgotten first: older PHP releases
        // keep the mode from before a chmod().
        $this->own && clearstatcache();
        $st = $this->own ? @lstat($this->dir) : null;
        if ($st !== null && ($st === false || ($st['mode'] & 0170000) !== 0040000 || $st['uid'] !== self::uid() || ($st['mode'] & 0077) !== 0)) {
            throw new \RuntimeException(sprintf('Session save path "%s" is not a directory of the server\'s user alone (0700): set framework.session.save_path', $this->dir));
        }
        // The one name of the directory from here on: tempnam() answers with
        // it (make() compares), and a save path that is relative or goes
        // through a link stays the same directory whatever changes later.
        $real = realpath($this->dir);
        if ($real === false) {
            throw new \RuntimeException(sprintf('Session save path "%s" cannot be read', $this->dir));
        }
        $this->dir = $real;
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
        return preg_match(self::ID, $sessionId) === 1 && self::mine($this->look($this->path($sessionId)));
    }

    /**
     * Writes the data again through the session's own file, as hold() checks it: touch()
     * would follow a link at its name, and make a file for a session that has none.
     */
    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        $st = $this->look($this->path($sessionId));
        if ($st === false) {
            return true;   // nothing stored: no file to keep
        }
        return self::mine($st) && $this->doWrite($sessionId, $data);
    }

    /**
     * Removes the sessions older than $maxlifetime, and the names that a make() which
     * stopped left behind (sess-new-...: tempnam()'s, sess-new_<id>: the new name).
     */
    public function gc(int $maxlifetime): int|false
    {
        $removed = 0;
        $before = time() - $maxlifetime;
        foreach (new \FilesystemIterator($this->dir, \FilesystemIterator::SKIP_DOTS) as $file) {
            $path = $file->getPathname();
            $name = $file->getFilename();
            if (str_starts_with($name, 'sess_')) {
                $st = $this->look($path);
                if (self::mine($st) && $st['mtime'] < $before && @unlink($path)) {
                    $removed++;
                }
            } elseif (str_starts_with($name, 'sess-new')) {
                clearstatcache();
                $st = @lstat($path);
                self::ours($st) && $st['mtime'] < $before && @unlink($path);
            }
        }
        return $removed;
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string
    {
        if (!self::mine($this->look($this->path($sessionId)))) {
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
        if (self::mine($this->look($path)) && !unlink($path)) {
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

    /** The name that make() gives the file of the session at $path before the session's own. */
    private static function pending(string $path): string
    {
        return dirname($path) . '/sess-new_' . substr(basename($path), 5);
    }

    /**
     * lstat() of the session's file at $path, once a make() that has not finished with it
     * is: the file then has two names, the session's and its new name (pending()), and
     * the new name is removed, as make() does next (make()'s own unlink() then finds
     * nothing). A file with any other second name is a hard link, which mine() refuses.
     */
    private function look(string $path): array|false
    {
        $pending = self::pending($path);
        while (true) {
            clearstatcache();
            $st = @lstat($path);
            if (!self::ours($st) || $st['nlink'] !== 2) {
                return $st;
            }
            $other = @lstat($pending);
            if (self::same($st, $other)) {
                @unlink($pending);
                clearstatcache();
                if (self::same($st, @lstat($pending))) {
                    return $st;   // cannot be removed: refused as it is
                }
                continue;
            }
            // Its new name may have been taken by another make() meanwhile: the file has
            // one name then. With the same two names as before, the other is not make()'s.
            clearstatcache();
            $again = @lstat($path);
            if (self::same($again, $st) && $again['nlink'] === 2) {
                return $again;
            }
        }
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
            $named = $this->look($path);
            if ($named === false) {
                $this->make($path);
                continue;
            }
            if (!self::mine($named)) {
                throw new \RuntimeException(sprintf('A session file in "%s" is a link or another user\'s: not used', $this->dir));
            }
            $file = @fopen($path, 'r+b');   // r+: nothing is made where the name points
            if ($file === false) {
                continue;   // removed meanwhile
            }
            if (!flock($file, LOCK_EX)) {
                fclose($file);
                throw new \RuntimeException('Session file cannot be locked');
            }
            $now = $this->look($path);
            if (self::mine($now) && self::same($now, fstat($file))) {
                $this->file = $file;
                $this->held = $id;
                return;
            }
            flock($file, LOCK_UN);
            fclose($file);
        }
        throw new \RuntimeException('Session file kept being replaced while it was opened');
    }

    /**
     * Makes the file at $path, 0600 from its first moment, unless its name is taken. Its
     * second name, while it has one, is its session's new name, so look() knows it.
     */
    private function make(string $path): void
    {
        $tmp = tempnam($this->dir, 'sess-new-');
        $pending = self::pending($path);
        if ($tmp === false || dirname($tmp) !== $this->dir || !@rename($tmp, $pending)) {
            $tmp === false || @unlink($tmp);
            throw new \RuntimeException(sprintf('Session file in "%s" cannot be made', $this->dir));
        }
        @link($pending, $path);   // fails where the name is taken: the loop looks at what is there
        @unlink($pending);
    }
}
