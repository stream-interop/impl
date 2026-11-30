<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use StreamInterop\Interface\StreamThrowable;

final class StringStreamTest extends TestCase
{
    /**
     * @return array<string, array{callable(StringStream) : mixed}>
     */
    public static function provideClosedFailures() : array
    {
        return [
            'read' => [fn (StringStream $s) => $s->read(1)],
            'getContents' => [fn (StringStream $s) => $s->getContents()],
            'eof' => [fn (StringStream $s) => $s->eof()],
            'write' => [fn (StringStream $s) => $s->write('x')],
            'seek' => [fn (StringStream $s) => $s->seek(0)],
            'tell' => [fn (StringStream $s) => $s->tell()],
            'rewind' => [fn (StringStream $s) => $s->rewind()],
            '__toString' => [fn (StringStream $s) => $s->__toString()],
            'subString' => [fn (StringStream $s) => $s->subString(0)],
        ];
    }

    /**
     * Each scenario is a list of operations; each operation is a method name
     * and its arguments.
     *
     * @return array<string, array{string, list<list<mixed>>}>
     */
    public static function provideMemoryParity() : array
    {
        return [
            'overwrite then read on' => [
                'hello',
                [['write', 'J'], ['read', 2], ['tell'], ['eof']],
            ],
            'overwrite then read all' => [
                'hello',
                [['write', 'J'], ['size'], ['rewind'], ['getContents']],
            ],
            'overread then write' => [
                'hello',
                [
                    ['read', 10],
                    ['eof'],
                    ['write', 'X'],
                    ['eof'],
                    ['tell'],
                    ['rewind'],
                    ['getContents'],
                ],
            ],
            'seek past end then read' => [
                'hello',
                [['seek', 100, SEEK_SET], ['read', 3], ['eof'], ['tell']],
            ],
            'seek past end then write' => [
                'hi',
                [
                    ['seek', 4, SEEK_SET],
                    ['write', 'X'],
                    ['rewind'],
                    ['getContents'],
                    ['size'],
                ],
            ],
            'seek relative' => [
                'hello',
                [
                    ['seek', 2, SEEK_SET],
                    ['seek', -1, SEEK_CUR],
                    ['tell'],
                    ['seek', -2, SEEK_END],
                    ['read', 5],
                    ['eof'],
                ],
            ],
            'read exactly then more' => [
                'hello',
                [['read', 5], ['eof'], ['read', 1], ['eof'], ['getContents']],
            ],
            'empty' => [
                '',
                [
                    ['eof'],
                    ['getContents'],
                    ['eof'],
                    ['size'],
                    ['write', 'ab'],
                    ['tell'],
                    ['eof'],
                    ['seek', 0, SEEK_SET],
                    ['eof'],
                    ['read', 1],
                ],
            ],
            'empty write past end' => [
                'hi',
                [
                    ['seek', 4, SEEK_SET],
                    ['write', ''],
                    ['size'],
                    ['rewind'],
                    ['getContents'],
                ],
            ],
            'longer overwrite' => [
                'hello',
                [
                    ['seek', 3, SEEK_SET],
                    ['write', 'p me!'],
                    ['size'],
                    ['tell'],
                    ['rewind'],
                    ['getContents'],
                ],
            ],
        ];
    }

    public function testPositionForNewStreamWithoutDataIsAtStart() : void
    {
        $stream = new StringStream();
        $this->assertEquals(0, $stream->tell());
    }

    public function testPositionForNewStreamWithDataIsAtStart() : void
    {
        $stream = new StringStream('hello');
        $this->assertEquals(0, $stream->tell());
    }

    public function testReadingFromEmptyStreamDoesNotAdvancePointer() : void
    {
        $stream = new StringStream();
        $stream->read(2);
        $this->assertEquals(0, $stream->tell());
    }

    public function testReadingFromStreamAdvancesPointerByAmountOfBytesRead() : void
    {
        $stream = new StringStream('hello');
        $stream->read(2);
        $this->assertEquals(2, $stream->tell());
    }

    public function testReadingFromStreamDoesNotAdvancePointerMoreThanWhatIsRead() : void
    {
        $stream = new StringStream('hello');
        $stream->read(512);
        $this->assertEquals(5, $stream->tell());
    }

    public function testReadingFromEmptyStreamReturnsNoData() : void
    {
        $stream = new StringStream();
        $dataRead = $stream->read(512);
        $this->assertEquals('', $dataRead);
    }

