<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Fileable;
use App\Entity\FilePurpose;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class UserAvatarStorage
{
    public function __construct(
        private EntityManagerInterface $em,
        private FileableService $files,
        private UserInvitationService $invitations,
    ) {
    }

    public function replace(User $user, ?UploadedFile $avatar): void
    {
        $this->change(
            function (callable $update) use ($user): ?Fileable {
                return $this->em->wrapInTransaction(function () use ($user, $update): ?Fileable {
                    $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);

                    return $update($user);
                });
            },
            $avatar,
        );
    }

    public function replaceInvited(#[\SensitiveParameter] string $token, ?UploadedFile $avatar): void
    {
        $this->change(fn (callable $update): ?Fileable => $this->invitations->withPendingUser($token, $update), $avatar);
    }

    /** @param callable(callable(User): ?Fileable): ?Fileable $withLockedUser */
    private function change(callable $withLockedUser, ?UploadedFile $avatar): void
    {
        $new = null;
        try {
            $previous = $withLockedUser(function (User $user) use ($avatar, &$new): ?Fileable {
                $previous = $user->getAvatar();
                if (null !== $avatar) {
                    $mime = $avatar->getMimeType();
                    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                        throw new \LogicException('Неподдерживаемый формат изображения.');
                    }
                    $new = $this->files->store($user, $avatar, FilePurpose::Avatar, mimeType: $mime);
                }
                $user->setAvatar($new);
                if (null !== $previous) {
                    $this->em->initializeObject($previous);
                    $this->em->remove($previous);
                }

                return $previous;
            });
        } catch (\Throwable $exception) {
            if (null !== $new) {
                $this->files->removeContents($new);
            }
            throw $exception;
        }
        if (null !== $previous) {
            $this->files->removeContents($previous);
        }
    }
}
