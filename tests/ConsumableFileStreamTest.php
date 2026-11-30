<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use PHPUnit\Framework\Attributes\TestWith;
use StreamInterop\Interface\StreamThrowable;

class ConsumableFileStreamTest extends TestCase
{
    /**
     * @var resource
     */
    protected mixed $resource;

    public function newConsumableFileStream() : ConsumableFileStream
    {
        $resource = $this->fopenFakeFile('r');
        assert(is_resource($resource));
        $this->resource = $resource;
        return new ConsumableFileStream($resource);
    }

    public function testNotReadable() : void
    {
        $resource = fopen($this->fakeFile(), 'a');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not readable.');
        $stream = new ConsumableFileStream($resource);
    }

    public function testModeWrIsNotReadable() : void
    {
        // 'wr' opens write-only, though it contains an 'r'
        $resource = fopen($this->tmpFile(), 'wr');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not readable.');
        $stream = new ConsumableFileStream($resource);
    }

    public function testReadHugeLength() : void
    {
        // fread() allocates $length bytes up front, a fatal error here
        $resource = fopen('php://memory', 'w+');
        assert(is_resource($resource));
        fwrite($resource, 'hello');
        rewind($resource);
        $stream = new ConsumableFileStream($resource);
        $this->assertSame('hello', $stream->read(PHP_INT_MAX));
        $this->assertTrue($stream->eof());
    }

    public function testReadHugeLengthFromPipe() : void
    {
        $resource = $this->popenHello();
        $stream = new ConsumableFileStream($resource);
        $this->assertSame('hello', $stream->read(PHP_INT_MAX));
        pclose($resource);
    }

    public function testReadLargeLengthOnSeekableIsNotChunked() : void
    {
        $resource = fopen('php://memory', 'w+');
        assert(is_resource($resource));
        fwrite($resource, str_repeat('a', 3 * 1024 * 1024));
        rewind($resource);
        $stream = new ConsumableFileStream($resource);
        $this->assertSame(2 * 1024 * 1024, strlen($stream->read(2 * 1024 * 1024)));
    }

    public function testReadThatWarnsFails() : void
    {
        WarningReadWrapper::register();
        $resource = fopen('warnread://x', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Call to read() failed; simulated read failure',
        );

        $stream->read(10);
    }

    public function testGetContentsThatWarnsFails() : void
    {
        WarningReadWrapper::register();
        $resource = fopen('warnread://x', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Call to getContents() failed; simulated read failure',
        );

        $stream->getContents();
    }

    public function testReadExactlyRemainingIsNotEof() : void
    {
        $resource = fopen('php://memory', 'w+');
        assert(is_resource($resource));
        fwrite($resource, 'hello');
        rewind($resource);
        $stream = new ConsumableFileStream($resource);
        $this->assertSame('hello', $stream->read(5));
        $this->assertFalse($stream->eof());
        $this->assertSame('', $stream->read(1));
        $this->assertTrue($stream->eof());
    }

