<?php

declare(strict_types=1);

namespace Win32ServiceBundle\Tests\Unit\MessengerIntegration;

require_once \dirname(__DIR__, 2).'/Win32serviceState.php';

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Driver\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Win32Service\Model\AbstractServiceRunner;
use Win32Service\Model\ServiceIdentifier;
use Win32Service\Model\Win32serviceState;
use Win32ServiceBundle\Model\MessengerServiceRunner;
use Win32ServiceBundle\Service\RunnerManager;
use Win32ServiceBundle\Service\ServiceConfigurationManager;
use Win32ServiceBundle\Tests\Application\Event\TestFailedMessage;

final class FaillureRetryMessageTest extends KernelTestCase
{
    protected function setUp(): void
    {
        Win32serviceState::reset();
    }

    protected function tearDown(): void
    {
        $container = static::getContainer();

        /** @var Connection $connexion */
        $connexion = $container->get('doctrine.dbal.default_connection');
        $connexion->rollBack();
    }

    public function testFailureMessage(): void
    {
        $serviceName = 'win32service.demo.messenger.async.0';
        self::bootKernel();
        $container = static::getContainer();

        /** @var Connection $connexion */
        $connexion = $container->get('doctrine.dbal.default_connection');
        $connexion->beginTransaction();
        $connexion->query('DELETE FROM messenger_messages');
        /** @var MessageBusInterface $messengerBus */
        $messengerBus = $container->get('messenger.bus.default');
        $messengerBus->dispatch(new TestFailedMessage());

        $c = $connexion->query('SELECT count(*) FROM messenger_messages WHERE queue_name = \'default\'');

        $this->assertSame(1, (int) $c->fetchOne());

        $runnerManager = $container->get(RunnerManager::class);
        $serviceConfigurationManager = $container->get(ServiceConfigurationManager::class);
        /** @var MessengerServiceRunner $runner */
        $runner = $runnerManager->getRunner($serviceConfigurationManager->getRunnerAliasForServiceId($serviceName));
        $runner->setServiceId(new ServiceIdentifier($serviceName));
        $runner->doRun(1, 0);

        // The failing message is rejected (and thus removed from the table by
        // Connection::reject(), which also deletes the row) and a new envelope is
        // scheduled for retry, so only that pending retry message remains, undelivered.
        $c = $connexion->query('SELECT count(*) FROM messenger_messages WHERE queue_name = \'default\' AND delivered_at IS NULL');
        $this->assertSame(1, (int) $c->fetchOne(), $this->dumpMessages($connexion));

        $c = $connexion->query('SELECT count(*) FROM messenger_messages WHERE queue_name = \'default\' AND delivered_at IS NOT NULL');
        $this->assertSame(0, (int) $c->fetchOne(), $this->dumpMessages($connexion));

        $msrRefrection = new \ReflectionClass(AbstractServiceRunner::class);
        $stopRequestedProperty = $msrRefrection->getProperty('stopRequested');

        Win32serviceState::reset();
        $stopRequestedProperty->setValue($runner, false);

        $this->waitForRetryToBeAvailable($connexion);

        $runner->doRun(1, 0);
        $connexion->commit();
        $connexion->beginTransaction();

        // The retry attempt also fails and has exhausted max_retries, so the message is rejected
        // from the 'default' queue (removing the row) and sent to the 'failed' transport instead.
        $c = $connexion->query('SELECT count(*) FROM messenger_messages WHERE queue_name = \'default\' AND delivered_at IS NOT NULL');
        $this->assertSame(0, (int) $c->fetchOne(), $this->dumpMessages($connexion));

        $c = $connexion->query('SELECT count(*) FROM messenger_messages WHERE queue_name = \'failed\' AND delivered_at IS NULL');
        $this->assertSame(1, (int) $c->fetchOne(), $this->dumpMessages($connexion));
    }

    /**
     * Wait (up to 10s) until the pending retry message is due, instead of a fixed sleep.
     */
    private function waitForRetryToBeAvailable(DbalConnection $connexion): void
    {
        $deadline = microtime(true) + 10;
        do {
            $c = $connexion->query(
                'SELECT count(*) FROM messenger_messages WHERE queue_name = \'default\' AND delivered_at IS NULL AND available_at > \''.gmdate('Y-m-d H:i:s').'\''
            );
            if (0 === (int) $c->fetchOne()) {
                // Doctrine transport compares at second precision: leave a small margin.
                usleep(200_000);

                return;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
    }

    private function dumpMessages(DbalConnection $connexion): string
    {
        $rows = $connexion->query('SELECT id, queue_name, created_at, available_at, delivered_at FROM messenger_messages ORDER BY id')->fetchAllAssociative();

        return 'messenger_messages (now UTC '.gmdate('Y-m-d H:i:s').'): '.json_encode($rows);
    }
}
