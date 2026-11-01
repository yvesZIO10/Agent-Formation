<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Easy\Container\Attributes\Inject;
use Microsoft\Infrastructure\Security\MicrosoftKeyMaterial;
use Option\Application\Commands\SaveOptionCommand;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'app:microsoft:prepare-local')]
final class PrepareMicrosoftLocalValidationCommand extends Command
{
    private const VERSION = 'local-1';

    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('config.dirs.root')]
        private string $rootDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Prepare local Microsoft key material without emitting private keys.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // It rewrites the site domain to avatawork.lvh.me and issues one-year
        // local certificates: never on a real server (app:microsoft:certificates).
        if (!in_array(strtolower(trim((string) env('ENVIRONMENT', 'production'))), ['dev', 'development', 'local'], true)) {
            $output->writeln('Local preparation only runs in development. On a server, use app:microsoft:certificates.');
            return Command::FAILURE;
        }
        try {
            $directory = $this->rootDir . '/var/microsoft-local';
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create the local Microsoft secret directory.');
            }

            $certificateFiles = [];
            foreach (['sso', 'delegated', 'service'] as $purpose) {
                $keyringPath = $directory . '/' . $purpose . '-certificate-keyring.json';
                $certificatePath = $directory . '/' . $purpose . '-certificate.pem';
                if (!is_file($keyringPath) || !is_file($certificatePath)) {
                    [$privateKey, $certificate] = MicrosoftKeyMaterial::certificate('Avatawork local ' . $purpose, 365);
                    MicrosoftKeyMaterial::writeSecret($keyringPath, json_encode([
                        self::VERSION => [
                            'private_key_b64' => base64_encode($privateKey),
                            'certificate_b64' => base64_encode($certificate),
                        ],
                    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                    MicrosoftKeyMaterial::writeSecret($certificatePath, $certificate);
                }
                $certificateFiles[$purpose] = $certificatePath;
            }

            $masterKeyring = $directory . '/token-master-keyring.json';
            if (!is_file($masterKeyring)) {
                MicrosoftKeyMaterial::writeSecret($masterKeyring, json_encode([
                    self::VERSION => base64_encode(random_bytes(32)),
                ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            }

            MicrosoftKeyMaterial::updateEnvironment($this->rootDir, [
                'MICROSOFT_SSO_CERTIFICATE_KEYRING' => '',
                'MICROSOFT_SSO_CERTIFICATE_KEYRING_FILE' => $directory . '/sso-certificate-keyring.json',
                'MICROSOFT_SSO_CERTIFICATE_CURRENT_VERSION' => self::VERSION,
                'MICROSOFT_GRAPH_DELEGATED_CERTIFICATE_KEYRING' => '',
                'MICROSOFT_GRAPH_DELEGATED_CERTIFICATE_KEYRING_FILE' => $directory
                    . '/delegated-certificate-keyring.json',
                'MICROSOFT_GRAPH_DELEGATED_CERTIFICATE_CURRENT_VERSION' => self::VERSION,
                'MICROSOFT_GRAPH_SERVICE_CERTIFICATE_KEYRING' => '',
                'MICROSOFT_GRAPH_SERVICE_CERTIFICATE_KEYRING_FILE' => $directory . '/service-certificate-keyring.json',
                'MICROSOFT_GRAPH_SERVICE_CERTIFICATE_CURRENT_VERSION' => self::VERSION,
                'MICROSOFT_TOKEN_MASTER_KEYRING_FILE' => $masterKeyring,
                'MICROSOFT_TOKEN_MASTER_KEY_VERSION' => self::VERSION,
            ]);
            $this->dispatcher->dispatch(new SaveOptionCommand(
                'site',
                json_encode([
                    'domain' => 'avatawork.lvh.me',
                    'is_secure' => true,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ));

            $output->writeln('Microsoft local cryptographic material is ready.');
            $output->writeln('Local application URL: https://avatawork.lvh.me');
            foreach ($certificateFiles as $purpose => $path) {
                $output->writeln(sprintf('Public certificate (%s): %s', $purpose, $path));
            }
            $output->writeln('Private key material was not printed and remains under var/microsoft-local.');
            return Command::SUCCESS;
        } catch (Throwable) {
            $output->writeln('Microsoft local preparation failed; no secret data was emitted.');
            return Command::FAILURE;
        }
    }
}
