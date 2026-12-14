<?php declare(strict_types = 1);

use Contributte\Notifier\Exception\LogicalException;
use Contributte\Notifier\Tracy\MessageState;
use Contributte\Notifier\Tracy\NotificationLogger;
use Contributte\Tester\Toolkit;
use Nette\DI\MissingServiceException;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\TexterInterface;
use Tester\Assert;
use Tests\Fixtures\FakeMailer;
use Tests\Fixtures\FakeTransport;
use Tests\Toolkit\Containers;

require_once __DIR__ . '/../../bootstrap.php';

// Messages are dispatched to the Messenger bus and handled (synchronously without a Messenger transport)
Toolkit::test(static function (): void {
	FakeTransport::$messages = [];
	$container = Containers::create('
	notifier:
		transportFactories:
			- Tests\Fixtures\FakeTransportFactory
		chatter:
			transports:
				chat: fake://chat
		texter:
			transports:
				sms: fake://sms
		messenger:
			enabled: true
		debug:
			panel: true
	', messenger: true);

	Assert::null($container->getByType(ChatterInterface::class)->send(new ChatMessage('Chat')));
	Assert::null($container->getByType(TexterInterface::class)->send(new SmsMessage('+420123456789', 'SMS')));
	$container->getByType(NotifierInterface::class)->send(new Notification('Notification', ['chat', 'sms']), new Recipient(phone: '+420123456789'));

	Assert::same(['Chat', 'SMS', 'Notification', 'Notification'], array_map(static fn ($message): string => $message->getSubject(), FakeTransport::$messages));

	$logger = $container->getService('notifier.tracy.logger');
	assert($logger instanceof NotificationLogger);
	Assert::same(
		[MessageState::Sent, MessageState::Sent, MessageState::Sent, MessageState::Sent],
		array_map(static fn ($logged): MessageState => $logged->state, $logger->getMessages()),
	);
});

// E-mails are dispatched to the Messenger bus and handled
Toolkit::test(static function (): void {
	$container = Containers::create('
	notifier:
		mail:
			enabled: true
			from: notifier@example.com
		messenger:
			enabled: true
	services:
		- Tests\Fixtures\FakeMailer
	', messenger: true);

	$container->getByType(NotifierInterface::class)->send(new Notification('E-mail', ['email/nette-mail']), new Recipient('operator@example.com'));

	$mails = $container->getByType(FakeMailer::class)->messages;
	Assert::count(1, $mails);
	Assert::same('E-mail', $mails[0]->getSubject());
});

// Custom bus
Toolkit::test(static function (): void {
	FakeTransport::$messages = [];
	$container = Containers::create('
	messenger:
		bus:
			notificationBus:
				autowired: false
	notifier:
		transportFactories:
			- Tests\Fixtures\FakeTransportFactory
		chatter:
			transports:
				chat: fake://chat
		messenger:
			enabled: true
			bus: notificationBus
	', messenger: true);

	$container->getByType(ChatterInterface::class)->send(new ChatMessage('Chat'));
	Assert::count(1, FakeTransport::$messages);
});

// Missing bus
Assert::exception(static fn () => Containers::create('
notifier:
	chatter:
		transports:
			chat: null://null
	messenger:
		enabled: true
		bus: missingBus
', messenger: true), MissingServiceException::class, 'Messenger bus "missingBus" used by the notifier does not exist.');

// Missing Messenger extension
Assert::exception(static fn () => Containers::create('
notifier:
	messenger:
		enabled: true
'), LogicalException::class, '~requires the "Contributte\\\\Messenger\\\\DI\\\\MessengerExtension" extension~');
