<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\Import;

use MauticPlugin\RgeStudioConnectorBundle\Import\ImageFiles;
use MauticPlugin\RgeStudioConnectorBundle\Tests\Unit\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageFilesTest extends TestCase
{
    private string $directory;

    private SpyLogger $logger;

    private ImageFiles $files;

    /**
     * Create an empty folder to work in, and file operations that log to a logger to read.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/rge-studio-files-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->logger = new SpyLogger();
        $this->files  = new ImageFiles($this->logger);
    }

    /**
     * Remove the folder and everything written in it.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->directory);
    }

    /**
     * A missing folder is created with its parents, an existing one is left alone, and one that cannot be created
     * is logged with its PHP error.
     *
     * @return void
     */
    public function testFoldersAreCreatedWhenMissing(): void
    {
        $this->files->createFolder($this->directory.'/a/b');
        $this->files->createFolder($this->directory.'/a/b');

        self::assertDirectoryExists($this->directory.'/a/b');
        self::assertSame([], $this->logger->records);

        touch($this->directory.'/file');
        $this->files->createFolder($this->directory.'/file/c');

        $this->assertLogged('the image folder could not be created.', ['path' => $this->directory.'/file/c'], 'mkdir(): ');
    }

    /**
     * A file is removed, and one that cannot be removed is logged with its PHP error.
     *
     * @return void
     */
    public function testRemoveLogsAFileThatStays(): void
    {
        touch($this->directory.'/a');
        $this->files->remove($this->directory.'/a');

        self::assertFileDoesNotExist($this->directory.'/a');
        self::assertSame([], $this->logger->records);

        $this->files->remove($this->directory.'/missing');

        $this->assertLogged('a temporary image file could not be removed.', ['path' => $this->directory.'/missing'], 'unlink(');
    }

    /**
     * A file takes its final name, and a name that a folder holds is logged with its PHP error while the file stays.
     *
     * @return void
     */
    public function testMoveLogsAFailedSave(): void
    {
        file_put_contents($this->directory.'/a', 'a');
        self::assertTrue($this->files->move($this->directory.'/a', $this->directory.'/b'));

        self::assertFileExists($this->directory.'/b');
        self::assertSame([], $this->logger->records);

        mkdir($this->directory.'/taken');
        file_put_contents($this->directory.'/c', 'c');
        self::assertFalse($this->files->move($this->directory.'/c', $this->directory.'/taken'));

        self::assertFileExists($this->directory.'/c');
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $this->directory.'/c', 'to' => $this->directory.'/taken'], 'fopen(', 'rename(');
    }

    /**
     * A disk that takes a rename gets no copy, so the file stays the same one.
     *
     * @return void
     */
    public function testMoveRenamesWhereTheDiskCan(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        $inode = fileinode($this->directory.'/a');

        self::assertTrue($this->files->move($this->directory.'/a', $this->directory.'/b'));
        self::assertSame($inode, fileinode($this->directory.'/b'));
    }

    /**
     * A folder reached through a link counts as the same folder, so its files are renamed too.
     *
     * @return void
     */
    public function testMoveRenamesThroughALink(): void
    {
        mkdir($this->directory.'/images');
        symlink($this->directory.'/images', $this->directory.'/link');
        file_put_contents($this->directory.'/images/a', 'image');
        $inode = fileinode($this->directory.'/images/a');

        self::assertTrue($this->files->move($this->directory.'/images/a', $this->directory.'/link/b'));
        self::assertSame($inode, fileinode($this->directory.'/images/b'));
        unlink($this->directory.'/link');
    }

    /**
     * A file in another folder is copied and removed, because PHP's own rename between disks warns on a mounted bucket.
     *
     * @return void
     */
    public function testMoveCopiesFromAnotherFolder(): void
    {
        mkdir($this->directory.'/temporary');
        file_put_contents($this->directory.'/temporary/a', 'image');
        $inode = fileinode($this->directory.'/temporary/a');

        self::assertTrue($this->files->move($this->directory.'/temporary/a', $this->directory.'/b'));

        self::assertSame('image', file_get_contents($this->directory.'/b'));
        self::assertNotSame($inode, fileinode($this->directory.'/b'));
        self::assertFileDoesNotExist($this->directory.'/temporary/a');
        self::assertSame([], $this->logger->records);
    }

    /**
     * A file in another folder that cannot be copied stays, and only the copy's error is logged.
     *
     * @return void
     */
    public function testMoveFromAnotherFolderLogsAFailedCopy(): void
    {
        mkdir($this->directory.'/temporary');
        mkdir($this->directory.'/taken');
        file_put_contents($this->directory.'/temporary/a', 'image');

        self::assertFalse($this->files->move($this->directory.'/temporary/a', $this->directory.'/taken'));

        self::assertFileExists($this->directory.'/temporary/a');
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $this->directory.'/temporary/a', 'to' => $this->directory.'/taken'], 'fopen(');
    }

    /**
     * On a mounted bucket the image is copied to its final name and the first file is removed, with nothing logged.
     *
     * @return void
     */
    public function testMoveCopiesOnAMountedBucket(): void
    {
        file_put_contents($this->directory.'/a', 'image');

        self::assertTrue($this->moveOnMountedBucket());

        self::assertSame(['b' => 'image'], $this->contents());
        self::assertSame([], $this->logger->records);
    }

    /**
     * On a mounted bucket an image that got the final name in the meantime stays, and the first file is removed.
     *
     * @return void
     */
    public function testMoveKeepsAnImageSavedInTheMeantime(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        file_put_contents($this->directory.'/b', 'saved');

        self::assertTrue($this->moveOnMountedBucket());

        self::assertSame(['b' => 'saved'], $this->contents());
        self::assertSame([], $this->logger->records);
    }

    /**
     * A copy that is not whole is removed and logged with both errors, and the first file stays.
     *
     * @param bool             $isWriteRejected Whether the write ends with a PHP error, or loses bytes without one
     * @param non-empty-string $copyError       Start of the copy's error
     *
     * @return void
     *
     * @dataProvider brokenWrites
     */
    #[DataProvider('brokenWrites')]
    public function testMoveRemovesACopyThatIsNotWhole(bool $isWriteRejected, string $copyError): void
    {
        file_put_contents($this->directory.'/a', 'image');

        self::assertFalse($this->moveOnMountedBucket(!$isWriteRejected, $isWriteRejected));

        self::assertSame(['a' => 'image'], $this->contents());
        $folder = MountedBucketWrapper::PREFIX.$this->directory;
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $folder.'/a', 'to' => $folder.'/b'], $copyError, 'rename(');
    }

    /**
     * Ways a write can break.
     *
     * @return iterable<string, array{bool, non-empty-string}>
     */
    public static function brokenWrites(): iterable
    {
        yield 'with a PHP error' => [true, 'fwrite(): Input/output error'];
        yield 'without a PHP error' => [false, 'The operation failed without a PHP error.'];
    }

    /**
     * A saved image becomes readable by everyone, and a missing one is logged with its PHP error.
     *
     * @return void
     */
    public function testMakeReadableLogsAMissingImage(): void
    {
        touch($this->directory.'/a');
        chmod($this->directory.'/a', 0600);
        $this->files->makeReadable($this->directory.'/a');
        clearstatcache();

        self::assertSame(0644, fileperms($this->directory.'/a') & 0777);
        self::assertSame([], $this->logger->records);

        $this->files->makeReadable($this->directory.'/missing');

        $this->assertLogged('a saved image could not be made readable.', ['path' => $this->directory.'/missing'], 'chmod(): ');
    }

    /**
     * A mounted bucket keeps its own permissions, which is logged only for an image that the group cannot read.
     *
     * @return void
     */
    public function testMakeReadableAcceptsThePermissionsOfAMountedBucket(): void
    {
        touch($this->directory.'/a');
        $path = MountedBucketWrapper::PREFIX.$this->directory.'/a';

        MountedBucketWrapper::start();
        try {
            chmod($this->directory.'/a', 0640);
            $this->files->makeReadable($path);
            self::assertSame([], $this->logger->records);

            chmod($this->directory.'/a', 0600);
            $this->files->makeReadable($path);
        } finally {
            MountedBucketWrapper::stop();
        }

        $this->assertLogged('a saved image could not be made readable.', ['path' => $path], 'chmod(): ');
    }

    /**
     * Bytes are appended to an open file, and a write that fails is logged with its PHP error.
     *
     * @return void
     */
    public function testWriteLogsAFailedWrite(): void
    {
        $writable = fopen($this->directory.'/a', 'wb');
        self::assertIsResource($writable);
        self::assertTrue($this->files->write($writable, 'abc'));
        fclose($writable);

        self::assertSame('abc', file_get_contents($this->directory.'/a'));
        self::assertSame([], $this->logger->records);

        $readOnly = fopen($this->directory.'/a', 'rb');
        self::assertIsResource($readOnly);
        self::assertFalse($this->files->write($readOnly, 'abc'));
        fclose($readOnly);

        $this->assertLogged('a downloaded image could not be written.', ['bytes' => 3], 'fwrite(): ');
    }

    /**
     * Move the file a to the name b while the test's folder acts as a mounted bucket.
     *
     * @param bool $isWriteCut      Whether only the first byte of a write arrives
     * @param bool $isWriteRejected Whether a write ends with a PHP error
     *
     * @return bool
     */
    private function moveOnMountedBucket(bool $isWriteCut = false, bool $isWriteRejected = false): bool
    {
        $folder = MountedBucketWrapper::PREFIX.$this->directory;

        MountedBucketWrapper::start();
        MountedBucketWrapper::$isWriteCut      = $isWriteCut;
        MountedBucketWrapper::$isWriteRejected = $isWriteRejected;
        try {
            return $this->files->move($folder.'/a', $folder.'/b');
        } finally {
            MountedBucketWrapper::stop();
        }
    }

    /**
     * Content of every file in the test's folder, by name.
     *
     * @return array<string, string>
     */
    private function contents(): array
    {
        $contents = [];
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            $contents[basename($path)] = (string) file_get_contents($path);
        }

        return $contents;
    }

    /**
     * The logger holds exactly one warning with this message, this context and a PHP error.
     *
     * @param string                $failure           End of the log message
     * @param array<string, mixed>  $context           Log context without the errors
     * @param non-empty-string      $errorPrefix       Start of the PHP error
     * @param non-empty-string|null $renameErrorPrefix Start of the rename's error, when a copy was tried after it
     *
     * @return void
     */
    private function assertLogged(string $failure, array $context, string $errorPrefix, ?string $renameErrorPrefix = null): void
    {
        self::assertCount(1, $this->logger->records);
        $record      = $this->logger->records[0];
        $error       = $record['context']['error'] ?? null;
        $renameError = $record['context']['rename_error'] ?? null;
        unset($record['context']['error'], $record['context']['rename_error']);

        self::assertSame(['level' => 'warning', 'message' => 'RGE Studio connector: '.$failure, 'context' => $context], $record);
        self::assertIsString($error);
        self::assertStringStartsWith($errorPrefix, $error);
        if (null === $renameErrorPrefix) {
            self::assertNull($renameError);

            return;
        }
        self::assertIsString($renameError);
        self::assertStringStartsWith($renameErrorPrefix, $renameError);
    }
}
