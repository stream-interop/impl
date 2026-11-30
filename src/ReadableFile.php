<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use ReflectionClass;
use StreamInterop\Interface\ClosableStream;
use StreamInterop\Interface\StreamThrowable;

/**
 * A lazy-ghost object for a fully-readable file stream; it opens the
 * encapsulated resource only on first use. It serializes to its file name,
 * and reopens the file on first use after unserializing.
 */
class ReadableFile extends ReadableFileStream implements ClosableStream
{
    /**
     * @param non-empty-string $filename
     */
    public function __construct(public readonly string $filename)
    {
        $ref = new ReflectionClass($this);

        $ref->resetAsLazyGhost(
            $this,
            $this->openResource(...),
            ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE
                | ReflectionClass::SKIP_DESTRUCTOR,
        );

        $ref->getProperty('filename')->skipLazyInitialization($this);
        $ref->getProperty('filename')->setValue($this, $filename);
    }

    /**
     * @return array{filename: non-empty-string, closed: bool}
     */
    public function __serialize() : array
    {
        return [
            'filename' => $this->filename,
            'closed' => ! $this->isUninitialized() && parent::isClosed(),
        ];
    }

    /**
     * Restores the object as a new lazy ghost on the same file name, closed
     * if it was closed.
     *
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data) : void
    {
        $filename = $data['filename'] ?? null;

        if (! is_string($filename) || $filename === '') {
            throw new StreamException("Cannot unserialize without a filename.");
        }

        $this->__construct($filename);

        if (($data['closed'] ?? false) === true) {
            $this->closeBeforeOpening();
        }
    }

    /**
     * @inheritdoc
     */
    public function close() : void
    {
        if ($this->isUninitialized()) {
            $this->closeBeforeOpening();
            return;
        }

        if ($this->isOpen()) {
            $this->closeOrThrow();
        }
    }

    /**
     * Opens the file if needed; if it cannot be opened, it is neither open
     * nor closed.
     *
     * @inheritdoc
     */
    public function isClosed() : bool
    {
        return $this->tryInitialize() && parent::isClosed();
    }

    /**
     * Opens the file if needed; if it cannot be opened, it is neither open
     * nor closed.
     *
     * @inheritdoc
     */
    public function isOpen() : bool
    {
        return $this->tryInitialize() && parent::isOpen();
    }

    /**
     * Opens the file if needed; if it cannot be opened, its size is
     * indeterminate.
     *
     * @inheritdoc
     */
    public function getSize() : ?int
    {
        return $this->tryInitialize() ? parent::getSize() : null;
    }

    protected function assertIsOpen(string $function) : void
    {
        (new ReflectionClass($this))->initializeLazyObject($this);
        parent::assertIsOpen($function);
    }

    /**
     * Marks the lazy ghost as initialized with a closed resource, without
     * opening the file.
     */
    protected function closeBeforeOpening() : void
    {
        (new ReflectionClass($this))->markLazyObjectAsInitialized($this);
        $resource = $this->openFile('php://memory', 'rb');
        fclose($resource);
        $this->resource = $resource;
    }

    protected function isUninitialized() : bool
    {
        return (new ReflectionClass($this))->isUninitializedLazyObject($this);
    }

    protected function openResource() : void
    {
        $this->setResource(
            $this->filename === 'php://input'
                ? $this->openInput()
                : $this->openFile($this->filename, 'rb'),
        );
    }

    protected function tryInitialize() : bool
    {
        try {
            (new ReflectionClass($this))->initializeLazyObject($this);
            return true;
        } catch (StreamThrowable) {
            return false;
        }
    }
}
