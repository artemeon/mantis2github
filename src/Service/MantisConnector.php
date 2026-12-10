<?php

declare(strict_types=1);

namespace Artemeon\M2G\Service;

use Artemeon\M2G\Config\ConfigValues;
use Artemeon\M2G\Dto\MantisAttachment;
use Artemeon\M2G\Dto\MantisIssue;
use Artemeon\M2G\Dto\MantisNote;
use Artemeon\M2G\Dto\MantisUser;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use JetBrains\PhpStorm\ExpectedValues;
use JsonException;
use RuntimeException;

/**
 * @phpstan-type MantisUserData array{
 *     id: int,
 *     name?: string,
 *     real_name?: ?string,
 *     email?: ?string,
 * }
 * @phpstan-type MantisEnumData array{
 *     id?: int,
 *     name: string,
 *     label?: string,
 * }
 * @phpstan-type MantisIssueData array{
 *     id: int,
 *     summary: string,
 *     description?: string,
 *     project: array{
 *         id?: int,
 *         name: string,
 *     },
 *     category?: array{
 *         id?: int,
 *         name: string,
 *     },
 *     status: array{
 *         name: string,
 *         label: string,
 *     },
 *     resolution: array{
 *         name: string,
 *     },
 *     priority?: MantisEnumData,
 *     severity?: MantisEnumData,
 *     reporter?: MantisUserData,
 *     handler?: MantisUserData,
 *     created_at?: string,
 *     updated_at?: string,
 *     custom_fields?: array{
 *         field: array{
 *             name: string,
 *             id: ?int
 *         },
 *         value: string
 *     }[],
 *     attachments?: array{
 *         id: int,
 *         filename: string,
 *         size: int,
 *         content_type?: ?string,
 *     }[],
 *     notes?: array{
 *         id: int,
 *         reporter: array{
 *             real_name: ?string,
 *             name: ?string,
 *         },
 *         text: string,
 *         created_at?: ?string,
 *         view_state?: array{
 *             name?: ?string,
 *         },
 *     }[],
 * }
 * @phpstan-type MantisProjectData array{
 *     id: int,
 *     name: string,
 *     subProjects?: list<array{id: int, name: string, subProjects?: list<mixed>}>,
 * }
 */
class MantisConnector
{
    /**
     * Page size used when paging through the issue list for searches.
     */
    private const SEARCH_PAGE_SIZE = 250;

    private readonly Client $client;

    public function __construct(private readonly ?ConfigValues $config)
    {
        $this->client = new Client([
            'headers' => [
                'Authorization' => $this->config?->getMantisToken(),
                'Content-Type' => 'application/json',
            ],
            'verify' => false,
            'base_uri' => rtrim($this->config?->getMantisUrl() ?? '', '/') . '/api/rest/',
        ]);
    }

    /**
     * @return MantisIssue[]
     */
    final public function fetchIssues(int | string | null $filterId = null): array
    {
        try {
            $query = http_build_query(array_filter([
                'filter_id' => $filterId,
                'page_size' => 400,
            ], static fn (mixed $value) => $value !== null));

            $response = $this->client->get($query !== '' && $query !== '0' ? 'issues?' . $query : 'issues');
            /** @var array{issues: list<MantisIssueData>} $result */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return [];
        }

        $output = [];
        foreach ($result['issues'] as $issue) {
            $output[] = $this->mapIssue($issue, 'label');
        }

        return $output;
    }

    /**
     * Page through the issue list, optionally narrowed server-side by project and/or filter.
     *
     * Mantis' REST API only filters by project and (saved or built-in) filter, so any finer filtering
     * has to happen on the returned issues. To keep requests bounded, at most $maxIssues are fetched.
     *
     * @return array{issues: list<MantisIssue>, complete: bool}|null Null if the request failed; "complete" is false
     *                                                               if more issues exist than were fetched.
     */
    final public function searchIssues(?int $projectId, int | string | null $filterId, int $maxIssues): ?array
    {
        $issues = [];
        $page = 1;

        while (count($issues) < $maxIssues) {
            try {
                $response = $this->client->get('issues', [
                    'query' => array_filter([
                        'project_id' => $projectId,
                        'filter_id' => $filterId,
                        'page_size' => self::SEARCH_PAGE_SIZE,
                        'page' => $page,
                    ], static fn (mixed $value): bool => $value !== null),
                ]);
                /** @var array{issues: list<MantisIssueData>} $result */
                $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            } catch (Exception | GuzzleException) {
                return null;
            }

            foreach ($result['issues'] as $issue) {
                $issues[] = $this->mapIssue($issue, 'label');
            }

            if (count($result['issues']) < self::SEARCH_PAGE_SIZE) {
                return ['issues' => array_slice($issues, 0, $maxIssues), 'complete' => count($issues) <= $maxIssues];
            }

            ++$page;
        }

        return ['issues' => array_slice($issues, 0, $maxIssues), 'complete' => false];
    }

