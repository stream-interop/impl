<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper over a socket, with no seek: it hands
 * back what the socket has, and counts the times it was asked to read
 * when the socket had nothing, which a real read would block on.
 */
class SocketWrapper
{
    /**
     * @var resource|null
     */
    public static mixed $socket = null;

    public static int $wouldBlock = 0;

    public static function register() : void
    {
        if (! in_array('sock', stream_get_wrappers(), true)) {
            stream_wrapper_register('sock', self::class);
        }
    }

    /**
     * @var resource
     */
    public mixed $context;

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
        assert(is_resource(self::$socket));
        $read = [self::$socket];
        $write = null;
        $except = null;

        if (stream_select($read, $write, $except, 0) === 0) {
            self::$wouldBlock ++;
            return '';
        }

        $data = fread(self::$socket, max(1, $count));
        return $data === false ? '' : $data;
    }

    public function stream_eof() : bool
    {
        return false;
    }
}
