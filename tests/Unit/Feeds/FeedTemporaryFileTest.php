<?php

namespace Tests\Unit\Feeds;

use App\Feeds\FeedTemporaryFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FeedTemporaryFileTest extends TestCase
{
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                if ($entry->isDir() && ! $entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($directory);
        }
        parent::tearDown();
    }

    public function test_allocation_reclaims_abandoned_copies_but_preserves_active_copies(): void
    {
        $directory = $this->directory();
        $active = FeedTemporaryFile::create($directory);
        file_put_contents($active->path, 'active feed');
        $abandoned = FeedTemporaryFile::create($directory);
        $orphan = $abandoned->path;
        file_put_contents($orphan, 'abandoned feed');
        unset($abandoned);

        $next = FeedTemporaryFile::create($directory);

        self::assertFileDoesNotExist($orphan);
        self::assertSame('active feed', file_get_contents($active->path));
        self::assertFileExists($next->path);
        $active->close();
        $active->close();
        self::assertFileExists($next->path);
        $next->close();
        self::assertSame([], glob($directory.'/.part-*'));
    }

    public function test_finished_cleanup_does_not_remove_an_atomically_published_file(): void
    {
        $directory = $this->directory();
        $temporary = FeedTemporaryFile::create($directory);
        file_put_contents($temporary->path, 'published feed');
        $published = $directory.'/published.json';
        rename($temporary->path, $published);

        $temporary->close();
        $temporary->close();

        self::assertSame('published feed', file_get_contents($published));
        self::assertSame([], glob($directory.'/.part-*'));
    }

    public function test_cleanup_leaves_symlinks_and_unrelated_files_untouched(): void
    {
        $directory = $this->directory();
        file_put_contents($directory.'/keep.json', 'keep');
        symlink($directory.'/keep.json', $directory.'/.part-link');

        $temporary = FeedTemporaryFile::create($directory);
        $temporary->close();

        self::assertSame('keep', file_get_contents($directory.'/keep.json'));
        self::assertTrue(is_link($directory.'/.part-link'));
    }

    public function test_cleanup_does_not_remove_a_replacement_with_another_file_identity(): void
    {
        $temporary = FeedTemporaryFile::create($this->directory());
        unlink($temporary->path);
        file_put_contents($temporary->path, 'replacement');

        $temporary->close();

        self::assertSame('replacement', file_get_contents($temporary->path));
    }

    public function test_oversized_scratch_directory_refuses_another_copy(): void
    {
        $directory = $this->directory();
        for ($i = 0; $i < 1001; $i++) {
            touch($directory.'/unrelated-'.$i);
        }
        try {
            FeedTemporaryFile::create($directory);
            self::fail('Unbounded cleanup scan was accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Feed scratch cleanup needs review before another copy is created.', $error->getMessage());
        }

        self::assertSame([], glob($directory.'/.part-*'));
        self::assertCount(1001, glob($directory.'/unrelated-*'));
    }

    public function test_allocation_rejects_a_file_or_symlink_as_its_private_directory(): void
    {
        $directory = $this->directory();
        file_put_contents($directory.'/file', 'keep');
        symlink($directory, $directory.'/link');
        foreach ([$directory.'/file', $directory.'/link'] as $invalid) {
            try {
                FeedTemporaryFile::create($invalid);
                self::fail('Invalid private directory was accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('Cannot create the private feed scratch directory.', $error->getMessage());
            }
        }

        self::assertSame('keep', file_get_contents($directory.'/file'));
    }

    public function test_another_process_cannot_reclaim_a_live_copy(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Cross-process locking requires POSIX process support.');
        }
        $directory = $this->directory();
        $active = FeedTemporaryFile::create($directory);
        file_put_contents($active->path, 'live feed');
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                $other = FeedTemporaryFile::create($directory);
                $preserved = file_get_contents($active->path) === 'live feed' && $other->path !== $active->path;
                $other->close();
                exit($preserved ? 0 : 98);
            } catch (\Throwable) {
                exit(99);
            }
        }
        pcntl_waitpid($pid, $status);
        try {
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(0, pcntl_wexitstatus($status));
            self::assertSame('live feed', file_get_contents($active->path));
        } finally {
            $active->close();
        }
    }

    public function test_allocation_rejects_a_symlinked_allocation_lock_without_changing_its_target(): void
    {
        $directory = $this->directory();
        file_put_contents($directory.'/keep', 'do not change');
        symlink($directory.'/keep', $directory.'/.allocation.lock');
        try {
            FeedTemporaryFile::create($directory);
            self::fail('Symlinked allocation lock was accepted.');
        } catch (RuntimeException $error) {
            self::assertSame('Invalid private feed scratch directory.', $error->getMessage());
        }

        self::assertSame('do not change', file_get_contents($directory.'/keep'));
        self::assertSame([], glob($directory.'/.part-*'));
    }

    private function directory(): string
    {
        $directory = sys_get_temp_dir().'/candler-scratch-test-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->directories[] = $directory;

        return $directory;
    }
}
