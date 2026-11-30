<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use PHPUnit\Framework\Attributes\DataProvider;
use StreamInterop\Interface\StreamThrowable;

class WritableFileTest extends TestCase
{
    /**
     * @return array<string, array{string, int, string}>
     */
    public static function provideDescriptorTargets() : array
    {
        $targets = [
            '/dev/stdin' => ['/dev/stdin', 0],
            '/dev/stdout' => ['/dev/stdout', 1],
            '/dev/stderr' => ['/dev/stderr', 2],
            '/dev/fd/1' => ['/dev/fd/1', 1],
            '/dev/fd/2' => ['/dev/fd/2', 2],
            'file:///dev/stdout' => ['file:///dev/stdout', 1],
            '//dev//stdout' => ['//dev//stdout', 1],
            '/dev/./stdout' => ['/dev/./stdout', 1],
            'filter to /dev/stdout' => [
                'php://filter/write=string.toupper/resource=/dev/stdout',
                1,
            ],
        ];

        $cases = [];

        foreach ($targets as $name => [$target, $fd]) {
            foreach (['w', 'a'] as $mode) {
                $cases["{$name}, descriptor opened {$mode}"] = [
                    $target,
                    $fd,
                    $mode,
                ];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{non-empty-string}>
     */
    public static function provideReadOnlyTargets() : array
    {
        return [
            'php://memory' => ['php://memory'],
            'php://temp' => ['php://temp'],
            'php://temp/maxmemory' => ['php://temp/maxmemory:10'],
        ];
    }

    public function testOnlyWritingTruncates() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');
        $stream = new WritableFile($file);

        // none of these truncate the file
        $this->assertTrue($stream->isOpen());
        $this->assertFalse($stream->isClosed());
        $this->assertSame('cb', $stream->metadata['mode']);
        $this->assertSame(8, $stream->getSize());
        $clone = clone $stream;
        json_encode($stream);
        $this->assertSame('precious', file_get_contents($file));

        // the first write does
        $stream->write('Hello');
        $stream->close();
        $this->assertSame('Hello', file_get_contents($file));
    }

    public function testClonesWritingInTurn() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');
        $stream = new WritableFile($file);
        $clone = clone $stream;
        $stream->write('aa');
        $clone->write('b');
        $stream->close();
        $this->assertSame('aab', file_get_contents($file));
    }

    public function testCloseBeforeUse() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');
        $stream = new WritableFile($file);
        $stream->close();
        $this->assertTrue($stream->isClosed());

        try {
            $stream->write('x');
            $this->fail('Expected StreamThrowable');
        } catch (StreamThrowable) {
            // expected
        }

        $this->assertSame('precious', file_get_contents($file));
    }

