<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper over in-memory contents that offers
 * only open, read, write, and eof: no seek, stat, or truncate. PHP still
 * reports such a stream as seekable, and warns when it is asked to seek,
 * stat, or truncate.
 */
class BareWrapper
{
    /**
     * @var array<string, string>
     */
    public static array $files = [];

    public static function register() : void
    {
        if (! in_array('bare', stream_get_wrappers(), true)) {
            stream_wrapper_register('bare', self::class);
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

        if (str_starts_with($mode, 'w')) {
            self::$files[$path] = '';
        }

        self::$files[$path] ??= '';
        return true;
    }

    public function stream_read(int $count) : string
    {
        $chunk = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_write(string $data) : int
    {
        $contents = self::$files[$this->path];

        $before = substr(
            str_pad($contents, $this->position, "\0"),
            0,
            $this->position,
        );

        $after = substr($contents, $this->position + strlen($data));
        self::$files[$this->path] = $before . $data . $after;
        $this->position += strlen($data);
        return strlen($data);
    }

    public function stream_eof() : bool
    {
        return $this->position >= strlen(self::$files[$this->path]);
    }
}
