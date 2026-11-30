<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\ClosableStream;
use StreamInterop\Interface\ReadableStream;
use StreamInterop\Interface\SeekableStream;
use StreamInterop\Interface\SizableStream;
use StreamInterop\Interface\StringableStream;
use StreamInterop\Interface\WritableStream;
use Stringable;

/**
 * A read+seek+write stream backed by a string of data instead of a resource;
 * it behaves as if it encapsulates a php://memory resource.
 */
final class StringStream implements
    ClosableStream,
    ReadableStream,
    SeekableStream,
    SizableStream,
    StringableStream,
    WritableStream
{
    /**
     * @inheritdoc
     */
    public array $metadata {
        get {
            if ($this->closed) {
                return [];
            }

            return [
                'timed_out' => false,
                'blocked' => true,
                'eof' => $this->eof,
                'wrapper_type' => '',
                'stream_type' => 'MEMORY',
                'mode' => 'w+b',
                'unread_bytes' => 0,
                'seekable' => true,
                'wrapper_data' => null,
            ];
        }
    }

    private int $position = 0;

    private bool $eof = false;

    private bool $closed = false;

    public function __construct(private string $data = '')
    {
    }

    /**
     * @inheritdoc
     */
    public function __toString() : string
    {
        $this->assertIsOpen(__FUNCTION__);
        return $this->data;
    }

    /**
     * @inheritdoc
     */
    public function close() : void
    {
        $this->closed = true;
        $this->data = '';
        $this->position = 0;
        $this->eof = false;
    }

    /**
     * @inheritdoc
     */
    public function isOpen() : bool
    {
        return ! $this->closed;
    }

    /**
     * @inheritdoc
     */
    public function isClosed() : bool
    {
        return $this->closed;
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

        $buffer = substr($this->data, $this->position, $length);
        $this->position += strlen($buffer);

        // as with fread(), end-of-file is reached only by reading past the end
        if (strlen($buffer) < $length) {
            $this->eof = true;
        }

        return $buffer;
    }

    /**
     * @inheritdoc
     */
    public function getContents() : string
    {
        $this->assertIsOpen(__FUNCTION__);
        $buffer = substr($this->data, $this->position);
        $this->position += strlen($buffer);
        $this->eof = true;
        return $buffer;
    }

    /**
     * @inheritdoc
     */
    public function eof() : bool
    {
        $this->assertIsOpen(__FUNCTION__);
        return $this->eof;
    }

    /**
     * @inheritdoc
     */
    public function write(string|Stringable $data) : int
    {
        $this->assertIsOpen(__FUNCTION__);
        $data = (string) $data;
        $length = strlen($data);

        if ($length === 0) {
            return 0;
        }

        $gap = $this->position - strlen($this->data);

        // as with php://memory, writing past the end fills the gap with nulls
        if ($gap > 0) {
            $this->data .= str_repeat("\0", $gap);
        }

        $this->data = substr_replace($this->data, $data, $this->position, $length);
        $this->position += $length;
        return $length;
    }

    /**
     * @inheritdoc
     */
    public function getSize() : ?int
    {
        return $this->closed ? null : strlen($this->data);
    }

    /**
     * @inheritdoc
     * @param int $whence Any int at runtime; checked below.
     */
    public function seek(int $offset, int $whence = SEEK_SET) : void
    {
        $this->assertIsOpen(__FUNCTION__);

        $base = match ($whence) {
            SEEK_SET => 0,
            SEEK_CUR => $this->position,
            SEEK_END => strlen($this->data),

            default
                => throw new StreamException(
                    "Call to seek() failed; whence must be SEEK_SET, SEEK_CUR, or SEEK_END, got {$whence}.",
                ),
        };

        $overflow = $offset > 0 && $base > PHP_INT_MAX - $offset;

        // as in php://memory, SEEK_CUR stops at PHP_INT_MAX and SEEK_END fails
        if ($overflow && $whence === SEEK_CUR) {
            $position = PHP_INT_MAX;
        } elseif ($overflow || $base + $offset < 0) {
            throw new StreamException("Call to seek() failed.");
        } else {
            $position = $base + $offset;
        }

        $this->position = $position;
        $this->eof = false;
    }

    /**
     * @inheritdoc
     */
    public function tell() : int
    {
        $this->assertIsOpen(__FUNCTION__);
        return $this->position;
    }

    /**
     * @inheritdoc
     */
    public function rewind() : void
    {
        $this->assertIsOpen(__FUNCTION__);
        $this->position = 0;
        $this->eof = false;
    }

    /**
     * @inheritdoc
     * @param ?int $length Any int at runtime; checked below.
     */
    public function subString(int $offset, ?int $length = null) : string
    {
        $this->assertIsOpen(__FUNCTION__);

        if ($length !== null && $length < 0) {
            throw new StreamException(
                "Call to subString() failed; length must be null or 0 or more, got {$length}.",
            );
        }

        $start = $offset < 0 ? strlen($this->data) + $offset : $offset;

        if ($start < 0) {
            throw new StreamException(
                "Call to subString() failed; cannot seek to offset {$offset}.",
            );
        }

        return substr($this->data, $start, $length);
    }

    private function assertIsOpen(string $function) : void
    {
        if ($this->closed) {
            throw new StreamException(
                "Call to {$function}() failed; stream is closed.",
            );
        }
    }
}