    public function testWrite() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');
        $stream = new WritableFile($file);
        $this->assertSame(5, $stream->write('Hello'));
        $this->assertTrue($stream->isOpen());
        $stream->close();
        $this->assertSame('Hello', file_get_contents($file));
    }

    public function testCannotOpen() : void
    {
        $stream = new WritableFile('noSuchWrapper://foobar');
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Could not open cb resource for noSuchWrapper://foobar',
        );

        $stream->write('x');
    }

    public function testCloseTwice() : void
    {
        $stream = new WritableFile($this->tmpFile());
        $stream->write('x');
        $stream->close();
        $stream->close();
        $this->assertTrue($stream->isClosed());
    }

    public function testSerializeNotAllowed() : void
    {
        // reopening would truncate the file again
        $stream = new WritableFile($this->tmpFile());
        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Cannot serialize a stream that encapsulates a resource.',
        );

        serialize($stream);
    }

    public function testUnserializeNotAllowed() : void
    {
        $class = WritableFile::class;

        $payload = 'O:'
            . strlen($class)
            . ':"'
            . $class
            . '":1:{s:8:"filename";s:4:"/tmp";}';

        $this->expectException(StreamThrowable::class);

        $this->expectExceptionMessage(
            'Cannot unserialize a stream that encapsulates a resource.',
        );

        unserialize($payload);
    }

    public function testPhpOutputIsNotTruncated() : void
    {
        // fopen('php://output', 'w') cannot truncate, and does not need to
        $stream = new WritableFile('php://output');
        ob_start();

        try {
            $first = $stream->write('abc');
            $second = $stream->write('def');
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertSame(3, $first);
        $this->assertSame(3, $second);
        $this->assertSame('abcdef', $output);
    }

    public function testPhpStdoutIsNotTruncated() : void
    {
        // php://stdout duplicates a descriptor; ftruncate() on it would cut
        // the file that descriptor points to, which fopen('w') never does
        $log = $this->tmpFile();
        file_put_contents($log, "old line\n");

        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);

        $code = "require {$autoload};"
            . '$s = new StreamInterop\Impl\WritableFile("php://stdout");'
            . '$s->write("new line\n");';

        $pipes = [];

        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [1 => ['file', $log, 'a'], 2 => ['pipe', 'w']],
            $pipes,
        );

        assert(is_resource($process));

        /** @var array<int, resource> $pipes */
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), (string) $stderr);

        $this->assertSame("old line\nnew line\n", file_get_contents($log));
    }

    #[DataProvider('provideDescriptorTargets')]
    public function testDescriptorTargetsWriteAsFopenInWriteModeDoes(
        string $target,
        int $fd,
        string $mode,
    ) : void
    {
        $this->requirePath('/dev/stdout');

        // on macOS fopen('w') on /dev/stdout truncates nothing, and on Linux
        // it truncates the file behind it; the stream must do the same
        $expected = $this->writeFromChild($target, $fd, $mode, 'fopen');
        $actual = $this->writeFromChild($target, $fd, $mode, 'stream');
        $this->assertStringContainsStringIgnoringCase('third', $expected);
        $this->assertSame($expected, $actual);
    }

    public function testDescriptorTargetsNamedIndirectlyWriteAsFopenInWriteModeDoes() : void
    {
        $this->requirePath('/dev/stdout');

        // a symlink to /dev/stdout, and /dev/../dev/stdout, name the
        // descriptor as plainly as /dev/stdout does, where it is resolved to
        // /dev/fd/1, as on macOS
        $link = $this->tmpFile();
        unlink($link);
        symlink('/dev/stdout', $link);

        foreach ([$link, '/dev/../dev/stdout'] as $target) {
            foreach (['w', 'a'] as $mode) {
                $expected = $this->writeFromChild($target, 1, $mode, 'fopen');
                $actual = $this->writeFromChild($target, 1, $mode, 'stream');
                $this->assertStringContainsStringIgnoringCase('third', $expected);
                $this->assertSame($expected, $actual, "{$target}, {$mode}");
            }
        }
    }

    public function testDevNullIsWritable() : void
    {
        $this->requirePath('/dev/null');

        // ftruncate() fails on a character device on Linux, and fopen('w')
        // truncates nothing there
        $stream = new WritableFile('/dev/null');
        $this->assertSame(3, $stream->write('abc'));
        $this->assertSame(3, $stream->write('def'));
        $stream->close();
    }

    public function testCompressedTargetCannotBeWritten() : void
    {
        // compress.zlib:// refuses the 'c' mode that opens without
        // truncating
        $file = $this->tmpFile();
        $stream = new WritableFile("compress.zlib://{$file}");
        $this->expectException(StreamThrowable::class);
        $stream->write('abc');
    }

    public function testPhpFilterIsStillTruncated() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');

        $stream = new WritableFile(
            "php://filter/write=string.toupper/resource={$file}",
        );

        $stream->write('abc');
        $stream->close();
        $this->assertSame('ABC', file_get_contents($file));
    }

    public function testFilterTargetIsFoundByLowercaseResourceOnly() : void
    {
        // PHP takes the file from the first "/resource=" as written, so the
        // leading "/Resource=php://stdout" is only a filter name
        $expected = $this->tmpFile();
        $actual = $this->tmpFile();

        foreach ([$expected, $actual] as $file) {
            file_put_contents($file, 'OLDCONTENTS');
        }

        $uri = 'php://filter/Resource=php://stdout/resource=';

        $resource = @fopen($uri . $expected, 'wb');
        assert(is_resource($resource));
        fwrite($resource, 'new');
        fclose($resource);

        $stream = new WritableFile($uri . $actual);
        $stream->write('new');
        $stream->close();

        $this->assertSame('new', file_get_contents($expected));
        $this->assertSame('new', file_get_contents($actual));
    }

    public function testPhpFilterOfPhpOutputIsNotTruncated() : void
    {
        $stream = new WritableFile(
            'php://filter/write=string.toupper/resource=php://output',
        );

        ob_start();

        try {
            $stream->write('abc');
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertSame('ABC', $output);
    }

    public function testFailedTruncateIsNotSkippedOnTheNextWrite() : void
    {
        BareWrapper::register();
        BareWrapper::$files['bare://x'] = 'precious';
        $stream = new WritableFile('bare://x');

        // without stream_truncate() every write throws, and none writes over
        // stale bytes
        for ($i = 0; $i < 3; $i ++) {
            try {
                $stream->write('Hi');
                $this->fail('Expected StreamThrowable');
            } catch (StreamThrowable $e) {
                $this->assertStringContainsString(
                    'could not truncate',
                    $e->getMessage(),
                );
            }
        }

        $this->assertSame('precious', BareWrapper::$files['bare://x']);
    }

    public function testFailedTruncateLeaksNoWarning() : void
    {
        BareWrapper::register();
        BareWrapper::$files['bare://x'] = 'precious';
        $stream = new WritableFile('bare://x');

        [$caught, $warnings] = $this->recordingWarnings(
            function () use ($stream) {
                try {
                    $stream->write('Hi');
                    return false;
                } catch (StreamThrowable) {
                    return true;
                }
            },
        );

        $this->assertTrue($caught);
        $this->assertSame([], $warnings);
    }

    public function testFailedTruncateThrowsStreamThrowableWhenWarningsConvert() : void
    {
        BareWrapper::register();
        BareWrapper::$files['bare://x'] = 'precious';
        $stream = new WritableFile('bare://x');
        $this->expectException(StreamThrowable::class);
        $this->convertingWarnings(fn () => $stream->write('Hi'));
    }

    public function testTruncatesOnlyOnce() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');
        $stream = new WritableFile($file);

        // an empty first write still truncates
        $stream->write('');
        $this->assertSame('', file_get_contents($file));

        // later writes do not
        file_put_contents($file, 'xyz');
        $stream->write('a');
        $stream->close();
        $this->assertSame('ayz', file_get_contents($file));
    }

    public function testNestedPhpFilterToAFileIsTruncated() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'precious');

        $stream = new WritableFile(
            'php://filter/write=string.rot13/resource='
                . "php://filter/write=string.toupper/resource={$file}",
        );

        $stream->write('abc');
        $stream->close();
        $this->assertSame('NOP', file_get_contents($file));
    }

    /**
     * Runs a child PHP process whose descriptor $fd is a file opened in
     * $mode; the child writes a line to that descriptor, then two lines to
     * $target (through a WritableFile, or through fopen() in 'w' mode), then
     * another line to the descriptor, and this returns what the file holds.
     */
    private function writeFromChild(
        string $target,
        int $fd,
        string $mode,
        string $method,
    ) : string
    {
        $log = $this->tmpFile();
        file_put_contents($log, "old line\n");

        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        $target = var_export($target, true);

        $open = $method === 'stream'
            ? "\$s = new StreamInterop\\Impl\\WritableFile({$target});"
                . '$put = fn ($data) => $s->write($data);'
            : "\$f = fopen({$target}, 'w');"
                . '$put = fn ($data) => fwrite($f, $data);';

        $code = "require {$autoload};"
            . "\$fd = fopen('php://fd/{$fd}', 'w');"
            . 'fwrite($fd, "earlier, longer line\n");'
            . $open
            . '$put("second\n");'
            . '$put("third\n");'
            . 'fwrite($fd, "after\n");';

        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $spec[$fd] = ['file', $log, $mode];
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-r', $code], $spec, $pipes);
        assert(is_resource($process));

        /** @var array<int, resource> $pipes */
        $output = '';

        foreach ($pipes as $number => $pipe) {
            if ($number !== 0) {
                $output .= stream_get_contents($pipe);
            }

            fclose($pipe);
        }

        $this->assertSame(0, proc_close($process), $output);

        return (string) file_get_contents($log);
    }

    public function testRewindAfterADirectWriteLetsTheFirstWriteTruncate() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'OLD-CONTENT-OLD');
        $stream = new WritableFile($file);
        fwrite($stream->resource, 'direct');
        fflush($stream->resource);
        $this->assertSame('directNTENT-OLD', file_get_contents($file));

        // the pointer is the only sign of a prior write
        rewind($stream->resource);
        $stream->write('X');
        $stream->close();
        $this->assertSame('X', file_get_contents($file));
    }

    public function testDirectWriteWithoutRewindIsKept() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'OLD-CONTENT-OLD');
        $stream = new WritableFile($file);
        fwrite($stream->resource, 'direct');
        $stream->write('X');
        $stream->close();
        $this->assertSame('directXTENT-OLD', file_get_contents($file));
    }

    public function testSeekAwayFromTheStartBeforeTheFirstWriteDoesNotTruncate() : void
    {
        $file = $this->tmpFile();
        file_put_contents($file, 'OLD');
        $stream = new WritableFile($file);
        fseek($stream->resource, 0, SEEK_END);
        $stream->write('NEW');
        $stream->close();
        $this->assertSame('OLDNEW', file_get_contents($file));
    }

    /**
     * @param non-empty-string $target
     */
    #[DataProvider('provideReadOnlyTargets')]
    public function testMemoryAndTempTargetsOpenReadOnly(string $target) : void
    {
        // 'c' mode opens them read-only
        $stream = new WritableFile($target);
        $this->assertFalse($stream->isOpen());
        $this->assertFalse($stream->isClosed());
        $this->expectException(StreamThrowable::class);
        $this->expectExceptionMessage('Resource is not writable.');
        $stream->write('abc');
    }

    public function testCloseThrowsWhenFilterCannotFlush() : void
    {
        $file = $this->tmpFile();
        $stream = new WritableFile($file);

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

    public function testCloseCapturesFlushWarningWithoutHandler() : void
    {
        $file = $this->tmpFile();
        $stream = new WritableFile($file);

        stream_filter_append(
            $stream->resource,
            'convert.iconv.UTF-8.ASCII',
            STREAM_FILTER_WRITE,
        );

        $stream->write("caf\xC3");

        [$result, $messages] = $this->recordingWarnings(
            function () use ($stream) {
                try {
                    $stream->close();
                } catch (StreamThrowable) {
                    return 'thrown';
                }

                return 'returned';
            },
        );

        $this->assertSame('thrown', $result);
        $this->assertSame([], $messages);
    }

    public function testFilterUriWithoutResourceIsAStreamThrowable() : void
    {
        foreach ([
            'php://filter/read=string.rot13',
            'php://filter/Resource=' . __FILE__,
        ] as $uri) {
            $stream = new WritableFile($uri);
            $this->assertFalse($stream->isOpen(), $uri);
            $this->assertFalse($stream->isClosed(), $uri);
            $this->assertNull($stream->getSize(), $uri);
            $this->assertSame([], $stream->metadata, $uri);

            try {
                $stream->write('x');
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
        $stream = new WritableFile('/no/such/dir/file');
        $this->assertFalse($stream->isOpen());
        $this->assertFalse($stream->isClosed());

        try {
            $resource = $stream->resource;

            $this->fail(
                "Expected StreamThrowable, got " . get_debug_type($resource),
            );
        } catch (StreamThrowable $e) {
            $this->assertStringContainsString(
                'Could not open cb resource for /no/such/dir/file',
                $e->getMessage(),
            );
        }
    }
}
