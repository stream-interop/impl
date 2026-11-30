<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\StreamThrowable;

class ReadonlyFileStreamTest extends TestCase
{
    /**
     * @var resource
     */
    protected mixed $origin;

    public function testFromResource() : void
    {
        $origin = $this->fopenFakeFile('r');
        $expect = stream_get_contents($origin);
        rewind($origin);
        $stream = new ReadonlyFileStream($origin);
        $this->assertSame($expect, (string) $stream);
    }

    public function testFromPartlyReadResource() : void
    {
        $origin = $this->fopenFakeFile('r');
        fread($origin, 4);
        $stream = new ReadonlyFileStream($origin);
        $this->assertSame(file_get_contents($this->fakeFile()), (string) $stream);
        $this->assertSame(0, $stream->tell());
        $this->assertSame(4, ftell($origin));
        $this->assertSame('quick', fread($origin, 5));
    }

    public function testFromNonSeekableResource() : void
    {
        $origin = $this->popenHello();
        $stream = new ReadonlyFileStream($origin);
        pclose($origin);
        $this->assertSame('hello', (string) $stream);
    }

    public function testFromPath() : void
    {
        $origin = $this->fakeFile();
        $expect = file_get_contents($origin);
        $stream = new ReadonlyFileStream($origin);
        $this->assertSame($expect, (string) $stream);
    }

