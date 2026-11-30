<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\ReadableStream;

/**
 * A forward-only readable stream to consume the resource without seeking or
 * writing; good for pipes, sockets, and remote streams.
 */
class ConsumableFileStream extends FileStream implements ReadableStream
{
    /**
     * The most that read() asks fread() for at once.
     */
    protected const int CHUNK = 1048576;

    protected function setResource(mixed $resource) : void
    {
        parent::setResource($resource);
        $this->assertReadable();
    }

    /**
     * @inheritdoc
     */
    public function eof() : bool
    {
        $this->assertIsOpen(__FUNCTION__);
        return feof($this->resource);
    }

    /**
     * @inheritdoc
     */
    public function getContents() : string
    {
        $this->assertIsOpen(__FUNCTION__);

        return $this->contentsOrThrow(null, __FUNCTION__);
    }

    /**
     * @inheritdoc
     * @param int $length Any int at runtime; checked below.
     */
    public function read(int $length) : string
    {
        $this->assertIsOpen(__FUNCTION__);

        if ($length < 1) {
            throw new StreamException(
                "Call to read() failed; length must be 1 or more, got {$length}.",
            );
        }

        // fread() allocates $length up front, and stream_get_contents() does
        // not; but stream_get_contents() can block on a pipe, a socket, or a
        // userland wrapper, and below 32 KiB it misses bytes added after
        // end-of-file
        $meta = stream_get_meta_data($this->resource);

        $seekable = $meta['seekable'] && $meta['stream_type'] !== 'user-space';
        $huge = $seekable && $length > self::CHUNK;

        return $this->callOrThrow(
            fn ()
                => $huge
                    ? stream_get_contents($this->resource, $length)
                    : fread($this->resource, min($length, self::CHUNK)),
            __FUNCTION__,
        );
    }
}
