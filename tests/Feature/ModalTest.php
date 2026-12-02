<?php

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Label;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\TextInput;
use Laracord\Discord\Modal;

it('preserves supported top-level modal components', function () {
    $label = Label::new('Name', TextInput::new(null, TextInput::STYLE_SHORT, 'name'));
    $display = TextDisplay::new('Instructions');
    $row = ActionRow::new()->addComponent(TextInput::new('Legacy', TextInput::STYLE_SHORT, 'legacy'));

    $components = Modal::make('Example')->components([$label, $display, $row])->getComponents();

    expect($components)->toBe([$label, $display, $row]);
});

it('wraps raw legacy components in exactly one action row', function () {
    $input = TextInput::new('Name', TextInput::STYLE_SHORT, 'name');

    $components = Modal::make('Example')->components([$input])->getComponents();

    expect($components)->toHaveCount(1)
        ->and($components[0])->toBeInstanceOf(ActionRow::class)
        ->and($components[0]->getComponents())->toBe([$input]);
});

it('wraps components created by the legacy convenience methods', function () {
    $components = Modal::make('Example')
        ->text('Name')
        ->paragraph('Notes')
        ->getComponents();

    expect($components)->toHaveCount(2)
        ->and($components[0])->toBeInstanceOf(ActionRow::class)
        ->and($components[1])->toBeInstanceOf(ActionRow::class)
        ->and($components[0]->getComponents())->toHaveCount(1)
        ->and($components[1]->getComponents())->toHaveCount(1);
});

it('preserves mixed component order', function () {
    $first = Label::new('Name', TextInput::new(null, TextInput::STYLE_SHORT, 'name'));
    $legacy = TextInput::new('Legacy', TextInput::STYLE_SHORT, 'legacy');
    $last = TextDisplay::new('Done');

    $components = Modal::make('Example')->components([$first, $legacy, $last])->getComponents();

    expect($components[0])->toBe($first)
        ->and($components[1])->toBeInstanceOf(ActionRow::class)
        ->and($components[1]->getComponents())->toBe([$legacy])
        ->and($components[2])->toBe($last);
});

it('rejects an empty modal', function () {
    Modal::make('Example')->getComponents();
})->throws(Exception::class, 'The modal must have at least one component.');
