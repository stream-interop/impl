<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\StreamThrowable;

class ReadWriteFileTest extends TestCase
{
    public function newReadWriteFile() : ReadWriteFile
    {
        return new ReadWriteFile($this->fakeFile());
    }

    public function testCannotOpen() : void
    {
        $stream = new ReadWriteFile('noSuchWrapper://foobar');
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Could not open rb+ resource for noSuchWrapper://foobar',
        );

        $stream->read(1);
    }

    public function testStatusChecksOpenAsIn10() : void
    {
        $stream = new ReadWriteFile($this->fakeFile());
        $this->assertTrue($stream->isOpen());
        $this->assertFalse($stream->isClosed());
        $this->assertNotSame([], $stream->metadata);
        $this->assertSame(filesize($this->fakeFile()), $stream->getSize());
    }

    public function testStatusChecksDoNotThrowWhenUnopenable() : void
    {
        $stream = new ReadWriteFile('noSuchWrapper://foobar');
        $this->assertFalse($stream->isOpen());
        $this->assertFalse($stream->isClosed());
        $this->assertSame([], $stream->metadata);
        $this->assertNull($stream->getSize());
    }

    public function testSerializeKeepsClosed() : void
    {
        $stream = new ReadWriteFile($this->fakeFile());
        $stream->close();
        $copy = unserialize(serialize($stream));
        $this->assertInstanceOf(ReadWriteFile::class, $copy);
        $this->assertTrue($copy->isClosed());
    }

    public function testCloseBeforeUse() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');
        $stream = new ReadWriteFile($file);
        $stream->close();
        $this->assertTrue($stream->isClosed());
        $this->expectException(StreamThrowable::class);
        $stream->write('J');
    }

    public function testClose() : void
    {
        $stream = $this->newReadWriteFile();
        $stream->read(1);
        $stream->close();
        $this->assertTrue($stream->isClosed());

        // closing again is a no-op
        $stream->close();
        $this->assertTrue($stream->isClosed());
    }

    public function testReadWrite() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');
        $stream = new ReadWriteFile($file);
        $stream->write('J');
        $this->assertSame('Jello', (string) $stream);
        $stream->close();
        $this->assertSame('Jello', file_get_contents($file));
    }

    public function testSerialize() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');
        $stream = new ReadWriteFile($file);
        $copy = unserialize(serialize($stream));
        $this->assertInstanceOf(ReadWriteFile::class, $copy);
        $this->assertSame('hello', (string) $copy);
    }

    public function testReadmeExampleOnAnEmptyFile() : void
    {
        $stream = new ReadWriteFile($this->tmpFile());
        $stream->write('Hello World!');
        $stream->rewind();
        $this->assertSame('He', $stream->read(2));
        $this->assertSame('llo ', $stream->read(4));
        $this->assertSame('World!', $stream->getContents());
        $this->assertTrue($stream->eof());
        $this->assertSame('Hello World!', (string) $stream);
    }

    public function testWriteOverwritesALongerFileInPlace() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, str_repeat('x', 20));
        $stream = new ReadWriteFile($file);
        $stream->write('Hello World!');
        $stream->rewind();
        $stream->read(6);
        $this->assertSame('World!xxxxxxxx', $stream->getContents());
        $this->assertSame('Hello World!xxxxxxxx', (string) $stream);
    }

    public function testMissingFileIsNotCreated() : void
    {
        $file = $this->tmpFile();
        unlink($file);
        $stream = new ReadWriteFile($file);
        $this->assertFalse($stream->isOpen());
        $this->assertFalse($stream->isClosed());

        try {
            $stream->write('Hello');
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
            $this->assertFileDoesNotExist($file);
        }
    }

    public function testCloseThrowsWhenFilterCannotFlush() : void
    {
        $file = $this->tmpFile();
        $stream = new ReadWriteFile($file);

        stream_filter_append(
            $stream->resource,
            'convert.iconv.UTF-8.ASCII',
            STREAM_FILTER_WRITE,
        );

        $stream->write("caf\xC3");

        try {
            $this->convertingWarnings(fn () => $stream->close());
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString(
                'Call to close() failed; fclose(): iconv stream filter',
                $e->getMessage(),
            );
        }

        $this->assertTrue($stream->isClosed());
    }

    public function testFilterUriWithoutResourceIsAStreamThrowable() : void
    {
        foreach ([
            'php://filter/read=string.rot13',
            'php://filter/Resource=' . __FILE__,
        ] as $uri) {
            $stream = new ReadWriteFile($uri);
            $this->assertFalse($stream->isOpen(), $uri);
            $this->assertFalse($stream->isClosed(), $uri);
            $this->assertNull($stream->getSize(), $uri);
            $this->assertSame([], $stream->metadata, $uri);

            try {
                $stream->read(1);
                $this->fail("Expected StreamThrowable for {$uri}");
            } catch (StreamThrowable $e) {
                $this->assertStringContainsString(
                    'No URL resource specified',
                    $e->getMessage(),
                );
            }
        }
    }

    public function testResourceThrowsWhenUnopenable() : void
    {
        $stream = new ReadWriteFile('/no/such/file');
        $this->assertFalse($stream->isOpen());
        $this->assertFalse($stream->isClosed());

        try {
            $resource = $stream->resource;

            $this->fail(
                "Expected StreamThrowable, got " . get_debug_type($resource),
            );
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString(
                'Could not open rb+ resource for /no/such/file',
                $e->getMessage(),
            );
        }
    }
}