    public function testRead() : void
    {
        $stream = $this->newConsumableFileStream();
        $expect = 'The quick brown fox';
        $actual = $stream->read(19);
        $this->assertSame($expect, $actual);

        fclose($this->resource);
        $this->expectException(StreamThrowable::class);
        $stream->read(1);
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testReadInvalidLength(int $length) : void
    {
        $stream = $this->newConsumableFileStream();
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage("length must be 1 or more, got {$length}");

        $stream->read($length);
    }

    public function testReadPipe() : void
    {
        $resource = $this->popenHello();
        $stream = new ConsumableFileStream($resource);
        $this->assertSame('he', $stream->read(2));
        $this->assertSame('llo', $stream->getContents());
        $this->assertTrue($stream->eof());
        pclose($resource);
    }

    public function testGetContents() : void
    {
        $stream = $this->newConsumableFileStream();
        $expect = file_get_contents($this->fakeFile());
        $actual = $stream->getContents();
        $this->assertSame($expect, $actual);
    }

    public function testEof() : void
    {
        $stream = $this->newConsumableFileStream();
        $this->assertFalse($stream->eof());
        $size = $stream->getSize();
        assert($size > 0);
        $stream->read($size);
        $this->assertFalse($stream->eof());
        $stream->read(1);
        $this->assertTrue($stream->eof());

        fclose($this->resource);
        $this->expectException(StreamThrowable::class);
        $stream->eof();
    }

    public function testReadDoesNotBlockOnUserlandWrapperThatReportsSeekable() : void
    {
        // a userland wrapper over a socket reports seekable = true, yet
        // cannot seek; a read() longer than the 1 MiB bound must return what
        // has arrived, and not wait for that many bytes
        SocketWrapper::register();
        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        assert(is_array($pair));
        SocketWrapper::$socket = $pair[0];
        SocketWrapper::$wouldBlock = 0;
        fwrite($pair[1], 'hi');

        $resource = fopen('sock://x', 'r');
        assert(is_resource($resource));
        $meta = stream_get_meta_data($resource);
        $this->assertTrue($meta['seekable']);
        $this->assertSame('user-space', $meta['wrapper_type']);

        $stream = new ConsumableFileStream($resource);
        $this->assertSame('hi', $stream->read(2 * 1048576));
        $this->assertSame(0, SocketWrapper::$wouldBlock);

        // later data arrives, and is returned as it does
        fwrite($pair[1], 'there');
        $this->assertSame('there', $stream->read(2 * 1048576));
        $this->assertSame(0, SocketWrapper::$wouldBlock);

        SocketWrapper::$socket = null;
    }

    public function testReadOnUserlandWrapperStillReadsInChunks() : void
    {
        BareWrapper::register();
        BareWrapper::$files['bare://x'] = 'hello world';
        $resource = fopen('bare://x', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);
        $this->assertSame('hello', $stream->read(5));
        $this->assertSame(' world', $stream->read(PHP_INT_MAX));
        $this->assertSame('', $stream->read(1));
        $this->assertTrue($stream->eof());
    }

    public function testReadDoesNotBlockOnUserlandWrapperBehindPhpFilter() : void
    {
        // php://filter reports its own wrapper_type, but the stream_type of
        // the userland stream it reads from
        SocketWrapper::register();
        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        assert(is_array($pair));
        SocketWrapper::$socket = $pair[0];
        SocketWrapper::$wouldBlock = 0;
        fwrite($pair[1], 'hi');

        $resource = fopen('php://filter/read=/resource=sock://x', 'r');
        assert(is_resource($resource));
        $meta = stream_get_meta_data($resource);
        $this->assertSame('PHP', $meta['wrapper_type']);
        $this->assertSame('user-space', $meta['stream_type']);

        $stream = new ConsumableFileStream($resource);
        $this->assertSame('hi', $stream->read(2 * 1048576));
        $this->assertSame(0, SocketWrapper::$wouldBlock);

        SocketWrapper::$socket = null;
    }

    public function testGetContentsAtTheEndOfWrapperWithoutStatIsNotAFailure() : void
    {
        SeekNoStatWrapper::register();
        SeekNoStatWrapper::$files['seeknostat://hello'] = 'hello';
        $resource = fopen('seeknostat://hello', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);

        [
            $results,
            $warnings,
        ] = $this->recordingWarnings(
            fn () => [$stream->getContents(), $stream->getContents()],
        );

        $this->assertSame(['hello', ''], $results);
        $this->assertSame([], $warnings);
    }

    public function testGetContentsKeepsTheByteItsProbeReads() : void
    {
        // stream_get_contents() stops at the first, empty read and warns
        // that it cannot stat; a plain fread() then finds data, so the read
        // did not fail, and the byte it took belongs in the result
        LateReadWrapper::register();
        LateReadWrapper::$files['lateread://x'] = 'hello';
        $resource = fopen('lateread://x', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);

        $this->assertSame('hello', $stream->getContents());
        $this->assertSame('', $stream->read(10));
        $this->assertTrue($stream->eof());
    }

    public function testGetContentsWhenTheProbeReadsTheLastByte() : void
    {
        LateReadWrapper::register();
        LateReadWrapper::$files['lateread://x'] = 'h';
        $resource = fopen('lateread://x', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);

        $this->assertSame('h', $stream->getContents());
    }

    public function testGetContentsOfAnEmptyLateSourceIsStillEmpty() : void
    {
        LateReadWrapper::register();
        LateReadWrapper::$files['lateread://x'] = '';
        $resource = fopen('lateread://x', 'r');
        assert(is_resource($resource));
        $stream = new ConsumableFileStream($resource);

        $this->assertSame('', $stream->getContents());
    }

    public function testReadReturnsBytesAppendedAfterEndOfFile() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, "line1\n");

        $stream = new ConsumableFileStream(
            fopen($file, 'rb') ?: throw new \LogicException(),
        );

        $this->assertSame("line1\n", $stream->read(100));
        $this->assertSame('', $stream->read(100));
        $this->assertTrue($stream->eof());

        file_put_contents($file, "line2\n", FILE_APPEND);

        foreach ([100, 40000] as $length) {
            $this->assertSame("line2\n", $stream->read($length));
            file_put_contents($file, "line2\n", FILE_APPEND);
        }
    }
}
