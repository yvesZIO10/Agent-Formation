<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\ValueObjects\Role;

/** AgentTestCase supplies the isolated audit configuration used by signed admin events. */
final class CreditAdjustmentTest extends AgentTestCase
{
    public function testCreditReasonLimitsAndSubmissionRetries(): void
    {
        $company = $this->c;
        $admin = $this->user('credit-admin@platform.test');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $url = "/admin/api/workspaces/{$company->id()}/credits";
        $db = $this->em()->getConnection();
        $count = static fn(): int => (int) $db->fetchOne(
            "SELECT COUNT(*) FROM credit_entry WHERE workspace_id = UUID_TO_BIN(?) AND kind = 'admin_adjustment'",
            [$company->id()],
        );
        $expected = $count();
        foreach ([2, 3, 64, 65, 200, 201] as $length) {
            $valid = $length >= 3 && $length <= 200;
            $body = ['amount' => 12, 'reason' => str_repeat('é', $length), 'operation_id' => \Ramsey\Uuid\Uuid::uuid4()->toString()];
            $expected += (int) $valid;
            for ($i = 0; $i < 2; ++$i) {
                $res = $this->request('POST', $url, $admin, $body);
                self::assertSame($valid ? 200 : 422, $res->getStatusCode(), (string) $res->getBody());
                self::assertSame($expected, $count());
                if ($valid) {
                    $receipt = json_decode($db->fetchOne(
                        "SELECT adjustment_receipt FROM credit_entry WHERE workspace_id = UUID_TO_BIN(?) AND adjustment_receipt->>'$.operation' = ?",
                        [$company->id(), $body['operation_id']],
                    ), true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame($body['reason'], $receipt['reason']);
                    self::assertEqualsWithDelta(12, (float) $receipt['after'] - (float) $receipt['before'], 0.000001);
                }
            }
        }
    }
}
