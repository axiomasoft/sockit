<?php

declare(strict_types=1);

use SocKit\Support\Data\ActorRef;
use SocKit\Support\Exceptions\InvalidPayloadException;
use SocKit\Tests\Fixtures\Social\Rows;

it('keeps one digest for the canonical columns and rejects a swapped digest', function (): void {
    $identity = Rows::identity();
    $row = Rows::reaction($identity);
    expect($identity->digest())->toBe($identity->digest())
        ->and($identity->digest())->toBe(hash('sha256', json_encode($identity->columns(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    $identity->verify($row);

    $count = Rows::identity(actor: null);
    expect($count->columns())->not->toHaveKey('actor_ref')
        ->and($count->digest())->not->toBe($identity->digest());
    $count->verify(Rows::reaction($count));

    $forged = [...$row, 'identity_digest' => $count->digest()];
    expect(fn () => $identity->verify($forged))->toThrow(InvalidPayloadException::class);
    expect(fn () => Rows::identity(kind: 'Thanks'))->toThrow(InvalidPayloadException::class);
    expect(Rows::identity(actor: new ActorRef('user', '0007'))->digest())->not->toBe($identity->digest());
});
