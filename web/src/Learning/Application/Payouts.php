<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\UnknownOutcomeException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Email\EmailService;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The revenues and the payouts of the market place (lot 6, palier 6, PR 5). Each sale gives its company the price
 * less the commission of the platform and its share of the Paystack fees. Once the refund delay is past, a sale is
 * due; at each payout date (every week or every month, set by the super-admin) what is due goes to the company by
 * Paystack Transfers, to the account its owner gave. Paystack checks that account and keeps it: the platform keeps
 * its code and its last four digits only. A transfer that fails is taken up again by the super-admin.
 */
class Payouts
{
    public const SENT = 'sent';
    public const SUCCESS = 'success';
    public const FAILED = 'failed';

    public function __construct(
        private Connection $db,
        private Paystack $paystack,
        private Refunds $refunds,
        #[Inject('option.market.payout_every')]
        private mixed $every = null,
        private ?LoggerInterface $logger = null,
        private ?EmailService $emails = null,
    ) {
    }

    /** Every minute, from the cron: at a new payout date, what is due leaves. */
    public function __invoke(CronEvent $event): void
    {
        $this->run();
    }

    /** « week » or « month », as set under Settings, Billing; every month while none is set. */
    public function every(): string
    {
        return $this->every === 'week' ? 'week' : 'month';
    }

    /**
     * The sales of a company, the latest first, what each brings, and where it stands: within the refund delay,
     * due, in a payout, refunded.
     *
     * @return array{summary: array<string,int>, sales: list<array<string,mixed>>, payouts: list<array<string,mixed>>}
     */
    public function of(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT i.id, i.title, i.price, i.list_price, i.commission, i.fee_share, i.payout_id, p.paid_at, rf.status AS refund_status, u.first_name, u.last_name
             FROM purchase_item i
             JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
             LEFT JOIN purchase_refund rf ON rf.purchase_item_id = i.id
             LEFT JOIN user u ON u.id = p.user_id
             WHERE i.workspace_id = ? ORDER BY p.paid_at DESC, i.id DESC LIMIT 500",
            [$this->bytes($workspace)],
            [ParameterType::BINARY],
        );
        $summary = ['sold' => 0, 'commission' => 0, 'fees' => 0, 'net' => 0, 'waiting' => 0, 'due' => 0, 'paying' => 0, 'paid' => 0, 'refunded' => 0];
        $paid = array_flip($this->paidPayouts($workspace));
        $sales = [];
        foreach ($rows as $row) {
            $net = self::net($row);
            $state = $this->stateOf($row, isset($paid[(string) $row['payout_id']]));
            $sales[] = [
                'title' => $row['title'],
                // The buyer by their first name and initial only: the company does not need more.
                'buyer' => trim($row['first_name'] . ' ' . mb_substr((string) $row['last_name'], 0, 1)) . ($row['last_name'] ? '.' : ''),
                'paid_at' => (int) $row['paid_at'],
                'price' => (int) $row['price'],
                'list_price' => $row['list_price'] === null ? null : (int) $row['list_price'],
                'commission' => (int) $row['commission'],
                'fees' => (int) $row['fee_share'],
                'net' => $net,
                'state' => $state,
                'due_on' => (int) $row['paid_at'] + $this->refunds->days() * 86400,
            ];
            if ($state === 'refunded') {
                $summary['refunded'] += (int) $row['price'];
                continue;
            }
            $summary['sold'] += (int) $row['price'];
            $summary['commission'] += (int) $row['commission'];
            $summary['fees'] += (int) $row['fee_share'];
            $summary['net'] += $net;
            $summary[$state === 'in_payout' ? 'paid' : $state] += $net;
        }

