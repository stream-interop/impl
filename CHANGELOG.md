# Change Log

## 1.1.0

Fixes from review and from blind implementations of the interface, plus two
new classes.

New:

- _ImmutableFileStream_, an _ImmutableStream_ and _SizableStream_ over a
  private copy.

- _WritableFile_, a lazy-opening write-only file stream that truncates on the
  first write, as `fopen(..., 'w')` does on opening.

Behavior changes:

- _StringStream_ behaves as if it encapsulates `php://memory`: `write()`
  overwrites at the pointer, writing past the end fills the gap with null
  bytes, `eof()` is `true` only after a read past the end, and a `SEEK_CUR`
  seek past `PHP_INT_MAX` stops there. It also implements _StringableStream_
  and _ClosableStream_.

- `seek()` throws on failure, on an invalid `$whence`, and when the new
  position would be negative, and leaves the pointer where it was.

- `read()` throws on a length below 1, and `subString()` on a negative length.

- `read()` reads at most 1 MiB per call with `fread()`, and uses
  `stream_get_contents()` only for longer lengths on a seekable resource. On a
  userland wrapper it always uses `fread()`.

- `__toString()` and `subString()` restore the end-of-file state, throw when
  the read fails or the pointer cannot be restored, and no longer call
  `tell()`, `seek()`, `rewind()`, or `getContents()`, which extended classes
  may override.

- `getContents()` no longer throws, or drops a byte, at the end of a userland
  wrapper without `stream_stat()`.

- `tell()` on a closed resource throws a _StreamException_ instead of a
  _TypeError_.

- `getSize()` returns `null` on a closed resource, when `fstat()` fails, for a
  pipe, socket, or other non-regular file, and for a negative size.

- Readability and writability go by the first character of the mode, or a `+`,
  as PHP judges them.

- Streams reject directory handles, including `glob://`, `phar://`, `ftp://`,
  and userland ones, and refuse `serialize()` and `unserialize()`.

- PHP warnings from `fopen()`, `fread()`, `fwrite()`, `stream_get_contents()`,
  `stream_copy_to_stream()`, `fseek()`, `rewind()`, `fstat()`, `ftruncate()`,
  and `fclose()` are silenced, so a failure is a _StreamException_ that
  includes the warning. An empty result with a warning is a failure unless a
  1-byte `fread()` succeeds.

- A `php://filter` URI with no `/resource=` gives a _StreamException_ instead
  of an _Error_.

- _ReadonlyFileStream_ copies all of a seekable resource and restores its
  pointer, gives each clone its own copy, implements _ClosableStream_, and
  throws a _StreamException_ for a missing file or invalid source.

- _ReadonlyFileStream_, _ImmutableFileStream_, and _ReadableFile_ read
  `php://input` through once on opening, so seeking works where PHP reads the
  body on demand.

- _ReadonlyFileStream_ and _ImmutableFileStream_ drop a warning from closing a
  source they opened only to copy from.

- _ReadonlyFileStream_, _ImmutableFileStream_, _ReadWriteFileStream_, and
  _WritableFileStream_ refuse a second constructor call.

- An append-mode _ReadWriteFileStream_ moves the pointer to the end after a
  `write()` of one or more bytes, and keeps the end-of-file state.

- The lazy file streams report neither open nor closed, and a `null` size,
  when the file cannot be opened, instead of throwing. `close()` before first
  use does not open the file, and _ReadableFile_ and _ReadWriteFile_ serialize
  to their filename.

- _WritableFile_ truncates as `fopen(..., 'w')` would: not a `php://` target
  or a non-regular file such as `/dev/null`, and a descriptor path such as
  `/dev/stdout` by reopening it. It finds a `php://filter` target by the first
  `/resource=`, case-sensitively, and retries a failed truncation on the next
  write.

Other:

- _StreamException_ extends _RuntimeException_.

- Documentation fixes, including the File Streams introduction and the
  _ReadWriteFile_, _WritableFile_, and _StringStream_ sections.

## 1.0.1

Point composer to Stream-Interop 1.0, not 1.x@dev.

## 1.0.0

Stable release.

## 1.0.0-beta1

Ready for wide adoption.

## 1.0.0-alpha2

Extended public review.

## 1.0.0-alpha1

Ready for public review.

