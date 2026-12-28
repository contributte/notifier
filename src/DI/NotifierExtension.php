<?php declare(strict_types = 1);

namespace Contributte\Notifier\DI;

use Contributte\Messenger\DI\MessengerExtension;
use Contributte\Notifier\Channel\ChannelLocator;
use Contributte\Notifier\Channel\ChannelTransports;
use Contributte\Notifier\Exception\LogicalException;
use Contributte\Notifier\Http\HttpClientFactory;
use Contributte\Notifier\Mail\MailTransport;
use Contributte\Notifier\Tracy\NotificationLogger;
use Contributte\Notifier\Tracy\NotifierPanel;
use Contributte\Notifier\Transport\DsnFormatter;
use Contributte\Notifier\Transport\TransportFactory;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use Nette\DI\MissingServiceException;
use Nette\Mail\Mailer;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Psr\Http\Client\ClientInterface;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Notifier\Channel\ChannelInterface;
use Symfony\Component\Notifier\Channel\ChannelPolicy;
use Symfony\Component\Notifier\Chatter;
use Symfony\Component\Notifier\Event\FailedMessageEvent;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Messenger\MessageHandler;
use Symfony\Component\Notifier\Notifier;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Texter;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Transports;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tracy\Bar;
use Tracy\Debugger;

/**
 * Symfony Notifier integration
 *
 * @property-read stdClass $config
 */
final class NotifierExtension extends CompilerExtension
{

	private bool $panel = false;

	/** @var list<array{ServiceDefinition, int}> Transport factories and the positions of their HTTP client argument */
	private array $clientAwareFactories = [];

	public function getConfigSchema(): Schema
	{
		$service = Expect::anyOf(Expect::string(), Expect::type(Statement::class));
		$dsn = Expect::anyOf(
			Expect::string()->dynamic(),
			Expect::structure([
				'scheme' => Expect::string()->required(),
				'host' => Expect::string('default')->dynamic(),
				'user' => Expect::string()->nullable()->dynamic(),
				'password' => Expect::string()->nullable()->dynamic(),
				'port' => Expect::int()->nullable()->dynamic(),
				'path' => Expect::string()->nullable()->dynamic(),
				'options' => Expect::arrayOf(Expect::mixed(), Expect::string()),
			]),
		);
		$transports = Expect::structure([
			'transports' => Expect::arrayOf($dsn, Expect::string()),
		]);

		return Expect::structure([
			'chatter' => clone $transports,
			'texter' => clone $transports,
			'mail' => Expect::structure([
				'enabled' => Expect::bool(false),
				'mailer' => (clone $service)->nullable(),
				'from' => Expect::string()->nullable()->dynamic(),
				'subjectPrefix' => Expect::string()->nullable()->dynamic(),
			]),
			'channels' => Expect::arrayOf(clone $service, Expect::string()),
			'channelPolicy' => Expect::arrayOf(
				Expect::listOf(Expect::string())->before(static fn (mixed $channels): mixed => is_string($channels) ? [$channels] : $channels),
				Expect::string(),
			),
			'adminRecipients' => Expect::listOf(
				Expect::structure([
					'email' => Expect::string('')->dynamic(),
					'phone' => Expect::string('')->dynamic(),
				])->assert(static fn (mixed $recipient): bool => $recipient instanceof stdClass && ($recipient->email !== '' || $recipient->phone !== ''), 'Admin recipient needs an e-mail or a phone'),
			),
			'transportFactories' => Expect::listOf(clone $service),
			'httpClient' => (clone $service)->nullable(),
			'httpFactory' => (clone $service)->nullable(),
			'eventDispatcher' => (clone $service)->nullable(),
			'messenger' => Expect::structure([
				'enabled' => Expect::bool(false),
				'bus' => Expect::string('messageBus'),
			]),
			'debug' => Expect::structure([
				'panel' => Expect::bool()->nullable(),
			]),
		]);
	}

