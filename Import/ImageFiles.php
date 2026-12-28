<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Import;

use Psr\Log\LoggerInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;

class ImageFiles
{
    /**
     * Build the file operations of the image folder.
     *
     * @param LoggerInterface $logger Mautic logger, which receives the PHP error of every failed operation
     */
    public function __construct(private LoggerInterface $logger)
    {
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
     * A file in another folder, or in a folder that takes no rename, such as a mounted S3 bucket, is copied and then
     * removed. A file that got the name in the meantime holds the same image, so it stays as it is.
     *
     * @param string $from File to move
     * @param string $to   Final name
     *
     * @return bool Whether the image has its final name
     */
    public function move(string $from, string $to): bool
    {
        $context = ['from' => $from, 'to' => $to];
        if (realpath(dirname($from)) === realpath(dirname($to))) {
            $renameError = $this->errorOf(static fn (): bool => rename($from, $to));
            if (null === $renameError) {
                return true;
            }
            $context['rename_error'] = $renameError;
        }

        if (!$this->attempt(fn (): bool => $this->copyImage($from, $to), 'an image could not be saved in the media folder.', $context)) {
            return false;
        }
        $this->remove($from);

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
     * Copy an image to its final name, unless another import saved it there in the meantime.
     *
     * A copy that is not whole is removed.
     *
     * @param string $from File to copy
     * @param string $to   Final name
     *
     * @return bool Whether the image has its final name
     *
     * @throws \ErrorException When PHP reports an error
     */
    private function copyImage(string $from, string $to): bool
    {
        $source = fopen($from, 'rb');
        try {
            $target = fopen($to, 'xb');
        } catch (\ErrorException $exception) {
            if (is_file($to)) {
                return true;
            }

            throw $exception;
        }
        if (false === $source || false === $target) {
            return false;
        }

        try {
            stream_copy_to_stream($source, $target);
        } finally {
            fclose($source);
            fclose($target);
            clearstatcache();

            $isWhole = is_file($to) && filesize($from) === filesize($to);
            if (!$isWhole && is_file($to)) {
                unlink($to);
            }
        }

        return $isWhole;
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
