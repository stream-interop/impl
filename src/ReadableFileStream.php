<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\SeekableStream;
use StreamInterop\Interface\StringableStream;

/**
 * A fully readable (and seekable) file stream.
 */
class ReadableFileStream extends ConsumableFileStream implements
    SeekableStream,
    StringableStream
{
    /**
     * @inheritdoc
     */
    public function __toString() : string
    {
        return $this->readIdempotent(__FUNCTION__, 0, null);
    }

    protected function setResource(mixed $resource) : void
    {
        parent::setResource($resource);
        $this->assertSeekable();
    }

    /**
     * @inheritdoc
     */
    public function subString(int $offset, ?int $length = null) : string
    {
        return $this->readIdempotent(__FUNCTION__, $offset, $length);
    }

    /**
     * @inheritdoc
     */
    public function rewind() : void
    {
        $this->assertIsOpen(__FUNCTION__);

        $this->voidOrThrow(
            $this->silencedCall(fn () => rewind($this->resource))[0],
            __FUNCTION__,
        );
    }

    /**
     * @inheritdoc
     * @param int $whence Any int at runtime; checked below.
     */
    public function seek(int $offset, int $whence = SEEK_SET) : void
    {
        $this->assertIsOpen(__FUNCTION__);

        if (! in_array($whence, [SEEK_SET, SEEK_CUR, SEEK_END], true)) {
            throw new StreamException(
                "Call to seek() failed; whence must be SEEK_SET, SEEK_CUR, or SEEK_END, got {$whence}.",
            );
        }

        $initial = ftell($this->resource);
        $eof = feof($this->resource);

        $sought = $this->silencedCall(
            fn () => fseek($this->resource, $offset, $whence),
        )[0];

        if ($sought !== 0 || $this->isPointerNegative()) {
            // a failed or overflowing fseek() can leave the pointer elsewhere
            if ($initial !== false) {
                $this->silencedCall(
                    fn () => $this->restorePointer($this->resource, $initial, $eof),
                );
            }

            throw new StreamException("Call to seek() failed.");
        }
    }

    /**
     * @inheritdoc
     */
    public function tell() : int
    {
        $this->assertIsOpen(__FUNCTION__);

        return $this->intOrThrow(ftell($this->resource), __FUNCTION__);
    }
}
