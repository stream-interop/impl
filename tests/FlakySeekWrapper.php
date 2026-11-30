<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper over in-memory contents whose
 * stream_seek() fails once a set number of seeks has been made, as when a
 * stream cannot return to where it was.
 */
class FlakySeekWrapper
{
    /**
     * @var array<string, string>
     */
    public static array $files = [];

    /**
     * The number of seeks that succeed before the rest fail.
     */
    public static int $seeksAllowed = PHP_INT_MAX;

    public static function register() : void
    {
        if (! in_array('flakyseek', stream_get_wrappers(), true)) {
            stream_wrapper_register('flakyseek', self::class);
        }
    }

    /**
     * @var resource
     */
    public mixed $context;

    private string $path = '';

    private int $position = 0;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ) : bool
    {
        $this->path = $path;
        self::$files[$path] ??= '';
        return true;
    }

    public function stream_read(int $count) : string
    {
        $chunk = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_eof() : bool
    {
        return $this->position >= strlen(self::$files[$this->path]);
    }

    public function stream_tell() : int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence) : bool
    {
        if (self::$seeksAllowed < 1) {
            return false;
        }

        self::$seeksAllowed --;

        $position = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen(self::$files[$this->path]) + $offset,
            default => -1,
        };

        if ($position < 0) {
            return false;
        }

        $this->position = $position;
        return true;
    }
}
