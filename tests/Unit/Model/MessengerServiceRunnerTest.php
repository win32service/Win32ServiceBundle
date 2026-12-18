<?php

declare(strict_types=1);

namespace Win32ServiceBundle\Tests\Unit\Model;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\RoutableMessageBus;
use Win32ServiceBundle\Model\MessengerServiceRunner;

/**
 * Issue #28: the runner must call the parent constructor, otherwise the properties of
 * AbstractServiceRunner (like "canPaused") are null and the service never starts.
 */
final class MessengerServiceRunnerTest extends TestCase
{
    public function testParentConstructorIsCalled(): void
    {
        $bus = new MessageBus();
        $runner = new MessengerServiceRunner(
            [],
            new RoutableMessageBus($this->createMock(ContainerInterface::class), $bus),
            $this->createMock(ContainerInterface::class),
            new EventDispatcher(),
            $bus
        );

        self::assertTrue($runner->canPaused());
        self::assertSame(-1, $runner->getThreadNumber());
    }
}
