<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper, like a non-blocking source with no
 * stream_stat(): the first read finds nothing yet, and the next finds the
 * contents. stream_get_contents() stops at the empty read, and warns that it
 * cannot stat; a plain fread() then gets the contents.
 */
class LateReadWrapper
{
    /**
     * @var array<string, string>
     */
    public static array $files = [];

    public static function register() : void
    {
        if (! in_array('lateread', stream_get_wrappers(), true)) {
            stream_wrapper_register('lateread', self::class);
        }
    }

    /**
     * @var resource
     */
    public mixed $context;

    private string $path = '';

    private int $position = 0;

    private int $reads = 0;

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
        $this->reads ++;

        if ($this->reads === 1) {
            return '';
        }

        $chunk = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_eof() : bool
    {
        return $this->reads > 1
            && $this->position >= strlen(self::$files[$this->path]);
    }
}