    public function testReadingFromStreamReturnsOnlyTheAmountOfBytesAskedFor() : void
    {
        $stream = new StringStream('hello');
        $readData = $stream->read(2);
        $this->assertEquals('he', $readData);
    }

    #[TestWith([0])]
    #[TestWith([-2])]
    public function testReadingInvalidLengthThrows(int $length) : void
    {
        $stream = new StringStream('hello');

        try {
            $stream->read($length);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString("got {$length}", $e->getMessage());
        }

        $this->assertSame(0, $stream->tell());
    }

    public function testWritingDataAdvancesPosition() : void
    {
        $stream = new StringStream();
        $stream->write('hello');
        $this->assertEquals(5, $stream->tell());
    }

    public function testWritingDataIsAddedToEndOfStream() : void
    {
        $stream = new StringStream();
        $stream->write('hello');
        $stream->rewind();
        $this->assertEquals('hello', $stream->read(8));
    }

    public function testWritingOverwritesAtPointer() : void
    {
        $stream = new StringStream('hello');
        $stream->write('J');
        $this->assertSame(1, $stream->tell());
        $this->assertSame('Jello', (string) $stream);
        $this->assertSame(5, $stream->getSize());
    }

    public function testWritingPastEndFillsGapWithNullBytes() : void
    {
        $stream = new StringStream('hi');
        $stream->seek(4);
        $stream->write('X');
        $this->assertSame("hi\0\0X", (string) $stream);
    }

    public function testWritingNothingPastEndDoesNotFill() : void
    {
        $stream = new StringStream('hi');
        $stream->seek(4);
        $this->assertSame(0, $stream->write(''));
        $this->assertSame('hi', (string) $stream);
        $this->assertSame(2, $stream->getSize());
    }

    public function testSeekEndOverflowThrows() : void
    {
        $stream = new StringStream('hi');
        $stream->seek(1);

        try {
            $stream->seek(PHP_INT_MAX, SEEK_END);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame('Call to seek() failed.', $e->getMessage());
        }

        $this->assertSame(1, $stream->tell());
    }

    #[TestWith([PHP_INT_MAX])]
    #[TestWith([PHP_INT_MAX - 2])]
    #[TestWith([PHP_INT_MAX - 3])]
    public function testSeekCurPastMaxClampsLikeMemory(int $offset) : void
    {
        $memory = fopen('php://memory', 'w+');
        assert(is_resource($memory));
        fwrite($memory, 'hello');
        fseek($memory, 3);
        $this->assertSame(0, fseek($memory, $offset, SEEK_CUR));

        $stream = new StringStream('hello');
        $stream->seek(3);
        $stream->seek($offset, SEEK_CUR);

        $this->assertSame(ftell($memory), $stream->tell());
        $this->assertSame(PHP_INT_MAX, $stream->tell());
        $this->assertSame('', $stream->read(1));
    }

    public function testSeekCurAtMaxStaysAtMax() : void
    {
        $stream = new StringStream('hi');
        $stream->seek(PHP_INT_MAX);
        $stream->seek(1, SEEK_CUR);
        $this->assertSame(PHP_INT_MAX, $stream->tell());
    }

    public function testWritingStringable() : void
    {
        $stream = new StringStream();
        $data = new class {
            public function __toString() : string
            {
                return 'abc';
            }
        };
        $this->assertSame(3, $stream->write($data));
        $this->assertSame('abc', (string) $stream);
    }

    public function testWritingDataReturnsAmountOfBytesAddedToEndOfStream() : void
    {
        $stream = new StringStream();
        $bytesWritten = $stream->write('hello');
        $this->assertEquals(5, $bytesWritten);
    }

    public function testAnEmptyStreamIsNotAtEofUntilRead() : void
    {
        $stream = new StringStream();
        $this->assertFalse($stream->eof());
        $stream->read(1);
        $this->assertTrue($stream->eof());
    }

    public function testAfterWritingDataStreamIsNotAtEof() : void
    {
        $stream = new StringStream();
        $stream->write('hello');
        $this->assertFalse($stream->eof());
    }

    public function testStreamIsNotAtEofAfterReadingExactlyAllData() : void
    {
        $stream = new StringStream('hello');
        $stream->read(5);
        $this->assertFalse($stream->eof());
        $stream->read(1);
        $this->assertTrue($stream->eof());
    }

