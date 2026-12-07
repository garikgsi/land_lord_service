<?php

declare(strict_types=1);

namespace App\Tests\Controller;

trait CreatesSignedContract
{
    private function createSignedContract(array $input): array
    {
        $contract = $this->postSignedContract($input);
        self::assertResponseStatusCodeSame(201);

        return $contract;
    }

    private function postSignedContract(array $input): array
    {
        $preview = $this->call('POST', '/api/contracts/signing-preview', $input);
        self::assertResponseStatusCodeSame(200);

        return $this->call('POST', '/api/contracts', [...$input, 'signingConfirmation' => $preview['confirmation']]);
    }
}
