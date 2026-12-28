<?php declare(strict_types = 1);

use Contributte\Notifier\Channel\ChannelLocator;
use Contributte\Notifier\Exception\LogicalException;
use Contributte\Tester\Toolkit;
use Nette\DI\Container;
use Nette\DI\ServiceCreationException;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Tester\Assert;
use Tests\Fixtures\FakeTransport;
use Tests\Fixtures\MemoryChannel;
use Tests\Toolkit\Containers;

require_once __DIR__ . '/../../bootstrap.php';

// Custom channels given by a class, a statement and a service reference, used by the channel policy
Toolkit::test(static function (): void {
	FakeTransport::$messages = [];
	$container = Containers::create('
	notifier:
		transportFactories:
			- Tests\Fixtures\FakeTransportFactory
		chatter:
			transports:
				default: fake://chat
		channels:
			database: Tests\Fixtures\MemoryChannel
			statement: Tests\Fixtures\MemoryChannel()
			service: @memoryChannel
		channelPolicy:
			high: [database, statement, service, chat]
			low: database
	services:
		memoryChannel: Tests\Fixtures\MemoryChannel
	');

	$locator = $container->getService('notifier.channelLocator');
	assert($locator instanceof ChannelLocator);
	Assert::same(['chat', 'database', 'statement', 'service'], $locator->getChannelNames());
	Assert::type(MemoryChannel::class, $container->getService('notifier.channel.database'));
	Assert::same($container->getService('memoryChannel'), $locator->get('service'));

	$notifier = $container->getByType(NotifierInterface::class);
	$notifier->send((new Notification('High'))->importance(Notification::IMPORTANCE_HIGH));
	$notifier->send((new Notification('Low'))->importance(Notification::IMPORTANCE_LOW));

	foreach (['database' => ['High', 'Low'], 'statement' => ['High'], 'service' => ['High']] as $name => $subjects) {
		$channel = $locator->get($name);
		assert($channel instanceof MemoryChannel);
		Assert::same($subjects, array_map(static fn (array $notification): string => $notification[0]->getSubject(), $channel->notifications));
	}

	Assert::count(1, FakeTransport::$messages);
});

// Custom channel without transports, e.g. only notifications in a database
Toolkit::test(static function (): void {
	$container = Containers::create('
	notifier:
		channels:
			database: Tests\Fixtures\MemoryChannel
		channelPolicy:
			medium: database
	');

	$container->getByType(NotifierInterface::class)->send((new Notification('Medium'))->importance(Notification::IMPORTANCE_MEDIUM));
	$channel = $container->getService('notifier.channel.database');
	assert($channel instanceof MemoryChannel);
	Assert::count(1, $channel->notifications);
});

// Custom channel with the name of a channel of transports
Toolkit::test(static function (): void {
	Assert::exception(
		static fn () => Containers::create('
		notifier:
			chatter:
				transports:
					default: null://null
			channels:
				chat: Tests\Fixtures\MemoryChannel
		'),
		LogicalException::class,
		'Notifier channel "chat" is already registered by its transports, choose another name of the custom channel.',
	);
});

// Custom channel given by a reference to a service type (class or interface) and by a method of a service
Toolkit::test(static function (): void {
	$references = [
		'@Tests\Fixtures\MemoryChannel',
		'@\Tests\Fixtures\MemoryChannel',
		'@Symfony\Component\Notifier\Channel\ChannelInterface',
		'@channels::offsetGet(memory)',
	];

	foreach ($references as $reference) {
		$container = Containers::create('
		notifier:
			channels:
				database: ' . $reference . '
			channelPolicy:
				medium: database
		services:
			memoryChannel: Tests\Fixtures\MemoryChannel
			channels: ArrayObject([memory: @memoryChannel])
		');

		$container->getByType(NotifierInterface::class)->send((new Notification('Medium'))->importance(Notification::IMPORTANCE_MEDIUM));
		Assert::count(1, $container->getByType(MemoryChannel::class)->notifications, $reference);
	}
});

// Custom channel given by a reference to a service type which is missing or ambiguous
Toolkit::test(static function (): void {
	$create = static fn (string $reference, string $services): Closure => static fn (): Container => Containers::create('
	notifier:
		channels:
			database: ' . $reference . '
	services:
		' . $services . '
	');
	$ambiguous = 'first: Tests\Fixtures\MemoryChannel
		second: Tests\Fixtures\MemoryChannel';

	Assert::exception($create('@Tests\Fixtures\MemoryChannel', '- stdClass'), ServiceCreationException::class, '%a%MemoryChannel%a%');
	Assert::exception($create('@Tests\Fixtures\MemoryChannel', $ambiguous), ServiceCreationException::class, '%a%first, second');

	// Name of the service is not ambiguous
	$container = $create('@second', $ambiguous)();
	$locator = $container->getService('notifier.channelLocator');
	assert($locator instanceof ChannelLocator);
	Assert::same($container->getService('second'), $locator->get('database'));
});
