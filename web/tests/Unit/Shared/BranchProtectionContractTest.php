<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-151 / US-152: the branch protection prepared for main requires every
 * job the CI really runs, and the review policy says who validates what.
 */
final class BranchProtectionContractTest extends TestCase
{
    public function testPreparedProtectionRequiresEveryJobOfTheCi(): void
    {
        $jobs = $this->pullRequestJobs();
        $required = array_column($this->rule('required_status_checks')['required_status_checks'], 'context');

        sort($jobs);
        sort($required);

        self::assertGreaterThanOrEqual(10, count($required));
        self::assertSame(
            $jobs,
            $required,
            'A CI job was added or renamed: update .github/rulesets/main-protection.json',
        );
    }

    /** C2-12 / US-016: a failed weekly scan opens an issue for the owner instead of an e-mail to the last author. */
    public function testAFailedScheduledScanOpensAnIssueAssignedToTheOwner(): void
    {
        $workflow = $this->read('.github/workflows/scheduled-scan-alert.yml');

        self::assertStringContainsString("workflows: [CI]", $workflow);
        self::assertStringContainsString("github.event.workflow_run.event == 'schedule'", $workflow);
        self::assertStringContainsString("github.event.workflow_run.conclusion == 'failure'", $workflow);
        self::assertStringContainsString('issues: write', $workflow);
        self::assertStringContainsString('gh issue create', $workflow);
        self::assertStringContainsString('gh issue comment', $workflow);
        self::assertStringContainsString('--assignee "$ASSIGNEES"', $workflow);
        self::assertStringContainsString('vars.SCAN_ALERT_ASSIGNEES', $workflow);
        self::assertStringNotContainsString('scheduled-scan-alert', $this->read('.github/workflows/ci.yml'));
        self::assertCount(10, $this->pullRequestJobs(), 'the alert is not a job of the CI workflow');
    }

    /**
     * Names of the jobs that report on a pull request: a job that runs on
     * the weekly schedule only (C2-12) can never be a required check.
     *
     * @return list<string>
     */
    private function pullRequestJobs(): array
    {
        $names = [];
        foreach ($this->jobs() as $block) {
            if (preg_match('/^    if: .*github\\.event_name == \'schedule\'/m', $block) === 1) {
                continue;
            }
            if (preg_match('/^    name: (.+)$/m', $block, $match) === 1) {
                $names[] = $match[1];
            }
        }

        return $names;
    }

    private function job(string $id): string
    {
        foreach ($this->jobs() as $block) {
            if (str_starts_with($block, '  ' . $id . ":\n")) {
                return $block;
            }
        }
        self::fail('The job ' . $id . ' is not in ci.yml');
    }

    /** @return list<string> The text of every job of ci.yml, from its id. */
    private function jobs(): array
    {
        $workflow = $this->read('.github/workflows/ci.yml');
        $jobs = substr($workflow, (int) strpos($workflow, "\njobs:\n") + 7);

        return array_values(array_filter(
            // Job ids may hold digits ("release-authenticated-e2e").
            preg_split('/^(?=  [a-z0-9_-]+:\n)/m', $jobs) ?: [],
            static fn (string $block): bool => preg_match('/^  [a-z0-9_-]+:\n/', $block) === 1,
        ));
    }

    public function testPreparedProtectionMatchesTheAuditPlan(): void
    {
        $ruleset = $this->ruleset();
        $review = $this->rule('pull_request');

        self::assertSame('active', $ruleset['enforcement']);
        self::assertSame(['refs/heads/main'], $ruleset['conditions']['ref_name']['include']);
        // Nobody bypasses the rules, administrators included.
        self::assertSame([], $ruleset['bypass_actors']);
        self::assertGreaterThanOrEqual(1, $review['required_approving_review_count']);
        self::assertTrue($review['require_code_owner_review']);
        self::assertTrue($review['dismiss_stale_reviews_on_push']);
        self::assertContains('non_fast_forward', array_column($ruleset['rules'], 'type'));
        self::assertContains('deletion', array_column($ruleset['rules'], 'type'));
    }

    public function testReviewPolicySaysWhoValidatesWhat(): void
    {
        $policy = $this->read('CONTRIBUTING.md');

        foreach (['### Roles', '### Nombre d\'approbations', '### Qui approuve une exception CVE'] as $section) {
            self::assertStringContainsString($section, $policy);
        }
        foreach (['Auteur', 'Relecteur', 'Responsable de zone', 'Responsable securite', 'Manager'] as $role) {
            self::assertStringContainsString('| ' . $role . ' |', $policy);
        }
        $zones = 'infrastructure, migrations, intelligence artificielle,';
        self::assertStringContainsString($zones, $policy);
        self::assertStringContainsString("n'approuve jamais sa propre PR", $policy);
    }

    /** @return array<string, mixed> */
    private function rule(string $type): array
    {
        foreach ($this->ruleset()['rules'] as $rule) {
            if ($rule['type'] === $type) {
                return $rule['parameters'];
            }
        }

        self::fail('Rule missing from the prepared protection: ' . $type);
    }

    /** @return array<string, mixed> */
    private function ruleset(): array
    {
        return json_decode($this->read('.github/rulesets/main-protection.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents, $path);

        return $contents;
    }
}