	/**
	 * Register services
	 */
	public function loadConfiguration(): void
	{
		$builder = $this->getContainerBuilder();
		$config = $this->config;

		$this->panel = $this->isPanelEnabled();
		$bus = $this->getMessageBus();

		// Event dispatcher of the transports, chatter and texter
		$builder->addDefinition($this->prefix('eventDispatcher'))
			->setType(EventDispatcherInterface::class)
			->setFactory(EventDispatcher::class)
			->setAutowired(false);

		// Transport factory
		$factories = [];
		foreach ($config->transportFactories as $index => $factory) {
			$definition = $builder->addDefinition($this->prefix('transportFactory.' . $index))
				->setAutowired(false);

			// Pass the event dispatcher and HTTP client to transport factories given by a class name
			if (is_string($factory) && !str_starts_with($factory, '@') && is_subclass_of($factory, AbstractTransportFactory::class)) {
				$definition->setFactory($factory, [$this->prefix('@eventDispatcher'), null]);
				$this->clientAwareFactories[] = [$definition, 1];
			} else {
				$definition->setFactory($factory);
			}

			$factories[] = $definition;
		}

		$transportFactory = $builder->addDefinition($this->prefix('transportFactory'))
			->setFactory(TransportFactory::class, [$factories, $this->prefix('@eventDispatcher'), null])
			->setAutowired(false);
		$this->clientAwareFactories[] = [$transportFactory, 2];

		$channels = [];
		$transports = [];

		// Chatter
		if ($config->chatter->transports !== []) {
			$this->addTransports(ChannelTransports::Chatter, $config->chatter->transports);
			$builder->addDefinition($this->prefix('chatter'))
				->setFactory(Chatter::class, [$this->prefix('@chatter.transports'), $bus, $this->prefix('@eventDispatcher')]);
			$transports[ChannelTransports::Chatter->value] = array_map('strval', array_keys($config->chatter->transports));
		}

		// Texter
		if ($config->texter->transports !== []) {
			$this->addTransports(ChannelTransports::Texter, $config->texter->transports);
			$builder->addDefinition($this->prefix('texter'))
				->setFactory(Texter::class, [$this->prefix('@texter.transports'), $bus, $this->prefix('@eventDispatcher')]);
			$transports[ChannelTransports::Texter->value] = array_map('strval', array_keys($config->texter->transports));
		}

		// Nette mailer
		if ($config->mail->enabled) {
			if (!interface_exists(Mailer::class)) {
				throw new LogicalException('Notifier e-mail channel requires nette/mail, install it or disable the channel.');
			}

			$builder->addDefinition($this->prefix('mail.transports'))
				->setFactory(MailTransport::class, [
					'mailer' => $config->mail->mailer !== null ? $this->createService($config->mail->mailer) : new Reference(Mailer::class),
					'dispatcher' => $this->prefix('@eventDispatcher'),
				])
				->setAutowired(false);
			$transports[ChannelTransports::Mail->value] = ['nette-mail'];
		}

		// Channels and Messenger handlers
		foreach (ChannelTransports::cases() as $channelTransports) {
			if (!isset($transports[$channelTransports->value])) {
				continue;
			}

			$channelsOfTransports = $channelTransports->getChannels();
			foreach ($channelsOfTransports as $name => $channel) {
				$channels[$name] = $this->addChannel($name, $channel['channel'], $channelTransports, $bus);
			}

			$this->addMessageHandler($channelTransports, $channelsOfTransports, $bus);
		}

		// Custom channels
		foreach ($config->channels as $name => $channel) {
			if (isset($channels[$name])) {
				throw new LogicalException(sprintf('Notifier channel "%s" is already registered by its transports, choose another name of the custom channel.', $name));
			}

			// Reference to a service type (@App\Channel) is resolved by the DI container below
			if (is_string($channel) && str_starts_with($channel, '@') && !str_contains($channel, '\\')) {
				$channels[$name] = substr($channel, 1);

				continue;
			}

			$channels[$name] = $this->prefix('channel.' . $name);
			$builder->addDefinition($channels[$name])
				->setType(ChannelInterface::class)
				->setFactory($channel)
				->setAutowired(false);
		}

		// Notifier
		$builder->addDefinition($this->prefix('channelLocator'))
			->setFactory(ChannelLocator::class, ['@container', $channels])
			->setAutowired(false);

		foreach ($config->channelPolicy as $importance => $policyChannels) {
			foreach ($policyChannels as $policyChannel) {
				$channelName = explode('/', $policyChannel, 2)[0];
				if (!isset($channels[$channelName])) {
					throw new LogicalException(sprintf('Notifier channel "%s" of the "%s" importance is not available (available channels: "%s"), configure its transports or register it in "channels".', $channelName, $importance, implode('", "', array_keys($channels))));
				}
			}
		}

		$policy = null;
		if ($config->channelPolicy !== []) {
			$policy = $builder->addDefinition($this->prefix('channelPolicy'))
				->setFactory(ChannelPolicy::class, [$config->channelPolicy])
				->setAutowired(false);
		}

		$notifier = $builder->addDefinition($this->prefix('notifier'))
			->setFactory(Notifier::class, [$this->prefix('@channelLocator'), $policy]);

		foreach ($config->adminRecipients as $recipient) {
			$notifier->addSetup('addAdminRecipient', [new Statement(Recipient::class, [$recipient->email, $recipient->phone])]);
		}

		// Tracy
		if ($this->panel) {
			$builder->addDefinition($this->prefix('tracy.logger'))
				->setFactory(NotificationLogger::class)
				->setAutowired(false);
			$builder->addDefinition($this->prefix('tracy.panel'))
				->setFactory(NotifierPanel::class, [$this->prefix('@tracy.logger'), $transports])
				->setAutowired(false);
		}
	}

