<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Billing\Application\Services\CreditConsumption;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A consumption report as the screens read it (t29): the total, the trash, the kinds, the members (when the reader
 * may see them) and the costliest entries. Shared by a folder's report and the workspace's.
 */
final class ConsumptionResource
{
    /**
     * A conversation, an Agent's work or a routine is its author's: someone else sees its kind, date and cost, never its
     * title nor a link (a title says what was asked; internal-knowledge conversations are their author's alone). Shared
     * creations (images, videos, music) keep theirs, as in the Library.
     */
    private static function readable(array $entry, string $viewer): array
    {
        if (in_array($entry['kind'], ['conversation', 'agent', 'routine'], true) && ($entry['user_id'] ?? null) !== $viewer) {
            return ['title' => '', 'conversation_id' => null] + $entry;
        }

        return $entry;
    }

    /** Who may see what each member spent: the workspace's owner and the platform's admins. */
    public static function seesMembers(WorkspaceEntity $workspace, UserEntity $user): bool
    {
        return $workspace->getOwner()->getId()->equals($user->getId()) || $user->isAdmin();
    }

    /**
     * Every entry of the period as a file to re-bill a client (t29 lot 4): « ; » and a UTF-8 mark, so a spreadsheet
     * in French opens it with its accents. The member's column is filled for the owner only, as on screen.
     *
     * @param list<array> $entries
     * @param array<string,string> $folders folder id => name
     */
    public static function csv(array $entries, WorkspaceEntity $workspace, bool $members, array $folders, string $viewer): \Psr\Http\Message\ResponseInterface
    {
        $people = [];
        foreach ([$workspace->getOwner(), ...iterator_to_array($workspace->getUsers(), false)] as $user) {
            $people[(string) $user->getId()] = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);
        }
        $kinds = ['conversation' => __('Conversations'), 'agent' => __('Agent works'), 'routine' => __('Routines'), 'image' => __('Images'), 'video' => __('Videos'),
            'composition' => __('Music'), 'speech' => __('Voice-overs'), 'transcription' => __('Transcriptions')];
        usort($entries, fn ($a, $b) => $a['at'] <=> $b['at']);
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [__('Date'), __('Kind'), __('Item'), __('Member'), __('Folder'), __('Credits'), __('In the trash')], ';');
        foreach ($entries as $e) {
            $e = self::readable($e, $viewer);
            fputcsv($out, [date('Y-m-d', $e['at']), $kinds[$e['kind']] ?? $e['kind'], $e['title'], $members ? ($people[$e['user_id'] ?? ''] ?? '') : '', $folders[$e['folder_id'] ?? ''] ?? '',
                number_format($e['credits'], 2, ',', ''), $e['trashed'] ? __('Yes') : ''], ';');
        }
        rewind($out);

        return new \Presentation\Response\Response(new \Laminas\Diactoros\Stream($out), \Easy\Http\Message\StatusCode::OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="consumption-' . date('Y-m-d') . '.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @param list<array> $entries */
    public static function build(array $entries, string $period, WorkspaceEntity $workspace, bool $members, string $viewer): array
    {
        $summary = CreditConsumption::summary($entries);
        $people = [];
        foreach ([$workspace->getOwner(), ...iterator_to_array($workspace->getUsers(), false)] as $user) {
            $people[(string) $user->getId()] = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value) ?: (string) $user->getEmail()?->value;
        }
        $round = fn (float $credits): float => round($credits, 2);

        return [
            'object' => 'consumption',
            'period' => $period,
            'total' => $round($summary['total']),
            'trashed' => $round($summary['trashed']),
            'by_kind' => array_map(fn ($kind, $credits) => ['kind' => $kind, 'credits' => $round($credits)], array_keys($summary['by_kind']), $summary['by_kind']),
            'by_member' => $members ? array_map(fn ($id, $credits) => ['id' => $id ?: null, 'name' => $people[$id] ?? null, 'credits' => $round($credits)],
                array_keys($summary['by_member']), $summary['by_member']) : null,
            'top' => array_map(function (array $e) use ($viewer, $round, $members, $people): array {
                $shown = self::readable($e, $viewer);
                $private = $shown['title'] === '' && $e['title'] !== '';

                return ['kind' => $e['kind'], 'id' => $e['id'], 'title' => $shown['title'], 'credits' => $round($e['credits']), 'at' => $e['at'],
                    'trashed' => $e['trashed'], 'url' => $private ? null : CreditConsumption::url($shown), 'member' => $members ? ($people[$e['user_id'] ?? ''] ?? null) : null];
            }, $summary['top']),
        ];
    }
}
