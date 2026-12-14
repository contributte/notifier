![](https://heatbadger.now.sh/github/readme/contributte/notifier/)

<p align=center>
  <a href="https://github.com/contributte/notifier/actions"><img src="https://badgen.net/github/checks/contributte/notifier/master"></a>
  <a href="https://codecov.io/gh/contributte/notifier"><img src="https://badgen.net/codecov/c/github/contributte/notifier"></a>
  <a href="https://packagist.org/packages/contributte/notifier"><img src="https://badgen.net/packagist/dm/contributte/notifier"></a>
  <a href="https://packagist.org/packages/contributte/notifier"><img src="https://badgen.net/packagist/v/contributte/notifier"></a>
</p>
<p align=center>
  <a href="https://packagist.org/packages/contributte/notifier"><img src="https://badgen.net/packagist/php/contributte/notifier"></a>
  <a href="https://github.com/contributte/notifier"><img src="https://badgen.net/github/license/contributte/notifier"></a>
  <a href="https://bit.ly/ctteg"><img src="https://badgen.net/badge/support/gitter/cyan"></a>
  <a href="https://bit.ly/cttfo"><img src="https://badgen.net/badge/support/forum/yellow"></a>
  <a href="https://contributte.org/partners.html"><img src="https://badgen.net/badge/sponsor/donations/F96854"></a>
</p>

<p align=center>
Website 🚀 <a href="https://contributte.org">contributte.org</a> | Contact 👨🏻‍💻 <a href="https://f3l1x.io">f3l1x.io</a> | Twitter 🐦 <a href="https://twitter.com/contributte">@contributte</a>
</p>

[Symfony Notifier](https://symfony.com/doc/current/notifier.html) integration for [Nette Framework](https://nette.org): chat, SMS, push and desktop messages over [Symfony Notifier bridges](https://symfony.com/doc/current/notifier.html#chat-channel), e-mails over [nette/mail](https://github.com/nette/mail), channel policies, asynchronous sending over [contributte/messenger](https://github.com/contributte/messenger) and a Tracy panel.

## Versions

| State       | Version       | Branch   | Symfony Notifier | Nette DI | PHP     |
|-------------|---------------|----------|------------------|----------|---------|
| dev         | `dev-master`  | `master` | 7.4+             | 3.1+     | `>=8.2` |

## Installation

To install the latest version of `contributte/notifier` use [Composer](https://getcomposer.org).

```bash
composer require contributte/notifier
```

Register the extension and install the Symfony Notifier bridges of the services you want to use, e.g. Slack or ntfy.

```bash
composer require symfony/slack-notifier symfony/ntfy-notifier
```

```neon
extensions:
	notifier: Contributte\Notifier\DI\NotifierExtension
```

## Configuration

The whole configuration lives in NEON. Every option is optional, the chatter, texter and their channels are registered only when they have a transport.

```neon
notifier:
	# Chat transports (Slack, Microsoft Teams, Telegram, Discord, ...)
	chatter:
		transports:
			slack: slack://xoxb-token@default?channel=production

	# SMS, push and desktop transports (ntfy, Twilio, Firebase, ...)
	texter:
		transports:
			ntfy: ntfy://ntfy.example.com/production

	# E-mail channel over nette/mail
	mail:
		enabled: true
		mailer: null # Nette\Mail\Mailer service, autowired by default
		from: Notifier <notifier@example.com> # sender of e-mails without the From header, required unless notifications set it
		subjectPrefix: "[Production] " # prefix of the subject of default e-mails

	# Channels used by notifications without channels, by the notification importance (checked against the configured channels)
	channelPolicy:
		urgent: [chat/slack, sms, email]
		high: [chat/slack, email]
		medium: chat/slack
		low: email

	# Recipients returned by Notifier::getAdminRecipients()
	adminRecipients:
		- {email: admin@example.com, phone: "+420123456789"}

	# Transport factories of transports which are not Symfony Notifier bridges
	transportFactories:
		- App\Notifier\CustomTransportFactory

	# HTTP client of the transports, see below
	httpClient: null
	httpFactory: null

	# Event dispatcher, see below
	eventDispatcher: null

	# Asynchronous sending, see below
	messenger:
		enabled: false
		bus: messageBus

	# Tracy panel, enabled in the debug mode outside of the console by default (when Tracy is installed)
	debug:
		panel: null
```

### Transports

A transport is configured by a DSN, see the documentation of the Symfony Notifier bridge for its format. DSNs can be combined: `slack://... || telegram://...` (failover) or `slack://... && telegram://...` (round-robin). The `null://null` transport does not send anything, which is useful in development and tests.

Secrets in a DSN must be URL encoded. The DSN can also be written as a structure, then the user, the password and the options are encoded by the extension (the host and the path are used as they are). DSNs and their parts can be given by dynamic parameters.

```neon
notifier:
	chatter:
		transports:
			slack: slack://xoxb-your-bot-token@default?channel=orders
			telegram:
				scheme: telegram
				user: "123456789"
				password: your-bot-token
				options:
					channel: "-1001234567890"
```

| Key        | Default   | Description                    |
|------------|-----------|--------------------------------|
| `scheme`   | –         | Transport scheme, required     |
| `host`     | `default` | Host                           |
| `user`     | `null`    | User or token                  |
| `password` | `null`    | Password                       |
| `port`     | `null`    | Port                           |
| `path`     | `null`    | Path                           |
| `options`  | `[]`      | Query options                  |

The transport factories of all installed Symfony Notifier bridges are available, the factories given by `transportFactories` take precedence. Factories extending `AbstractTransportFactory` given by a class name get the event dispatcher and the HTTP client.

### Chat and SMS services

Adding a service means installing its Symfony Notifier bridge and configuring its transport, there is nothing to register: the extension uses the transport factories of all installed bridges.

1. Create the bot, the app or the webhook in the service and get its token or URL.
2. Install the bridge, e.g. `composer require symfony/slack-notifier`, see the list of [chat](https://symfony.com/doc/current/notifier.html#chat-channel) and [SMS](https://symfony.com/doc/current/notifier.html#sms-channel) bridges. Clear the DI container cache (e.g. `temp/cache`) if it is not rebuilt automatically.
3. Add a chatter (chat services) or a texter (SMS services) transport with the DSN of the bridge, its name selects the transport. Keep secrets in a local configuration file which is not versioned.
4. Route notifications to the transport by the channel policy (`chat/slack`, `sms/smsSluzba`) or send chat and SMS messages to it (`->transport('slack')`).

Step-by-step guides for chat services:

- [Slack](.docs/chatter-slack.md)
- [Microsoft Teams](.docs/chatter-microsoft-teams.md)
- [Mattermost](.docs/chatter-mattermost.md)
- [Telegram](.docs/chatter-telegram.md)
- [Discord](.docs/chatter-discord.md)

Step-by-step guides for SMS services:

- [SMS služba](.docs/texter-sms-sluzba.md)

### HTTP client

The transports of Symfony Notifier bridges send requests by an HTTP client. `httpClient` accepts a PSR-18 client (or a Symfony HTTP client). A PSR-18 client gets the PSR-17 request and stream factories from `httpFactory`, from autowiring, or the Guzzle factory is used. Without `httpClient`, the single autowired PSR-18 client of the application is used, e.g. Guzzle registered by [contributte/guzzlette](https://github.com/contributte/guzzlette), so its configuration (proxy, timeouts, ...) applies to the notifier too. Only without any PSR-18 client the bridges create their own Symfony HTTP client. A few bridges (e.g. ntfy) create their transports without the given client, so they always use the Symfony HTTP client.

```neon
notifier:
	httpClient: @guzzle.client
	httpFactory: GuzzleHttp\Psr7\HttpFactory
```

### Channels

| Channel   | Transports | Message                                 |
|-----------|------------|-----------------------------------------|
| `chat`    | chatter    | `ChatMessage`                           |
| `sms`     | texter     | `SmsMessage`                            |
| `push`    | texter     | `PushMessage`                           |
| `desktop` | texter     | `DesktopMessage`                        |
| `email`   | nette/mail | `Contributte\Notifier\Mail\MailMessage` |

A channel is registered when its transports are configured. Notifications and the channel policy refer to channels by their names, `channel/transport` selects a transport of the channel.

The browser channel and the e-mail channel of Symfony Notifier are not supported, they depend on Symfony HttpFoundation and Symfony Mailer.

### Custom channels

An application can add its own channels, e.g. one storing notifications in a database to show them in the application. A custom channel implements `Symfony\Component\Notifier\Channel\ChannelInterface` and is registered under its name by a class name, a statement or a service reference (`@service`); its constructor dependencies are autowired. The channel policy and notifications refer to it by the name like to the other channels:

```neon
notifier:
	channels:
		log: App\Notifications\LogChannel
	channelPolicy:
		low: [log]
		high: [log, chat/slack]
```

```php
use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\Channel\ChannelInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

final class LogChannel implements ChannelInterface
{

	public function __construct(
		private readonly LoggerInterface $logger,
	)
	{
	}

	/**
	 * Logs the notification, the recipient is a NoRecipient instance if the notification is sent without recipients
	 */
	public function notify(Notification $notification, RecipientInterface $recipient, ?string $transportName = null): void
	{
		$this->logger->notice($notification->getSubject(), [
			'content' => $notification->getContent(),
			'importance' => $notification->getImportance(),
		]);
	}

	public function supports(Notification $notification, RecipientInterface $recipient): bool
	{
		return true;
	}

}
```

## Usage

### Chatter and texter

`Symfony\Component\Notifier\ChatterInterface` and `TexterInterface` send a single message, to the transport given by the message or to the first transport supporting it. The example sends the message by the chatter transport named `slack`:

```php
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;

final class OrderChatNotifier
{

	public function __construct(
		private readonly ChatterInterface $chatter,
	)
	{
	}

	public function notifyShipped(string $orderId): void
	{
		$this->chatter->send((new ChatMessage(sprintf('Order %s has been shipped', $orderId)))->transport('slack'));
	}

}
```

### Notifier

`Symfony\Component\Notifier\NotifierInterface` sends a notification to its channels or to the channels given by the channel policy for its importance. The admin recipients (`adminRecipients`) are provided by the `Symfony\Component\Notifier\Notifier` class, which is the autowired notifier service.

```php
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Notifier;
use Symfony\Component\Notifier\Recipient\Recipient;

final class OrderNotifier
{

	public function __construct(
		private readonly Notifier $notifier,
	)
	{
	}

	/**
	 * Sends the notification to the chat and to the customer's e-mail
	 */
	public function notifyShipped(string $orderId, string $customerEmail): void
	{
		$notification = (new Notification(sprintf('Order %s has been shipped', $orderId), ['chat', 'email']))
			->content(sprintf('Order %s is on its way.', $orderId));
		$this->notifier->send($notification, new Recipient($customerEmail));
	}

	/**
	 * Sends the notification to the admin recipients by the channels of the channel policy for the urgent importance
	 */
	public function notifyPaymentFailed(string $orderId): void
	{
		$notification = (new Notification(sprintf('Payment of order %s has failed', $orderId)))
			->importance(Notification::IMPORTANCE_URGENT);
		$this->notifier->send($notification, ...$this->notifier->getAdminRecipients());
	}

}
```

### E-mails

E-mails are sent by the `Nette\Mail\Mailer` service, so the `mail` section of the Nette configuration applies. The channel works like the e-mail channel of Symfony Notifier: by default, `MailMessage::fromNotification()` creates a plain text e-mail with the subject, the content and the exception of the notification. A notification can create its own message, e.g. with an HTML body rendered by Latte, by implementing `Contributte\Notifier\Mail\MailNotification` (the counterpart of Symfony's `EmailNotificationInterface`, returning a `Nette\Mail\Message`); returning `null` falls back to the default message. The channel adds the sender (`mail.from`) and the recipient, if the message has none; an e-mail without any sender is not sent. The only e-mail transport is `nette-mail` (`email/nette-mail` in the channel policy), other transport names are rejected.

```php
use Contributte\Notifier\Mail\MailNotification;
use Nette\Mail\Message;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

final class OrderShippedNotification extends Notification implements MailNotification
{

	public function asMailMessage(EmailRecipientInterface $recipient, ?string $transport = null): Message
	{
		return (new Message())
			->setSubject($this->getSubject())
			->setHtmlBody('<p>' . htmlspecialchars($this->getContent()) . '</p>');
	}

}
```

The notification is sent by the notifier like any other (see `OrderNotifier` above), its channels or the channel policy must contain the `email` channel.

### Asynchronous sending

With `messenger.enabled`, the chatter, the texter and the channels dispatch messages to the [contributte/messenger](https://github.com/contributte/messenger) bus given by `messenger.bus` instead of sending them. The extension registers their handlers; route the messages to a Messenger transport to send them by a worker:

```neon
messenger:
	transport:
		async:
			dsn: doctrine://default
	routing:
		Symfony\Component\Notifier\Message\ChatMessage: [async]
		Symfony\Component\Notifier\Message\SmsMessage: [async]
		Symfony\Component\Notifier\Message\PushMessage: [async]
		Symfony\Component\Notifier\Message\DesktopMessage: [async]
		Contributte\Notifier\Mail\MailMessage: [async]

notifier:
	messenger:
		enabled: true
```

Without routing, the messages are handled synchronously by the bus.

### Events

The transports dispatch `MessageEvent`, `SentMessageEvent` and `FailedMessageEvent` of Symfony Notifier. If the application has a single autowired Symfony event dispatcher, e.g. from [contributte/event-dispatcher](https://github.com/contributte/event-dispatcher), it is used, so the events can be handled by its subscribers. Another dispatcher can be given by `eventDispatcher`, otherwise a private one is used. The dispatcher must implement `Symfony\Component\EventDispatcher\EventDispatcherInterface`.

### Tracy

The Tracy panel lists the messages sent during the request with their state (queued, sending, sent, failed), transport (its name, or the scheme and host of the transport without secrets), recipient, subject, error and message ID, and the names of the configured transports. It is enabled in the debug mode outside of the console (not to collect messages of long-running workers) when Tracy is installed and can be disabled or enabled explicitly:

```neon
notifier:
	debug:
		panel: false
```

## Development

See [how to contribute](https://contributte.org/contributing.html) to this package.

This package is currently maintained by:

<a href="https://github.com/Roman3349">
  <img width="80" height="80" src="https://avatars.githubusercontent.com/Roman3349?s=80">
</a>

-----

Consider to [support](https://contributte.org/partners.html) **contributte** development team.
Also thank you for using this package.
