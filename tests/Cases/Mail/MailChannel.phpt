<?php declare(strict_types = 1);

use Contributte\Notifier\Mail\MailChannel;
use Contributte\Notifier\Mail\MailMessage;
use Contributte\Notifier\Mail\MailNotification;
use Contributte\Notifier\Mail\MailTransport;
use Contributte\Tester\Toolkit;
use Nette\Mail\Message;
use Nette\Mail\SendException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Notifier\Event\FailedMessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Exception\InvalidArgumentException as NotifierInvalidArgumentException;
use Symfony\Component\Notifier\Exception\LogicException as NotifierLogicException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Recipient\Recipient;
use Tester\Assert;
use Tests\Fixtures\FailingMailer;
use Tests\Fixtures\FakeMailer;
use Tests\Fixtures\FakeMessageBus;
use Tests\Fixtures\HtmlNotification;
use Tests\Toolkit\Containers;

require_once __DIR__ . '/../../bootstrap.php';

// Notification sent as a plain text e-mail
Toolkit::test(static function (): void {
	$container = Containers::create('
	notifier:
		mail:
			enabled: true
			from: Notifier <notifier@example.com>
			subjectPrefix: "[Test] "
		channelPolicy:
			high: [email]
	services:
		- Tests\Fixtures\FakeMailer
	');

	$notifier = $container->getByType(NotifierInterface::class);
	$notification = (new Notification('Gateway is ready'))
		->content('Gateway 0123 can be finished.')
		->importance(Notification::IMPORTANCE_HIGH)
		->emoji('🔔');
	$notifier->send($notification, new Recipient('operator@example.com'));

	$mailer = $container->getByType(FakeMailer::class);
	Assert::count(1, $mailer->messages);
	$mail = $mailer->messages[0];
	Assert::same(['notifier@example.com' => 'Notifier'], $mail->getFrom());
	Assert::same(['operator@example.com' => null], $mail->getHeader('To'));
	Assert::same('[Test] 🔔 Gateway is ready', $mail->getSubject());
	Assert::same('Gateway 0123 can be finished.', $mail->getBody());
});

// Notification with an exception and without content, custom mailer service
Toolkit::test(static function (): void {
	$container = Containers::create('
	notifier:
		mail:
			enabled: true
			mailer: @notifierMailer
			from: notifier@example.com
	services:
		notifierMailer:
			factory: Tests\Fixtures\FakeMailer
			autowired: false
	');

	$notifier = $container->getByType(NotifierInterface::class);
	$notifier->send((new Notification('Failure', ['email']))->exception(new RuntimeException('Boom')), new Recipient('operator@example.com'));
	$notifier->send(new Notification('Subject only', ['email']), new Recipient('operator@example.com'));

	$mailer = $container->getService('notifierMailer');
	assert($mailer instanceof FakeMailer);
	Assert::count(2, $mailer->messages);
	Assert::same('🌧️ RuntimeException: Boom', $mailer->messages[0]->getSubject());
	Assert::match("RuntimeException: Boom in %a%MailChannel.phpt:%d%\nStack trace:\n%A%", $mailer->messages[0]->getBody());
	Assert::same('Subject only', $mailer->messages[1]->getBody());
});

// E-mail channel without a sender
Toolkit::test(static function (): void {
	$container = Containers::create('
	notifier:
		mail:
			enabled: true
	services:
		- Tests\Fixtures\FakeMailer
	');

	Assert::exception(
		static fn () => $container->getByType(NotifierInterface::class)->send(new Notification('Test', ['email']), new Recipient('operator@example.com')),
		NotifierLogicException::class,
		'~you must configure the "mail.from" option~',
	);
	Assert::count(0, $container->getByType(FakeMailer::class)->messages);
});

// Notification creating its own e-mail, the channel adds the sender, the recipient and the transport
Toolkit::test(static function (): void {
	$mailer = new FakeMailer();
	$channel = new MailChannel(new MailTransport($mailer), from: 'notifier@example.com', subjectPrefix: '[Test] ');
	$channel->notify((new HtmlNotification('HTML'))->content('<Gateway>'), new Recipient('operator@example.com'), 'nette-mail');

	Assert::count(1, $mailer->messages);
	Assert::same(['notifier@example.com' => null], $mailer->messages[0]->getFrom());
	Assert::same(['operator@example.com' => null], $mailer->messages[0]->getHeader('To'));
	Assert::same('HTML', $mailer->messages[0]->getSubject());
	Assert::same('<p>&lt;Gateway&gt;</p>', $mailer->messages[0]->getHtmlBody());

	// Without its own e-mail, the default one is sent
	$channel->notify(new HtmlNotification('Plain'), new Recipient('operator@example.com'));
	Assert::count(2, $mailer->messages);
	Assert::same('[Test] Plain', $mailer->messages[1]->getSubject());
	Assert::same('Plain', $mailer->messages[1]->getBody());
});

// Sender and recipient set by the notification are kept
Toolkit::test(static function (): void {
	$mailer = new FakeMailer();
	$sent = new ArrayObject();
	$dispatcher = new EventDispatcher();
	$dispatcher->addListener(SentMessageEvent::class, static function (SentMessageEvent $event) use ($sent): void {
		$sent[] = $event->getMessage()->getOriginalMessage();
	});
	$channel = new MailChannel(new MailTransport($mailer, $dispatcher), from: 'notifier@example.com');
	$notification = new class ('Own') extends Notification implements MailNotification {

		public function asMailMessage(EmailRecipientInterface $recipient, string|null $transport = null): Message
		{
			return (new Message())->setFrom('shop@example.com')->addTo('archive@example.com')->setSubject($this->getSubject());
		}

	};
	$channel->notify($notification, new Recipient('operator@example.com'), 'nette-mail');

	Assert::same(['shop@example.com' => null], $mailer->messages[0]->getFrom());
	Assert::same(['archive@example.com' => null], $mailer->messages[0]->getHeader('To'));
	Assert::count(1, $sent);
	Assert::type(MailMessage::class, $sent[0]);
	Assert::same('nette-mail', $sent[0]->getTransport());
	Assert::same($notification, $sent[0]->getNotification());
});

// Sender set as a string header is kept, a message with Cc only gets the recipient
Toolkit::test(static function (): void {
	$mailer = new FakeMailer();
	$channel = new MailChannel(new MailTransport($mailer), from: 'notifier@example.com');
	$notification = new class ('Own') extends Notification implements MailNotification {

		public function asMailMessage(EmailRecipientInterface $recipient, string|null $transport = null): Message
		{
			return (new Message())->setHeader('From', 'Shop <shop@example.com>')->addCc('archive@example.com');
		}

	};
	$channel->notify($notification, new Recipient('operator@example.com'));

	Assert::same('Shop <shop@example.com>', $mailer->messages[0]->getHeader('From'));
	Assert::same(['operator@example.com' => null], $mailer->messages[0]->getHeader('To'));
	Assert::same(['archive@example.com' => null], $mailer->messages[0]->getHeader('Cc'));

	// The recipient without an e-mail address cannot be added
	Assert::exception(
		static fn () => $channel->notify($notification, new Recipient(phone: '+420123456789')),
		NotifierInvalidArgumentException::class,
		'"Contributte\Notifier\Mail\MailChannel" needs a recipient e-mail address, it cannot be empty.',
	);
	Assert::count(1, $mailer->messages);
});

// Unknown transport
Toolkit::test(static function (): void {
	$mailer = new FakeMailer();
	$transport = new MailTransport($mailer);
	$channel = new MailChannel($transport, from: 'notifier@example.com');

	Assert::exception(
		static fn () => $channel->notify(new Notification('Test'), new Recipient('operator@example.com'), 'typo'),
		NotifierInvalidArgumentException::class,
		'The "typo" transport does not exist (available transports: "nette-mail").',
	);
	Assert::false($transport->supports((new MailMessage(new Message()))->transport('typo')));
	Assert::true($transport->supports(new MailMessage(new Message())));
	Assert::count(0, $mailer->messages);
});

// Missing sender
Toolkit::test(static function (): void {
	$mailer = new FakeMailer();
	$channel = new MailChannel(new MailTransport($mailer));

	Assert::exception(
		static fn () => $channel->notify(new Notification('Test'), new Recipient('operator@example.com')),
		NotifierLogicException::class,
		'To send the "Symfony\Component\Notifier\Notification\Notification" notification by email, you must configure the "mail.from" option%a%',
	);
	Assert::count(0, $mailer->messages);
});

// Transport or bus is required
Toolkit::test(static function (): void {
	Assert::exception(
		static fn () => new MailChannel(),
		NotifierLogicException::class,
		'"Contributte\Notifier\Mail\MailChannel" needs a Transport or a Bus but both cannot be "null".',
	);
});

// Failing mailer
Toolkit::test(static function (): void {
	$dispatcher = new EventDispatcher();
	$events = new ArrayObject();
	$dispatcher->addListener(FailedMessageEvent::class, static function (FailedMessageEvent $event) use ($events): void {
		$events[] = $event;
	});
	$channel = new MailChannel(new MailTransport(new FailingMailer(), $dispatcher), from: 'notifier@example.com');

	Assert::exception(
		static fn () => $channel->notify(new Notification('Test'), new Recipient('operator@example.com')),
		SendException::class,
		'Mail server is not available.',
	);
	Assert::count(1, $events);
	Assert::type(MailMessage::class, $events[0]->getMessage());
});

// Messenger bus
Toolkit::test(static function (): void {
	$bus = new FakeMessageBus();
	$channel = new MailChannel(bus: $bus, from: 'notifier@example.com');
	$channel->notify(new Notification('Queued'), new Recipient('operator@example.com'), 'nette-mail');

	Assert::count(1, $bus->messages);
	Assert::type(MailMessage::class, $bus->messages[0]);
	Assert::same('nette-mail', $bus->messages[0]->getTransport());
});

// Recipient support
Toolkit::test(static function (): void {
	$channel = new MailChannel(new MailTransport(new FakeMailer()), from: 'notifier@example.com');
	$notification = new Notification('Test');

	Assert::true($channel->supports($notification, new Recipient('operator@example.com')));
	Assert::false($channel->supports($notification, new NoRecipient()));
	Assert::exception(
		static fn () => $channel->notify($notification, new NoRecipient()),
		NotifierLogicException::class,
		'~needs a recipient with an e-mail address~',
	);
	Assert::exception(
		static fn () => $channel->notify($notification, new Recipient(phone: '+420123456789')),
		NotifierInvalidArgumentException::class,
		'"Contributte\Notifier\Mail\MailMessage" needs an email, it cannot be empty.',
	);
});

// Mail message and transport
Toolkit::test(static function (): void {
	$notification = (new Notification('Test'))->content('Content');
	$message = MailMessage::fromNotification($notification, new Recipient('a@example.com'));
	$message->getMessage()->addTo('b@example.com');

	Assert::same('a@example.com, b@example.com', $message->getRecipientId());
	Assert::same('Test', $message->getSubject());
	Assert::same('Content', $message->getMessage()->getBody());
	Assert::same($notification, $message->getNotification());
	Assert::null($message->getOptions());
	Assert::null($message->getTransport());
	Assert::same('nette-mail', $message->transport('nette-mail')->getTransport());
	Assert::same('nette-mail', $message->transport(null)->getTransport());
	Assert::null((new MailMessage(new Message()))->getRecipientId());
	Assert::null((new MailMessage(new Message()))->getNotification());
	Assert::same('', (new MailMessage(new Message()))->getSubject());

	$transport = new MailTransport(new FakeMailer());
	Assert::same('nette-mail', (string) $transport);
	Assert::true($transport->supports($message));
	Assert::false($transport->supports(new ChatMessage('Chat')));
	Assert::same($message, $transport->send($message)->getOriginalMessage());
	Assert::exception(
		static fn () => $transport->send(new ChatMessage('Chat')),
		NotifierLogicException::class,
		'~only supports instances of~',
	);
});

// Content which is falsy is sent, blank one is replaced by the subject, exception is appended to the content
Toolkit::test(static function (): void {
	$body = static fn (Notification $notification): string => MailMessage::fromNotification($notification, new Recipient('operator@example.com'))->getMessage()->getBody();

	Assert::same('0', $body((new Notification('Subject'))->content('0')));
	Assert::same('Subject', $body((new Notification('Subject'))->content("  \n")));
	Assert::match("Content\n\nRuntimeException: Boom%A%", $body((new Notification('Subject'))->exception(new RuntimeException('Boom'))->content('Content')));
});

// Notification sent repeatedly creates independent e-mails, the prefix is added once
Toolkit::test(static function (): void {
	$mailer = new FakeMailer();
	$channel = new MailChannel(new MailTransport($mailer), from: 'notifier@example.com', subjectPrefix: '[Test] ');
	$notification = new Notification('Gateway is ready');
	$channel->notify($notification, new Recipient('first@example.com'));
	$channel->notify($notification, new Recipient('second@example.com'));

	Assert::same(['[Test] Gateway is ready', '[Test] Gateway is ready'], array_map(static fn (Message $mail): string|null => $mail->getSubject(), $mailer->messages));
	Assert::same(['first@example.com' => null], $mailer->messages[0]->getHeader('To'));
	Assert::same(['second@example.com' => null], $mailer->messages[1]->getHeader('To'));
});

// Line breaks in the subject cannot add headers
Toolkit::test(static function (): void {
	$mail = MailMessage::fromNotification(new Notification("Alert\r\nBcc: spy@example.com"), new Recipient('operator@example.com'))->getMessage();

	Assert::same('Alert Bcc: spy@example.com', $mail->getSubject());
	Assert::null($mail->getHeader('Bcc'));
});

// Notification returning the same e-mail for more recipients is sent to each of them
Toolkit::test(static function (): void {
	$notification = new class extends Notification implements MailNotification {

		private readonly Message $mail;

		public function __construct()
		{
			parent::__construct('Subject');
			$this->mail = (new Message())->setSubject('Shared')->setBody('Body');
		}

		public function asMailMessage(EmailRecipientInterface $recipient, string|null $transport = null): Message
		{
			return $this->mail;
		}

	};
	$mailer = new FakeMailer();
	$channel = new MailChannel(new MailTransport($mailer), from: 'notifier@example.com');
	$channel->notify($notification, new Recipient('first@example.com'));
	$channel->notify($notification, new Recipient('second@example.com'));

	Assert::same(['first@example.com' => null], $mailer->messages[0]->getHeader('To'));
	Assert::same(['second@example.com' => null], $mailer->messages[1]->getHeader('To'));
});
