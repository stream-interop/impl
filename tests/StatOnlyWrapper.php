<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

/**
 * A test-only userland stream wrapper whose stream_stat() reports a size but
 * no file type, as many userland wrappers do.
 */
class StatOnlyWrapper
{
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

    /**
     * @return array{size: int}
     */
    public function stream_stat() : array
    {
        return ['size' => 3];
    }
}
