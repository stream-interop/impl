<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\ClosableStream;
use StreamInterop\Interface\ReadonlyStream;

/**
 * A fully readable (and seekable) file stream in readonly mode; it opens its
 * own copy of the original resource, and so affords closing it.
 */
class ReadonlyFileStream extends ReadableFileStream implements
    ClosableStream,
    ReadonlyStream
{
    /**
     * @param string|resource $resource A file name or URI, or an open
     * resource to copy from; it opens 'php://input' directly.
     */
    public function __construct(mixed $resource)
    {
        if (isset($this->resource)) {
            throw new StreamException("Cannot re-initialize a readonly stream.");
        }

        parent::__construct($this->openCopy($resource));
    }

    /**
     * Gives the clone its own copy of the resource, so that reading or
     * seeking one does not move the pointer of the other.
     */
    public function __clone()
    {
        if (! $this->isOpen()) {
            return;
        }

        $position = $this->tell();
        $eof = feof($this->resource);

        // the body has been read through, so a new handle can seek anywhere
        $this->resource = ($this->metadata['uri'] ?? '') === 'php://input'
            ? $this->openFile('php://input', 'rb')
            : $this->copyStream($this->resource);

        $this->restorePointer($this->resource, $position, $eof);
    }

    /**
     * @inheritdoc
     */
    public function close() : void
    {
        if ($this->isOpen()) {
            $this->closeOrThrow();
        }
    }

    /**
     * Routes every open through openResource(), as in 1.0, so that
     * extended classes can still override it.
     *
     * @return resource
     */
    protected function openFile(string $filename, string $mode) : mixed
    {
        return $this->openResource($filename, $mode);
    }

    /**
     * @return resource
     */
    protected function openResource(string $filename, string $mode) : mixed
    {
        return parent::openFile($filename, $mode);
    }
}
