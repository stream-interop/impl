<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use PHPUnit\Framework\Attributes\DataProvider;
use StreamInterop\Interface\StreamThrowable;

class ReadWriteFileStreamTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function provideWriteModes() : array
    {
        return ['a+' => ['a+b'], 'r+' => ['r+b'], 'w+' => ['w+b']];
    }

    public function newReadWriteFileStream() : ReadWriteFileStream
    {
        $resource = fopen('php://memory', 'r+');
        assert(is_resource($resource));
        return new ReadWriteFileStream($resource);
    }

    public function testReadWrite() : void
    {
        $stream = $this->newReadWriteFileStream();
        $expect = 'The quick brown fox';
        $stream->write($expect);
        $actual = (string) $stream;
        $this->assertSame($expect, $actual);
    }

    public function testWriteAtPointer() : void
    {
        $stream = $this->newReadWriteFileStream();
        $stream->write('hello');
        $stream->rewind();
        $stream->write('J');
        $this->assertSame('Jello', (string) $stream);
        $this->assertSame(1, $stream->tell());
    }

    public function testToStringWhenEofIsSetBeforeTheEnd() : void
    {
        // extending the resource after end-of-file leaves the eof flag set
        // with bytes after the pointer; __toString() must not consume one
        $stream = $this->newReadWriteFileStream();
        $stream->write('hello');
        $stream->rewind();
        $stream->read(10);
        ftruncate($stream->resource, 8);
        $this->assertTrue($stream->eof());
        $this->assertSame("hello\0\0\0", (string) $stream);
        $this->assertSame(5, $stream->tell());
        $this->assertSame("\0\0\0", $stream->getContents());
    }

    /**
     * @return array{ReadWriteFileStream, resource}
     */
    protected function newAppendStream(string $contents = 'hello') : array
    {
        $file = $this->tmpFile();
        file_put_contents($file, $contents);
        $resource = fopen($file, 'a+');
        assert(is_resource($resource));
        return [new ReadWriteFileStream($resource), $resource];
    }

    public function testAppendModeReadAfterIdempotentReadMatchesPlainResource() : void
    {
        // the same steps on a plain resource
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');
        $plain = fopen($file, 'a+');
        assert(is_resource($plain));
        fseek($plain, 0);
        fwrite($plain, 'X');
        $expect = fread($plain, 10);
        $this->assertSame('', $expect);

        [$stream] = $this->newAppendStream();
        $stream->seek(0);
        $stream->write('X');
        $this->assertSame('', $stream->read(10));

        // and the same after a read that must restore the pointer
        [$stream] = $this->newAppendStream();
        $stream->seek(0);
        $stream->write('X');
        $this->assertSame('helloX', (string) $stream);
        $this->assertSame('', $stream->read(10));
        $this->assertSame('ello', $stream->subString(1, 4));
        $this->assertSame('', $stream->read(10));
    }

    public function testAppendModeWriteMovesThePointerToTheEnd() : void
    {
        [$stream] = $this->newAppendStream();
        $stream->seek(0);
        $this->assertSame(1, $stream->write('X'));
        $this->assertSame(6, $stream->tell());
        $stream->write('YZ');
        $this->assertSame(8, $stream->tell());
        $this->assertSame('helloXYZ', (string) $stream);
        $this->assertSame(8, $stream->tell());
    }

    public function testAppendModeCopyOfTheResourceAfterWrite() : void
    {
        [$stream, $resource] = $this->newAppendStream();
        $stream->seek(0);
        $stream->write('X');

        $copy = new ReadonlyFileStream($resource);
        $this->assertSame('helloX', (string) $copy);

        // the original resource reads on from where it was
        $this->assertSame('', fread($resource, 10));
    }

    public function testNonAppendWriteDoesNotMoveThePointerToTheEnd() : void
    {
        $stream = $this->newReadWriteFileStream();
        $stream->write('hello');
        $stream->rewind();
        $stream->write('J');
        $this->assertSame(1, $stream->tell());
        $this->assertSame('ello', $stream->read(10));
    }

    public function testAppendModeEmptyWriteDoesNotMoveThePointer() : void
    {
        // the same steps on a plain resource
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');
        $plain = fopen($file, 'a+');
        assert(is_resource($plain));
        fseek($plain, 0);
        fwrite($plain, '');
        $this->assertSame(0, ftell($plain));
        $this->assertSame('hello', fread($plain, 10));

        [$stream] = $this->newAppendStream();
        $stream->seek(0);
        $this->assertSame(0, $stream->write(''));
        $this->assertSame(0, $stream->tell());
        $this->assertSame('hello', $stream->read(10));
    }

    #[DataProvider('provideWriteModes')]
    public function testWriteAfterReadingToTheEndKeepsEof(string $mode) : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');

        // the same steps on a plain resource
        $plain = fopen($file, $mode);
        assert(is_resource($plain));

        if ($mode === 'w+b') {
            fwrite($plain, 'hello');
            rewind($plain);
        }

        fread($plain, 100);
        $before = feof($plain);
        fwrite($plain, 'X');
        $after = feof($plain);
        $this->assertTrue($before);
        $this->assertTrue($after);

        $resource = fopen($file, $mode);
        assert(is_resource($resource));
        $stream = new ReadWriteFileStream($resource);

        if ($mode === 'w+b') {
            $stream->write('hello');
            $stream->rewind();
        }

        $stream->read(100);
        $this->assertSame($before, $stream->eof());
        $stream->write('X');
        $this->assertSame($after, $stream->eof());
        $this->assertSame($after, stream_get_meta_data($stream->resource)['eof']);
    }

    public function testAppendModeWriteBeforeTheEndKeepsEofFalse() : void
    {
        [$stream] = $this->newAppendStream();
        $stream->seek(1);
        $this->assertFalse($stream->eof());
        $stream->write('X');
        $this->assertFalse($stream->eof());
        $this->assertSame(6, $stream->tell());
    }

    public function testSecondConstructCallIsRefused() : void
    {
        $first = fopen('php://memory', 'r+');
        $second = fopen('php://memory', 'r+');
        assert(is_resource($first) && is_resource($second));
        fwrite($first, 'AAAA');
        fwrite($second, 'BBBB');
        $stream = new ReadWriteFileStream($first);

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
        $this->assertSame('AAAA', (string) $stream);
    }

    public function testReadReturnsBytesAddedAfterEndOfFile() : void
    {
        $resource = fopen('php://memory', 'w+b');
        assert(is_resource($resource));
        fwrite($resource, 'hello');
        rewind($resource);
        $stream = new ReadWriteFileStream($resource);
        $this->assertSame('hello', $stream->read(100));
        $this->assertSame('', $stream->read(100));
        $this->assertTrue($stream->eof());

        // as a tail-follower sees it when the file grows
        ftruncate($resource, 10);
        $this->assertSame("\0\0\0", $stream->read(3));
        $this->assertSame("\0\0", $stream->read(100));
    }
}
