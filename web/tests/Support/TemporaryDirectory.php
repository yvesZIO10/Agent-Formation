<?php
declare(strict_types=1);
namespace Tests\Support;

final class TemporaryDirectory
{
    public static function remove(string $path): void
    {
        if (realpath(dirname($path)) !== realpath(sys_get_temp_dir()) || !str_starts_with(basename($path), 'avatawork-')) { throw new \RuntimeException('Refusing cleanup outside the test temporary directory.'); }
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            clearstatcache(true, $path);
            if (!file_exists($path)) { return; }
            try { (new \Symfony\Component\Filesystem\Filesystem())->remove($path); return; }
            catch (\Symfony\Component\Filesystem\Exception\IOExceptionInterface $error) {
                clearstatcache(true, $path);
                if (!file_exists($path)) { return; }
                if ($attempt === 9) { throw $error; }
                usleep(50000);
            }
        }
    }
}
