<?php

declare(strict_types=1);

namespace Artemeon\M2G\Helper;

use Artemeon\M2G\Dto\MantisIssue;
use Artemeon\M2G\Dto\MantisUser;
use DateTimeImmutable;
use Exception;

/**
 * Client-side filter for Mantis issues, covering criteria the Mantis REST API cannot filter on itself.
 *
 * Every criterion is optional; an issue matches if it satisfies all criteria that are set. Text comparisons are
 * case-insensitive. List criteria (status, priority, ...) match if the issue's value equals any list entry.
 */
final class IssueFilter
{
    public const USER_ME = 'me';

    public const USER_NONE = 'none';

    /**
     * @param list<string> $statuses
     * @param list<string> $excludedStatuses
     * @param list<string> $priorities
     * @param list<string> $severities
     * @param list<string> $categories
     */
    public function __construct(
        private readonly array $statuses = [],
        private readonly array $excludedStatuses = [],
        private readonly ?string $assignee = null,
        private readonly ?string $reporter = null,
        private readonly array $priorities = [],
        private readonly array $severities = [],
        private readonly array $categories = [],
        private readonly ?string $text = null,
        private readonly ?DateTimeImmutable $createdAfter = null,
        private readonly ?DateTimeImmutable $createdBefore = null,
        private readonly ?DateTimeImmutable $updatedAfter = null,
        private readonly ?DateTimeImmutable $updatedBefore = null,
        private readonly ?MantisUser $currentUser = null,
    ) {
    }

    public function matches(MantisIssue $issue): bool
    {
        $statusValues = [$issue->status, $issue->statusName];

        return ($this->statuses === [] || self::anyIn($statusValues, $this->statuses))
            && ($this->excludedStatuses === [] || !self::anyIn($statusValues, $this->excludedStatuses))
            && ($this->assignee === null || $this->matchesUser($issue->handler, $this->assignee))
            && ($this->reporter === null || $this->matchesUser($issue->reporter, $this->reporter))
            && ($this->priorities === [] || self::anyIn([$issue->priority, $issue->priorityName], $this->priorities))
            && ($this->severities === [] || self::anyIn([$issue->severity, $issue->severityName], $this->severities))
            && ($this->categories === [] || self::anyIn([$issue->category], $this->categories))
            && ($this->text === null || $this->matchesText($issue))
            && self::inRange($issue->createdAt, $this->createdAfter, $this->createdBefore)
            && self::inRange($issue->updatedAt, $this->updatedAfter, $this->updatedBefore);
    }

    /**
     * @param list<?string> $values
     * @param list<string> $candidates
     */
    private static function anyIn(array $values, array $candidates): bool
    {
        $candidates = array_map(mb_strtolower(...), $candidates);
        foreach ($values as $value) {
            if ($value !== null && in_array(mb_strtolower($value), $candidates, true)) {
                return true;
            }
        }

        return false;
    }

    private function matchesUser(?MantisUser $user, string $criterion): bool
    {
        $criterion = mb_strtolower(trim($criterion));

        if ($criterion === self::USER_NONE) {
            return $user === null;
        }

        if ($user === null) {
            return false;
        }

        if ($criterion === self::USER_ME) {
            return $this->currentUser !== null && $user->id === $this->currentUser->id;
        }

        if (mb_strtolower($user->name) === $criterion) {
            return true;
        }

        return $user->realName !== null && str_contains(mb_strtolower($user->realName), $criterion);
    }

    private function matchesText(MantisIssue $issue): bool
    {
        $needle = mb_strtolower((string) $this->text);

        return str_contains(mb_strtolower($issue->summary), $needle)
            || str_contains(mb_strtolower($issue->description), $needle);
    }

    private static function inRange(?string $value, ?DateTimeImmutable $after, ?DateTimeImmutable $before): bool
    {
        if ($after === null && $before === null) {
            return true;
        }

        if ($value === null) {
            return false;
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception) {
            return false;
        }

        return ($after === null || $date >= $after) && ($before === null || $date <= $before);
    }
}
