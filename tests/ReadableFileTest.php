<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\StreamThrowable;

class ReadableFileTest extends TestCase
{
    public function newReadableFile() : ReadableFile
    {
        return new ReadableFile($this->fakeFile());
    }

    public function testCannotOpen() : void
    {
        $stream = new ReadableFile('noSuchWrapper://foobar');
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Could not open rb resource for noSuchWrapper://foobar',
        );

        $stream->read(1);
    }

    public function testStatusChecksOpenAsIn10() : void
    {
        $stream = new ReadableFile($this->fakeFile());
        $this->assertTrue($stream->isOpen());
        $this->assertFalse($stream->isClosed());
        $this->assertNotSame([], $stream->metadata);
        $this->assertSame(filesize($this->fakeFile()), $stream->getSize());
    }

    public function testStatusChecksDoNotThrowWhenUnopenable() : void
    {
        $stream = new ReadableFile('noSuchWrapper://foobar');
        $this->assertFalse($stream->isOpen());
        $this->assertFalse($stream->isClosed());
        $this->assertSame([], $stream->metadata);
        $this->assertNull($stream->getSize());
    }

    public function testSerializeKeepsClosed() : void
    {
        $stream = new ReadableFile($this->fakeFile());
        $stream->close();
        $copy = unserialize(serialize($stream));
        $this->assertInstanceOf(ReadableFile::class, $copy);
        $this->assertTrue($copy->isClosed());
    }

    public function testCloseBeforeUse() : void
    {
        $stream = new ReadableFile('noSuchWrapper://foobar');
        $stream->close();
        $this->assertTrue($stream->isClosed());
        $this->assertFalse($stream->isOpen());
        $this->assertNull($stream->getSize());
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Call to read() failed; stream resource is not open.',
        );

        $stream->read(1);
    }

    public function testClose() : void
    {
        $stream = $this->newReadableFile();
        $stream->read(1);
        $stream->close();
        $this->assertTrue($stream->isClosed());

        // closing again is a no-op
        $stream->close();
        $this->assertTrue($stream->isClosed());
    }

    public function testSerialize() : void
    {
        $stream = $this->newReadableFile();
        $stream->read(4);
        $copy = unserialize(serialize($stream));
        $this->assertInstanceOf(ReadableFile::class, $copy);
        $this->assertSame($this->fakeFile(), $copy->filename);

        // the copy opens its own resource, from the start
        $this->assertSame('The', $copy->read(3));
        $this->assertSame('quick', $stream->read(5));
    }

    public function testToStringThrowsWhenTheReadFails() : void
    {
        // a directory opens as a file, then fails every read
        $this->fopenDirectory();
        $stream = new ReadableFile(__DIR__);
        $this->expectException(StreamThrowable::class);
        (string) $stream;
    }

    public function testCloseThrowsWhenFcloseWarns() : void
    {
        WarningCloseWrapper::register();
        $stream = new ReadableFile('warnclose://foo');
        $this->assertTrue($stream->isOpen());

        try {
            $this->convertingWarnings(fn () => $stream->close());
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame(
                'Call to close() failed; simulated close failure',
                $e->getMessage(),
            );
        }

        $this->assertTrue($stream->isClosed());
    }

    public function testReadReturnsBytesAppendedAfterEndOfFile() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, "line1\n");
        $stream = new ReadableFile($file);
        $this->assertSame("line1\n", $stream->read(100));
        $this->assertSame('', $stream->read(100));

        file_put_contents($file, "line2\n", FILE_APPEND);
        $this->assertSame("line2\n", $stream->read(100));
    }

    public function testFilterUriWithoutResourceIsAStreamThrowable() : void
    {
        foreach ([
            'php://filter/read=string.rot13',
            'php://filter/Resource=' . __FILE__,
        ] as $uri) {
            $stream = new ReadableFile($uri);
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

    public function testPhpInputSeeksCorrectlyWhenPhpReadsTheBodyOnDemand() : void
    {
        $code = <<<'PHP'
            $stream = new \StreamInterop\Impl\ReadableFile('php://input');
            $out = [
                $stream->subString(10000, 5),
                $stream->subString(10000, 5),
                $stream->subString(-5),
            ];
            $stream->seek(10000);
            $out[] = $stream->read(5);
            $out[] = $stream->tell();
            $stream->seek(-5, SEEK_END);
            $out[] = $stream->read(5);
            $out[] = strlen((string) $stream);
            echo json_encode($out);
            PHP;

        $body = '';

        foreach (range('A', 'T') as $letter) {
            $body .= str_repeat($letter, 1000);
        }

        foreach (['PUT', 'PATCH', 'POST'] as $method) {
            $actual = $this->runCgi($method, $body, $code);

            $this->assertSame(
                '["KKKKK","KKKKK","TTTTT","KKKKK",10005,"TTTTT",20000]',
                $actual,
                $method,
            );
        }
    }
}