    public function testStreamIsNotAtEofAfterSeekingToEnd() : void
    {
        $stream = new StringStream('hello');
        $stream->seek(0, SEEK_END);
        $this->assertFalse($stream->eof());
    }

    public function testStreamIsAtEofAfterReadingLastOfData() : void
    {
        $stream = new StringStream('hello');
        $stream->read(512);
        $this->assertTrue($stream->eof());
    }

    public function testStreamIsAtEofAfterReadingContents() : void
    {
        $stream = new StringStream('hello');
        $stream->getContents();
        $this->assertTrue($stream->eof());
    }

    public function testStreamIsNoLongerAtEofAfterRewinding() : void
    {
        $stream = new StringStream();
        $stream->write('hello');
        $stream->read(1);
        $this->assertTrue($stream->eof());
        $stream->rewind();
        $this->assertFalse($stream->eof());
    }

    public function testEmptyStreamHasNoSize() : void
    {
        $stream = new StringStream();
        $this->assertEquals(0, $stream->getSize());
    }

    public function testCanGetSizeOfDataInStream() : void
    {
        $stream = new StringStream('hello');
        $this->assertEquals(5, $stream->getSize());
    }

    public function testThrowsErrorForInvalidSeekOperation() : void
    {
        $stream = new StringStream('hello');
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'whence must be SEEK_SET, SEEK_CUR, or SEEK_END, got 546',
        );

