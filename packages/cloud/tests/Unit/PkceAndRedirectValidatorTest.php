<?php

declare(strict_types=1);

use Vaulter\Cloud\Data\CloudProblem;
use Vaulter\Cloud\Identity\PkceValidator;
use Vaulter\Cloud\Identity\RedirectUriValidator;

it('validates RFC 7636 PKCE S256 challenges and verifiers strictly', function (): void {
    $verifier = str_repeat('aB3-._~', 7);
    $challenge = PkceValidator::deriveS256($verifier);

    PkceValidator::assertVerifier($verifier);
    PkceValidator::assertChallenge($challenge, 'S256');
    expect(PkceValidator::matches($challenge, $verifier))->toBeTrue()
        ->and(PkceValidator::matches($challenge, $verifier.'x'))->toBeFalse();

    expect(fn (): mixed => PkceValidator::assertChallenge($challenge, 'plain'))
        ->toThrow(CloudProblem::class);
    expect(fn (): mixed => PkceValidator::assertChallenge('too-short', 'S256'))
        ->toThrow(CloudProblem::class);
    expect(fn (): mixed => PkceValidator::assertChallenge(str_repeat('+', 43), 'S256'))
        ->toThrow(CloudProblem::class);
    expect(fn (): mixed => PkceValidator::assertVerifier('short'))
        ->toThrow(CloudProblem::class);
});

it('validates redirect URIs strictly against the configured allowlist using RFC 3986 checks', function (): void {
    $validator = app(RedirectUriValidator::class);

    $validator->assertAllowed('vaulter-office://oauth/callback');
    $validator->assertAllowed('https://app.vaulter.test/oauth/callback');

    expect(fn (): mixed => $validator->assertAllowed('https://evil.example/cb'))
        ->toThrow(CloudProblem::class);
    expect(fn (): mixed => $validator->assertAllowed('vaulter-office://oauth/callback#fragment'))
        ->toThrow(CloudProblem::class);
    expect(fn (): mixed => $validator->assertAllowed('not-a-uri'))
        ->toThrow(CloudProblem::class);
});
