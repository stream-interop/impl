<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper whose close warns, as fclose() does
 * when a filter cannot flush what it buffered.
 */
class WarningCloseWrapper
{
    public static function register() : void
    {
        if (! in_array('warnclose', stream_get_wrappers(), true)) {
            stream_wrapper_register('warnclose', self::class);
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
        return '';
    }

    public function stream_eof() : bool
    {
        return true;
    }

    public function stream_close() : void
    {
        trigger_error('simulated close failure', E_USER_WARNING);
    }
}
