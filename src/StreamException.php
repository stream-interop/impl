<?php
declare(strict_types=1);

namespace StreamInterop\Impl;

use RuntimeException;
use StreamInterop\Interface\StreamThrowable;

class StreamException extends RuntimeException implements StreamThrowable
{
}