	/**
	 * Decorate services
	 */
	public function beforeCompile(): void
	{
		$builder = $this->getContainerBuilder();
		$config = $this->config;

		$dispatcher = $builder->getDefinition($this->prefix('eventDispatcher'));
		assert($dispatcher instanceof ServiceDefinition);

		// Use the configured or the application event dispatcher (e.g. contributte/event-dispatcher), if there is any
		if ($config->eventDispatcher !== null) {
			$dispatcher->setFactory($this->createService($config->eventDispatcher));
		} else {
			// Ambiguous application event dispatchers are not used
			$applicationDispatchers = array_keys($builder->findAutowired(EventDispatcherInterface::class));
			if (count($applicationDispatchers) === 1) {
				$dispatcher->setFactory(new Reference($applicationDispatchers[0]));
			}
		}

		// HTTP client of the transports
		$client = $this->getHttpClient();
		foreach ($this->clientAwareFactories as [$factory, $position]) {
			$factory->setArgument($position, $client);
		}

		if ($this->panel) {
			$listeners = [
				MessageEvent::class => 'onMessage',
				SentMessageEvent::class => 'onSentMessage',
				FailedMessageEvent::class => 'onFailedMessage',
			];
			foreach ($listeners as $event => $method) {
				$dispatcher->addSetup('addListener', [$event, [$this->prefix('@tracy.logger'), $method], -255]);
			}

			$this->registerPanel();
		}

		// Ensure the Messenger bus exists
		if ($config->messenger->enabled) {
			$busService = $this->getMessageBusServiceName();
			if (!$builder->hasDefinition($busService)) {
				throw new MissingServiceException(sprintf('Messenger bus "%s" used by the notifier does not exist.', $config->messenger->bus));
			}
		}
	}

	/**
	 * Registers the HTTP client of the transports: the configured one or the application PSR-18 HTTP client, if there is a single one
	 */
	private function getHttpClient(): Reference|null
	{
		$builder = $this->getContainerBuilder();
		$config = $this->config;

		// Symfony HTTP client is installed with every Symfony Notifier bridge, there is nothing to send HTTP requests without it
		$httpClientInstalled = class_exists(MockHttpClient::class);

		if ($config->httpClient !== null) {
			if (!$httpClientInstalled) {
				throw new LogicalException('Notifier HTTP client requires symfony/http-client, install a Symfony Notifier bridge or remove the HTTP client.');
			}

			$client = $this->createService($config->httpClient);
		} elseif (!$httpClientInstalled) {
			return null;
		} else {
			$clients = array_keys($builder->findAutowired(ClientInterface::class));
			if (count($clients) !== 1) {
				// Transports create the Symfony HTTP client by themselves
				return null;
			}

			$client = new Reference($clients[0]);
		}

		$arguments = ['client' => $client];
		if ($config->httpFactory !== null) {
			$arguments['requestFactory'] = $arguments['streamFactory'] = $this->createService($config->httpFactory);
		}

		$builder->addDefinition($this->prefix('httpClient'))
			->setType(HttpClientInterface::class)
			->setFactory([HttpClientFactory::class, 'create'], $arguments)
			->setAutowired(false);

		return new Reference($this->prefix('httpClient'));
	}

