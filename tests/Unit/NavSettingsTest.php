<?php

declare(strict_types=1);

use justinholtweb\heat\models\Settings;
use justinholtweb\heat\Plugin;

/**
 * The sidebar settings' validation and drawing, the load generator settings, and the Craft version
 * gate on the MCP tools.
 */

function heatNavPlugin(): Plugin
{
    // customiseNavItem() reads nothing from the plugin instance, so it can be exercised without
    // booting Craft to construct one.
    return (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
}

it('accepts one <svg> element and nothing else', function() {
    expect(Settings::isSvgMarkup('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle r="4"/></svg>'))->toBeTrue()
        ->and(Settings::isSvgMarkup("<?xml version=\"1.0\"?>\n<!-- icon -->\n<svg viewBox=\"0 0 1 1\"></svg>\n"))->toBeTrue()
        ->and(Settings::isSvgMarkup(''))->toBeFalse()
        ->and(Settings::isSvgMarkup('/var/www/icon.svg'))->toBeFalse()
        ->and(Settings::isSvgMarkup('<div><svg></svg></div>'))->toBeFalse()
        ->and(Settings::isSvgMarkup('<svg><g></svg>'))->toBeFalse()
        ->and(Settings::isSvgMarkup('<svg></svg><script>alert(1)</script>'))->toBeFalse()
        ->and(Settings::isSvgMarkup('<svg>'))->toBeFalse()
        ->and(Settings::isSvgMarkup('<svg>' . str_repeat(' ', Settings::MAX_SVG_BYTES) . '</svg>'))->toBeFalse();
});

it('rejects icon names that are not icon-picker names, before any file lookup', function() {
    expect(Settings::isIconName('fire'))->toBeTrue()
        ->and(Settings::isIconName('temperature-high'))->toBeTrue()
        ->and(Settings::isIconName('my-set:flame'))->toBeTrue()
        ->and(Settings::isIconName(''))->toBeFalse()
        ->and(Settings::isIconName('../../etc/passwd'))->toBeFalse()
        ->and(Settings::isIconName('Fire'))->toBeFalse()
        ->and(Settings::isIconName('fire.svg'))->toBeFalse()
        ->and(Settings::isIconName('a:b:c'))->toBeFalse()
        ->and(Settings::isIconName(str_repeat('a', 65)))->toBeFalse()
        ->and(Settings::iconExists('../../etc/passwd'))->toBeFalse()
        // A custom set's icon is accepted on its shape; Craft draws it or falls back.
        ->and(Settings::iconExists('my-set:flame'))->toBeTrue();
});

it('validates the new settings', function() {
    $settings = new Settings();
    $settings->loadGenerator = 'curl';
    $settings->navLabel = str_repeat('x', 65);
    $settings->navIconSvg = '<div>not an icon</div>';
    $settings->navIcon = 'Not An Icon';

    expect($settings->validate())->toBeFalse()
        ->and($settings->getErrors())->toHaveKeys(['loadGenerator', 'navLabel', 'navIconSvg', 'navIcon']);

    $settings = new Settings();
    $settings->navLabel = 'Capacity';
    $settings->navIconSvg = '<svg viewBox="0 0 1 1"></svg>';

    expect($settings->validate())->toBeTrue()
        ->and($settings->loadGenerator)->toBe(Settings::LOAD_GENERATOR_AUTO)
        ->and($settings->loadGeneratorPath)->toBeNull();
});

it('applies a label, and ignores an icon or SVG it cannot draw rather than breaking the nav', function() {
    $settings = new Settings();
    $settings->navLabel = '  Capacity  ';
    $settings->navIcon = 'Not An Icon';
    $settings->navIconSvg = '<script>alert(1)</script>';

    $item = heatNavPlugin()->customiseNavItem(['label' => 'Heat', 'url' => 'heat', 'icon' => '/path/icon.svg'], $settings);

    expect($item)->toBe(['label' => 'Capacity', 'url' => 'heat', 'icon' => '/path/icon.svg']);
});

it('sanitises a pasted SVG every time it is drawn, and prefers it to an icon name', function() {
    $settings = new Settings();
    $settings->navIcon = 'my-set:flame';
    $settings->navIconSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><script>alert(1)</script><circle r="4" onload="steal()"/></svg>';

    $icon = heatNavPlugin()->customiseNavItem(['label' => 'Heat', 'icon' => '/path/icon.svg'], $settings)['icon'];

    expect($icon)->toStartWith('<svg')
        ->and($icon)->toContain('<circle')
        ->and($icon)->not->toContain('script')
        ->and($icon)->not->toContain('onload');
});

it('uses an icon name when there is no SVG', function() {
    $settings = new Settings();
    $settings->navIcon = 'my-set:flame';

    expect(heatNavPlugin()->customiseNavItem(['icon' => '/path/icon.svg'], $settings)['icon'])->toBe('my-set:flame');
});

it('leaves the nav item alone when nothing is set', function() {
    $item = ['label' => 'Heat', 'url' => 'heat', 'icon' => '/path/icon.svg', 'subnav' => []];

    expect(heatNavPlugin()->customiseNavItem($item, new Settings()))->toBe($item);
});

it('only registers MCP tools on Craft 5.12.1 and later', function() {
    expect(Plugin::mcpAvailable('5.3.0'))->toBeFalse()
        ->and(Plugin::mcpAvailable('5.12.0'))->toBeFalse();

    $hasServer = class_exists(\craft\services\Mcp::class) && class_exists(\Mcp\Capability\Attribute\McpTool::class);

    expect(Plugin::mcpAvailable('5.12.1'))->toBe($hasServer)
        ->and(Plugin::mcpAvailable('5.13.0'))->toBe($hasServer);
});