        $stream->seek(2, 546);
    }

    #[TestWith([-1, SEEK_SET])]
    #[TestWith([-3, SEEK_CUR])]
    #[TestWith([-6, SEEK_END])]
    public function testSeekingBeforeStartThrowsAndKeepsPosition(
        int $offset,
        int $whence,
    ) : void
    {
        $stream = new StringStream('hello');
        $stream->seek(2);

        try {
            $stream->seek($offset, $whence);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame('Call to seek() failed.', $e->getMessage());
        }

        $this->assertSame(2, $stream->tell());
    }

    public function testFailedSeekKeepsEof() : void
    {
        $stream = new StringStream('hello');
        $stream->read(10);

        try {
            $stream->seek(-1);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
            // expected
        }

        $this->assertTrue($stream->eof());
        $this->assertSame(5, $stream->tell());
    }

    public function testSeekSetOpSetsToOffset() : void
    {
        $stream = new StringStream('hello');
        $stream->seek(2, SEEK_SET);
        $this->assertEquals(2, $stream->tell());
    }

    public function testSeekCurrentOpAddsOffset() : void
    {
        $stream = new StringStream('hello');
        $stream->seek(1);
        $stream->seek(2, SEEK_CUR);
        $this->assertEquals(3, $stream->tell());
    }

    public function testSeekEndOpAddsOffsetToEof() : void
    {
        $stream = new StringStream('hello');
        $stream->seek(-1, SEEK_END);
        $this->assertEquals(4, $stream->tell());
    }

    public function testRewindingStreamRetursPositionToStart() : void
    {
        $stream = new StringStream();
        $stream->write('hello');
        $stream->rewind();
        $this->assertEquals(0, $stream->tell());
    }

    public function testStreamWithNoDataHasNoContents() : void
    {
        $stream = new StringStream();
        $remainingData = $stream->getContents();
        $this->assertEquals('', $remainingData);
    }

    public function testStreamWithPositionAtStartReturnsAllData() : void
    {
        $stream = new StringStream('hello');
        $this->assertEquals('hello', $stream->getContents());
    }

    public function testStreamWithPositionNotAtStartReturnsRemamingContentsFromPositionToEof() : void
    {
        $stream = new StringStream('hello');
        $stream->seek(2);
        $remainingData = $stream->getContents();
        $this->assertEquals('llo', $remainingData);
    }

    public function testGettingContentsFromStreamAdvancesPosition() : void
    {
        $stream = new StringStream('hello');
        $stream->getContents();
        $this->assertEquals(5, $stream->tell());
    }

    public function testToStringKeepsPointerAndEof() : void
    {
        $stream = new StringStream('hello');
        $stream->read(10);
        $this->assertSame('hello', (string) $stream);
        $this->assertSame(5, $stream->tell());
        $this->assertTrue($stream->eof());
    }

    public function testSubString() : void
    {
        $stream = new StringStream('hello');
        $stream->seek(1);
        $this->assertSame('ll', $stream->subString(2, 2));
        $this->assertSame('llo', $stream->subString(-3));
        $this->assertSame('', $stream->subString(100));
        $this->assertSame('', $stream->subString(1, 0));
        $this->assertSame(1, $stream->tell());
    }

    public function testSubStringBeforeStartThrows() : void
    {
        $stream = new StringStream('hello');
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Call to subString() failed');
        $stream->subString(-6);
    }

    public function testSubStringNegativeLengthThrows() : void
    {
        $stream = new StringStream('hello');
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('length must be null or 0 or more, got -1');

        $stream->subString(0, -1);
    }

    public function testOpenAndClosed() : void
    {
        $stream = new StringStream('hello');
        $this->assertTrue($stream->isOpen());
        $this->assertFalse($stream->isClosed());
    }

    public function testClose() : void
    {
        $stream = new StringStream('hello');
        $stream->close();
        $this->assertFalse($stream->isOpen());
        $this->assertTrue($stream->isClosed());
        $this->assertSame([], $stream->metadata);
        $this->assertNull($stream->getSize());

        // closing again is a no-op
        $stream->close();
        $this->assertTrue($stream->isClosed());
    }

    /**
     * @param callable(StringStream) : mixed $call
     */
    #[DataProvider('provideClosedFailures')]
    public function testClosedFailures(callable $call) : void
    {
        $stream = new StringStream('hello');
        $stream->close();
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('stream is closed');
        $call($stream);
    }

    public function testMetadataMatchesMemory() : void
    {
        // everything php://memory reports, except that the wrapper is empty
        // as in 1.0 (claiming PHP's wrapper and URI would invite reopening an
        // unrelated, empty php://memory)
        $memory = fopen('php://memory', 'w+');
        assert(is_resource($memory));
        fwrite($memory, 'hello');
        rewind($memory);
        $stream = new StringStream('hello');
        $this->assertSame($this->memoryMetadata($memory), $stream->metadata);

        fread($memory, 10);
        $stream->read(10);
        $this->assertSame($this->memoryMetadata($memory), $stream->metadata);
    }

    /**
     * @param resource $memory
     * @return array<string, mixed>
     */
    protected function memoryMetadata(mixed $memory) : array
    {
        $metadata = stream_get_meta_data($memory);
        $metadata['wrapper_type'] = '';
        unset($metadata['uri']);
        $metadata['wrapper_data'] = null;
        return $metadata;
    }

    /**
     * @param list<list<mixed>> $ops
     */
    #[DataProvider('provideMemoryParity')]
    public function testMemoryParity(string $data, array $ops) : void
    {
        $memory = fopen('php://memory', 'w+');
        assert(is_resource($memory));
        fwrite($memory, $data);
        rewind($memory);
        $stream = new StringStream($data);

        foreach ($ops as $i => $op) {
            $name = $op[0] ?? null;

            assert(
                in_array(
                    $name,
                    [
                        'write',
                        'read',
                        'seek',
                        'tell',
                        'eof',
                        'rewind',
                        'getContents',
                        'size',
                    ],
                    true,
                ),
            );

            $arg = $op[1] ?? null;
            assert(is_int($arg) || is_string($arg) || $arg === null);
            $whence = $op[2] ?? SEEK_SET;
            assert(is_int($whence));

            $expect = match ($name) {
                'write' => fwrite($memory, (string) $arg),
                'read' => fread($memory, max(1, (int) $arg)),
                'seek' => fseek($memory, (int) $arg, $whence),
                'tell' => ftell($memory),
                'eof' => feof($memory),
                'rewind' => rewind($memory),
                'getContents' => stream_get_contents($memory),
                'size' => fstat($memory)['size'] ?? null,
            };

            $actual = match ($name) {
                'write' => $stream->write((string) $arg),
                'read' => $stream->read(max(1, (int) $arg)),
                'seek' => $stream->seek((int) $arg, $whence),
                'tell' => $stream->tell(),
                'eof' => $stream->eof(),
                'rewind' => $stream->rewind(),
                'getContents' => $stream->getContents(),
                'size' => $stream->getSize(),
            };

            // seek() and rewind() return void; fseek() and rewind() report success
            if ($name === 'seek') {
                $expect = $expect === 0 ? null : $expect;
            }

            if ($name === 'rewind') {
                $expect = $expect === true ? null : $expect;
            }

            $this->assertSame($expect, $actual, "op #{$i}: {$name}");
        }
    }
}
