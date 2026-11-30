<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper whose read fails the way PHP reports a
 * read of a bad file descriptor: a warning, and an empty string.
 */
class WarningReadWrapper
{
    /**
     * How many times a stream of this wrapper has been closed.
     */
    public static int $closes = 0;

    public static function register() : void
    {
        if (! in_array('warnread', stream_get_wrappers(), true)) {
            stream_wrapper_register('warnread', self::class);
        }
    }

    /**
     * @var resource
     */
    public mixed $context;

    private bool $read = false;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ) : bool
    {
        return true;
    }

    public function stream_read(int $count) : string
    {
        $this->read = true;
        trigger_error('simulated read failure', E_USER_WARNING);
        return '';
    }

    public function stream_eof() : bool
    {
        return $this->read;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat() : array
    {
        return [];
    }

    public function stream_close() : void
    {
        self::$closes ++;
    }
}
