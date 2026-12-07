<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessToken;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class UserPreferenceControllerTest extends WebTestCase
{
    private const PATH = '/api/me/preferences';

    private KernelBrowser $client;
    private ?EntityManagerInterface $em = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        if (!str_ends_with($this->em->getConnection()->getDatabase(), '_test')) {
            throw new \LogicException('Separate test database required.');
        }
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->em?->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function testPreferencesRequireAuthentication(): void
    {
        $this->client->request('GET', self::PATH);
        self::assertResponseStatusCodeSame(401);
        $this->client->jsonRequest('PUT', self::PATH.'/theme', ['value' => 'dark']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testPreferenceKeysAndValuesAreValidated(): void
    {
        $this->authenticate($this->token());

        $this->client->jsonRequest('PUT', self::PATH.'/general-settings', ['value' => true]);
        self::assertResponseStatusCodeSame(404);
        $this->client->jsonRequest('PUT', self::PATH.'/theme', ['value' => false]);
        self::assertResponseStatusCodeSame(422);
        $this->client->jsonRequest('PUT', self::PATH.'/dashboard.contracts', ['value' => 'false']);
        self::assertResponseStatusCodeSame(422);
        $this->client->jsonRequest('PUT', self::PATH.'/dashboard.contracts', []);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnAccountWithoutPreferencesReceivesAnEmptyObject(): void
    {
        $this->authenticate($this->token());
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        self::assertSame('{"values":{}}', $this->client->getResponse()->getContent());
    }

    public function testPreferencesPersistPerAccountAndUpdateIndependently(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('user_preferences') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261204160000 to the test database first.');
        }

        $first = $this->token();
        $second = $this->token();
        $this->authenticate($first);
        $this->client->jsonRequest('PUT', self::PATH.'/dashboard.contracts', ['value' => false]);
        self::assertResponseStatusCodeSame(204);
        $this->client->jsonRequest('PUT', self::PATH.'/theme', ['value' => 'dark']);
        self::assertResponseStatusCodeSame(204);

        $this->authenticate($second);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        self::assertSame('{"values":{}}', $this->client->getResponse()->getContent());
        $this->client->jsonRequest('PUT', self::PATH.'/theme', ['value' => 'light']);
        self::assertResponseStatusCodeSame(204);

        $this->authenticate($first);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        $values = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['values'];
        self::assertSame(false, $values['dashboard.contracts']);
        self::assertSame('dark', $values['theme']);
        $this->client->jsonRequest('PUT', self::PATH.'/dashboard.contracts', ['value' => true]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        $values = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['values'];
        self::assertSame(true, $values['dashboard.contracts']);
        self::assertSame('dark', $values['theme']);
    }

    private function authenticate(string $token): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
    }

    private function token(): string
    {
        $user = new User(bin2hex(random_bytes(8)).'@preferences.test');
        $user->setActive(true);
        $token = bin2hex(random_bytes(32));
        $this->em->persist($user);
        $this->em->persist(new AccessToken($user, $token, new \DateTimeImmutable('+1 hour')));
        $this->em->flush();

        return $token;
    }
}
