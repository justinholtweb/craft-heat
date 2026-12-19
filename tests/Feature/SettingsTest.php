<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Data\NavItem;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Plugin;

it('keeps Heat 5’s setting keys and defaults', function () {
    $settings = new Settings;

    expect($settings->defaultMix)->toBe('browsing')
        ->and($settings->samplesPerScenario)->toBe(12)
        ->and($settings->maxRequests)->toBe(400)
        ->and($settings->loadGenerator)->toBe(Settings::LOAD_GENERATOR_AUTO)
        ->and($settings->validate())->toBeTrue();
});

it('caps the limits on how hard a pass may push', function () {
    $settings = new Settings;
    $settings->maxRequests = 50000;
    $settings->abortErrorRate = 2.0;
    $settings->loadGenerator = 'curl';

    expect($settings->validate())->toBeFalse()
        ->and($settings->errors()->keys())->toContain('maxRequests', 'abortErrorRate', 'loadGenerator');
});

it('resolves the heat-load path from an environment variable', function () {
    putenv('HEAT_TEST_BINARY=/opt/heat-load');
    $settings = new Settings;
    $settings->loadGeneratorPath = '$HEAT_TEST_BINARY';

    expect($settings->resolvedLoadGeneratorPath())->toBe('/opt/heat-load');

    $settings->loadGeneratorPath = '  ';
    expect($settings->validate())->toBeTrue()
        ->and($settings->loadGeneratorPath)->toBeNull()
        ->and($settings->resolvedLoadGeneratorPath())->toBeNull();
    putenv('HEAT_TEST_BINARY');
});

it('accepts one <svg> and real icons, and refuses the rest', function () {
    $settings = new Settings;

    $settings->navIconSvg = '<svg viewBox="0 0 16 16"><path d="M0 0h16v16H0z"/></svg>';
    $settings->navIcon = 'temperature-high';
    $settings->navLabel = 'Capacity';
    expect($settings->validate())->toBeTrue();

    $settings->navIconSvg = '/etc/passwd';
    $settings->navIcon = 'not-a-real-icon-name';
    $settings->navLabel = str_repeat('x', 65);
    expect($settings->validate())->toBeFalse()
        ->and($settings->errors()->keys())->toContain('navIconSvg', 'navIcon', 'navLabel');

    $settings->navIconSvg = '<svg>'.str_repeat(' ', Settings::MAX_SVG_BYTES).'</svg>';
    expect(Settings::isSvgMarkup($settings->navIconSvg))->toBeFalse();
});

it('draws the custom nav label and a sanitised SVG, and never breaks the nav', function () {
    $plugin = Plugin::getInstance();
    $settings = new Settings;
    $settings->navLabel = 'Capacity';
    $settings->navIconSvg = '<svg viewBox="0 0 16 16" onload="alert(1)"><script>alert(1)</script><path d="M0 0h16v16H0z"/></svg>';

    $item = $plugin->customiseNavItem(new NavItem()->label('Heat')->icon('x'), $settings);

    expect($item->label)->toBe('Capacity')
        ->and($item->iconSvg)->toContain('<svg')
        ->and($item->iconSvg)->not->toContain('onload')
        ->and($item->iconSvg)->not->toContain('<script');

    $settings->navIconSvg = '<svg><unclosed';
    $settings->navIcon = 'not-a-real-icon-name';
    expect($plugin->customiseNavItem(new NavItem()->label('Heat')->icon('x'), $settings)->icon)->toBe('x');
});

it('gives the nav to people who can view Heat, with settings for admins only', function () {
    $this->actingAs($this->admin());
    $item = Plugin::getInstance()->getCpNavItem();
    expect($item)->toBeInstanceOf(NavItem::class)
        ->and(collect($item->subnav)->pluck('url')->filter()->implode(' '))->toContain('settings/plugins/heat');

    $this->actingAs($this->userWith([], 'nobody'));
    expect(Plugin::getInstance()->getCpNavItem())->toBeNull();
});
