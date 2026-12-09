<?php

declare(strict_types=1);

namespace Artemeon\M2G\Service\Mcp;

use Artemeon\M2G\Dto\MantisIssue;
use Artemeon\M2G\Dto\MantisUser;
use Artemeon\M2G\Helper\IssueFilter;
use Artemeon\M2G\Service\MantisConnector;
use DateTimeImmutable;
use Exception;
use HelgeSverre\Toon\Toon;
use InvalidArgumentException;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\ClientGateway;

class SearchIssuesTool implements McpTool
{
    public const NAME = 'mantis-search-issues';

    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 200;

    /**
     * Upper bound of issues fetched from Mantis per search, to keep a broad query from paging through the whole
     * tracker. Narrow by project or filter to search beyond it.
     */
    private const MAX_SCANNED = 2000;

    private const BUILT_IN_FILTERS = ['assigned', 'reported', 'monitored', 'unassigned'];

    private const SORT_FIELDS = ['updated', 'created', 'id'];

    public function __construct(private readonly MantisConnector $mantisConnector)
    {
    }

    public function getDefinition(): Tool
    {
        $stringList = static fn (string $description): array => [
            'type' => 'array',
            'items' => ['type' => 'string'],
            'description' => $description,
        ];

        return new Tool(
            name: self::NAME,
            title: 'Search Mantis Issues',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'project' => [
                        'type' => ['string', 'integer'],
                        'description' => 'Only issues of this project, given by numeric project id or project name (case-insensitive).',
                    ],
                    'filter' => [
                        'type' => ['string', 'integer'],
                        'description' => 'A Mantis filter applied server-side: one of "assigned" (assigned to me), "reported" (reported by me), "monitored" (monitored by me), "unassigned", or the numeric id of a saved filter.',
                    ],
                    'status' => $stringList('Only issues with one of these statuses (e.g. ["new", "assigned", "feedback"]). Matches the status name or its localized label, case-insensitive.'),
                    'exclude_status' => $stringList('Exclude issues with one of these statuses (e.g. ["resolved", "closed"] to get open issues only).'),
                    'assignee' => [
                        'type' => 'string',
                        'description' => 'Only issues handled by this user: a username (exact), part of a real name, "me" for the current user, or "none" for unassigned issues.',
                    ],
                    'reporter' => [
                        'type' => 'string',
                        'description' => 'Only issues reported by this user: a username (exact), part of a real name, or "me" for the current user.',
                    ],
                    'priority' => $stringList('Only issues with one of these priorities (e.g. ["high", "urgent", "immediate"]).'),
                    'severity' => $stringList('Only issues with one of these severities (e.g. ["major", "crash", "block"]).'),
                    'category' => $stringList('Only issues in one of these categories.'),
                    'search' => [
                        'type' => 'string',
                        'description' => 'Only issues whose summary or description contains this text (case-insensitive).',
                    ],
                    'created_after' => [
                        'type' => 'string',
                        'description' => 'Only issues created at or after this date/time (ISO 8601, e.g. "2025-01-31").',
                    ],
                    'created_before' => [
                        'type' => 'string',
                        'description' => 'Only issues created at or before this date/time (ISO 8601; a plain date includes the whole day).',
                    ],
                    'updated_after' => [
                        'type' => 'string',
                        'description' => 'Only issues last updated at or after this date/time (ISO 8601).',
                    ],
                    'updated_before' => [
                        'type' => 'string',
                        'description' => 'Only issues last updated at or before this date/time (ISO 8601; a plain date includes the whole day).',
                    ],
                    'sort' => [
                        'type' => 'string',
                        'enum' => self::SORT_FIELDS,
                        'description' => 'Sort field. Defaults to "updated".',
                    ],
                    'order' => [
                        'type' => 'string',
                        'enum' => ['asc', 'desc'],
                        'description' => 'Sort order. Defaults to "desc" (newest / highest first).',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => self::MAX_LIMIT,
                        'description' => sprintf('Maximum number of issues to return. Defaults to %d.', self::DEFAULT_LIMIT),
                    ],
                ],
                'required' => [],
            ],
            description: sprintf(
                'Search and list Mantis tickets, filtered by any combination of project, saved/built-in filter, status, assignee, reporter, priority, severity, category, text and created/updated dates. All filters are optional and combined with AND. Returns a lean summary per ticket; use mantis-issue-details for the full ticket. Project and filter narrow the search on the Mantis server; all other criteria are applied to at most %d fetched issues, so set project or filter for large trackers ("scan_complete: false" in the result means not every issue was searched).',
                self::MAX_SCANNED,
            ),
            annotations: new ToolAnnotations(
                readOnlyHint: true,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: true,
            ),
        );
    }

    public function execute(array $arguments, ClientGateway $gateway): CallToolResult
    {
        try {
            $projectId = $this->resolveProjectId($arguments['project'] ?? null);
            $filterId = self::parseFilter($arguments['filter'] ?? null);
            $issueFilter = $this->buildIssueFilter($arguments);
            $sort = self::stringArgument($arguments, 'sort') ?? 'updated';
            if (!in_array($sort, self::SORT_FIELDS, true)) {
                throw new InvalidArgumentException(sprintf('Invalid sort "%s"; expected one of: %s.', $sort, implode(', ', self::SORT_FIELDS)));
            }
            $descending = (self::stringArgument($arguments, 'order') ?? 'desc') !== 'asc';
            $limit = self::parseLimit($arguments['limit'] ?? null);
        } catch (InvalidArgumentException $e) {
            return CallToolResult::error([new TextContent($e->getMessage())]);
        }

        $result = $this->mantisConnector->searchIssues($projectId, $filterId, self::MAX_SCANNED);
        if ($result === null) {
            return CallToolResult::error([new TextContent('Mantis issues could not be fetched.')]);
        }

        $matches = array_values(array_filter($result['issues'], $issueFilter->matches(...)));
        usort($matches, static function (MantisIssue $a, MantisIssue $b) use ($sort, $descending): int {
            $comparison = match ($sort) {
                'created' => strcmp((string) $a->createdAt, (string) $b->createdAt),
                'id' => $a->id <=> $b->id,
                default => strcmp((string) $a->updatedAt, (string) $b->updatedAt),
            };

            return $descending ? -$comparison : $comparison;
        });

        $payload = [
            'match_count' => count($matches),
            'returned_count' => min($limit, count($matches)),
            'scanned_count' => count($result['issues']),
            'scan_complete' => $result['complete'],
            'issues' => array_map(self::toSummary(...), array_slice($matches, 0, $limit)),
        ];

        return CallToolResult::success([new TextContent(Toon::encode($payload))]);
    }

    /**
     * @return array<string, int|string>
     */
    private static function toSummary(MantisIssue $issue): array
    {
        return array_filter([
            'id' => $issue->id,
            'summary' => $issue->summary,
            'status' => $issue->status,
            'project' => $issue->project,
            'category' => $issue->category,
            'priority' => $issue->priority,
            'severity' => $issue->severity,
            'assignee' => $issue->assignee,
            'updated' => $issue->updatedAt,
            'url' => $issue->issueUrl,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function resolveProjectId(mixed $project): ?int
    {
        if ($project === null || $project === '') {
            return null;
        }

        if (is_int($project) || (is_string($project) && ctype_digit($project))) {
            return (int) $project;
        }

        if (!is_string($project)) {
            throw new InvalidArgumentException('"project" must be a project id or name.');
        }

        $projects = $this->mantisConnector->fetchProjects();
        if ($projects === null) {
            throw new InvalidArgumentException('Mantis projects could not be fetched to resolve the project name.');
        }

        foreach ($projects as $candidate) {
            if (mb_strtolower($candidate['name']) === mb_strtolower(trim($project))) {
                return $candidate['id'];
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Unknown project "%s". Available projects: %s.',
            $project,
            implode(', ', array_column($projects, 'name')),
        ));
    }

    private static function parseFilter(mixed $filter): int | string | null
    {
        if ($filter === null || $filter === '') {
            return null;
        }

        if (is_int($filter) || (is_string($filter) && ctype_digit($filter))) {
            return (int) $filter;
        }

        if (is_string($filter) && in_array(mb_strtolower($filter), self::BUILT_IN_FILTERS, true)) {
            return mb_strtolower($filter);
        }

        throw new InvalidArgumentException(sprintf(
            '"filter" must be a saved filter id or one of: %s.',
            implode(', ', self::BUILT_IN_FILTERS),
        ));
    }

    private static function parseLimit(mixed $limit): int
    {
        if ($limit === null) {
            return self::DEFAULT_LIMIT;
        }

        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf('"limit" must be an integer between 1 and %d.', self::MAX_LIMIT));
        }

        return $limit;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function buildIssueFilter(array $arguments): IssueFilter
    {
        $assignee = self::stringArgument($arguments, 'assignee');
        $reporter = self::stringArgument($arguments, 'reporter');

        $currentUser = null;
        if (self::isMe($assignee) || self::isMe($reporter)) {
            $currentUser = $this->mantisConnector->fetchCurrentUser();
            if (!$currentUser instanceof MantisUser) {
                throw new InvalidArgumentException('The current Mantis user could not be fetched to resolve "me".');
            }
        }

        return new IssueFilter(
            statuses: self::listArgument($arguments, 'status'),
            excludedStatuses: self::listArgument($arguments, 'exclude_status'),
            assignee: $assignee,
            reporter: $reporter,
            priorities: self::listArgument($arguments, 'priority'),
            severities: self::listArgument($arguments, 'severity'),
            categories: self::listArgument($arguments, 'category'),
            text: self::stringArgument($arguments, 'search'),
            createdAfter: self::dateArgument($arguments, 'created_after', false),
            createdBefore: self::dateArgument($arguments, 'created_before', true),
            updatedAfter: self::dateArgument($arguments, 'updated_after', false),
            updatedBefore: self::dateArgument($arguments, 'updated_before', true),
            currentUser: $currentUser,
        );
    }

    private static function isMe(?string $user): bool
    {
        return $user !== null && mb_strtolower(trim($user)) === IssueFilter::USER_ME;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function stringArgument(array $arguments, string $key): ?string
    {
        $value = $arguments[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('"%s" must be a string.', $key));
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Accepts a list of strings or, leniently, a single string.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    private static function listArgument(array $arguments, string $key): array
    {
        $value = $arguments[$key] ?? null;
        if ($value === null) {
            return [];
        }

        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('"%s" must be a list of strings.', $key));
        }

        $items = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException(sprintf('"%s" must be a list of strings.', $key));
            }
            if (trim($item) !== '') {
                $items[] = trim($item);
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param bool $endOfDay Whether a plain date (without time) means the end of that day, for inclusive upper bounds.
     */
    private static function dateArgument(array $arguments, string $key, bool $endOfDay): ?DateTimeImmutable
    {
        $value = self::stringArgument($arguments, $key);
        if ($value === null) {
            return null;
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid date: "%s".', $key, $value));
        }

        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $date->setTime(23, 59, 59);
        }

        return $date;
    }
}
