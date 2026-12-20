<?php

declare(strict_types=1);

use SocKit\Tests\Arch\Support\Gates;
use SocKit\Tests\Arch\Support\SourceScanner;
use Symfony\Component\Process\Process;

it('A9 accepts the real core tree', function (): void {
    expect(Gates::signatures(SourceScanner::php('packages/core/src')))->toBe([]);
});

it('A9 rejects its negative control', function (): void {
    $violations = Gates::signatures(SourceScanner::fixture('violations/public-signature.php.txt'));
    expect($violations)->not->toBe([]);
    foreach ($violations as $violation) {
        expect($violation['gate'])->toBe('A9')
            ->and($violation['message'])->toStartWith('A9 ')
            ->and($violation['line'])->toBeGreaterThan(0);
    }
});

it('A9 reflects aliases, nullable, union, intersection, DNF, SPI, traits and hidden base types', function (): void {
    $violations = Gates::signatures(SourceScanner::fixture('violations/public-signature.php.txt'));
    expect($violations)->toHaveCount(11);
    expect(implode("\n", array_column($violations, 'message')))
        ->toContain('::intersection exposes Closure', '::dnf exposes Closure', '::leak exposes SocKit\\Support\\Internal\\Hidden', 'HiddenBase::handle', 'BadPort::handle', 'BadTrait::callback');
});

it('A9 accepts safe signatures, private and protected implementation details and empty input', function (): void {
    expect(Gates::signatures(SourceScanner::fixture('valid/public-signature.php.txt')))->toBe([])
        ->and(Gates::signatures([]))->toBe([]);
});

it('F1 rejects inherited Internal self and parent in parameters and return types', function (): void {
    $files = SourceScanner::fixture('violations/relative-internal-signature.php.txt');
    expect(Gates::markers($files))->toBe([])
        ->and(Gates::internals($files))->toBe([])
        ->and(Gates::modules($files))->toBe([])
        ->and(Gates::ownership($files))->toBe([]);
    $violations = Gates::signatures($files);
    expect($violations)->toHaveCount(8);
    foreach ($violations as $violation) {
        expect($violation['gate'])->toBe('A9')
            ->and($violation['message'])->toEndWith(' exposes SocKit\\Support\\Internal\\RelativeBase');
    }
    $messages = implode("\n", array_column($violations, 'message'));
    expect($messages)->toContain('::selfReturn ', '::selfArgument ', '::nullableSelf ', '::unionSelf ', '::parentReturn ', '::parentArgument ');
    expect(str_contains($messages, '::safeStatic '))->toBeFalse();
});

it('F1 rejects self parent and static hiding Eloquent or HTTP base types', function (): void {
    $violations = Gates::signatures(SourceScanner::fixture('violations/relative-framework-signature.php.txt'));
    expect($violations)->toHaveCount(9);
    foreach (['RelativeRecord', 'RelativeRequest', 'RelativeResponse'] as $type) {
        foreach (['relativeSelf', 'relativeParent', 'relativeStatic'] as $method) {
            $matches = array_values(array_filter($violations, fn (array $violation): bool => str_contains($violation['message'], $type.'::'.$method.' exposes ')));
            expect($matches)->toHaveCount(1)->and($matches[0]['gate'])->toBe('A9');
        }
    }
});

it('F1 allows safe relative types traits and late binding to the public inheritor', function (): void {
    expect(Gates::signatures(SourceScanner::fixture('valid/relative-signature.php.txt')))->toBe([]);
});

it('F3 defers parent on a public trait and accepts its safe consuming class', function (): void {
    $files = SourceScanner::fixture('valid/trait-parent-signature.php.txt');
    expect(Gates::markers($files))->toBe([])
        ->and(Gates::signatures($files))->toBe([]);
});

it('F3 still rejects composed Internal parents and explicit forbidden types on the trait', function (): void {
    $files = SourceScanner::fixture('violations/trait-parent-signature.php.txt');
    expect(Gates::markers($files))->toBe([]);
    $violations = Gates::signatures($files);
    expect($violations)->toHaveCount(6);
    $messages = implode("\n", array_column($violations, 'message'));
    expect($messages)->toContain(
        'PublicHiddenTraitChild::base exposes SocKit\\Support\\Internal\\TraitHiddenBase',
        'PublicHiddenTraitChild::parentArgument exposes SocKit\\Support\\Internal\\TraitHiddenBase',
        'ExplicitForbiddenParentSignature::callback exposes Closure',
        'ExplicitForbiddenParentSignature::request exposes Illuminate\\Http\\Request',
        'ExplicitForbiddenParentSignature::record exposes Illuminate\\Database\\Eloquent\\Model',
        'ExplicitForbiddenParentSignature::internal exposes SocKit\\Support\\Internal\\TraitHiddenBase',
    );
    expect(str_contains($messages, 'Cannot reflect'))->toBeFalse();
    foreach ($violations as $violation) {
        expect($violation['gate'])->toBe('A9');
    }
});

it('A9 limits owner callbacks to the exact declared SPI parameters', function (string $from, string $to, int $violations): void {
    // Each mutation needs a fresh PHP process so the real interface cannot mask a forged declaration.
    $source = SourceScanner::read('packages/core/src/Operations/Contracts/OwnerTransactionRunner.php');
    $fixture = tempnam(sys_get_temp_dir(), 'sockit-a9-');
    if ($fixture === false) {
        throw new RuntimeException('Cannot create A9 signature fixture');
    }
    try {
        $changed = str_replace($from, $to, $source);
        expect($changed)->not->toBe($source);
        file_put_contents($fixture, $changed);
        $probe = new Process([PHP_BINARY, '-r', <<<'PROBE'
            require 'vendor/autoload.php';
            require $argv[1];
            echo json_encode(SocKit\Tests\Arch\Support\Gates::signatures([$argv[1]]), JSON_THROW_ON_ERROR);
            PROBE, $fixture]);
        $probe->mustRun();
        $output = $probe->getOutput();
        expect(json_decode($output, true, flags: JSON_THROW_ON_ERROR))->toHaveCount($violations);
        expect(substr_count($output, 'exposes Closure'))->toBe($violations);
    } finally {
        unlink($fixture);
    }
})->with([
    'another argument' => ['?CommandNamespace $namespace, Closure $read', 'Closure $read, ?CommandNamespace $namespace', 1],
    'different connection type' => ['Connection $connection', 'object $connection', 2],
    'nullable callback' => ['Closure $write', '?Closure $write', 1],
    'union callback' => ['Closure $read', 'Closure|string $read', 1],
    'return type' => ['Closure $write): mixed', 'Closure $write): Closure', 2],
    'another SPI' => ['interface OwnerTransactionRunner', 'interface OtherRunner', 2],
    'another method' => ['function read(', 'function deferred(', 1],
    'another parameter name' => ['Closure $write', 'Closure $callback', 1],
    'by reference' => ['Closure $read', 'Closure &$read', 1],
]);
