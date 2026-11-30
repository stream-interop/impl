<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\StreamThrowable;

class ReadableFileStreamTest extends TestCase
{
    public function newReadableFileStream() : ReadableFileStream
    {
        return new ReadableFileStream($this->fopenFakeFile('r'));
    }

    /**
     * @return resource
     */
    protected function memory(string $data = 'hello') : mixed
    {
        $resource = fopen('php://memory', 'w+');
        assert(is_resource($resource));
        fwrite($resource, $data);
        rewind($resource);
        return $resource;
    }

    public function testNotSeekable() : void
    {
        $resource = $this->popenHello();
        fread($resource, 1); // avoid broken pipe by reading at least one char
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not seekable.');
        $stream = new ReadableFileStream($resource);
    }

    public function testNotReadable() : void
    {
        $resource = fopen($this->fakeFile(), 'a');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not readable.');
        $stream = new ReadableFileStream($resource);
    }

    public function test__toString() : void
    {
        $stream = $this->newReadableFileStream();
        $stream->seek(8);

        // first time
        $expect = file_get_contents($this->fakeFile());
        $actual = (string) $stream;
        $this->assertSame($expect, $actual);

        // again
        $actual = (string) $stream;
        $this->assertSame($expect, $actual);

        // pointer is where it was
        $this->assertSame(8, $stream->tell());
    }

