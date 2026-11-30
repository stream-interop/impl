<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\ImmutableStream;

/**
 * An immutable file stream: a private copy of the original resource that
 * affords only idempotent reading and getting its size.
 */
final class ImmutableFileStream extends FileStream implements ImmutableStream
{
    /**
     * @param string|resource $resource A file name or URI, or an open
     * resource to copy from; it opens 'php://input' directly.
     */
    public function __construct(mixed $resource)
    {
        if (isset($this->resource)) {
            throw new StreamException("Cannot re-initialize an immutable stream.");
        }

        parent::__construct($this->openCopy($resource));
    }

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
        $this->assertReadable();
        $this->assertSeekable();
    }

    /**
     * @inheritdoc
     */
    public function subString(int $offset, ?int $length = null) : string
    {
        return $this->readIdempotent(__FUNCTION__, $offset, $length);
    }
}
