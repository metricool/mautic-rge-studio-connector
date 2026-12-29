<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Import;

/**
 * Stands in for a folder on a mounted S3 bucket. It takes no rename, no new permissions and nothing on a file that is
 * still open, as Mountpoint for Amazon S3 does.
 */
final class MountedBucketWrapper
{
    public const PREFIX = 'mounted-bucket://';

    /**
     * Step that fails while a file is written, or null for none. The step open rejects every file. The steps silent, write
     * and close lose all bytes but the first, so they never break a file of one byte.
     */
    public static ?string $brokenStep = null;

    /**
     * Called before each write of more than one byte.
     *
     * @var (\Closure(): void)|null
     */
    public static ?\Closure $beforeWrite = null;

    /**
     * Number of renames that were tried.
     */
    public static int $renameCount = 0;

    /**
     * @var resource|null
     */
    public $context;

    /**
     * @var array<string, true>
     */
    private static array $openPaths = [];

    /**
     * @var resource|null
     */
    private $handle;

    private string $path = '';

    private bool $canLoseBytes = false;

    /**
     * Let PHP open paths that start with the prefix.
     *
     * @return void
     */
    public static function start(): void
    {
        self::$brokenStep  = null;
        self::$beforeWrite = null;
        self::$renameCount = 0;
        self::$openPaths   = [];
        stream_wrapper_register(rtrim(self::PREFIX, ':/'), self::class);
    }

    /**
     * Remove the prefix from PHP again.
     *
     * @return void
     */
    public static function stop(): void
    {
        stream_wrapper_unregister(rtrim(self::PREFIX, ':/'));
    }

    /**
     * Open a file that is not open yet, to read it or to write all of it.
     *
     * @param string $path Path with the prefix
     * @param string $mode Mode of fopen
     *
     * @return bool
     */
    public function stream_open(string $path, string $mode): bool
    {
        $this->path = self::realPath($path);
        if (!in_array($mode, ['rb', 'wb'], true) || isset(self::$openPaths[$this->path])) {
            return false;
        }
        if ('wb' === $mode && 'open' === self::$brokenStep) {
            return false;
        }

        $this->handle                 = fopen($this->path, $mode) ?: null;
        self::$openPaths[$this->path] = true;

        return null !== $this->handle;
    }

    /**
     * Read from the open file.
     *
     * @param int<1, max> $length Most bytes to read
     *
     * @return string
     */
    public function stream_read(int $length): string
    {
        return null === $this->handle ? '' : (string) fread($this->handle, $length);
    }

    /**
     * Write to the open file.
     *
     * @param string $content Bytes to write
     *
     * @return int
     */
    public function stream_write(string $content): int
    {
        $this->canLoseBytes = strlen($content) > 1;
        if ($this->canLoseBytes && null !== self::$beforeWrite) {
            (self::$beforeWrite)();
        }
        if (null === $this->handle) {
            return 0;
        }

        fwrite($this->handle, null === self::$brokenStep ? $content : substr($content, 0, 1));
        if ($this->canLoseBytes && 'write' === self::$brokenStep) {
            $this->stream_close();
            trigger_error('copy(): Write failed: Input/output error', E_USER_WARNING);
        }

        return strlen($content);
    }

    /**
     * Tell whether the open file is read to its end.
     *
     * @return bool
     */
    public function stream_eof(): bool
    {
        return null === $this->handle || feof($this->handle);
    }

    /**
     * Give the details of the open file.
     *
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return null === $this->handle ? false : fstat($this->handle);
    }

    /**
     * Close the open file.
     *
     * @return void
     */
    public function stream_close(): void
    {
        if (null !== $this->handle) {
            fclose($this->handle);
        }
        $this->handle = null;
        unset(self::$openPaths[$this->path]);
        if ($this->canLoseBytes && 'close' === self::$brokenStep) {
            trigger_error('copy(): Close failed: Input/output error', E_USER_WARNING);
        }
    }

    /**
     * Reject new permissions.
     *
     * @param string $path   Path with the prefix
     * @param int    $option Detail to change
     * @param mixed  $value  New value
     *
     * @return bool
     */
    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        trigger_error('chmod(): Operation not permitted', E_USER_WARNING);

        return false;
    }

    /**
     * Give the details of a file.
     *
     * @param string $path  Path with the prefix
     * @param int    $flags Flags of the call
     *
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        clearstatcache();

        return file_exists(self::realPath($path)) ? stat(self::realPath($path)) : false;
    }

    /**
     * Count and reject a rename.
     *
     * @param string $from Path with the prefix
     * @param string $to   New path with the prefix
     *
     * @return bool
     */
    public function rename(string $from, string $to): bool
    {
        ++self::$renameCount;
        trigger_error('rename('.$from.','.$to.'): Function not implemented', E_USER_WARNING);

        return false;
    }

    /**
     * Remove a file that is not open.
     *
     * @param string $path Path with the prefix
     *
     * @return bool
     */
    public function unlink(string $path): bool
    {
        if (isset(self::$openPaths[self::realPath($path)])) {
            trigger_error('unlink('.$path.'): Operation not permitted', E_USER_WARNING);

            return false;
        }

        return unlink(self::realPath($path));
    }

    /**
     * Path on the disk of the test.
     *
     * @param string $path Path with the prefix
     *
     * @return string
     */
    private static function realPath(string $path): string
    {
        return substr($path, strlen(self::PREFIX));
    }
}
