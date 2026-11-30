<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use ReflectionClass;
use StreamInterop\Interface\ClosableStream;
use StreamInterop\Interface\StreamThrowable;
use Stringable;

/**
 * A lazy-ghost object for a write-only file stream; it opens the
 * encapsulated resource only on first use. It opens the file without
 * truncating it, and truncates it on the first write; it cannot be
 * serialized, since reopening would truncate it again.
 */
class WritableFile extends WritableFileStream implements ClosableStream
{
    private bool $truncated = false;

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

    /**
     * Truncates the file on the first write, as fopen(..., 'w') would, unless
     * something has already been written through the resource (as by a
     * clone).
     *
     * @inheritdoc
     */
    public function write(string|Stringable $data) : int
    {
        $this->assertIsOpen(__FUNCTION__);

        if (! $this->truncated) {
            if ($this->isTruncatable() && ftell($this->resource) === 0) {
                $this->truncate();
            }

            // set only after success, so a failed truncation is retried
            $this->truncated = true;
        }

        return parent::write($data);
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

    /**
     * fopen(..., 'w') truncates nothing behind a php:// target such as
     * php://stdout, so neither does a write.
     */
    protected function isTruncatable() : bool
    {
        return ! str_starts_with(strtolower($this->target()), 'php://');
    }

    /**
     * Does the target resolve to a descriptor (/dev/fd/N), as /dev/stdout
     * and a symlink to it do on macOS? On Linux they resolve to the file.
     */
    protected function isDescriptorPath() : bool
    {
        $path = preg_replace('#^file://#i', '', $this->target()) ?? '';
        $resolved = $path === '' ? false : realpath($path);

        return $resolved !== false
            && preg_match('#^/dev/fd/[0-9]+$#', $resolved) === 1;
    }

    /**
     * Truncates a descriptor path as fopen(..., 'w') would, by reopening it
     * in 'w' mode; where the path duplicates a descriptor (as on macOS), 'w'
     * truncates nothing, and ftruncate() would truncate the file behind it.
     */
    protected function reopenToTruncate() : bool
    {
        $resource = fopen($this->target(), 'wb');

        return $resource !== false && fclose($resource);
    }

    /**
     * The file name with any php://filter layers removed.
     */
    protected function target() : string
    {
        $target = $this->filename;

        while (str_starts_with(strtolower($target), 'php://filter/')) {
            // the target follows the first "/resource=", case-sensitively
            $at = strpos($target, '/resource=');

            if ($at === false) {
                break;
            }

            $target = substr($target, $at + 10);
        }

        return $target;
    }

    /**
     * Truncates the file as fopen(..., 'w') would.
     */
    protected function truncate() : void
    {
        if (stream_get_meta_data($this->resource)['stream_type'] === 'STDIO') {
            // 'w' truncates only a regular file, and on Linux ftruncate()
            // fails on a device such as /dev/null
            $stat = $this->silencedCall(fn () => fstat($this->resource))[0];

            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                return;
            }
        }

        [$truncated, $error,] = $this->isDescriptorPath()
            ? $this->silencedCall(fn () => $this->reopenToTruncate())
            : $this->silencedCall(fn () => ftruncate($this->resource, 0));

        if ($truncated !== true) {
            throw new StreamException(
                "Call to write() failed; could not truncate"
                    . $this->reason($error),
            );
        }
    }

    protected function isUninitialized() : bool
    {
        return (new ReflectionClass($this))->isUninitializedLazyObject($this);
    }

    protected function openResource() : void
    {
        $this->setResource($this->openFile($this->filename, 'cb'));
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
