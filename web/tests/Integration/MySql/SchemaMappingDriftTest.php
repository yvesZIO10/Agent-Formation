<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;

/**
 * US-058 / US-059: the Doctrine mapping and the migrated MySQL schema match,
 * except for the tables driven by raw SQL, which have no entity. This test
 * fails as soon as an entity gains a column without its migration.
 */
final class SchemaMappingDriftTest extends MySqlTestCase
{
    /** The model of a thread, before the back office chose it for all (28/12/2026): kept for the version before this one. */
    private const LEFT_BEHIND = ['ALTER TABLE conversation DROP model, DROP effort'];

    private const RAW_SQL_TABLES = '/\A(ALTER TABLE|DROP TABLE) `?((?:film_rgb_export|learning_path_enrollment(?:_item)?)\b|privacy_|security_|workspace_usage|member_usage|usage_credit|workspace_credit|credit_entry|live_voice|member_credit_cap|credit_rate|credit_rate_change|notification|reminder_|xapi_|composio_|webinar|certificate|course_announcement|course_review|course_question|course_answer|content_report|moderation_log|listing_coupon|listing|market_category|purchase|basket_item|payout|knowledge_|kb_|org_role|learner_question|cms_|contact_message|user_totp)/';

    public function testMappingIsInternallyConsistent(): void
    {
        $errors = (new SchemaValidator($this->entityManager()))->validateMapping();

        self::assertSame([], $errors);
    }

    public function testMigratedSchemaMatchesTheMapping(): void
    {
        $entityManager = $this->entityManager();
        $statements = (new SchemaTool($entityManager))->getUpdateSchemaSql(
            $entityManager->getMetadataFactory()->getAllMetadata(),
        );
        $unexpected = array_filter(
            array_diff($statements, self::LEFT_BEHIND),
            static fn (string $statement): bool => preg_match(self::RAW_SQL_TABLES, $statement) !== 1,
        );

        self::assertSame([], array_values($unexpected), 'Add the missing migration.');
    }
}
