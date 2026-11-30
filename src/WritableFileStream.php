<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\ResourceStream;
use StreamInterop\Interface\WritableStream;
use Stringable;

/**
 * A write-only file stream; does not afford reading or seeking.
 */
class WritableFileStream extends FileStream implements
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

        return $this->callOrThrow(
            fn () => fwrite($this->resource, $data),
            __FUNCTION__,
        );
    }
}