        return [
            'summary' => $summary + ['every' => $this->every(), 'refund_days' => $this->refunds->days()],
            'sales' => $sales,
            'payouts' => array_map(self::view(...), $this->db->fetchAllAssociative('SELECT * FROM payout WHERE workspace_id = ? ORDER BY created_at DESC LIMIT 100', [$this->bytes($workspace)], [ParameterType::BINARY])),
        ];
    }

    /**
     * The account a company receives its sales on, as it may see it: never the whole number.
     *
     * @return array<string,mixed>|null
     */
    public function account(WorkspaceEntity $workspace): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM payout_account WHERE workspace_id = ?', [$this->bytes($workspace)], [ParameterType::BINARY]);

        return $row === false ? null : [
            'kind' => $row['kind'],
            'bank_code' => $row['bank_code'],
            'bank_name' => $row['bank_name'],
            'holder' => $row['holder'],
            'last4' => $row['last4'],
            'updated_at' => (int) $row['updated_at'],
            'updated_by' => $row['updated_by'],
        ];
    }

    /**
     * Given by the owner: Paystack checks the account and keeps it as a recipient of transfers; the platform keeps
     * its code, the bank and the last four digits.
     *
     * @param array<string,mixed> $input kind, bank_code, account_number, holder
     * @throws InvalidArgumentException
     * @throws PaymentException when Paystack refuses the account
     */
    public function saveAccount(WorkspaceEntity $workspace, array $input, UserEntity $by): void
    {
        $holder = is_string($input['holder'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $input['holder'])) : '';
        $number = is_string($input['account_number'] ?? null) ? (string) preg_replace('/[\s.-]/', '', $input['account_number']) : '';
        if ($holder === '' || mb_strlen($holder) > 120) {
            throw new InvalidArgumentException('Give the name of the holder, 120 characters at most.');
        }
        if (preg_match('/\A[A-Za-z0-9]{6,34}\z/', $number) !== 1) {
            throw new InvalidArgumentException('Give the account number or the phone number, its digits only.');
        }
        $bank = null;
        foreach ($this->paystack->banks() as $one) {
            if ($one['code'] === ($input['bank_code'] ?? null)) {
                $bank = $one;
            }
        }
        if ($bank === null) {
            throw new InvalidArgumentException('Choose a bank or an operator of the list.');
        }
        $code = $this->paystack->createRecipient($bank['type'], $holder, $number, $bank['code']);
        $now = time();
        $values = [
            'recipient_code' => $code,
            'kind' => $bank['kind'],
            'bank_code' => $bank['code'],
            'bank_name' => mb_substr($bank['name'], 0, 120),
            'holder' => $holder,
            'last4' => substr($number, -4),
            'updated_by' => mb_substr(trim($by->getFirstName()->value . ' ' . $by->getLastName()->value), 0, 255),
            'updated_at' => $now,
        ];
        if ($this->account($workspace) === null) {
            $this->db->insert('payout_account', $values + ['workspace_id' => $this->bytes($workspace), 'created_at' => $now], ['workspace_id' => ParameterType::BINARY]);
        } else {
            $this->db->update('payout_account', $values, ['workspace_id' => $this->bytes($workspace)], ['workspace_id' => ParameterType::BINARY]);
        }
        $this->tellOwner($workspace, $values);
    }

    /**
     * Where the sales go changes with a session alone: the owner is told at once by e-mail, whoever did it, so that
     * a stolen session cannot divert them unnoticed.
     *
     * @param array<string,mixed> $account
     */
    private function tellOwner(WorkspaceEntity $workspace, array $account): void
    {
        $owner = $workspace->getOwner();
        $email = $owner->getEmail()?->value;
        if ($this->emails === null || $email === null) {
            return;
        }
        try {
            $this->emails->sendTextOrFail([$email], 'Le compte de reversement de vos ventes a changé', sprintf(
                "Bonjour %s,\n\nLes ventes de %s sur la place de marché seront désormais versées sur ce compte : %s ••••%s, au nom de %s. Modifié par %s.\n\n"
                . "Si ce changement ne vient pas de vous, changez votre mot de passe sans attendre et corrigez le compte de reversement dans Ventes.\n",
                $owner->getFirstName()->value,
                $workspace->getName()->value,
                $account['bank_name'],
                $account['last4'],
                $account['holder'],
                $account['updated_by'],
            ));
        } catch (Throwable $error) {
            // The account is saved: a mail that does not leave is reported, it does not undo it.
            $this->logger?->warning('Payout account change not e-mailed', ['exception' => $error]);
        }
    }

    /**
     * What is due leaves, one transfer a company: at a new payout date, or at once when the super-admin asks.
     * A company with no account waits; its sales stay due.
     *
     * @return int the payouts made
     */
    public function run(bool $now = false): int
    {
        $period = $now ? 'N' . date('Ymd-His') : ($this->every() === 'week' ? date('o-\WW') : date('Y-m'));
        $limit = time() - $this->refunds->days() * 86400;
        $companies = $this->db->fetchFirstColumn(
            "SELECT DISTINCT i.workspace_id FROM purchase_item i
             JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
             JOIN payout_account a ON a.workspace_id = i.workspace_id
             LEFT JOIN purchase_refund rf ON rf.purchase_item_id = i.id
             WHERE i.payout_id IS NULL AND p.paid_at <= ? AND (rf.id IS NULL OR rf.status = 'refused')
               AND NOT EXISTS (SELECT 1 FROM payout x WHERE x.workspace_id = i.workspace_id AND x.period = ?)",
            [$limit, $period],
            [ParameterType::INTEGER, ParameterType::STRING],
        );
        $made = 0;
        foreach ($companies as $company) {
            if ($this->payCompany($company, $period, $limit)) {
                $made++;
            }
        }

        return $made;
    }

    /**
     * For the super-admin: every payout, the latest first, its company and its state.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return array_map(
            fn(array $row): array => self::view($row) + ['company' => $row['company'], 'due' => $this->dueOf($row['workspace_id'])],
            $this->db->fetchAllAssociative('SELECT x.*, w.name AS company FROM payout x JOIN workspace w ON w.id = x.workspace_id ORDER BY x.created_at DESC LIMIT 200'),
        );
    }

    /**
     * A failed payout sent again, under a new reference: Paystack refuses one it has seen. Failed means refused or
     * failed for sure (see send()); taken by one click only, so that a second one sends nothing.
     *
     * @throws InvalidArgumentException
     */
    public function retry(string $id): void
    {
        $row = Uuid::isValid($id) ? $this->db->fetchAssociative('SELECT * FROM payout WHERE id = ?', [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY]) : false;
        if ($row === false || $row['status'] !== self::FAILED) {
            throw new InvalidArgumentException('Only a failed payout is sent again.');
        }
        $attempts = (int) $row['attempts'] + 1;
        $reference = 'pay-' . Uuid::fromBytes($row['id'])->toString() . '-' . $attempts;
        $claimed = $this->db->executeStatement(
            'UPDATE payout SET status = ?, attempts = ?, reference = ?, failure = NULL WHERE id = ? AND status = ? AND attempts = ?',
            [self::SENT, $attempts, $reference, $row['id'], self::FAILED, $attempts - 1],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING, ParameterType::INTEGER],
        );
        if ($claimed !== 1) {
            throw new InvalidArgumentException('Ce reversement vient déjà d’être renvoyé.');
        }
        $this->send($row['id'], $row['workspace_id'], (int) $row['amount'], $reference);
    }

    /** What Paystack says of a transfer: done, failed or reversed. */
    public function settled(mixed $reference, string $event, mixed $reason = null): void
    {
        if (!is_string($reference) || !str_starts_with($reference, 'pay-')) {
            return;
        }
        $done = $event === 'transfer.success';
        $this->db->executeStatement(
            'UPDATE payout SET status = ?, settled_at = ?, failure = ? WHERE reference = ? AND status IN (?, ?)',
            [$done ? self::SUCCESS : self::FAILED, time(), $done ? null : mb_substr(is_string($reason) && $reason !== '' ? $reason : ($event === 'transfer.reversed' ? 'Reversed by Paystack.' : 'Failed at Paystack.'), 0, 255), $reference, self::SENT, self::FAILED],
        );
    }

    /** One company paid: its due sales gathered in one payout, then the transfer. */
    private function payCompany(string $company, string $period, int $limit): bool
    {
        $id = Uuid::uuid7();
        $reference = 'pay-' . $id->toString() . '-1';
        $amount = $this->db->transactional(function () use ($company, $period, $limit, $id, $reference): int {
            $this->db->insert('payout', [
                'id' => $id->getBytes(), 'workspace_id' => $company, 'period' => $period, 'amount' => 0, 'status' => self::SENT,
                'reference' => $reference, 'created_at' => time(),
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
            $this->db->executeStatement(
                "UPDATE purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
                 LEFT JOIN purchase_refund rf ON rf.purchase_item_id = i.id
                 SET i.payout_id = ? WHERE i.workspace_id = ? AND i.payout_id IS NULL AND p.paid_at <= ? AND (rf.id IS NULL OR rf.status = 'refused')",
                [$id->getBytes(), $company, $limit],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
            );
            $amount = (int) $this->db->fetchOne(
                'SELECT COALESCE(SUM(price - COALESCE(commission, 0) - COALESCE(fee_share, 0)), 0) FROM purchase_item WHERE payout_id = ?',
                [$id->getBytes()],
                [ParameterType::BINARY],
            );
            $this->db->update('payout', ['amount' => $amount], ['id' => $id->getBytes()], ['id' => ParameterType::BINARY]);

            return $amount;
        });
        if ($amount <= 0) {
            // Nothing to send: the sales go back to due, the period stays free.
            $this->db->executeStatement('UPDATE purchase_item SET payout_id = NULL WHERE payout_id = ?', [$id->getBytes()], [ParameterType::BINARY]);
            $this->db->delete('payout', ['id' => $id->getBytes()], ['id' => ParameterType::BINARY]);

            return false;
        }
        $this->send($id->getBytes(), $company, $amount, $reference);

        return true;
    }

    /**
     * The transfer itself. Refused, the payout is marked failed with what Paystack said, for the super-admin to send
     * it again. Gone with no clear answer, or waiting for a code by SMS, it stays sent with a note: only Paystack's
     * word (its webhook) settles it, since a transfer under a new reference could pay the company twice.
     */
    private function send(string $payout, string $company, int $amount, string $reference): void
    {
        $account = $this->db->fetchAssociative('SELECT * FROM payout_account WHERE workspace_id = ?', [$company], [ParameterType::BINARY]);
        $status = self::SENT;
        $failure = null;
        $code = null;
        if ($account === false) {
            [$status, $failure] = [self::FAILED, 'The company has no payout account.'];
        } else {
            try {
                $sent = $this->paystack->transfer($account['recipient_code'], $amount, $reference, 'Ventes de la place de marché');
                $code = $sent['code'];
                // A code by SMS asked for each transfer: this one waits for it, the next ones once it is turned off.
                if ($sent['status'] === 'otp') {
                    $failure = 'Ce virement attend un code OTP : il reste en cours tant qu’il n’est ni validé ni annulé chez le prestataire de paiement. Désactivez l’OTP des virements pour les suivants.';
                }
            } catch (UnknownOutcomeException $unknown) {
                $failure = 'Aucune réponse lisible à l’envoi : le virement est peut-être parti. Il reste en cours jusqu’à la confirmation du prestataire de paiement.';
                $this->logger?->warning('Payout outcome unknown', ['reference' => $reference, 'reason' => $unknown->getMessage()]);
            } catch (PaymentException $refused) {
                [$status, $failure] = [self::FAILED, mb_substr($refused->getMessage(), 0, 255)];
                $this->logger?->warning('Payout refused by Paystack', ['reference' => $reference, 'reason' => $failure]);
            }
        }
        $this->db->update('payout', [
            'status' => $status,
            'failure' => $failure,
            'transfer_code' => $code,
            'sent_at' => time(),
            'recipient' => $account === false ? null : mb_substr($account['bank_name'] . ' ••••' . $account['last4'], 0, 160),
        ], ['id' => $payout], ['id' => ParameterType::BINARY]);
    }

    /** @param array<string,mixed> $row */
    private static function net(array $row): int
    {
        return (int) $row['price'] - (int) $row['commission'] - (int) $row['fee_share'];
    }

    /** @param array<string,mixed> $row */
    private function stateOf(array $row, bool $paid): string
    {
        return match (true) {
            in_array($row['refund_status'], [Refunds::SENT, Refunds::PROCESSED], true) => 'refunded',
            $row['payout_id'] !== null => $paid ? 'in_payout' : 'paying',
            in_array($row['refund_status'], [Refunds::REQUESTED, Refunds::PROCESSING], true) || (int) $row['paid_at'] + $this->refunds->days() * 86400 > time() => 'waiting',
            default => 'due',
        };
    }

    /** @return list<string> the payouts of a company Paystack has done */
    private function paidPayouts(WorkspaceEntity $workspace): array
    {
        return $this->db->fetchFirstColumn("SELECT id FROM payout WHERE workspace_id = ? AND status = 'success'", [$this->bytes($workspace)], [ParameterType::BINARY]);
    }

    /** What a company is owed now, not yet in a payout. */
    private function dueOf(string $company): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(i.price - COALESCE(i.commission, 0) - COALESCE(i.fee_share, 0)), 0) FROM purchase_item i
             JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid' LEFT JOIN purchase_refund rf ON rf.purchase_item_id = i.id
             WHERE i.workspace_id = ? AND i.payout_id IS NULL AND (rf.id IS NULL OR rf.status = 'refused') AND p.paid_at <= ?",
            [$company, time() - $this->refunds->days() * 86400],
            [ParameterType::BINARY, ParameterType::INTEGER],
        );
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function view(array $row): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'amount' => (int) $row['amount'],
            'status' => $row['status'],
            'recipient' => $row['recipient'],
            'failure' => $row['failure'],
            'attempts' => (int) $row['attempts'],
            'created_at' => (int) $row['created_at'],
            'settled_at' => $row['settled_at'] === null ? null : (int) $row['settled_at'],
        ];
    }

    private function bytes(WorkspaceEntity $workspace): string
    {
        return $workspace->getId()->getValue()->getBytes();
    }
}
