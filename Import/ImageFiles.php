<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Import;

use Psr\Log\LoggerInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

class ImageFiles
{
    /**
     * Error of the first rename that a folder rejected, by folder.
     *
     * @var array<string, string>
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
     * import that was stopped left, so it is replaced. The imports of one server take turns on a name, because on a
     * mounted S3 bucket they can see a file that another one is still writing.
     *
     * @param string $from File to move
     * @param string $to   Final name
     *
     * @return bool Whether the image has its final name
     */
    public function move(string $from, string $to): bool
    {
        $lock = $this->acquireLock($to);
        try {
            $isSaved = $this->isWholeCopy($from, $to) || $this->renameImage($from, $to) || $this->copyImage($from, $to);
        } finally {
            $lock?->release();
        }

        if ($isSaved && is_file($from)) {
            $this->remove($from);
        }

        return $isSaved;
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
     * Wait until no other import of this server saves an image under this name.
     *
     * The names share 256 lock files. Without a lock the image is still saved.
     *
     * @param string $path Final name of the image
     *
     * @return LockInterface|null The lock to release, or null when the server gives none
     */
    private function acquireLock(string $path): ?LockInterface
    {
        try {
            $lock = (new LockFactory(new FlockStore($this->lockFolder)))->createLock('rge-studio-image-'.substr(hash('sha256', $path), 0, 2));
            $lock->acquire(true);

            return $lock;
        } catch (LockException $exception) {
            $this->logFailure('an image is saved without a lock.', ['path' => $path], $exception->getMessage());

            return null;
        }
    }

    /**
     * Rename an image to its final name, so nobody sees a part of it under that name.
     *
     * An image in another folder is first copied under a temporary name beside its final one. A folder that rejected a
     * rename, as a mounted S3 bucket does, is not asked again.
     *
     * @param string $from File to rename
     * @param string $to   Final name
     *
     * @return bool Whether the image has its final name
     */
    private function renameImage(string $from, string $to): bool
    {
        $folder = dirname($to);
        if (isset($this->renameErrors[$folder])) {
            return false;
        }

        $isInFolder = realpath(dirname($from)) === realpath($folder);
        $image      = $isInFolder ? $from : $folder.'/.rge'.bin2hex(random_bytes(8));
        $error      = $isInFolder ? null : $this->copyErrorOf($from, $image);
        $error ??= $this->errorOf(static fn (): bool => rename($image, $to));
        if (null === $error) {
            return true;
        }

        $this->renameErrors[$folder] = $error;
        if (!$isInFolder && is_file($image)) {
            $this->remove($image);
        }

        return false;
    }

    /**
     * Copy an image to its final name, for a folder that takes no rename.
     *
     * @param string $from File to copy
     * @param string $to   Final name
     *
     * @return bool Whether the image has its final name
     */
    private function copyImage(string $from, string $to): bool
    {
        $error = $this->copyErrorOf($from, $to);
        if (null === $error) {
            return true;
        }

        $this->logFailure('an image could not be saved in the media folder.', ['from' => $from, 'to' => $to, 'rename_error' => $this->renameErrors[dirname($to)]], $error);

        return false;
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
