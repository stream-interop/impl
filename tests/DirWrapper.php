<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper that opens directory handles, whose
 * stream_type is 'user-space-dir'.
 */
class DirWrapper
{
    public static function register() : void
    {
        if (! in_array('dirwrap', stream_get_wrappers(), true)) {
            stream_wrapper_register('dirwrap', self::class);
        }
    }

    /**
     * @var resource
     */
    public mixed $context;

    public function dir_opendir(string $path, int $options) : bool
    {
        return true;
    }

    public function dir_readdir() : false|string
    {
        return false;
    }

    public function dir_rewinddir() : bool
    {
        return true;
    }

    public function dir_closedir() : bool
    {
        return true;
    }
}
