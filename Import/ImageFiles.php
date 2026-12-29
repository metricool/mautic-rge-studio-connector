<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Import;

use Psr\Log\LoggerInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

class ImageFiles
{
    /**
     * Error of the rename that was tried in a folder, or null when the folder took it, by folder.
     *
     * @var array<string, string|null>
     */
    private array $renameErrors = [];

    /**
     * Build the file operations of the image folder.
     *
     * @param LoggerInterface $logger     Mautic logger, which receives the PHP error of every failed operation
     * @param string|null     $lockFolder Folder for the lock files, null for the system's temporary folder
     */
    public function __construct(
        private LoggerInterface $logger,
        private ?string $lockFolder = null,
    ) {
    }

    /**
     * Create a folder and its parents when missing.
     *
     * @param string $directory Folder to create
     *
     * @return void
     */
    public function createFolder(string $directory): void
    {
        if (!is_dir($directory)) {
            $this->attempt(static fn (): bool => mkdir($directory, 0775, true), 'the image folder could not be created.', ['path' => $directory]);
        }
    }

    /**
     * Remove a temporary file.
     *
     * @param string $path File to remove
     *
     * @return void
     */
    public function remove(string $path): void
    {
        $this->attempt(static fn (): bool => unlink($path), 'a temporary image file could not be removed.', ['path' => $path]);
    }

    /**
     * Give an image its final name, which comes from its content.
     *
     * A file that already has the name and the right size is the same image, so it stays. One of another size is what an
     * import that was stopped left, so it is replaced. The image is renamed, or copied in a folder that takes no rename,
     * such as a mounted S3 bucket.
     *
     * @param string $from     File to move
     * @param string $to       Final name
     * @param float  $deadline Unix time with microseconds when waiting for another import must stop
     *
     * @return bool Whether the image has its final name
     */
    public function move(string $from, string $to, float $deadline): bool
    {
        $folder = dirname($to);
        $error  = $this->canRenameIn($folder) ? $this->renameErrorOf($from, $to) : $this->lockedCopyErrorOf($from, $to, $deadline);
        if (null !== $error) {
            $this->logFailure('an image could not be saved in the media folder.', array_filter(['from' => $from, 'to' => $to, 'rename_error' => $this->renameErrors[$folder] ?? null]), $error);

            return false;
        }

        if (is_file($from)) {
            $this->remove($from);
        }

        return true;
    }

    /**
     * Let every user of the server read a saved image, the web server included.
     *
     * A mounted S3 bucket sets the permissions of its files itself and rejects a change. That is only logged when the
     * group cannot read the image.
     *
     * @param string $path Saved image
     *
     * @return void
     */
    public function makeReadable(string $path): void
    {
        $error = $this->errorOf(static fn (): bool => chmod($path, 0644));
        clearstatcache();
        if (null !== $error && !(is_file($path) && 0 !== (fileperms($path) & 0040))) {
            $this->logFailure('a saved image could not be made readable.', ['path' => $path], $error);
        }
    }

    /**
     * Append bytes to an open file.
     *
     * @param resource $handle  Open file
     * @param string   $content Bytes to append
     *
     * @return bool Whether every byte was written
     */
    public function write(mixed $handle, string $content): bool
    {
        return $this->attempt(static fn (): bool => strlen($content) === fwrite($handle, $content), 'a downloaded image could not be written.', ['bytes' => strlen($content)]);
    }

    /**
     * Whether files can be renamed in a folder, tried once with a file of one byte.
     *
     * An empty file would not do, because a mounted S3 bucket creates it some time after it is closed. A folder where the
     * file cannot be written may be such a bucket, so it counts as one that takes no rename until the next save tries
     * again.
     *
     * @param string $folder Folder of the final names
     *
     * @return bool
     */
    private function canRenameIn(string $folder): bool
    {
        if (!array_key_exists($folder, $this->renameErrors)) {
            $testFile    = $folder.'/.rge'.bin2hex(random_bytes(8));
            $renamedFile = $testFile.'.renamed';
            if (null !== $this->errorOf(static fn (): bool => 1 === file_put_contents($testFile, '1'))) {
                return false;
            }

            $this->renameErrors[$folder] = $this->errorOf(static fn (): bool => rename($testFile, $renamedFile));
            $this->remove(null === $this->renameErrors[$folder] ? $renamedFile : $testFile);
        }

        return null === $this->renameErrors[$folder];
    }

