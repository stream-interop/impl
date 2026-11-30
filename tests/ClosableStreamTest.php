<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use PHPUnit\Framework\Attributes\DataProvider;
use StreamInterop\Interface\ClosableStream;

/**
 * ClosableStream: implementations SHOULD NOT throw when the encapsulated
 * resource is already closed.
 */
class ClosableStreamTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function provideClosableClasses() : array
    {
        return [
            'ReadableFile' => ['ReadableFile'],
            'ReadWriteFile' => ['ReadWriteFile'],
            'WritableFile' => ['WritableFile'],
            'ReadonlyFileStream' => ['ReadonlyFileStream'],
            'StringStream' => ['StringStream'],
        ];
    }

    #[DataProvider('provideClosableClasses')]
    public function testRepeatedCloseDoesNotThrow(string $class) : void
    {
        $stream = $this->newOpenStream($class);
        $this->assertTrue($stream->isOpen());
        $stream->close();
        $stream->close();
        $this->assertTrue($stream->isClosed());
    }

    public function testCloseAfterTheResourceWasClosedFromOutsideDoesNotThrow() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');

        foreach ([new ReadWriteFile($file), new WritableFile($file)] as $stream) {
            $this->assertTrue($stream->isOpen());
            fclose($stream->resource);
            $stream->close();
            $this->assertTrue($stream->isClosed());
        }
    }

    private function newOpenStream(string $class) : ClosableStream
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'hello');

        return match ($class) {
            'ReadableFile' => new ReadableFile($file),
            'ReadWriteFile' => new ReadWriteFile($file),
            'WritableFile' => new WritableFile($file),
            'ReadonlyFileStream' => new ReadonlyFileStream($file),
            'StringStream' => new StringStream('hello'),
            default => throw new \LogicException("unknown class {$class}"),
        };
    }
}
