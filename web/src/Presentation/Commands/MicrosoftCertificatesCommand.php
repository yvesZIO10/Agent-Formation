<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Easy\Container\Attributes\Inject;
use Microsoft\Infrastructure\Security\MicrosoftKeyMaterial;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Certificates of the three Microsoft applications on a real server.
 *
 * Without options it creates whatever is missing. A rotation never cuts the
 * service: --rotate adds a new version next to the current one and prints the
 * public certificates to upload to Entra; --activate=<version> switches to it
 * once they are uploaded. The token encryption keyring is created once and
 * never rotated here (tokens encrypted with it would become unreadable).
 */
#[AsCommand(name: 'app:microsoft:certificates')]
final class MicrosoftCertificatesCommand extends Command
{
    private const DAYS = 730;
    private const PURPOSES = [
        'sso' => 'MICROSOFT_SSO',
        'delegated' => 'MICROSOFT_GRAPH_DELEGATED',
        'service' => 'MICROSOFT_GRAPH_SERVICE',
    ];

    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Create, rotate or activate the Microsoft application certificates (private keys are never printed).')
            ->addOption('rotate', null, InputOption::VALUE_NONE, 'Add a new certificate version next to the current one.')
            ->addOption('activate', null, InputOption::VALUE_REQUIRED, 'Switch the three applications to this certificate version.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $directory = $this->rootDir . '/var/microsoft';
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create var/microsoft.');
            }
            $activate = $input->getOption('activate');
            if (is_string($activate) && $activate !== '') {
                return $this->activate($directory, $activate, $output);
            }

            $version = 'v' . gmdate('Ymd-His');
            $updates = [];
            foreach (self::PURPOSES as $purpose => $prefix) {
                $keyringPath = $directory . '/' . $purpose . '-certificate-keyring.json';
                $keyring = is_file($keyringPath) ? json_decode((string) file_get_contents($keyringPath), true, 8, JSON_THROW_ON_ERROR) : [];
                if ($keyring !== [] && !$input->getOption('rotate')) {
                    continue;
                }
                [$privateKey, $certificate] = MicrosoftKeyMaterial::certificate('Avatawork ' . $purpose, self::DAYS);
                $keyring[$version] = [
                    'private_key_b64' => base64_encode($privateKey),
                    'certificate_b64' => base64_encode($certificate),
                ];
                MicrosoftKeyMaterial::writeSecret($keyringPath, json_encode($keyring, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                $certificatePath = $directory . '/' . $purpose . '-certificate-' . $version . '.pem';
                MicrosoftKeyMaterial::writeSecret($certificatePath, $certificate);
                @chmod($certificatePath, 0644);
                $output->writeln(sprintf('Public certificate (%s): %s', $purpose, $certificatePath));
                $updates[$prefix . '_CERTIFICATE_KEYRING'] = '';
                $updates[$prefix . '_CERTIFICATE_KEYRING_FILE'] = $keyringPath;
                if (count($keyring) === 1) {
                    // First certificate of this application: nothing to keep running.
                    $updates[$prefix . '_CERTIFICATE_CURRENT_VERSION'] = $version;
                }
            }
            $masterKeyring = $directory . '/token-master-keyring.json';
            if (!is_file($masterKeyring)) {
                MicrosoftKeyMaterial::writeSecret($masterKeyring, json_encode([
                    'v1' => base64_encode(random_bytes(32)),
                ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                $updates['MICROSOFT_TOKEN_MASTER_KEYRING_FILE'] = $masterKeyring;
                $updates['MICROSOFT_TOKEN_MASTER_KEY_VERSION'] = 'v1';
            }
            if ($updates !== []) {
                MicrosoftKeyMaterial::updateEnvironment($this->rootDir, $updates);
            }
            if ($updates === []) {
                $output->writeln('Every application already has a certificate. Use --rotate to prepare new ones.');
            } elseif ($input->getOption('rotate')) {
                $output->writeln(sprintf('Upload the public certificates above to the three Entra applications, then run: php bin/console app:microsoft:certificates --activate=%s', $version));
            } else {
                $output->writeln('Upload the public certificates above to the three Entra applications (Certificates & secrets).');
            }
            $output->writeln('Private keys stay under var/microsoft and were not printed. Copy this folder when moving the server.');

            return Command::SUCCESS;
        } catch (Throwable) {
            $output->writeln('Microsoft certificates could not be prepared; no secret data was emitted.');

            return Command::FAILURE;
        }
    }

    private function activate(string $directory, string $version, OutputInterface $output): int
    {
        $updates = [];
        foreach (self::PURPOSES as $purpose => $prefix) {
            $keyringPath = $directory . '/' . $purpose . '-certificate-keyring.json';
            $keyring = is_file($keyringPath) ? json_decode((string) file_get_contents($keyringPath), true, 8, JSON_THROW_ON_ERROR) : [];
            if (!isset($keyring[$version])) {
                $output->writeln(sprintf('Version %s is missing for the %s application; nothing was changed.', $version, $purpose));

                return Command::FAILURE;
            }
            $updates[$prefix . '_CERTIFICATE_KEYRING'] = '';
            $updates[$prefix . '_CERTIFICATE_KEYRING_FILE'] = $keyringPath;
            $updates[$prefix . '_CERTIFICATE_CURRENT_VERSION'] = $version;
        }
        MicrosoftKeyMaterial::updateEnvironment($this->rootDir, $updates);
        $output->writeln(sprintf('The three applications now sign with %s. Restart long-running workers (RoadRunner, Temporal) so they read it.', $version));

        return Command::SUCCESS;
    }
}