    /**
     * Rename an image to its final name and give the error.
     *
     * Nobody sees a part of the image under that name, so this needs no lock. An image in another folder is first copied
     * under a temporary name beside its final one.
     *
     * @param string $from File to rename
     * @param string $to   Final name
     *
     * @return string|null The error, or null when the image has its final name
     */
    private function renameErrorOf(string $from, string $to): ?string
    {
        if ($this->isWholeCopy($from, $to)) {
            return null;
        }

        $folder = dirname($to);
        if (realpath(dirname($from)) === realpath($folder)) {
            return $this->errorOf(static fn (): bool => rename($from, $to));
        }

        $copy  = $folder.'/.rge'.bin2hex(random_bytes(8));
        $error = $this->copyErrorOf($from, $copy) ?? $this->errorOf(static fn (): bool => rename($copy, $to));
        if (null !== $error && is_file($copy)) {
            $this->remove($copy);
        }

        return $error;
    }

    /**
     * Copy an image to its final name while no other import of this server does, and give the error.
     *
     * On a mounted S3 bucket an import sees the file that another one is still writing.
     *
     * @param string $from     File to copy
     * @param string $to       Final name
     * @param float  $deadline Unix time with microseconds when waiting for another import must stop
     *
     * @return string|null The error, or null when the image has its final name
     */
    private function lockedCopyErrorOf(string $from, string $to, float $deadline): ?string
    {
        try {
            $lock  = $this->acquireLock($to, $deadline);
            $error = $this->isWholeCopy($from, $to) ? null : $this->copyErrorOf($from, $to);
            $lock->release();

            return $error;
        } catch (LockException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * Wait until no other import of this server saves an image under this name. The names share 256 lock files.
     *
     * @param string $path     Final name of the image
     * @param float  $deadline Unix time with microseconds when waiting must stop
     *
     * @return LockInterface The lock to release
     *
     * @throws LockException When the server gives no lock, or another import keeps it until the deadline
     */
    private function acquireLock(string $path, float $deadline): LockInterface
    {
        $lock = (new LockFactory(new FlockStore($this->lockFolder)))->createLock('rge-studio-image-'.substr(hash('sha256', $path), 0, 2));
        while (!$lock->acquire()) {
            if (microtime(true) >= $deadline) {
                throw new LockConflictedException('Another import kept the lock until the time limit.');
            }
            usleep(20000);
        }

        return $lock;
    }

    /**
     * Copy a file and give the error, after removing a copy that is not whole.
     *
     * The size is what counts, because a mounted S3 bucket can lose a file while it is closed, without a PHP error.
     *
     * @param string $from File to copy
     * @param string $to   Name of the copy
     *
     * @return string|null The error, or null when the copy is whole
     */
    private function copyErrorOf(string $from, string $to): ?string
    {
        $error = $this->errorOf(static fn (): bool => copy($from, $to));
        if ($this->isWholeCopy($from, $to)) {
            return null;
        }
        if (is_file($to)) {
            $this->remove($to);
        }

        return $error ?? 'The copy is not whole.';
    }

    /**
     * Whether a file exists with the size of the original.
     *
     * @param string $original File that is whole
     * @param string $copy     File to compare
     *
     * @return bool
     */
    private function isWholeCopy(string $original, string $copy): bool
    {
        clearstatcache();

        return is_file($copy) && filesize($original) === filesize($copy);
    }

    /**
     * Run a file operation, turning its PHP error into a log entry instead of letting it pass unseen.
     *
     * @param callable(): bool     $operation Operation that tells whether it succeeded
     * @param string               $failure   End of the log message when it fails
     * @param array<string, mixed> $context   Log context
     *
     * @return bool Whether the operation succeeded
     */
    private function attempt(callable $operation, string $failure, array $context): bool
    {
        $error = $this->errorOf($operation);
        if (null === $error) {
            return true;
        }

        $this->logFailure($failure, $context, $error);

        return false;
    }

    /**
     * Run a file operation and give its PHP error.
     *
     * @param callable(): bool $operation Operation that tells whether it succeeded
     *
     * @return string|null The error, or null when the operation succeeded
     */
    private function errorOf(callable $operation): ?string
    {
        try {
            return true === ErrorHandler::call($operation) ? null : 'The operation failed without a PHP error.';
        } catch (\ErrorException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * Log a file operation that failed.
     *
     * @param string               $failure End of the log message
     * @param array<string, mixed> $context Log context
     * @param string               $error   PHP error of the operation
     *
     * @return void
     */
    private function logFailure(string $failure, array $context, string $error): void
    {
        $this->logger->warning('RGE Studio connector: '.$failure, $context + ['error' => $error]);
    }
}
