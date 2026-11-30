<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\ResourceStream;
use StreamInterop\Interface\WritableStream;
use Stringable;

/**
 * A read+write file stream that affords seeking and stringability.
 */
class ReadWriteFileStream extends ReadableFileStream implements
    ResourceStream,
    WritableStream
{
    /**
     * @var resource
     */
    public protected(set) mixed $resource;

    /**
     * @param resource $resource
     */
    public function __construct(mixed $resource)
    {
        if (isset($this->resource)) {
            throw new StreamException(
                "Cannot re-initialize a stream that exposes its resource.",
            );
        }

        parent::__construct($resource);
    }

    protected function setResource(mixed $resource) : void
    {
        parent::setResource($resource);
        $this->assertWritable();
    }

    /**
     * @inheritdoc
     */
    public function write(string|Stringable $data) : int
    {
        $this->assertIsOpen(__FUNCTION__);

        $data = (string) $data;

        $written = $this->callOrThrow(
            fn () => fwrite($this->resource, $data),
            __FUNCTION__,
        );

        // after an append-mode write PHP still reports the old position, so
        // seek to the end, where the write went, and keep the end-of-file state
        if (
            $written > 0
            && str_starts_with(stream_get_meta_data($this->resource)['mode'], 'a')
        ) {
            $eof = feof($this->resource);

            $this->silencedCall(
                function () use ($eof) : bool {
                    if (fseek($this->resource, 0, SEEK_END) !== 0) {
                        return false;
                    }

                    $end = ftell($this->resource);

                    return $end !== false
                        && $this->restorePointer($this->resource, $end, $eof);
                },
            );
        }

        return $written;
    }
}
