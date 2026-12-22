<?php

declare(strict_types=1);

namespace App\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ChangePasswordInput
{
    public function __construct(
        #[Assert\NotBlank(message: 'Введите текущий пароль.')]
        #[Assert\Length(max: PasswordInput::MAX_LENGTH)]
        #[OA\Property(writeOnly: true)]
        #[\SensitiveParameter]
        public string $currentPassword,
        #[Assert\NotBlank(message: 'Введите новый пароль.')]
        #[Assert\Length(min: PasswordInput::MIN_LENGTH, max: PasswordInput::MAX_LENGTH, minMessage: 'Введите не менее {{ limit }} символов.')]
        #[OA\Property(writeOnly: true)]
        #[\SensitiveParameter]
        public string $newPassword,
        #[Assert\NotBlank(message: 'Повторите новый пароль.')]
        #[Assert\Length(max: PasswordInput::MAX_LENGTH)]
        #[Assert\IdenticalTo(propertyPath: 'newPassword', message: 'Пароли не совпадают.')]
        #[OA\Property(writeOnly: true)]
        #[\SensitiveParameter]
        public string $confirmPassword,
    ) {
    }
}
