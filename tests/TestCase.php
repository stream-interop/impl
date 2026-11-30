<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /**
     * @var string[]
     */
    private array $tmpFiles = [];

    protected function tearDown() : void
    {
        foreach ($this->tmpFiles as $tmpFile) {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    /**
     * @return non-empty-string
     */
    protected function fakeFile() : string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'fake-file.txt';
    }

    /**
     * @return resource
     */
    protected function fopenFakeFile(string $mode) : mixed
    {
        $resource = fopen($this->fakeFile(), $mode);
        assert(is_resource($resource));
        return $resource;
    }

    /**
     * Opens a pipe from a process that prints "hello", portably (no printf
     * on Windows).
     *
     * @return resource
     */
    protected function popenHello() : mixed
    {
        $command = escapeshellarg(PHP_BINARY)
            . ' -r '
            . escapeshellarg("echo 'hello';");

        $resource = popen($command, 'r');
        assert(is_resource($resource));
        return $resource;
    }

    /**
     * Returns a metadata value, or null if the key is absent; takes a plain
     * array so the check reads the same under any metadata_array shape.
     *
     * @param array<string, mixed> $metadata
     */
    protected function metaValue(array $metadata, string $key) : mixed
    {
        return $metadata[$key] ?? null;
    }

    /**
     * Runs a callable under a handler that turns every warning or notice
     * into an ErrorException, as many frameworks do.
     */
    protected function convertingWarnings(callable $call) : mixed
    {
        set_error_handler(
            function (int $errno, string $errstr) : never {
                throw new \ErrorException($errstr, 0, $errno);
            },
        );

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Runs a callable under a handler that records every warning or notice
     * that reaches it, and swallows it.
     *
     * @return array{mixed, list<string>}
     */
    protected function recordingWarnings(callable $call) : array
    {
        $messages = [];

        set_error_handler(
            function (
                int $errno,
                string $errstr,
            ) use (&$messages) : bool {
                $messages[] = $errstr;

                return true;
            },
        );

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return [$result, $messages];
    }

    /**
     * Skips the test where a path does not exist, as /dev paths do not on
     * Windows.
     */
    protected function requirePath(string $path) : void
    {
        if (! file_exists($path)) {
            $this->markTestSkipped("This platform has no {$path}.");
        }
    }

    /**
     * Opens a directory as a plain read-only resource, as fopen() allows on
     * most platforms; every read from it then fails.
     *
     * @return resource
     */
    protected function fopenDirectory() : mixed
    {
        $resource = @fopen(__DIR__, 'rb');

        if (! is_resource($resource)) {
            $this->markTestSkipped('This platform cannot fopen() a directory.');
        }

        return $resource;
    }

    /**
     * Returns the name of a new empty temporary file, removed on tear-down.
     *
     * @return non-empty-string
     */
    protected function tmpFile() : string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'stream-interop-');
        assert(is_string($tmpFile));
        $this->tmpFiles[] = $tmpFile;
        return $tmpFile;
    }

    /**
     * Runs PHP code under php-cgi with a request body, as a web server
     * would, and returns what the code printed; skips the test where there
     * is no php-cgi next to the PHP binary.
     */
    protected function runCgi(string $method, string $body, string $code) : string
    {
        $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi';

        if (! is_executable($cgi)) {
            $this->markTestSkipped('There is no php-cgi to run.');
        }

        $script = $this->tmpFile();

        file_put_contents(
            $script,
            "<?php\nrequire "
                . var_export(dirname(__DIR__) . '/vendor/autoload.php', true)
                . ";\n{$code}\n",
        );

        $process = proc_open(
            [$cgi, '-q', '-f', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'REQUEST_METHOD' => $method,
                'CONTENT_LENGTH' => (string) strlen($body),
                'CONTENT_TYPE' => 'application/octet-stream',
                'REDIRECT_STATUS' => '1',
                'SCRIPT_FILENAME' => $script,
            ],
        );

        assert(is_resource($process));

        /** @var array<int, resource> $pipes */
        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        // drop the headers
        $parts = explode("\r\n\r\n", $output, 2);

        return $parts[1] ?? $output;
    }
}