    public function test__toStringKeepsEof() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->read(10);
        $this->assertTrue($stream->eof());
        $this->assertSame('hello', (string) $stream);
        $this->assertTrue($stream->eof());
        $this->assertSame(5, $stream->tell());
    }

    public function test__toStringKeepsNotEof() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->read(2);
        $this->assertSame('hello', (string) $stream);
        $this->assertFalse($stream->eof());
        $this->assertSame('llo', $stream->getContents());
    }

    public function testSubString() : void
    {
        $stream = $this->newReadableFileStream();
        $expect = file_get_contents($this->fakeFile());

        // first time
        $expect = 'quick';
        $actual = $stream->subString(4, 5);
        $this->assertSame($expect, $actual);

        // again
        $actual = $stream->subString(4, 5);
        $this->assertSame($expect, $actual);

        // read from ending
        $expect = 'dog.';
        $actual = $stream->subString(-5, 4);
        $this->assertSame($expect, $actual);

        // again
        $actual = $stream->subString(-5, 4);
        $this->assertSame($expect, $actual);
    }

    public function testSubStringKeepsEof() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->read(10);
        $this->assertSame('ell', $stream->subString(1, 3));
        $this->assertTrue($stream->eof());
    }

    public function testSubStringPastEnd() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $this->assertSame('', $stream->subString(100));
        $this->assertSame(0, $stream->tell());
    }

    public function testSubStringZeroLength() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $this->assertSame('', $stream->subString(1, 0));
    }

    public function testSubStringBeforeStart() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->seek(2);

        try {
            $stream->subString(-100);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString('subString()', $e->getMessage());
        }

        $this->assertSame(2, $stream->tell());
        $this->assertSame('llo', $stream->getContents());
    }

    public function testSubStringNegativeLength() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('length must be null or 0 or more, got -1');

        /** @phpstan-ignore argument.type (intentionally invalid length) */
        $stream->subString(1, -1);
    }

    public function testPosition() : void
    {
        $stream = $this->newReadableFileStream();
        $this->assertFalse($stream->eof());
        $this->assertSame(0, $stream->tell());
        $stream->seek(8);
        $this->assertSame(8, $stream->tell());
        $stream->rewind();
        $this->assertSame(0, $stream->tell());
    }

    public function testSeekPastEnd() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->seek(100);
        $this->assertSame(100, $stream->tell());
        $this->assertSame('', $stream->getContents());
    }

    public function testSeekBeforeStartOnFile() : void
    {
        $stream = $this->newReadableFileStream();
        $stream->seek(2);

        try {
            $stream->seek(-1);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame('Call to seek() failed.', $e->getMessage());
        }

        $this->assertSame(2, $stream->tell());
    }

    public function testSeekBeforeStartOnMemory() : void
    {
        // a failed fseek() leaves php://memory with ftell() === false
        $stream = new ReadableFileStream($this->memory());
        $stream->seek(2);

        try {
            $stream->seek(-100, SEEK_END);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame('Call to seek() failed.', $e->getMessage());
        }

        $this->assertSame(2, $stream->tell());
        $this->assertSame('ll', $stream->read(2));
    }

    public function testSeekOverflowOnMemoryThrowsAndKeepsThePointer() : void
    {
        // fseek() on php://memory accepts an offset that wraps SEEK_END
        // around to a negative position
        $stream = new ReadableFileStream($this->memory());
        $stream->seek(2);

        foreach ([1, 2] as $attempt) {
            try {
                $stream->seek(PHP_INT_MAX, SEEK_END);
                $this->fail('Expected StreamThrowable');
            } catch (StreamThrowable $e) {
                $this->assertSame('Call to seek() failed.', $e->getMessage());
            }

            $this->assertSame(2, $stream->tell());
            $this->assertSame('ll', $stream->subString(2, 2));
        }

        $this->assertSame(2, $stream->tell());
        $this->assertSame('llo', $stream->read(3));
    }

    public function testSeekOverflowKeepsEof() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->read(1000);
        $this->assertTrue($stream->eof());

        try {
            $stream->seek(PHP_INT_MAX, SEEK_END);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
            // expected
        }

        $this->assertTrue($stream->eof());
        $this->assertSame(5, $stream->tell());
    }

    public function testSeekOverflowOnReadonlyAndTemp() : void
    {
        $readonly = new ReadonlyFileStream('data://text/plain,hello');
        $temp = new ReadWriteFileStream($this->temp());

        foreach ([$readonly, $temp] as $stream) {
            try {
                $stream->seek(PHP_INT_MAX, SEEK_END);
                $this->fail('Expected StreamThrowable');
            } catch (StreamThrowable) {
                // expected
            }

            $this->assertSame(0, $stream->tell());
            $this->assertSame('el', $stream->subString(1, 2));
            $this->assertSame(0, $stream->tell());
            $this->assertSame('hello', (string) $stream);
            $this->assertSame(0, $stream->tell());
        }
    }

    public function testSubStringThrowsWhenTheInitialPointerIsNegative() : void
    {
        // a resource a caller drove negative before handing it over
        $resource = $this->memory();
        fseek($resource, PHP_INT_MAX, SEEK_END);
        $initial = ftell($resource);
        $this->assertLessThan(0, $initial);
        $stream = new ReadableFileStream($resource);

        try {
            $stream->subString(1, 2);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString('pointer position', $e->getMessage());
        }

        // it fails before moving the pointer
        $this->assertSame($initial, ftell($resource));
    }

    public function testSubStringOverflowThrowsAndKeepsThePointer() : void
    {
        $stream = new ReadableFileStream($this->memory());
        $stream->seek(2);

        try {
            $stream->subString(PHP_INT_MIN);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
            // expected
        }

        $this->assertSame(2, $stream->tell());
    }

    public function testSubStringThrowsWhenItCannotRestoreThePointer() : void
    {
        FlakySeekWrapper::register();
        FlakySeekWrapper::$files['flakyseek://x'] = 'hello';
        $resource = fopen('flakyseek://x', 'r');
        assert(is_resource($resource));
        $stream = new ReadableFileStream($resource);
        $stream->seek(2);

        // the seek to the offset succeeds; the seek back does not
        FlakySeekWrapper::$seeksAllowed = 1;

        try {
            $stream->subString(0, 2);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString('restore', $e->getMessage());
        } finally {
            FlakySeekWrapper::$seeksAllowed = PHP_INT_MAX;
        }
    }

    public function testToStringThrowsWhenItCannotRestoreThePointer() : void
    {
        FlakySeekWrapper::register();
        FlakySeekWrapper::$files['flakyseek://x'] = 'hello';
        $resource = fopen('flakyseek://x', 'r');
        assert(is_resource($resource));
        $stream = new ReadableFileStream($resource);
        $stream->seek(2);
        FlakySeekWrapper::$seeksAllowed = 1;

        try {
            $stream->__toString();
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString('restore', $e->getMessage());
        } finally {
            FlakySeekWrapper::$seeksAllowed = PHP_INT_MAX;
        }
    }

    public function testSubStringKeepsItsOwnFailureWhenRestoringAlsoFails() : void
    {
        FlakySeekWrapper::register();
        FlakySeekWrapper::$files['flakyseek://x'] = 'hello';
        $resource = fopen('flakyseek://x', 'r');
        assert(is_resource($resource));
        $stream = new ReadableFileStream($resource);
        FlakySeekWrapper::$seeksAllowed = 0;

        try {
            $stream->subString(1);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString(
                'cannot seek to offset 1',
                $e->getMessage(),
            );
        } finally {
            FlakySeekWrapper::$seeksAllowed = PHP_INT_MAX;
        }
    }

    /**
     * @return resource
     */
    protected function temp(string $data = 'hello') : mixed
    {
        $resource = fopen('php://temp', 'w+');
        assert(is_resource($resource));
        fwrite($resource, $data);
        rewind($resource);
        return $resource;
    }

    public function testSeekFailureKeepsEof() : void
    {
        $stream = $this->newReadableFileStream();
        $stream->read(1000);
        $this->assertTrue($stream->eof());

        try {
            $stream->seek(-1);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
            // expected
        }

        $this->assertTrue($stream->eof());
    }

    public function testSeekInvalidWhence() : void
    {
        $stream = $this->newReadableFileStream();
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'whence must be SEEK_SET, SEEK_CUR, or SEEK_END, got 99',
        );

        /** @phpstan-ignore argument.type (intentionally invalid whence) */
        $stream->seek(0, 99);
    }

    public function testTellOnClosed() : void
    {
        $resource = $this->fopenFakeFile('r');
        $stream = new ReadableFileStream($resource);
        fclose($resource);
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Call to tell() failed; stream resource is not open.',
        );

        $stream->tell();
    }

    public function testRead() : void
    {
        $stream = $this->newReadableFileStream();
        $expect = 'The quick brown fox';
        $actual = $stream->read(19);
        $this->assertSame($expect, $actual);
    }

    public function testGetContents() : void
    {
        $stream = $this->newReadableFileStream();
        $expect = file_get_contents($this->fakeFile());
        $actual = $stream->getContents();
        $this->assertSame($expect, $actual);
    }

    public function testEof() : void
    {
        $stream = $this->newReadableFileStream();
        $this->assertFalse($stream->eof());
        $size = $stream->getSize();
        assert($size > 0);
        $stream->read($size);
        $this->assertFalse($stream->eof());
        $stream->read(1);
        $this->assertTrue($stream->eof());
    }

    /**
     * @return resource
     */
    protected function bare(string $contents = 'hello world') : mixed
    {
        BareWrapper::register();
        BareWrapper::$files['bare://x'] = $contents;
        $resource = fopen('bare://x', 'r');
        assert(is_resource($resource));
        return $resource;
    }

    public function testToStringThrowsWhenTheReadFails() : void
    {
        $stream = new ReadableFileStream($this->fopenDirectory());

        // the same failure that read() and getContents() report
        try {
            $stream->getContents();
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
        }

        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Call to __toString() failed');
        (string) $stream;
    }

    public function testSubStringThrowsWhenTheReadFails() : void
    {
        $stream = new ReadableFileStream($this->fopenDirectory());
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Call to subString() failed');
        $stream->subString(0, 5);
    }

    public function testFailedIdempotentReadLeaksNoWarning() : void
    {
        $stream = new ReadableFileStream($this->fopenDirectory());

        [$caught, $warnings] = $this->recordingWarnings(
            function () use ($stream) {
                try {
                    $stream->__toString();
                    return false;
                } catch (StreamThrowable) {
                    return true;
                }
            },
        );

        $this->assertTrue($caught);
        $this->assertSame([], $warnings);
    }

    public function testFailedIdempotentReadThrowsStreamThrowableWhenWarningsConvert() : void
    {
        $stream = new ReadableFileStream($this->fopenDirectory());
        $this->expectException(StreamThrowable::class);
        $this->convertingWarnings(fn () => (string) $stream);
    }

    public function testSeekFailureLeaksNoWarning() : void
    {
        $gz = $this->tmpFile();
        file_put_contents($gz, gzencode('hello world'));
        $resource = fopen("compress.zlib://{$gz}", 'r');
        assert(is_resource($resource));
        $stream = new ReadableFileStream($resource);

        [$caught, $warnings] = $this->recordingWarnings(
            function () use ($stream) {
                try {
                    $stream->seek(-5, SEEK_END);
                    return false;
                } catch (StreamThrowable) {
                    return true;
                }
            },
        );

        $this->assertTrue($caught);
        $this->assertSame([], $warnings);
        $this->assertSame(0, $stream->tell());
    }

    public function testSeekFailureThrowsStreamThrowableWhenWarningsConvert() : void
    {
        $stream = new ReadableFileStream($this->bare());
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Call to seek() failed.');
        $this->convertingWarnings(fn () => $stream->seek(3));
    }

    public function testRewindFailureLeaksNoWarning() : void
    {
        $stream = new ReadableFileStream($this->bare());
        $stream->read(3);

        [$caught, $warnings] = $this->recordingWarnings(
            function () use ($stream) {
                try {
                    $stream->rewind();
                    return false;
                } catch (StreamThrowable) {
                    return true;
                }
            },
        );

        $this->assertTrue($caught);
        $this->assertSame([], $warnings);
    }

    public function testRewindFailureThrowsStreamThrowableWhenWarningsConvert() : void
    {
        $stream = new ReadableFileStream($this->bare());
        $this->expectException(StreamThrowable::class);
        $this->convertingWarnings(fn () => $stream->rewind());
    }

    public function testSubStringSeekFailureThrowsStreamThrowableWhenWarningsConvert() : void
    {
        $stream = new ReadableFileStream($this->bare());
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('cannot seek to offset -5');
        $this->convertingWarnings(fn () => $stream->subString(-5));
    }

    public function testSubStringSeekFailureLeaksNoWarning() : void
    {
        $stream = new ReadableFileStream($this->bare());

        [$caught, $warnings] = $this->recordingWarnings(
            function () use ($stream) {
                try {
                    $stream->subString(-5);
                    return false;
                } catch (StreamThrowable) {
                    return true;
                }
            },
        );

        $this->assertTrue($caught);
        $this->assertSame([], $warnings);
    }

    public function testEmptyIdempotentReadOnWrapperWithoutStatIsNotAFailure() : void
    {
        // stream_get_contents() warns when it cannot stat the resource; an
        // empty result after that warning is still a successful read
        SeekNoStatWrapper::register();
        SeekNoStatWrapper::$files['seeknostat://empty'] = '';
        SeekNoStatWrapper::$files['seeknostat://hello'] = 'hello';

        $empty = fopen('seeknostat://empty', 'r');
        assert(is_resource($empty));
        $empty = new ReadableFileStream($empty);

        $hello = fopen('seeknostat://hello', 'r');
        assert(is_resource($hello));
        $hello = new ReadableFileStream($hello);

        [
            $results,
            $warnings,
        ] = $this->recordingWarnings(
            fn ()
                => [
                    (string) $empty,
                    $empty->subString(0),
                    $hello->subString(5),
                    $hello->subString(2, 0),
                    (string) $hello,
                    $hello->subString(1, 3),
                ],
        );

        $this->assertSame(['', '', '', '', 'hello', 'ell'], $results);
        $this->assertSame([], $warnings);
        $this->assertSame(0, $hello->tell());
    }
}