    public function testOriginChangesNotReflected() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'foo bar');
        $stream = new ReadonlyFileStream($file);
        file_put_contents($file, 'baz dib');
        $this->assertSame('foo bar', (string) $stream);
    }

    public function testFromPhpInput() : void
    {
        $origin = 'php://input';
        $expect = file_get_contents($origin);
        $stream = new ReadonlyFileStream($origin);
        $this->assertSame($expect, (string) $stream);
        $this->assertSame('php://input', $stream->metadata['uri'] ?? null);
    }

    public function testPhpInputSeeksCorrectlyWhenPhpReadsTheBodyOnDemand() : void
    {
        $code = <<<'PHP'
            $stream = new \StreamInterop\Impl\ReadonlyFileStream('php://input');
            $clone = clone $stream;
            $out = [$stream->subString(-5), $stream->subString(10000, 5)];
            $stream->seek(-5, SEEK_END);
            $out[] = $stream->read(5);
            $stream->seek(10000);
            $out[] = $stream->read(5);
            $out[] = $stream->tell();
            $out[] = $clone->subString(-5);
            $clone->seek(15000);
            $out[] = $clone->read(5);
            $out[] = strlen($stream->getContents());
            echo json_encode($out);
            PHP;

        $body = '';

        foreach (range('A', 'T') as $letter) {
            $body .= str_repeat($letter, 1000);
        }

        foreach (['PUT', 'PATCH', 'POST'] as $method) {
            $actual = $this->runCgi($method, $body, $code);

            $this->assertSame(
                '["TTTTT","KKKKK","TTTTT","KKKKK",10005,"TTTTT","PPPPP",9995]',
                $actual,
                $method,
            );
        }
    }

    public function testCloneOfPhpInputOpensItsOwnHandle() : void
    {
        $stream = new ReadonlyFileStream('php://input');
        $clone = clone $stream;
        $this->assertSame('php://input', $clone->metadata['uri'] ?? null);
        $this->assertSame((string) $stream, (string) $clone);

        // php://input is empty under the CLI, so compare the handles directly
        $this->assertNotSame(
            get_resource_id($this->resourceOf($stream)),
            get_resource_id($this->resourceOf($clone)),
        );
    }

    public function testReconstructNotAllowed() : void
    {
        $stream = new ReadonlyFileStream($this->fakeFile());
        $file = $this->tmpFile();
        file_put_contents($file, 'EVIL');

        try {
            $stream->__construct($file);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame(
                'Cannot re-initialize a readonly stream.',
                $e->getMessage(),
            );
        }

        $this->assertSame(file_get_contents($this->fakeFile()), (string) $stream);
    }

    public function testFromWriteOnlyResourceUnderStrictErrorHandler() : void
    {
        $origin = fopen($this->tmpFile(), 'w');
        assert(is_resource($origin));
        $this->assertCopyFailsCleanly($origin);
    }

    public function testCopyThatWarnsFails() : void
    {
        // stream_copy_to_stream() returns 0 here, with a warning
        WarningReadWrapper::register();
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Could not copy resource: simulated read failure',
        );

        new ReadonlyFileStream('warnread://x');
    }

    public function testFromDirectoryUnderStrictErrorHandler() : void
    {
        $this->fopenDirectory();
        $this->assertCopyFailsCleanly(__DIR__);
    }

    public function testOpenResourceIsStillTheHook() : void
    {
        $stream = new class ($this->fakeFile()) extends ReadonlyFileStream {
            /**
             * @var string[]
             */
            public array $opened = [];

            protected function openResource(string $filename, string $mode) : mixed
            {
                $this->opened[] = "{$filename} {$mode}";
                return parent::openResource($filename, $mode);
            }
        };

        $this->assertSame(
            [$this->fakeFile() . ' rb', 'php://memory w+b'],
            $stream->opened,
        );
    }

    /**
     * @param string|resource $source
     */
    protected function assertCopyFailsCleanly(mixed $source) : void
    {
        set_error_handler(
            function (int $errno, string $errstr) : never {
                throw new \ErrorException($errstr, 0, $errno);
            },
        );

        try {
            new ReadonlyFileStream($source);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString(
                'Could not copy resource',
                $e->getMessage(),
            );
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return resource
     */
    protected function resourceOf(ReadonlyFileStream $stream) : mixed
    {
        $resource = (new \ReflectionProperty(FileStream::class, 'resource'))
            ->getValue($stream);

        assert(is_resource($resource));
        return $resource;
    }

    public function testFailedCopyClosesTheOpenedSource() : void
    {
        // with exception arguments kept, the exception would otherwise hold
        // the opened source open until it is gone
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        WarningReadWrapper::register();
        WarningReadWrapper::$closes = 0;

        try {
            new ReadonlyFileStream('warnread://x');
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame(1, WarningReadWrapper::$closes);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }

    public function testClosingTheOpenedSourceCapturesItsWarning() : void
    {
        WarningCloseWrapper::register();

        $stream = new ReadonlyFileStream('warnclose://foo');
        $this->assertSame('', (string) $stream);

        $this->convertingWarnings(
            fn () => new ReadonlyFileStream('warnclose://foo'),
        );

        $seen = [];

        set_error_handler(function (
            int $errno,
            string $errstr,
        ) use (&$seen) : bool {
            $seen[] = $errstr;

            return true;
        });

        try {
            new ReadonlyFileStream('warnclose://foo');
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $seen);
    }

    public function testMissingFile() : void
    {
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Could not open rb resource for /no/such/file',
        );

        $stream = new ReadonlyFileStream('/no/such/file');
    }

    public function testMissingFileUnderStrictErrorHandler() : void
    {
        // a handler that turns warnings into exceptions, ignoring
        // error_reporting(), as some frameworks do
        set_error_handler(
            function (int $errno, string $errstr) : never {
                throw new \ErrorException($errstr, 0, $errno);
            },
        );

        try {
            new ReadonlyFileStream('/no/such/file');
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString(
                'No such file or directory',
                $e->getMessage(),
            );
        } finally {
            restore_error_handler();
        }
    }

    public function testEmptyPath() : void
    {
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Could not open rb resource for ""');
        new ReadonlyFileStream('');
    }

    public function testInvalidSource() : void
    {
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream) or string, got int.',
        );

        /** @phpstan-ignore argument.type (intentionally invalid source) */
        $stream = new ReadonlyFileStream(123);
    }

    public function testClosedSource() : void
    {
        $origin = $this->fopenFakeFile('r');
        fclose($origin);
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Expected resource (stream) or string, got resource (closed).',
        );

        $stream = new ReadonlyFileStream($origin);
    }

    public function testClose() : void
    {
        $stream = new ReadonlyFileStream($this->fakeFile());
        $clone = clone $stream;
        $stream->close();
        $this->assertTrue($stream->isClosed());
        $this->assertSame([], $stream->metadata);

        // closing again is a no-op
        $stream->close();

        // the clone has its own copy, still open
        $this->assertTrue($clone->isOpen());
        $this->assertSame('The', $clone->read(3));

        $this->expectException(StreamThrowable::class);
        $stream->read(1);
    }

    public function testCloneIsIndependent() : void
    {
        $stream = new ReadonlyFileStream($this->fakeFile());
        $stream->seek(4);
        $clone = clone $stream;

        // the clone starts where the original was
        $this->assertSame(4, $clone->tell());
        $this->assertSame('quick', $clone->read(5));

        // reading the clone does not move the original
        $this->assertSame(4, $stream->tell());
        $this->assertSame('quick', $stream->read(5));
    }

    public function testFilterUriWithoutResourceIsAStreamThrowable() : void
    {
        foreach ([
            'php://filter/read=string.rot13',
            'php://filter/Resource=' . __FILE__,
        ] as $uri) {
            try {
                new ReadonlyFileStream($uri);
                $this->fail("Expected StreamThrowable for {$uri}");
            } catch (StreamThrowable $e) {
                $this->assertStringContainsString(
                    'No URL resource specified',
                    $e->getMessage(),
                );
            }
        }
    }
}