    /**
     * @return list<array{id: int, name: string}>|null All projects accessible to the current user, sub-projects
     *                                                 included; null if the request failed.
     */
    final public function fetchProjects(): ?array
    {
        try {
            $response = $this->client->get('projects');
            /** @var array{projects: list<MantisProjectData>} $result */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return null;
        }

        $projects = [];
        $stack = $result['projects'];
        while ($stack !== []) {
            /** @var array{id: int, name: string, subProjects?: list<array{id: int, name: string, subProjects?: list<mixed>}>} $project */
            $project = array_shift($stack);
            $projects[] = ['id' => $project['id'], 'name' => $project['name']];
            foreach ($project['subProjects'] ?? [] as $subProject) {
                $stack[] = $subProject;
            }
        }

        return $projects;
    }

    /**
     * @return list<array{id: int, name: string, public: bool, project: ?string, owner: ?string}>|null Saved filters
     *                                                                                                 visible to the current user; null if the request failed.
     */
    final public function fetchFilters(): ?array
    {
        try {
            $response = $this->client->get('filters');
            /**
             * @var array{filters: list<array{
             *     id: int,
             *     name: string,
             *     public?: bool,
             *     project?: array{id?: int, name?: string},
             *     owner?: array{name?: string},
             * }>} $result
             */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return null;
        }

        return array_map(static fn (array $filter): array => [
            'id' => $filter['id'],
            'name' => $filter['name'],
            'public' => $filter['public'] ?? false,
            'project' => $filter['project']['name'] ?? null,
            'owner' => $filter['owner']['name'] ?? null,
        ], $result['filters']);
    }

    final public function fetchCurrentUser(): ?MantisUser
    {
        try {
            $response = $this->client->get('users/me');
            /**
             * @var array{
             *     id: int,
             *     name: string,
             *     real_name?: ?string,
             *     email?: ?string,
             *     access_level?: array{
             *         name?: ?string,
             *         label?: ?string,
             *     },
             * } $result
             */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return null;
        }

        return new MantisUser(
            id: $result['id'],
            name: $result['name'],
            realName: $result['real_name'] ?? null,
            email: $result['email'] ?? null,
            accessLevel: $result['access_level']['label'] ?? $result['access_level']['name'] ?? null,
        );
    }

    final public function readIssue(int $number): ?MantisIssue
    {
        try {
            $response = $this->client->get('issues/' . $number);
            /** @var array{issues: list<MantisIssueData>} $result */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return null;
        }

        return $this->mapIssue($result['issues'][0]);
    }

    /**
     * @return MantisAttachment[]|null Null on fetch failure, empty array if the issue has no files.
     */
    final public function listIssueFiles(int $issueId): ?array
    {
        try {
            $response = $this->client->get('issues/' . $issueId . '/files');
            /**
             * @var array{
             *     files: array{
             *         id: int,
             *         filename: string,
             *         size: int,
             *         content_type?: ?string,
             *     }[]
             * } $result
             */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return null;
        }

        $attachments = [];
        foreach ($result['files'] as $file) {
            $attachments[] = new MantisAttachment(
                id: $file['id'],
                filename: $file['filename'],
                size: $file['size'],
                contentType: $file['content_type'] ?? null,
            );
        }

        return $attachments;
    }

    final public function fetchIssueFile(int $issueId, int $fileId): ?MantisAttachment
    {
        try {
            $response = $this->client->get('issues/' . $issueId . '/files/' . $fileId);
            /**
             * @var array{
             *     files: array{
             *         id: int,
             *         filename: string,
             *         size: int,
             *         content_type?: ?string,
             *         content?: ?string,
             *     }[]
             * } $result
             */
            $result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception | GuzzleException) {
            return null;
        }

        if ($result['files'] === []) {
            return null;
        }

        $file = $result['files'][0];

        return new MantisAttachment(
            id: $file['id'],
            filename: $file['filename'],
            size: $file['size'],
            contentType: $file['content_type'] ?? null,
            contentBase64: $file['content'] ?? null,
        );
    }

