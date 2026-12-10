<?php

declare(strict_types=1);

namespace Artemeon\M2G\Service\Mcp;

use Artemeon\M2G\Service\MantisConnector;
use HelgeSverre\Toon\Toon;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\ClientGateway;

class ListFiltersTool implements McpTool
{
    public const NAME = 'mantis-list-filters';

    public function __construct(private readonly MantisConnector $mantisConnector)
    {
    }

    public function getDefinition(): Tool
    {
        return new Tool(
            name: self::NAME,
            title: 'List Mantis Filters',
            // @phpstan-ignore argument.type (empty "properties" must serialize to a JSON object {}, not [])
            inputSchema: [
                'type' => 'object',
                'properties' => (object) [],
                'required' => [],
            ],
            description: sprintf(
                'List the Mantis filters available to the current user: the built-in filters (%s) and the saved filters (id, name, public, project, owner) the user can see. Pass a built-in name or saved filter id as "filter" to %s.',
                implode(', ', SearchIssuesTool::BUILT_IN_FILTERS),
                SearchIssuesTool::NAME,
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
        $filters = $this->mantisConnector->fetchFilters();
        if ($filters === null) {
            return CallToolResult::error([new TextContent('Failed to fetch saved filters from Mantis.')]);
        }

        $payload = [
            'built_in_filters' => SearchIssuesTool::BUILT_IN_FILTERS,
            'saved_filter_count' => count($filters),
            'saved_filters' => array_map(
                static fn (array $filter): array => array_filter(
                    $filter,
                    static fn (mixed $value): bool => $value !== null && $value !== '',
                ),
                $filters,
            ),
        ];

        return CallToolResult::success([new TextContent(Toon::encode($payload))]);
    }
}
