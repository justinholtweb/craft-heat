<?php

declare(strict_types=1);

use craft\mcp\attributes\RequiresPermission;
use justinholtweb\heat\mcp\HeatTools;
use justinholtweb\heat\Plugin;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;

/**
 * The MCP tools' names, permissions and arguments.
 *
 * Heat's development install is Craft 5.10, which has no MCP server, so the tools cannot be called
 * here. What can be checked without one is the declaration — and the declaration is the contract:
 * Craft stores public approvals by tool name, and Heat 6 has to declare the same tools with the
 * same arguments. The stand-in attribute classes come from tests/_stubs/mcp.php, and are only
 * declared when the real ones are missing.
 */

require_once __DIR__ . '/../_stubs/mcp.php';

/**
 * @return array<string, ReflectionMethod>
 */
function heatTools(): array
{
    $tools = [];

    foreach ((new ReflectionClass(HeatTools::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $attributes = $method->getAttributes(McpTool::class);

        if ($attributes !== []) {
            $tools[$attributes[0]->newInstance()->name] = $method;
        }
    }

    return $tools;
}

it('declares exactly the seven tools the contract names', function() {
    expect(array_keys(heatTools()))->toBe([
        'heat_status', 'heat_project', 'heat_mixes_list', 'heat_machine', 'heat_runs_list', 'heat_run_get', 'heat_measure',
    ]);
});

it('requires control panel access and a Heat permission on every tool', function() {
    foreach (heatTools() as $name => $method) {
        $permissions = array_map(
            fn(ReflectionAttribute $attribute) => $attribute->newInstance()->permission,
            $method->getAttributes(RequiresPermission::class),
        );

        expect($permissions)->toBe([
            'accessCp',
            $name === 'heat_measure' ? Plugin::PERMISSION_RUN : Plugin::PERMISSION_VIEW,
        ]);
    }
});

it('marks every tool read-only except the one that queues a pass', function() {
    foreach (heatTools() as $name => $method) {
        $tool = $method->getAttributes(McpTool::class)[0]->newInstance();

        expect($tool->annotations?->readOnlyHint === true)->toBe($name !== 'heat_measure')
            ->and($tool->description)->not->toBeEmpty();
    }
});

it('takes the arguments the contract names, with the same defaults', function() {
    $arguments = static function(ReflectionMethod $method): array {
        $list = [];

        foreach ($method->getParameters() as $parameter) {
            $list[$parameter->getName()] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : '(required)';
        }

        return $list;
    };

    $tools = heatTools();

    expect($arguments($tools['heat_status']))->toBe([])
        ->and($arguments($tools['heat_project']))->toBe([
            'mix' => null, 'users' => null, 'thinkTimeSeconds' => null, 'workers' => null, 'cores' => null,
            'memoryMb' => null, 'connections' => null,
        ])
        ->and($arguments($tools['heat_mixes_list']))->toBe([])
        ->and($arguments($tools['heat_machine']))->toBe([])
        ->and($arguments($tools['heat_runs_list']))->toBe(['limit' => 20, 'offset' => 0])
        ->and($arguments($tools['heat_run_get']))->toBe(['runId' => null])
        ->and($arguments($tools['heat_measure']))->toBe([]);
});

it('offers every mix, and null, to heat_project', function() {
    $parameter = heatTools()['heat_project']->getParameters()[0];
    $schema = $parameter->getAttributes(Schema::class)[0]->getArguments();

    expect($schema['enum'])->toBe(['browsing', 'launch', 'members', 'editorial', null]);
});