	private function registerPanel(): void
	{
		$bar = $this->getContainerBuilder()->getByType(Bar::class);
		if ($bar !== null) {
			$this->initialization->addBody('$this->getService(?)->addPanel($this->getService(?));', [$bar, $this->prefix('tracy.panel')]);
		} else {
			$this->initialization->addBody('\\' . Debugger::class . '::getBar()->addPanel($this->getService(?));', [$this->prefix('tracy.panel')]);
		}
	}

	private function isPanelEnabled(): bool
	{
		$panel = $this->config->debug->panel;
		$tracy = class_exists(Debugger::class);

		if ($panel === true && !$tracy) {
			throw new LogicalException('Notifier Tracy panel requires tracy/tracy, install it or disable the panel.');
		}

		// The panel is not useful in CLI and its messages would pile up in long-running processes (e.g. Messenger workers)
		$parameters = $this->getContainerBuilder()->parameters;

		return $panel ?? ($tracy && (bool) ($parameters['debugMode'] ?? false) && !(bool) ($parameters['consoleMode'] ?? PHP_SAPI === 'cli'));
	}

	private function getMessageBus(): Reference|null
	{
		if (!$this->config->messenger->enabled) {
			return null;
		}

		return new Reference($this->getMessageBusServiceName());
	}

	private function getMessageBusServiceName(): string
	{
		if (!class_exists(MessengerExtension::class)) {
			throw new LogicalException('Notifier Messenger integration requires contributte/messenger, install it or disable the integration.');
		}

		$extensions = $this->compiler->getExtensions(MessengerExtension::class);
		if ($extensions === []) {
			throw new LogicalException(sprintf('Notifier Messenger integration requires the "%s" extension to be registered.', MessengerExtension::class));
		}

		return sprintf('%s.bus.%s.bus', array_key_first($extensions), $this->config->messenger->bus);
	}

	/**
	 * @param array<string, mixed> $dsns DSN strings, dynamic parameters or structured DSNs
	 */
	private function addTransports(ChannelTransports $transports, array $dsns): void
	{
		// Dynamic parameters must not be cast to strings
		$dsns = array_map(fn (mixed $dsn): mixed => $dsn instanceof stdClass ? $this->formatDsn($dsn) : $dsn, $dsns);

		$this->getContainerBuilder()->addDefinition($this->prefix($transports->value . '.transports'))
			->setType(Transports::class)
			->setFactory([$this->prefix('@transportFactory'), 'fromStrings'], [$dsns])
			->setAutowired(false);
	}

	/**
	 * @param class-string $class Channel class
	 */
	private function addChannel(string $name, string $class, ChannelTransports $transports, Reference|null $bus): string
	{
		$service = $this->prefix('channel.' . $name);
		$arguments = [$this->prefix('@' . $transports->value . '.transports'), $bus];

		if ($transports === ChannelTransports::Mail) {
			$arguments[] = $this->config->mail->from;
			$arguments[] = $this->config->mail->subjectPrefix;
		}

		$this->getContainerBuilder()->addDefinition($service)
			->setFactory($class, $arguments)
			->setAutowired(false);

		return $service;
	}

	/**
	 * Registers the Messenger handler of messages sent asynchronously
	 *
	 * @param array<string, array{channel: class-string, message: class-string}> $channels
	 */
	private function addMessageHandler(ChannelTransports $transports, array $channels, Reference|null $bus): void
	{
		if ($bus === null || $channels === []) {
			return;
		}

		$tags = array_map(fn (array $channel): array => [
			'bus' => $this->config->messenger->bus,
			'handles' => $channel['message'],
		], array_values($channels));

		$this->getContainerBuilder()->addDefinition($this->prefix($transports->value . '.messageHandler'))
			->setFactory(MessageHandler::class, [$this->prefix('@' . $transports->value . '.transports')])
			->setAutowired(false)
			->addTag(MessengerExtension::HANDLER_TAG, $tags);
	}

	private function formatDsn(stdClass $dsn): Statement
	{
		return new Statement([DsnFormatter::class, 'format'], [
			'scheme' => $dsn->scheme,
			'host' => $dsn->host,
			'user' => $dsn->user,
			'password' => $dsn->password,
			'port' => $dsn->port,
			'path' => $dsn->path,
			'options' => $dsn->options,
		]);
	}

	private function createService(string|Statement $service): string|Statement
	{
		return is_string($service) && !str_starts_with($service, '@') ? new Statement($service) : $service;
	}

}
