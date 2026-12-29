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

    private float $deadline;

    /**
     * Create an empty folder to work in, file operations that log to a logger to read, and a time limit for a save.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/rge-studio-files-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->logger   = new SpyLogger();
        $this->files    = new ImageFiles($this->logger, $this->directory.'/locks');
        $this->deadline = microtime(true) + 10;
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
        self::assertTrue($this->files->move($this->directory.'/a', $this->directory.'/b', $this->deadline));

        self::assertFileExists($this->directory.'/b');
        self::assertSame([], $this->logger->records);

        mkdir($this->directory.'/taken');
        file_put_contents($this->directory.'/c', 'c');
        self::assertFalse($this->files->move($this->directory.'/c', $this->directory.'/taken', $this->deadline));

        self::assertSame(['b' => 'a', 'c' => 'c'], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $this->directory.'/c', 'to' => $this->directory.'/taken'], 'rename(');
    }

    /**
     * A disk that takes a rename gets no copy, so the file stays the same one. It needs no lock and leaves no other file.
     *
     * @return void
     */
    public function testMoveRenamesWhereTheDiskCan(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        $inode = fileinode($this->directory.'/a');

        self::assertTrue($this->files->move($this->directory.'/a', $this->directory.'/b', $this->deadline));
        self::assertSame($inode, fileinode($this->directory.'/b'));
        self::assertSame(['b' => 'image'], $this->contents());
        self::assertDirectoryDoesNotExist($this->directory.'/locks');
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

        self::assertTrue($this->files->move($this->directory.'/images/a', $this->directory.'/link/b', $this->deadline));
        self::assertSame($inode, fileinode($this->directory.'/images/b'));
        unlink($this->directory.'/link');
    }

    /**
     * An image in another folder is copied beside its final name and renamed, so the final name replaces a half
     * written file at once and never holds one itself.
     *
     * @return void
     */
    public function testMoveFromAnotherFolderEndsWithARename(): void
    {
        mkdir($this->directory.'/temporary');
        file_put_contents($this->directory.'/temporary/a', 'image');
        file_put_contents($this->directory.'/b', 'im');
        $inode = fileinode($this->directory.'/b');

        self::assertTrue($this->files->move($this->directory.'/temporary/a', $this->directory.'/b', $this->deadline));
        clearstatcache();

        self::assertSame(['b' => 'image'], $this->contents());
        self::assertNotSame($inode, fileinode($this->directory.'/b'));
        self::assertFileDoesNotExist($this->directory.'/temporary/a');
        self::assertSame([], $this->logger->records);
        self::assertDirectoryDoesNotExist($this->directory.'/locks');
    }

    /**
     * An image in another folder that gets no final name stays where it is, the copy beside the final name is removed,
     * and the error is logged.
     *
     * @param string           $target Final name, in the test's folder
     * @param non-empty-string $error  Start of the error
     *
     * @return void
     *
     * @dataProvider unusableTargets
     */
    #[DataProvider('unusableTargets')]
    public function testMoveFromAnotherFolderLogsAFailedSave(string $target, string $error): void
    {
        mkdir($this->directory.'/temporary');
        mkdir($this->directory.'/taken');
        file_put_contents($this->directory.'/temporary/a', 'image');

        self::assertFalse($this->files->move($this->directory.'/temporary/a', $this->directory.$target, $this->deadline));

        self::assertFileExists($this->directory.'/temporary/a');
        self::assertSame([], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $this->directory.'/temporary/a', 'to' => $this->directory.$target], $error);
    }

    /**
     * Final names that no image can get.
     *
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function unusableTargets(): iterable
    {
        yield 'a folder has the name' => ['/taken', 'rename('];
        yield 'the folder is missing' => ['/missing/b', 'copy('];
    }

    /**
     * A failed save does not end the renames in a folder that takes them, whether the image could not be copied or the
     * folder could not be written. The later saves need no lock, so they pass while another import keeps it.
     *
     * @return void
     */
    public function testMoveStillRenamesAfterAFailedSave(): void
    {
        mkdir($this->directory.'/temporary');
        file_put_contents($this->directory.'/temporary/a', 'image');
        self::assertFalse($this->files->move($this->directory.'/temporary/missing', $this->directory.'/b', $this->deadline));
        self::assertFalse($this->files->move($this->directory.'/temporary/a', $this->directory.'/images/b', $this->deadline));
        self::assertCount(2, $this->logger->records);

        $lockFile = $this->openLockFile();
        self::assertTrue(flock($lockFile, LOCK_EX | LOCK_NB));
        $this->deadline = microtime(true);
        mkdir($this->directory.'/images');
        self::assertTrue($this->files->move($this->directory.'/temporary/a', $this->directory.'/images/b', $this->deadline));
        file_put_contents($this->directory.'/temporary/a', 'image');
        self::assertTrue($this->files->move($this->directory.'/temporary/a', $this->directory.'/b', $this->deadline));
        fclose($lockFile);

        self::assertSame(['b' => 'image'], $this->contents());
        self::assertSame('image', file_get_contents($this->directory.'/images/b'));
        self::assertCount(1, glob($this->directory.'/locks/*') ?: []);
        self::assertCount(2, $this->logger->records);
    }

    /**
     * On a mounted bucket an image is copied to its final name and the first file is removed, with nothing logged, from
     * the same folder and from another disk. A half written file under the final name is replaced.
     *
     * @param string $prefix    Prefix of the first file's path
     * @param string $savedFile Content already under the final name, empty for no file
     *
     * @return void
     *
     * @dataProvider mountedBucketMoves
     */
    #[DataProvider('mountedBucketMoves')]
    public function testMoveCopiesOnAMountedBucket(string $prefix, string $savedFile): void
    {
        mkdir($this->directory.'/temporary');
        $from = '' === $prefix ? $this->directory.'/temporary/a' : $this->directory.'/a';
        file_put_contents($from, 'image');
        if ('' !== $savedFile) {
            file_put_contents($this->directory.'/b', $savedFile);
        }

        self::assertTrue($this->moveOnMountedBucket($prefix.$from));

        self::assertSame(['b' => 'image'], $this->contents());
        self::assertFileDoesNotExist($from);
        self::assertSame([], $this->logger->records);
    }

    /**
     * Places an image comes from, and what already has its final name.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function mountedBucketMoves(): iterable
    {
        yield 'from the bucket' => [MountedBucketWrapper::PREFIX, ''];
        yield 'from another disk' => ['', ''];
        yield 'over a half written file' => [MountedBucketWrapper::PREFIX, 'im'];
        yield 'from another disk over a half written file' => ['', 'im'];
    }

    /**
     * A folder that rejected a rename is not asked again, and the rename's error is in the log of a later failure.
     *
     * @return void
     */
    public function testMoveTriesOneRenameInAFolder(): void
    {
        $folder = MountedBucketWrapper::PREFIX.$this->directory;
        file_put_contents($this->directory.'/a', 'first');
        file_put_contents($this->directory.'/c', 'second');

        MountedBucketWrapper::start();
        try {
            self::assertTrue($this->files->move($folder.'/a', $folder.'/b', $this->deadline));
            MountedBucketWrapper::$brokenStep = 'silent';
            self::assertFalse($this->files->move($folder.'/c', $folder.'/d', $this->deadline));
            self::assertSame(1, MountedBucketWrapper::$renameCount);
        } finally {
            MountedBucketWrapper::stop();
        }

        self::assertSame(['b' => 'first', 'c' => 'second'], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $folder.'/c', 'to' => $folder.'/d'], 'The copy is not whole.', 'rename(');
    }

    /**
     * An image that is already saved whole stays as it is, on any disk, and the first file is removed.
     *
     * @return void
     */
    public function testMoveKeepsAnImageThatIsAlreadySaved(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        file_put_contents($this->directory.'/b', 'saved');
        self::assertTrue($this->files->move($this->directory.'/a', $this->directory.'/b', $this->deadline));
        self::assertSame(['b' => 'saved'], $this->contents());

        file_put_contents($this->directory.'/a', 'image');
        self::assertTrue($this->moveOnMountedBucket(MountedBucketWrapper::PREFIX.$this->directory.'/a'));
        self::assertSame(['b' => 'saved'], $this->contents());
        self::assertSame([], $this->logger->records);
    }

    /**
     * A copy that is not whole is removed and logged with both errors, and the first file stays.
     *
     * @param string           $brokenStep Step that loses bytes
     * @param non-empty-string $copyError  Start of the copy's error
     *
     * @return void
     *
     * @dataProvider brokenCopies
     */
    #[DataProvider('brokenCopies')]
    public function testMoveRemovesACopyThatIsNotWhole(string $brokenStep, string $copyError): void
    {
        file_put_contents($this->directory.'/a', 'image');
        $folder = MountedBucketWrapper::PREFIX.$this->directory;

        self::assertFalse($this->moveOnMountedBucket($folder.'/a', $brokenStep));

        self::assertSame(['a' => 'image'], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $folder.'/a', 'to' => $folder.'/b'], $copyError, 'rename(');
    }

    /**
     * Steps of a copy that can lose bytes.
     *
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function brokenCopies(): iterable
    {
        yield 'without a PHP error' => ['silent', 'The copy is not whole.'];
        yield 'while it is written' => ['write', 'copy(): Write failed: '];
        yield 'while it is closed' => ['close', 'copy(): Close failed: '];
    }

    /**
     * Another import of the same server waits while an image is written, and no longer once it is saved.
     *
     * @return void
     */
    public function testMoveHoldsALockWhileTheImageIsWritten(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        $areLocksFree = [];
        $lookAtLock   = function () use (&$areLocksFree): void {
            $lockFile       = $this->openLockFile();
            $areLocksFree[] = flock($lockFile, LOCK_EX | LOCK_NB);
            fclose($lockFile);
        };

        self::assertTrue($this->moveOnMountedBucket(MountedBucketWrapper::PREFIX.$this->directory.'/a', null, $lookAtLock));
        $lookAtLock();

        self::assertSame([false, true], $areLocksFree);
    }

    /**
     * An image whose lock another import keeps is given up at the time limit, not before and not much later, and the
     * saved file stays as it is.
     *
     * @return void
     */
    public function testMoveGivesUpALockAtTheTimeLimit(): void
    {
        $folder = MountedBucketWrapper::PREFIX.$this->directory;
        file_put_contents($this->directory.'/a', 'image');
        self::assertTrue($this->moveOnMountedBucket($folder.'/a'));
        file_put_contents($this->directory.'/a', 'other image');

        $lockFile = $this->openLockFile();
        self::assertTrue(flock($lockFile, LOCK_EX | LOCK_NB));
        $start          = microtime(true);
        $this->deadline = $start + 0.3;
        self::assertFalse($this->moveOnMountedBucket($folder.'/a'));
        $seconds = microtime(true) - $start;
        fclose($lockFile);

        self::assertGreaterThanOrEqual(0.3, $seconds);
        self::assertLessThan(3, $seconds);
        self::assertSame(['a' => 'other image', 'b' => 'image'], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $folder.'/a', 'to' => $folder.'/b'], 'Another import kept the lock ', 'rename(');
    }

    /**
     * In a folder that rejects every new file, nothing shows whether it takes a rename. An image that another import may
     * still be writing counts as saved only once that import gives its lock back.
     *
     * @return void
     */
    public function testMoveNeedsALockInAFolderThatRejectsFiles(): void
    {
        $folder = MountedBucketWrapper::PREFIX.$this->directory;
        file_put_contents($this->directory.'/a', 'image');
        self::assertTrue($this->moveOnMountedBucket($folder.'/a'));
        file_put_contents($this->directory.'/a', 'image');
        $this->files = new ImageFiles($this->logger, $this->directory.'/locks');

        $lockFile = $this->openLockFile();
        self::assertTrue(flock($lockFile, LOCK_EX | LOCK_NB));
        $this->deadline = microtime(true);
        self::assertFalse($this->moveOnMountedBucket($folder.'/a', 'open'));
        fclose($lockFile);

        self::assertSame(['a' => 'image', 'b' => 'image'], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $folder.'/a', 'to' => $folder.'/b'], 'Another import kept the lock ');

        self::assertTrue($this->moveOnMountedBucket($folder.'/a', 'open'));
        self::assertSame(['b' => 'image'], $this->contents());
        self::assertCount(1, $this->logger->records);
    }

    /**
     * An image waits for a lock that another process gives back before the time limit.
     *
     * @return void
     */
    public function testMoveWaitsForALock(): void
    {
        $folder = MountedBucketWrapper::PREFIX.$this->directory;
        file_put_contents($this->directory.'/a', 'image');
        self::assertTrue($this->moveOnMountedBucket($folder.'/a'));
        file_put_contents($this->directory.'/a', 'other image');

        $lockFile     = $this->openLockFile();
        $otherProcess = proc_open([\PHP_BINARY, '-r', '$file = fopen($argv[1], "rb"); flock($file, LOCK_EX); echo "x"; usleep(300000);', stream_get_meta_data($lockFile)['uri'] ?? ''], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($otherProcess);
        self::assertSame('x', fread($pipes[1], 1));
        self::assertFalse(flock($lockFile, LOCK_EX | LOCK_NB));
        self::assertTrue($this->moveOnMountedBucket($folder.'/a'));
        fclose($lockFile);
        fclose($pipes[1]);
        proc_close($otherProcess);

        self::assertSame(['b' => 'other image'], $this->contents());
        self::assertSame([], $this->logger->records);
    }

    /**
     * An image that is downloaded just before the time limit is still saved when its lock is free.
     *
     * @return void
     */
    public function testMoveTakesAFreeLockAfterTheTimeLimit(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        $this->deadline = microtime(true) - 1;

        self::assertTrue($this->moveOnMountedBucket(MountedBucketWrapper::PREFIX.$this->directory.'/a'));
        self::assertSame(['b' => 'image'], $this->contents());
    }

    /**
     * A server that gives no lock saves no image on a mounted bucket, and the log says why. An ordinary disk needs none.
     *
     * @return void
     */
    public function testMoveOnAMountedBucketNeedsALock(): void
    {
        file_put_contents($this->directory.'/a', 'image');
        touch($this->directory.'/file');
        $this->files = new ImageFiles($this->logger, $this->directory.'/file');
        $folder      = MountedBucketWrapper::PREFIX.$this->directory;

        self::assertFalse($this->moveOnMountedBucket($folder.'/a'));
        self::assertSame(['a' => 'image', 'file' => ''], $this->contents());
        $this->assertLogged('an image could not be saved in the media folder.', ['from' => $folder.'/a', 'to' => $folder.'/b'], 'The FlockStore directory ', 'rename(');

        self::assertTrue($this->files->move($this->directory.'/a', $this->directory.'/b', $this->deadline));
        self::assertSame(['b' => 'image', 'file' => ''], $this->contents());
        self::assertCount(1, $this->logger->records);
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
     * Move a file to the name b in the test's folder, which acts as a mounted bucket.
     *
     * @param string                  $from        File to move
     * @param string|null             $brokenStep  Step of the copy that loses bytes, null for none
     * @param (\Closure(): void)|null $beforeWrite Called before each write
     *
     * @return bool
     */
    private function moveOnMountedBucket(string $from, ?string $brokenStep = null, ?\Closure $beforeWrite = null): bool
    {
        MountedBucketWrapper::start();
        MountedBucketWrapper::$brokenStep  = $brokenStep;
        MountedBucketWrapper::$beforeWrite = $beforeWrite;
        try {
            return $this->files->move($from, MountedBucketWrapper::PREFIX.$this->directory.'/b', $this->deadline);
        } finally {
            MountedBucketWrapper::stop();
        }
    }

    /**
     * Open the only lock file that the moves of this test made.
     *
     * @return resource
     */
    private function openLockFile(): mixed
    {
        $paths = glob($this->directory.'/locks/*') ?: [];
        self::assertCount(1, $paths);
        $lockFile = fopen($paths[0], 'rb');
        self::assertIsResource($lockFile);

        return $lockFile;
    }

    /**
     * Content of every file in the test's folder, hidden ones included, by name.
     *
     * @return array<string, string>
     */
    private function contents(): array
    {
        $contents = [];
        foreach (array_filter(glob($this->directory.'/{,.}[!.]*', GLOB_BRACE) ?: [], is_file(...)) as $path) {
            $contents[basename($path)] = (string) file_get_contents($path);
        }
        ksort($contents);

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
