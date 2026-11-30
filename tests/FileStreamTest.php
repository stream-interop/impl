<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use RuntimeException;
use StreamInterop\Interface\StreamThrowable;

class FileStreamTest extends TestCase
{
    protected function newFileStream() : FileStream
    {
        $resource = $this->fopenFakeFile('r');
        assert(is_resource($resource));
        return new FileStream($resource);
    }

    public function testResourceNotOpen() : void
    {
        $resource = $this->fopenFakeFile('r');
        fclose($resource);
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream), got resource (closed).',
        );

        $stream = new FileStream($resource);
    }

    public function testResourceNotValid() : void
    {
        $resource = stream_context_create();
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream), got resource (stream-context).',
        );

        $stream = new FileStream($resource);
    }

    public function testDirectoryHandleNotValid() : void
    {
        $resource = opendir(__DIR__);
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream), got directory handle.',
        );

        $stream = new FileStream($resource);
    }

    public function testGlobHandleNotValid() : void
    {
        $resource = opendir('glob://' . __DIR__ . '/*.php');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream), got directory handle.',
        );

        $stream = new FileStream($resource);
    }

    public function testUserlandDirectoryHandleNotValid() : void
    {
        DirWrapper::register();
        $resource = opendir('dirwrap://anything');
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream), got directory handle.',
        );

        $stream = new FileStream($resource);
    }

    public function testPharDirectoryHandleNotValid() : void
    {
        if (! extension_loaded('phar')) {
            $this->markTestSkipped('The phar extension is not loaded.');
        }

        $tar = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . uniqid('stream-interop-', true)
            . '.tar';

        $archive = new \PharData($tar);
        $archive['a/b.txt'] = 'hi';
        unset($archive);

        try {
            $classes = [
                FileStream::class,
                ConsumableFileStream::class,
                ReadableFileStream::class,
                ReadWriteFileStream::class,
                WritableFileStream::class,
            ];

            foreach ($classes as $class) {
                $resource = opendir('phar://' . $tar . '/a');
                assert(is_resource($resource));

                $this->assertSame(
                    'phar dir',
                    stream_get_meta_data($resource)['stream_type'],
                );

                try {
                    new $class($resource);
                    $this->fail("{$class} accepted a phar directory handle");
                } catch (StreamThrowable $e) {
                    $this->assertSame(
                        'Expected resource (stream), got directory handle.',
                        $e->getMessage(),
                    );
                }
            }
        } finally {
            @unlink($tar);
        }
    }

    public function testEveryReadingClassRejectsEveryDirectoryHandle() : void
    {
        DirWrapper::register();

        $classes = [
            ConsumableFileStream::class,
            ReadableFileStream::class,
            ReadWriteFileStream::class,
            WritableFileStream::class,
        ];

        foreach (['glob://' . __DIR__ . '/*.php', 'dirwrap://anything'] as $uri) {
            foreach ($classes as $class) {
                $resource = opendir($uri);
                assert(is_resource($resource));

                try {
                    new $class($resource);
                    $this->fail("{$class} accepted {$uri}");
                } catch (StreamThrowable $e) {
                    $this->assertSame(
                        'Expected resource (stream), got directory handle.',
                        $e->getMessage(),
                    );
                }
            }
        }
    }

    public function testPersistentStreamNotValid() : void
    {
        // ResourceStream requires a resource of type (stream) in 1.x
        $server = stream_socket_server('tcp://127.0.0.1:0');
        assert(is_resource($server));
        $name = (string) stream_socket_get_name($server, false);
        [$host, $port] = explode(':', $name);
        $resource = pfsockopen($host, (int) $port);
        assert(is_resource($resource));
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream), got resource (persistent stream).',
        );

        $stream = new FileStream($resource);
    }

    public function testSerializeNotAllowed() : void
    {
        // PHP would serialize the resource as 0
        $stream = $this->newFileStream();
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Cannot serialize a stream that encapsulates a resource.',
        );

        serialize($stream);
    }

    public function testUnserializeNotAllowed() : void
    {
        $class = FileStream::class;
        $payload = 'O:' . strlen($class) . ':"' . $class . '":0:{}';
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Cannot unserialize a stream that encapsulates a resource.',
        );

        unserialize($payload);
    }

    public function testExceptionIsRuntimeException() : void
    {
        $this->expectException(RuntimeException::class);

        /** @phpstan-ignore argument.type (intentionally not a resource) */
        $stream = new FileStream('not a resource');
    }

    public function testGetSize() : void
    {
        $expect = filesize($this->fakeFile());
        $actual = $this->newFileStream()->getSize();
        $this->assertSame($expect, $actual);
    }

    public function testGetSizeOfMemory() : void
    {
        $resource = fopen('php://memory', 'w+');
        assert(is_resource($resource));
        fwrite($resource, 'hello');
        $stream = new FileStream($resource);
        $this->assertSame(5, $stream->getSize());
    }

    public function testGetSizeOnClosed() : void
    {
        $resource = $this->fopenFakeFile('r');
        $stream = new FileStream($resource);
        fclose($resource);
        $this->assertNull($stream->getSize());
    }

    public function testGetSizeOfPipe() : void
    {
        $resource = $this->popenHello();
        usleep(200000); // on some platforms fstat() then reports 5
        $stream = new FileStream($resource);
        $this->assertNull($stream->getSize());
        pclose($resource);
    }

    public function testGetSizeWhenFstatReportsNoFileType() : void
    {
        // userland wrappers often report a size but no file type
        if (! in_array('statonly', stream_get_wrappers(), true)) {
            stream_wrapper_register('statonly', StatOnlyWrapper::class);
        }

        $resource = fopen('statonly://x', 'r');
        assert(is_resource($resource));
        $stream = new FileStream($resource);
        $this->assertSame(3, $stream->getSize());
    }

    public function testGetSizeIsNullWhenAWrapperReportsANegativeSize() : void
    {
        // a negative size is indeterminate
        if (! in_array('negsize', stream_get_wrappers(), true)) {
            stream_wrapper_register('negsize', NegativeSizeWrapper::class);
        }

        $resource = fopen('negsize://x', 'r');
        assert(is_resource($resource));
        $this->assertSame(-1, fstat($resource)['size'] ?? null);
        $stream = new FileStream($resource);
        $this->assertNull($stream->getSize());
    }

    public function testGetSizeWhenFstatFails() : void
    {
        $resource = fopen('compress.zlib://' . $this->fakeFile(), 'r');
        assert(is_resource($resource));
        $stream = new FileStream($resource);
        $this->assertNull($stream->getSize());
    }

    public function testGetSizeLeaksNoWarningWhenWrapperCannotStat() : void
    {
        // a userland wrapper with no stream_stat() makes fstat() warn
        BareWrapper::register();
        BareWrapper::$files['bare://x'] = 'hello';
        $resource = fopen('bare://x', 'r');
        assert(is_resource($resource));
        $stream = new FileStream($resource);

        [$size, $warnings] = $this->recordingWarnings(fn () => $stream->getSize());

        $this->assertNull($size);
        $this->assertSame([], $warnings);
        $this->assertNull($this->convertingWarnings(fn () => $stream->getSize()));
    }
}
