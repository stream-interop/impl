<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use PHPUnit\Framework\Attributes\TestWith;
use StreamInterop\Interface\StreamThrowable;

class WritableFileStreamTest extends TestCase
{
    public function newWritableFileStream() : WritableFileStream
    {
        $resource = fopen('php://memory', 'w+');
        assert(is_resource($resource));
        return new WritableFileStream($resource);
    }

    public function testNotWritable() : void
    {
        $resource = fopen($this->fakeFile(), 'r');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not writable.');
        $stream = new WritableFileStream($resource);
    }

    #[TestWith(['a', 'helloX'])]
    #[TestWith(['c', 'Xello'])]
    #[TestWith(['x', 'X'])]
    #[TestWith(['w', 'X'])]
    public function testWritableModes(string $mode, string $expect) : void
    {
        $file = $this->tmpFile();

        if ($mode === 'x') {
            unlink($file);
        } else {
            file_put_contents($file, 'hello');
        }

        $resource = fopen($file, $mode);
        assert(is_resource($resource));
        $stream = new WritableFileStream($resource);
        $this->assertSame(1, $stream->write('X'));
        fclose($resource);
        $this->assertSame($expect, file_get_contents($file));
    }

    public function testModeRwIsNotWritable() : void
    {
        // 'rw' opens read-only, though it contains a 'w'
        $resource = fopen($this->tmpFile(), 'rw');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not writable.');
        $stream = new WritableFileStream($resource);
    }

    public function testWriteToBrokenPipeUnderStrictErrorHandler() : void
    {
        // fwrite() reports this failure with a notice as well as false
        $pair = @stream_socket_pair(
            STREAM_PF_UNIX,
            STREAM_SOCK_STREAM,
            STREAM_IPPROTO_IP,
        );

        if (! is_array($pair)) {
            $this->markTestSkipped(
                'This platform has no Unix-domain socket pairs.',
            );
        }

        [$peer, $resource] = $pair;
        fclose($peer);
        $stream = new WritableFileStream($resource);

        set_error_handler(
            function (int $errno, string $errstr) : never {
                throw new \ErrorException($errstr, 0, $errno);
            },
        );

        try {
            $stream->write('x');
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString('Broken pipe', $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testWrite() : void
    {
        $stream = $this->newWritableFileStream();
        $expect = 'The quick brown fox';
        $stream->write($expect);
        rewind($stream->resource);
        $actual = stream_get_contents($stream->resource);
        $this->assertSame($expect, $actual);
    }

    public function testIsOpen() : void
    {
        $stream = $this->newWritableFileStream();
        $this->assertTrue($stream->isOpen());
        fclose($stream->resource);
        $this->assertFalse($stream->isOpen());
    }

    public function testIsClosed() : void
    {
        $stream = $this->newWritableFileStream();
        $this->assertFalse($stream->isClosed());
        fclose($stream->resource);
        $this->assertTrue($stream->isClosed());
    }

    public function testSecondConstructCallIsRefused() : void
    {
        $first = fopen('php://memory', 'w+');
        $second = fopen('php://memory', 'w+');
        assert(is_resource($first) && is_resource($second));
        $stream = new WritableFileStream($first);

        try {
            $stream->__construct($second);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame(
                'Cannot re-initialize a stream that exposes its resource.',
                $e->getMessage(),
            );
        }

        $this->assertSame($first, $stream->resource);
    }
}
