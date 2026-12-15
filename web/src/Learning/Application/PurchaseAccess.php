<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a purchase of the market place opens (lot 6, palier 6, PR 3), apart from the payment so that the access
 * rules need nothing of Paystack: a course paid opens to its buyer, and only it; its forum and its announcements
 * when its sheet of sale opens them.
 */
class PurchaseAccess
{
    /** A line refunded, or being refunded, opens nothing any more; `i` is the line of the purchase. */
    public const NOT_REFUNDED = "NOT EXISTS (SELECT 1 FROM purchase_refund rf WHERE rf.purchase_item_id = i.id AND rf.status IN ('sent', 'processed'))";

    public function __construct(private Connection $db)
    {
    }

    /**
     * Whether this person bought and paid this course; with no course, any course of this company: the videos and
     * files are then opened lesson by lesson, by the catalogue.
     */
    public function bought(UserEntity $buyer, WorkspaceEntity $workspace, ?string $courseId = null): bool
    {
        if ($courseId !== null && !Uuid::isValid($courseId)) {
            return false;
        }
        $params = [$buyer->getId()->getValue()->getBytes(), $workspace->getId()->getValue()->getBytes()];
        $types = [ParameterType::BINARY, ParameterType::BINARY];
        if ($courseId !== null) {
            $params[] = Uuid::fromString($courseId)->getBytes();
            $types[] = ParameterType::BINARY;
        }

        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM purchase_item i JOIN purchase p ON p.id = i.purchase_id AND p.status = 'paid'
             WHERE p.user_id = ? AND i.workspace_id = ? AND " . self::NOT_REFUNDED . ($courseId === null ? '' : ' AND i.course_id = ?') . ' LIMIT 1',
            $params,
            $types,
        );
    }

    /** Whether this person is the owner or a member of this company. */
    public function isMember(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        $uid = $user->getId()->getValue()->getBytes();
        $wid = $workspace->getId()->getValue()->getBytes();

        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM workspace w WHERE w.id = ? AND (w.owner_id = ? OR EXISTS (SELECT 1 FROM workspace_membership m WHERE m.workspace_id = w.id AND m.user_id = ? AND m.status = 'active'))",
            [$wid, $uid, $uid],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /** Whether the buyers of this course reach its forum and its announcements: the option of its sheet. */
    public function communityOpen(CourseEntity $course): bool
    {
        return (bool) $this->db->fetchOne('SELECT community_open FROM listing WHERE course_id = ?', [$course->getId()->getValue()->getBytes()], [ParameterType::BINARY]);
    }
}
