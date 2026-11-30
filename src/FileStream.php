<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use Error;
use StreamInterop\Interface\SizableStream;
use StreamInterop\Interface\StreamTypeAliases;
use ValueError;

/**
 * Basic functionality for file resources; state-reporting only (no reading,
 * seeking, or writing) with support methods for extended classes.
 *
 * @phpstan-import-type stat_array from StreamTypeAliases
 */
class FileStream implements SizableStream
{
    /**
     * How much of php://input to read at a time.
     */
    protected const int INPUT_CHUNK = 65536;

    /**
     * @inheritdoc
     */
    public array $metadata {
        get {
            return $this->isOpen() ? stream_get_meta_data($this->resource) : [];
        }
    }

    /**
     * @var resource
     */
    protected mixed $resource;

    /**
     * @param resource $resource
     */
    public function __construct(mixed $resource)
    {
        $this->setResource($resource);
    }

    /**
     * PHP would serialize the resource as the integer 0.
     *
     * @return array<string, mixed>
     */
    public function __serialize() : array
    {
        throw new StreamException(
            "Cannot serialize a stream that encapsulates a resource.",
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data) : void
    {
        throw new StreamException(
            "Cannot unserialize a stream that encapsulates a resource.",
        );
    }

    /**
     * @inheritdoc
     */
    public function getSize() : ?int
    {
        if (! $this->isOpen()) {
            return null;
        }

        /** @var false|stat_array $stat */
        $stat = $this->silencedCall(fn () => fstat($this->resource))[0];

        if ($stat === false) {
            return null;
        }

        // only a regular file, or a stream with no file type, has a size
        $type = $stat['mode'] & 0170000;

        if ($type !== 0 && $type !== 0100000) {
            return null;
        }

        // a userland wrapper can report a negative size

        /** @var int $size */
        $size = $stat['size'];

        return $size < 0 ? null : $size;
    }

    /**
     * @inheritdoc
     */
    public function isClosed() : bool
    {
        return strtolower(get_resource_type($this->resource)) === 'unknown';
    }

    /**
     * @inheritdoc
     */
    public function isOpen() : bool
    {
        return strtolower(get_resource_type($this->resource)) === 'stream';
    }

    protected function setResource(mixed $resource) : void
    {
        $type = get_debug_type($resource);

        if (! is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new StreamException("Expected resource (stream), got {$type}.");
        }

        // directory handles report 'glob', or a stream_type ending in 'dir'
        $streamType = stream_get_meta_data($resource)['stream_type'];

        if ($streamType === 'glob' || str_ends_with($streamType, 'dir')) {
            throw new StreamException(
                "Expected resource (stream), got directory handle.",
            );
        }

        $this->resource = $resource;
    }

    protected function assertIsOpen(string $function) : void
    {
        if (! $this->isOpen()) {
            throw new StreamException(
                "Call to {$function}() failed; stream resource is not open.",
            );
        }
    }

    protected function intOrThrow(
        bool|int $result,
        string $function,
        false|int $failure = false,
    ) : int
    {
        if ($result === $failure) {
            throw new StreamException("Call to {$function}() failed.");
        }

        /** @var int */
        return $result;
    }

    protected function stringOrThrow(
        false|string $result,
        string $function,
    ) : string
    {
        if ($result === false) {
            throw new StreamException("Call to {$function}() failed.");
        }

        /** @var string */
        return $result;
    }

    protected function voidOrThrow(
        mixed $result,
        string $function,
        false|int $failure = false,
    ) : void
    {
        if ($result === $failure) {
            throw new StreamException("Call to {$function}() failed.");
        }
    }

    /**
     * Closes the resource with warnings silenced, and throws a
     * StreamException if fclose() fails or warns. A warning (as from a write
     * filter that cannot flush) still leaves the resource closed.
     */
    protected function closeOrThrow() : void
    {
        [$closed, $error] = $this->silencedCall(fn () => fclose($this->resource));

        if ($closed !== true || $error !== null) {
            throw new StreamException(
                "Call to close() failed" . $this->reason($error),
            );
        }
    }

    protected function assertReadable() : void
    {
        // PHP judges the mode by its first character, or a '+'
        $mode = stream_get_meta_data($this->resource)['mode'];
        $readable = str_starts_with($mode, 'r') || str_contains($mode, '+');

        if (! $readable) {
            throw new StreamException("Resource is not readable.");
        }
    }

    protected function assertSeekable() : void
    {
        $seekable = stream_get_meta_data($this->resource)['seekable'];

        if (! $seekable) {
            throw new StreamException("Resource is not seekable.");
        }
    }

    protected function assertWritable() : void
    {
        // PHP judges the mode by its first character, or a '+'
        $mode = stream_get_meta_data($this->resource)['mode'];

        $writable = in_array(substr($mode, 0, 1), ['w', 'a', 'x', 'c'], true)
            || str_contains($mode, '+');

        if (! $writable) {
            throw new StreamException("Resource is not writable.");
        }
    }

    /**
     * Reads for the StringableStream methods, and restores the pointer and
     * the end-of-file state.
     */
    protected function readIdempotent(
        string $function,
        int $offset,
        ?int $length,
    ) : string
    {
        $this->assertIsOpen($function);

        if ($length !== null && $length < 0) {
            throw new StreamException(
                "Call to {$function}() failed; length must be null or 0 or more, got {$length}.",
            );
        }

        $initial = $this->intOrThrow(ftell($this->resource), $function);

        // an overflowing fseek() can leave php://memory at a negative position
        if ($initial < 0) {
            throw new StreamException(
                "Call to {$function}() failed; the pointer position is {$initial}.",
            );
        }

        $eof = feof($this->resource);

        try {
            $whence = $offset < 0 ? SEEK_END : SEEK_SET;

            $sought = $this->silencedCall(
                fn () => fseek($this->resource, $offset, $whence),
            )[0];

            if ($sought !== 0) {
                throw new StreamException(
                    "Call to {$function}() failed; cannot seek to offset {$offset}.",
                );
            }

            $contents = $this->contentsOrThrow($length, $function);
        } finally {
            $restored = $this->silencedCall(
                fn () => $this->restorePointer($this->resource, $initial, $eof),
            )[0];
        }

        if ($restored !== true) {
            throw new StreamException(
                "Call to {$function}() failed; could not restore the pointer to {$initial}.",
            );
        }

        return $contents;
    }

    /**
     * Is the pointer below zero, as after an overflowing fseek() on
     * php://memory?
     */
    protected function isPointerNegative() : bool
    {
        $position = ftell($this->resource);

        return is_int($position) && $position < 0;
    }

    /**
     * Opens a file or URI, and throws a StreamException on failure.
     *
     * @return resource
     */
    protected function openFile(string $filename, string $mode) : mixed
    {
        try {
            [
                $resource,
                $error,
            ] = $this->silencedCall(fn () => fopen($filename, $mode));
        } catch (Error $e) {
            // php://filter without "/resource=" throws a plain Error; a
            // subclass such as TypeError is rethrown
            if ($e::class !== Error::class) {
                throw $e;
            }

            [$resource, $error] = [false, $e->getMessage()];
        }

        if (! is_resource($resource)) {
            $name = $filename === '' ? '""' : $filename;
            $reason = $error === null ? '' : ": {$error}";

            throw new StreamException(
                "Could not open {$mode} resource for {$name}{$reason}",
            );
        }

        return $resource;
    }

    /**
     * Calls a read or write function with warnings silenced, and throws a
     * StreamException if it returns false, or returns nothing with a warning.
     *
     * @template T of int|string
     * @param callable() : (T|false) $call
     * @return T
     */
    protected function callOrThrow(callable $call, string $function) : int|string
    {
        [$result, $error] = $this->silencedCall($call);

        if ($result === false || ($result === '' && $error !== null)) {
            throw new StreamException(
                "Call to {$function}() failed" . $this->reason($error),
            );
        }

        return $result;
    }

    /**
     * Calls stream_get_contents() with warnings silenced, and throws a
     * StreamException if it fails. An empty result with a warning fails only
     * if a 1-byte fread() also fails, since stream_get_contents() also warns
     * when it cannot stat a userland wrapper; a byte from that fread() starts
     * the result.
     */
    protected function contentsOrThrow(?int $length, string $function) : string
    {
        $taken = '';

        while (true) {
            [
                $contents,
                $error,
            ] = $this->silencedCall(
                fn () => stream_get_contents($this->resource, $length),
            );

            if ($contents !== '' || $error === null || $length === 0) {
                break;
            }

            [$probe, $probeError,] = $this->silencedCall(
                fn () => fread($this->resource, 1),
            );

            if ($probe === false || $probeError !== null) {
                break;
            }

            if ($probe === '') {
                return $taken;
            }

            // not a failure; keep the byte and read on
            $taken .= $probe;

            if ($length !== null && -- $length === 0) {
                return $taken;
            }
        }

        if ($contents === false || ($contents === '' && $error !== null)) {
            throw new StreamException(
                "Call to {$function}() failed" . $this->reason($error),
            );
        }

        /** @var string $contents */
        return $taken . $contents;
    }

    /**
     * Calls a function with PHP warnings and notices silenced, so that no
     * error handler turns one into an exception other than a
     * StreamException. Returns the call's result and the first message
     * silenced (or a ValueError's message), for the caller to add to its own
     * exception.
     *
     * @template T
     * @param callable() : T $call
     * @return array{T|false, ?string}
     */
    protected function silencedCall(callable $call) : array
    {
        $error = null;

        set_error_handler(
            function (
                int $errno,
                string $errstr,
            ) use (&$error) : bool {
                $error ??= $errstr;

                return true;
            },
        );

        try {
            return [$call(), $error];
        } catch (ValueError $e) {
            return [false, $e->getMessage()];
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Returns the end of an exception message: the silenced message, if
     * any, or a period.
     */
    protected function reason(?string $error) : string
    {
        return $error === null ? '.' : "; {$error}";
    }

    /**
     * Opens php://input directly, or a private php://memory copy of any
     * other file, URI, or resource; for readonly and immutable streams.
     *
     * @return resource
     */
    protected function openCopy(mixed $source) : mixed
    {
        if ($source === 'php://input') {
            return $this->openInput();
        }

        if (is_string($source)) {
            $origin = $this->openFile($source, 'rb');

            try {
                return $this->copyStream($origin);
            } finally {
                // the source was only read, so its close warning is dropped
                $this->silencedCall(fn () => fclose($origin));
            }
        }

        if (is_resource($source) && get_resource_type($source) === 'stream') {
            return $this->copyStream($source);
        }

        $type = get_debug_type($source);

        throw new StreamException(
            "Expected resource (stream) or string, got {$type}.",
        );
    }

    /**
     * Opens php://input and reads the whole request body once; where PHP
     * reads the body on demand (as for PUT or PATCH), seeking fails until
     * then.
     *
     * @return resource
     */
    protected function openInput() : mixed
    {
        $input = $this->openFile('php://input', 'rb');

        do {
            [
                $chunk,
                $error,
            ] = $this->silencedCall(fn () => fread($input, self::INPUT_CHUNK));

            if ($chunk === false || $error !== null) {
                fclose($input);

                throw new StreamException(
                    "Could not read php://input" . $this->reason($error),
                );
            }
        } while ($chunk !== '' && ! feof($input));

        if ($this->silencedCall(fn () => rewind($input))[0] !== true) {
            fclose($input);

            throw new StreamException("Could not rewind php://input.");
        }

        return $input;
    }

    /**
     * Copies a resource into a new php://memory resource: all of a seekable
     * origin, restoring its pointer, or the rest of any other.
     *
     * @param resource $origin
     * @return resource
     */
    protected function copyStream(mixed $origin) : mixed
    {
        $copy = $this->openFile('php://memory', 'w+b');

        $position = stream_get_meta_data($origin)['seekable']
            ? ftell($origin)
            : false;

        $eof = feof($origin);

        // if a rewind fails (as on a userland wrapper), copy from the pointer
        if (
            $position !== false
            && $this->silencedCall(fn () => rewind($origin))[0] !== true
        ) {
            $position = false;
        }

        [$copied, $error] = $this->silencedCall(
            fn () => stream_copy_to_stream($origin, $copy),
        );

        if ($position !== false) {
            $this->silencedCall(
                fn () => $this->restorePointer($origin, $position, $eof),
            );
        }

        if ($copied === false || $error !== null) {
            $reason = $error === null ? '' : ": {$error}";
            throw new StreamException("Could not copy resource{$reason}");
        }

        rewind($copy);
        return $copy;
    }

    /**
     * Moves the pointer of a resource to a position, and restores its
     * end-of-file state, which fseek() clears.
     *
     * @param resource $resource
     * @return bool Whether the pointer is back at the position.
     */
    protected function restorePointer(
        mixed $resource,
        int $position,
        bool $eof,
    ) : bool
    {
        if (fseek($resource, $position) !== 0) {
            return false;
        }

        if ($eof && fread($resource, 1) !== '') {
            // the read found a byte, so seek back to the position
            return fseek($resource, $position) === 0;
        }

        return true;
    }
}