    /**
     * @throws JsonException
     */
    final public function patchUpstreamField(MantisIssue $issue): bool
    {
        $body = json_encode([
            'custom_fields' => [
                [
                    'field' => [
                        'id' => $issue->upstreamTicketFieldId,
                        'name' => $issue->upstreamTicketFieldName,
                    ],
                    'value' => $issue->upstreamTicket,
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        try {
            $this->client->patch(
                'issues/' . $issue->id,
                [
                    'body' => $body,
                ],
            );

            return true;
        } catch (Exception | GuzzleException) {
            return false;
        }
    }

    /**
     * @throws JsonException
     */
    final public function assignIssue(int $issueId, int $handlerId): bool
    {
        $body = json_encode([
            'handler' => [
                'id' => $handlerId,
            ],
        ], JSON_THROW_ON_ERROR);

        try {
            $this->client->patch(
                'issues/' . $issueId,
                [
                    'body' => $body,
                ],
            );

            return true;
        } catch (Exception | GuzzleException) {
            return false;
        }
    }

    /**
     * @param MantisIssueData $data
     */
    private function mapIssue(array $data, #[ExpectedValues(['name', 'label'])] string $status = 'name'): MantisIssue
    {
        if ($this->config === null) {
            throw new RuntimeException('Config is missing.');
        }

        $mantisBaseUrl = $this->config->getMantisUrl();
        if (!str_ends_with($mantisBaseUrl, '/')) {
            $mantisBaseUrl .= '/';
        }

        $attachments = [];
        foreach ($data['attachments'] ?? [] as $attachment) {
            $attachments[] = new MantisAttachment(
                id: $attachment['id'],
                filename: $attachment['filename'],
                size: $attachment['size'],
                contentType: $attachment['content_type'] ?? null,
            );
        }

        $notes = [];
        foreach ($data['notes'] ?? [] as $note) {
            $notes[] = new MantisNote(
                id: $note['id'],
                reporter: $note['reporter']['real_name'] ?? $note['reporter']['name'] ?? null,
                text: $note['text'],
                createdAt: $note['created_at'] ?? null,
                viewState: $note['view_state']['name'] ?? null,
            );
        }

        $issue = new MantisIssue(
            id: $data['id'],
            summary: $data['summary'],
            description: $data['description'] ?? '',
            project: $data['project']['name'],
            status: $data['status'][$status],
            resolution: $data['resolution']['name'],
            assignee: $data['handler']['real_name'] ?? $data['handler']['name'] ?? null,
            issueUrl: $mantisBaseUrl . 'view.php?id=' . $data['id'],
            attachments: $attachments,
            notes: $notes,
            handler: isset($data['handler']) ? self::mapUser($data['handler']) : null,
            reporter: isset($data['reporter']) ? self::mapUser($data['reporter']) : null,
            statusName: $data['status']['name'],
            priority: isset($data['priority']) ? self::enumValue($data['priority'], $status) : null,
            severity: isset($data['severity']) ? self::enumValue($data['severity'], $status) : null,
            priorityName: $data['priority']['name'] ?? null,
            severityName: $data['severity']['name'] ?? null,
            category: $data['category']['name'] ?? null,
            createdAt: $data['created_at'] ?? null,
            updatedAt: $data['updated_at'] ?? null,
        );
        $this->updateUpstreamFieldsIssue($data, $issue);

        return $issue;
    }

    /**
     * @param MantisIssueData $issue
     */
    private function updateUpstreamFieldsIssue(array $issue, MantisIssue $mantisIssue): void
    {
        foreach ($issue['custom_fields'] ?? [] as $field) {
            if ($field['field']['name'] === 'Upstream Ticket') {
                $mantisIssue->upstreamTicketFieldName = $field['field']['name'];
                $mantisIssue->upstreamTicketFieldId = $field['field']['id'];
                $mantisIssue->upstreamTicket = $field['value'];
            }
        }
    }

    /**
     * @param MantisEnumData $data
     */
    private static function enumValue(array $data, string $variant): string
    {
        return $variant === 'label' ? ($data['label'] ?? $data['name']) : $data['name'];
    }

    /**
     * @param MantisUserData $data
     */
    private static function mapUser(array $data): MantisUser
    {
        return new MantisUser(
            id: $data['id'],
            // Mantis omits the name of deleted users.
            name: $data['name'] ?? '',
            realName: $data['real_name'] ?? null,
            email: $data['email'] ?? null,
            accessLevel: null,
        );
    }
}
