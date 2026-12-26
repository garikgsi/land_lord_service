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
        $this->client->jsonRequest('PUT', self::PATH.'/dashboard.meter-verifications', ['value' => false]);
        self::assertResponseStatusCodeSame(204);
        $this->client->jsonRequest('PUT', self::PATH.'/table.dashboard-meter-verifications.sort', ['value' => '-nextVerificationDate']);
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
        self::assertSame(false, $values['dashboard.meter-verifications']);
        self::assertSame('-nextVerificationDate', $values['table.dashboard-meter-verifications.sort']);
        self::assertSame('dark', $values['theme']);
        $this->client->jsonRequest('PUT', self::PATH.'/dashboard.contracts', ['value' => true]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        $values = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['values'];
        self::assertSame(true, $values['dashboard.contracts']);
        self::assertSame('dark', $values['theme']);
    }

    public function testPropertyTableAndObligationPreferencesArePersonal(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('user_preferences') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261204160000 to the test database first.');
        }

        $first = $this->token();
        $second = $this->token();
        $group = 'object-tax.42.expanded';
        $columns = 'table.object-tax-accruals-object.hidden-columns';
        $this->authenticate($first);
        $this->client->jsonRequest('PUT', self::PATH.'/'.$group, ['value' => true]);
        self::assertResponseStatusCodeSame(204);
        $this->client->jsonRequest('PUT', self::PATH.'/'.$columns, ['value' => ['paymentDueDate']]);
        self::assertResponseStatusCodeSame(204);
        $this->client->jsonRequest('PUT', self::PATH.'/'.$group, ['value' => 'true']);
        self::assertResponseStatusCodeSame(422);

        $this->authenticate($second);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        self::assertSame('{"values":{}}', $this->client->getResponse()->getContent());

        $this->authenticate($first);
        $this->client->request('GET', self::PATH);
        $values = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['values'];
        self::assertTrue($values[$group]);
        self::assertSame(['paymentDueDate'], $values[$columns]);
        $this->client->jsonRequest('PUT', self::PATH.'/'.$group, ['value' => false]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', self::PATH);
        $values = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['values'];
        self::assertFalse($values[$group]);
    }

    public function testTablePreferencesValidateKeysAndValues(): void
    {
        $this->authenticate($this->token());

        foreach ([
            'table.unknown.sort' => '-amount',
            'table.dashboard-debts.filters' => [],
        ] as $key => $value) {
            $this->client->jsonRequest('PUT', self::PATH.'/'.$key, ['value' => $value]);
            self::assertResponseStatusCodeSame(404);
        }

        foreach ([
            ['hidden-columns', ['amount' => true]],
            ['hidden-columns', ['amount', 'amount']],
            ['sort', 'amount desc'],
            ['show-deleted', 1],
            ['page-size', 0],
            ['page-size', 101],
            ['page-size', '25'],
        ] as [$field, $value]) {
            $this->client->jsonRequest('PUT', self::PATH.'/table.dashboard-debts.'.$field, ['value' => $value]);
            self::assertResponseStatusCodeSame(422);
        }
    }

    public function testTablePreferencesPersistSeparatelyFromEachOtherAndWidgets(): void
    {
        if (!$this->em->getConnection()->fetchOne("SELECT to_regclass('user_preferences') IS NOT NULL")) {
            self::markTestSkipped('Apply Version20261204160000 to the test database first.');
        }

        $first = $this->token();
        $second = $this->token();
        $this->authenticate($first);

        $expected = [
            'dashboard.debt-report' => false,
            'table.dashboard-debts.hidden-columns' => ['objectName', 'amount'],
            'table.dashboard-debts.sort' => '',
            'table.dashboard-debts.page-size' => 25,
            'table.dashboard-accruals.sort' => '-periodMonth',
            'table.dashboard-accruals.hidden-columns' => [],
            'table.renters.show-deleted' => true,
        ];
        $this->client->jsonRequest('PUT', self::PATH.'/table.dashboard-debts.sort', ['value' => '-amount']);
        self::assertResponseStatusCodeSame(204);
        foreach ($expected as $key => $value) {
            $this->client->jsonRequest('PUT', self::PATH.'/'.$key, ['value' => $value]);
            self::assertResponseStatusCodeSame(204);
        }

        $this->authenticate($second);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        self::assertSame('{"values":{}}', $this->client->getResponse()->getContent());

        $this->authenticate($first);
        $this->client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        $values = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['values'];
        ksort($expected);
        ksort($values);
        self::assertSame($expected, $values);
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
