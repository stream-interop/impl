<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use StreamInterop\Interface\StreamThrowable;

class ImmutableFileStreamTest extends TestCase
{
    public function testAffordsNothingImmutabilityForbids() : void
    {
        $actual = array_values(class_implements(ImmutableFileStream::class));
        sort($actual);

        $expect = [
            'StreamInterop\Interface\ImmutableStream',
            'StreamInterop\Interface\ReadonlyStream',
            'StreamInterop\Interface\SizableStream',
            'StreamInterop\Interface\Stream',
            'StreamInterop\Interface\StringableStream',
            'Stringable',
        ];

        $this->assertSame($expect, $actual);
    }

    public function testFromPath() : void
    {
        $stream = new ImmutableFileStream($this->fakeFile());
        $expect = 'The quick brown fox jumps over the lazy dog.';
        $first = (string) $stream;
        $second = (string) $stream;
        $this->assertSame($expect, rtrim($first));
        $this->assertSame($first, $second);
        $this->assertSame('quick', $stream->subString(4, 5));
        $this->assertSame('dog.', $stream->subString(-5, 4));
        $this->assertSame(filesize($this->fakeFile()), $stream->getSize());
    }

    public function testFromResource() : void
    {
        $origin = $this->fopenFakeFile('r');
        fread($origin, 4);
        $stream = new ImmutableFileStream($origin);
        $this->assertSame(file_get_contents($this->fakeFile()), (string) $stream);
        $this->assertSame(4, ftell($origin));
    }

    public function testOriginChangesNotReflected() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'foo bar');
        $stream = new ImmutableFileStream($file);
        file_put_contents($file, 'baz dib');
        $this->assertSame('foo bar', (string) $stream);
        $this->assertSame(7, $stream->getSize());
    }

    public function testMetadataStable() : void
    {
        $stream = new ImmutableFileStream($this->fakeFile());
        $before = $stream->metadata;
        $stream->subString(-5);
        (string) $stream;
        $this->assertSame($before, $stream->metadata);
        $this->assertFalse($this->metaValue($stream->metadata, 'eof'));
    }

    public function testSubStringBeforeStart() : void
    {
        $stream = new ImmutableFileStream($this->fakeFile());

        try {
            $stream->subString(-1000);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString('subString()', $e->getMessage());
        }

        $this->assertSame('The', $stream->subString(0, 3));
    }

    public function testEmpty() : void
    {
        $file = $this->tmpFile();
        $stream = new ImmutableFileStream($file);
        $this->assertSame('', (string) $stream);
        $this->assertSame(0, $stream->getSize());
    }

    public function testReconstructNotAllowed() : void
    {
        $stream = new ImmutableFileStream($this->fakeFile());
        $file = $this->tmpFile();
        file_put_contents($file, 'EVIL');

        try {
            $stream->__construct($file);
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable $e) {
            $this->assertSame(
                'Cannot re-initialize an immutable stream.',
                $e->getMessage(),
            );
        }

        $this->assertSame(file_get_contents($this->fakeFile()), (string) $stream);
    }

    public function testClosingTheOpenedSourceCapturesItsWarning() : void
    {
        WarningCloseWrapper::register();

        $stream = new ImmutableFileStream('warnclose://foo');
        $this->assertSame('', (string) $stream);

        $this->convertingWarnings(
            fn () => new ImmutableFileStream('warnclose://foo'),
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
            new ImmutableFileStream('warnclose://foo');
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

        $stream = new ImmutableFileStream('/no/such/file');
    }

    public function testPhpInputSeeksCorrectlyWhenPhpReadsTheBodyOnDemand() : void
    {
        $code = <<<'PHP'
            $stream = new \StreamInterop\Impl\ImmutableFileStream('php://input');
            echo json_encode([
                $stream->subString(10000, 5),
                $stream->subString(10000, 5),
                $stream->subString(-5),
                $stream->subString(-5),
                $stream->subString(0, 3),
                strlen((string) $stream),
            ]);
            PHP;

        $body = '';

        foreach (range('A', 'T') as $letter) {
            $body .= str_repeat($letter, 1000);
        }

        foreach (['PUT', 'PATCH', 'POST'] as $method) {
            $actual = $this->runCgi($method, $body, $code);

            $this->assertSame(
                '["KKKKK","KKKKK","TTTTT","TTTTT","AAA",20000]',
                $actual,
                $method,
            );
        }
    }

    public function testFilterUriWithoutResourceIsAStreamThrowable() : void
    {
        foreach ([
            'php://filter/read=string.rot13',
            'php://filter/Resource=' . __FILE__,
        ] as $uri) {
            try {
                new ImmutableFileStream($uri);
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
