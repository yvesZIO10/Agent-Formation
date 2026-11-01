<?php

declare(strict_types=1);

namespace Tests\Unit\Plugin;

use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Plugin\Application\Commands\InstallPluginCommand;
use Plugin\Domain\Context;
use Plugin\Domain\Services\PluginValidationService;
use Presentation\RequestHandlers\Admin\Api\Plugins\InstallPluginRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class PluginZipUploadRequestHandlerTest extends TestCase
{
    public function testAdminUploadAcceptsTheArchiveRegardlessOfItsFormFieldName(): void
    {
        $artifacts = sys_get_temp_dir()
            . '/avatawork-plugin-upload-'
            . bin2hex(random_bytes(4));

        $context = new Context(json_encode([
            'name' => 'avatawork/upload-test',
            'type' => 'avatawork-plugin',
            'version' => '1.0.0',
            'title' => 'Upload test',
            'require' => ['avatawork/composer' => '*'],
            'extra' => ['entry_class' => 'Tests\\Support\\FakePlugin'],
        ], JSON_THROW_ON_ERROR));

        $validator = $this->createMock(PluginValidationService::class);
        $validator
            ->expects(self::once())
            ->method('validateZipFile')
            ->with(self::callback(static fn(string $path): bool => is_file($path)))
            ->willReturn($context);

        $dispatcher = $this
            ->getMockBuilder(Dispatcher::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['dispatch'])
            ->getMock();
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (object $command): bool {
                return $command instanceof InstallPluginCommand
                    && $command->name->value === 'avatawork/upload-test'
                    && $command->version->value === '1.0.0';
            }));

        $upload = new UploadedFile(
            (new StreamFactory())->createStream('zip fixture'),
            strlen('zip fixture'),
            UPLOAD_ERR_OK,
            'plugin.zip',
            'application/zip'
        );

        try {
            $response = (new InstallPluginRequestHandler(
                $dispatcher,
                $validator,
                $artifacts,
                new \Shared\Infrastructure\FileSystem\SafeFileRemover(null, null, null, $artifacts)
            ))->handle(
                (new ServerRequest())->withUploadedFiles([
                    'plugin_archive' => $upload,
                ])
            );

            self::assertSame(200, $response->getStatusCode());
            self::assertSame([], glob($artifacts . '/*') ?: []);
        } finally {
            foreach (glob($artifacts . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($artifacts);
        }
    }
}
