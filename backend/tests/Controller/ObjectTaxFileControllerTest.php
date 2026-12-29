<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessToken;
use App\Entity\Contractor;
use App\Entity\ContractPaymentOrder;
use App\Entity\Fileable;
use App\Entity\LandLord;
use App\Entity\ObjectTax;
use App\Entity\Period;
use App\Entity\RentalObject;
use App\Entity\Tax;
use App\Entity\User;
use App\Security\Role;
use App\Service\FileableService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ObjectTaxFileControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Filesystem $filesystem;
    private string $directory;

    public function testFileNamesAndRenamingRespectAssignmentScopeAndPermissions(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $database = $this->em->getConnection();
        if (!str_ends_with($database->getDatabase(), '_test')) {
            throw new \LogicException('Test database required.');
        }

        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir().'/lls-tax-files-'.bin2hex(random_bytes(8));
        $container->set(FileableService::class, new FileableService($this->em, $this->filesystem, $this->directory.'/storage'));
        $database->beginTransaction();

        try {
            [$first, $second] = $this->assignments();
            $lawyer = $this->token(Role::Lawyer);
            $accountant = $this->token(Role::Accountant);
            $director = $this->token(Role::Director);
            $admin = $this->token(Role::Admin);
            $endpoint = '/api/objects/'.$first->object->getId().'/taxes/'.$first->id.'/files';
            $otherEndpoint = '/api/objects/'.$second->object->getId().'/taxes/'.$second->id.'/files';

            $this->client->request('GET', $endpoint);
            self::assertResponseStatusCodeSame(401);

            self::assertSame(['items' => [], 'canUpload' => true], $this->list($endpoint, $lawyer));
            $this->client->request('POST', $endpoint, server: $this->authorization($accountant));
            self::assertResponseStatusCodeSame(422);

            $this->upload($endpoint, $director, 'denied.txt');
            self::assertResponseStatusCodeSame(403);

            $this->upload($endpoint, $lawyer, 'Договор № 1.PDF', 'Имущественный налог за декабрь');
            self::assertResponseStatusCodeSame(201);
            $document = $this->json();
            self::assertSame('Имущественный налог за декабрь.PDF', $document['name']);
            $stored = $this->em->find(Fileable::class, $document['id']);
            self::assertSame('object_taxes', $stored->entityType);
            self::assertSame((string) $first->id, $stored->entityId);
            self::assertContains(Role::Lawyer->value, $stored->uploadedBy->getRoles());

            $this->upload($endpoint, $accountant, 'Оплата.txt');
            self::assertResponseStatusCodeSame(201);
            $payment = $this->json();
            self::assertSame('Оплата.txt', $payment['name']);
            $this->upload($otherEndpoint, $admin, 'Счёт');
            self::assertResponseStatusCodeSame(201);

            self::assertSame(['items' => [$payment, $document], 'canUpload' => false], $this->list($endpoint, $director));
            $withoutExtension = $this->list($otherEndpoint, $director)['items'][0];
            self::assertSame('Счёт', $withoutExtension['name']);
            $this->rename($otherEndpoint.'/'.$withoutExtension['id'], $admin, 'Счёт.pdf');
            self::assertResponseIsSuccessful();
            self::assertSame('Счёт.pdf', $this->json()['name']);

            $downloadUrl = $endpoint.'/'.$document['id'];
            $this->rename($downloadUrl, $director, 'Переименование');
            self::assertResponseStatusCodeSame(403);
            $this->rename($otherEndpoint.'/'.$document['id'], $accountant, 'Переименование');
            self::assertResponseStatusCodeSame(404);

            $this->rename($downloadUrl, $accountant, 'Налог за декабрь.pdf');
            self::assertResponseIsSuccessful();
            $renamed = $this->json();
            self::assertSame([...$document, 'name' => 'Налог за декабрь.PDF'], $renamed);
            self::assertSame([$payment, $renamed], $this->list($endpoint, $director)['items']);
            self::assertSame('Налог за декабрь.PDF', $this->em->getConnection()->fetchOne(
                'SELECT original_name FROM fileables WHERE id = ?',
                [$document['id']],
            ));

            $this->client->request('GET', $downloadUrl, server: $this->authorization($director));
            self::assertResponseIsSuccessful();
            $response = $this->client->getResponse();
            self::assertInstanceOf(BinaryFileResponse::class, $response);
            $disposition = $response->headers->get('Content-Disposition');
            self::assertStringStartsWith('attachment;', $disposition);
            self::assertStringContainsString("filename*=utf-8''".rawurlencode($renamed['name']), $disposition);
            self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
            self::assertSame('Пример вложения', file_get_contents($response->getFile()->getPathname()));

            $this->client->request('GET', $otherEndpoint.'/'.$document['id'], server: $this->authorization($director));
            self::assertResponseStatusCodeSame(404);

            $wrongObject = '/api/objects/'.$second->object->getId().'/taxes/'.$first->id.'/files';
            $this->client->request('GET', $wrongObject, server: $this->authorization($director));
            self::assertResponseStatusCodeSame(404);

            $this->upload($endpoint, $accountant, 'Оплата.txt', 'папка/Оплата.txt');
            self::assertResponseStatusCodeSame(422);
            self::assertArrayHasKey('name', $this->json()['errors']);

            $this->rename($downloadUrl, $lawyer, '');
            self::assertResponseStatusCodeSame(422);
            self::assertArrayHasKey('name', $this->json()['errors']);
        } finally {
            $database->rollBack();
            $this->filesystem->remove($this->directory);
        }
    }

    /** @return array{ObjectTax, ObjectTax} */
    private function assignments(): array
    {
        $owner = new LandLord('Арендодатель');
        $contractor = new Contractor('Контрагент');
        $firstObject = new RentalObject($owner, '100', 'Первый объект', 'Адрес');
        $secondObject = new RentalObject($owner, '100', 'Второй объект', 'Адрес');
        $tax = new Tax();
        $tax->name = 'Имущественный налог';
        $tax->period = $this->em->getReference(Period::class, 1);
        $tax->paymentOrder = ContractPaymentOrder::Advance;
        $tax->paymentDueDay = null;
        $tax->paymentDueLastDay = false;
        $first = new ObjectTax($firstObject, $tax, $contractor);
        $second = new ObjectTax($secondObject, $tax, $contractor);
        foreach ([$first, $second] as $assignment) {
            $assignment->active = true;
            $assignment->validFrom = new \DateTimeImmutable('2026-01-01');
            $assignment->validUntil = null;
        }
        foreach ([$owner, $contractor, $firstObject, $secondObject, $tax, $first, $second] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [$first, $second];
    }

    private function token(Role $role): string
    {
        $user = new User(bin2hex(random_bytes(8)).'@tax-files.test');
        $user->setRoles([$role->value]);
        $user->setActive(true);
        $token = bin2hex(random_bytes(32));
        $this->em->persist($user);
        $this->em->persist(new AccessToken($user, $token, new \DateTimeImmutable('+1 hour')));
        $this->em->flush();

        return $token;
    }

    private function upload(string $endpoint, string $token, string $name, ?string $downloadName = null): void
    {
        $source = $this->directory.'/upload';
        $this->filesystem->dumpFile($source, 'Пример вложения');
        $this->client->request(
            'POST',
            $endpoint,
            parameters: null === $downloadName ? [] : ['name' => $downloadName],
            files: ['file' => new UploadedFile($source, $name, test: true)],
            server: $this->authorization($token),
        );
    }

    private function rename(string $endpoint, string $token, string $name): void
    {
        $this->client->request(
            'PUT',
            $endpoint.'/name',
            server: $this->authorization($token) + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['name' => $name], JSON_THROW_ON_ERROR),
        );
    }

    private function list(string $endpoint, string $token): array
    {
        $this->client->request('GET', $endpoint, server: $this->authorization($token));
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private function authorization(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }
}
